<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit\PaymentDrivers\Vipps;

use App\Exceptions\PaymentFailed;
use App\Factory\InvoiceFactory;
use App\Http\Requests\Payments\PaymentWebhookRequest;
use App\Libraries\MultiDB;
use App\Models\CompanyGateway;
use App\Models\Currency;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\Vipps\MobilePayment;
use App\PaymentDrivers\VippsPaymentDriver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Tests for the Vipps payment method (paymentData), the webhook entry point
 * with a valid signature, and refunds. All Vipps calls are faked.
 */
class VippsMobilePaymentTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private const WEBHOOK_SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->makeTestData();
        Http::preventStrayRequests();
    }

    public function testPaymentDataCreatesVippsPaymentAndStoresRedirectUrl(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(125.50);
        $this->fakeCreatePayment($hash->hash);

        $data = (new MobilePayment($driver))->paymentData([]);

        $this->assertSame('https://pay-mt.vipps.no/redirect', $data['redirect_url']);
        $this->assertSame('https://pay-mt.vipps.no/redirect', $hash->fresh()->data->vipps_redirect_url);

        Http::assertSent(function (Request $request) use ($hash) {
            if (! str_ends_with($request->url(), '/epayment/v1/payments')) {
                return false;
            }

            $body = $request->data();

            return $body['reference'] === $hash->hash
                && $body['amount'] === ['currency' => 'NOK', 'value' => 12550]
                && str_contains($body['returnUrl'], 'payment_hash=' . $hash->hash)
                && str_contains($body['returnUrl'], 'payment_method_id=' . GatewayType::MOBILE_PAYMENT);
        });
    }

    public function testPaymentDataReusesStoredRedirectUrl(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeCreatePayment($hash->hash);

        $method = new MobilePayment($driver);
        $first = $method->paymentData([]);
        $second = $method->paymentData([]);

        $this->assertSame($first['redirect_url'], $second['redirect_url']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/epayment/v1/payments')));
    }

    public function testPaymentDataRejectsUnsupportedCurrencyWithoutCallingVipps(): void
    {
        $this->setClientCurrency('USD');
        [$driver] = $this->buildDriver(100.00);
        Http::fake();

        try {
            (new MobilePayment($driver))->paymentData([]);
            $this->fail('Expected PaymentFailed was not thrown.');
        } catch (PaymentFailed $e) {
            Http::assertNothingSent();
        }
    }

    public function testValidWebhookBehindTrustedProxyCapturesAndRecordsPayment(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeAuthorized($hash->hash, 10000);

        $request = $this->signedWebhookRequest(['reference' => $hash->hash], self::WEBHOOK_SECRET, $driver->company_gateway->webhookUrl());
        $request->server->set('REMOTE_ADDR', '127.0.0.1');
        $request->server->set('HTTP_X_FORWARDED_HOST', $request->getHttpHost());
        $request->server->set('HTTP_X_FORWARDED_PROTO', $request->getScheme());
        $request->server->set('HTTP_X_FORWARDED_PORT', $request->getPort());
        config(['ninja.trusted_proxies' => ['127.0.0.1']]);
        $databases = MultiDB::$dbs;
        MultiDB::$dbs = [config('database.default')];

        try {
            $internal_url = 'http://internal-proxy.invalid:8000' . $request->getRequestUri();
            $response = $this->call('POST', $internal_url, [], [], [], $request->server->all(), $request->getContent());
            config(['ninja.trusted_proxies' => []]);
            $untrusted_response = $this->call('POST', $internal_url, [], [], [], $request->server->all(), $request->getContent());
        } finally {
            MultiDB::$dbs = $databases;
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(401, $untrusted_response->getStatusCode());
        $this->assertSame(1, Payment::where('transaction_reference', $hash->hash)->count());
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/capture')));
        $this->assertEquals(0, $hash->fee_invoice->fresh()->balance);
    }

    public function testTerminalWebhooksAreAcknowledgedWithoutCreatingPayment(): void
    {
        foreach (['ABORTED', 'EXPIRED', 'TERMINATED'] as $state) {
            [$driver, $hash] = $this->buildDriver(100.00);
            Http::fake([
                '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
                '*/epayment/v1/payments/*' => Http::response(['state' => $state]),
            ]);

            $response = $driver->company_gateway->driver()->processWebhookRequest($this->signedWebhookRequest(['reference' => $hash->hash]));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertNull($hash->fresh()->payment_id);
            $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
        }
    }

    public function testWebhookCannotProcessAnotherCompanysPaymentHash(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $driver->company_gateway->company_id = 0;
        Http::fake();

        $response = $driver->processWebhookRequest($this->signedWebhookRequest(['reference' => $hash->hash]));

        $this->assertSame(404, $response->getStatusCode());
        Http::assertNothingSent();
    }

    public function testValidWebhookIsIdempotent(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeAuthorized($hash->hash, 10000);

        $driver->processWebhookRequest($this->signedWebhookRequest(['reference' => $hash->hash]));
        $driver->processWebhookRequest($this->signedWebhookRequest(['reference' => $hash->hash]));

        $this->assertSame(1, Payment::where('transaction_reference', $hash->hash)->count());
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/capture')));
    }

    public function testValidWebhookForUnknownReferenceReturns404(): void
    {
        $this->setClientCurrency('NOK');
        [$driver] = $this->buildDriver(100.00);
        Http::fake();

        $response = $driver->processWebhookRequest($this->signedWebhookRequest(['reference' => 'does-not-exist']));

        $this->assertSame(404, $response->getStatusCode());
        Http::assertNothingSent();
    }

    public function testWebhookSignedWithWrongSecretIsRejected(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(100.00);
        Http::fake();

        $response = $driver->processWebhookRequest($this->signedWebhookRequest(['reference' => $hash->hash], 'wrong-secret'));

        $this->assertSame(401, $response->getStatusCode());
        Http::assertNothingSent();
    }

    public function testRefundUsesOriginalCurrencyAfterClientCurrencyChanges(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeAuthorized($hash->hash, 10000);
        $payment = $driver->processPaymentState($hash);
        $this->setClientCurrency('DKK');
        $payment->load('client');

        $result = $driver->refund($payment, 40.00);

        $this->assertTrue($result['success']);
        $this->assertSame($hash->hash, $result['transaction_reference']);
        $this->assertEquals(40.00, $result['amount']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/refund')
            && $request->data()['modificationAmount'] === ['currency' => 'NOK', 'value' => 4000]);
    }

    public function testCreateWebhooksRegistersUrlAndStoresSecret(): void
    {
        [$driver] = $this->buildDriver(100.00);
        $driver->company_gateway->setConfigField('webhookSecret', '');
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/webhooks/v1/webhooks' => Http::response(['id' => 'wh-1', 'secret' => 'issued-secret']),
        ]);

        $driver->createWebhooks();

        $this->assertSame('issued-secret', $driver->company_gateway->fresh()->getConfigField('webhookSecret'));

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/webhooks/v1/webhooks')
            && $request->data()['url'] === $driver->company_gateway->webhookUrl()
            && in_array('epayments.payment.authorized.v1', $request->data()['events'], true));
    }

    public function testCreateWebhooksSkipsWhenSecretAlreadyStored(): void
    {
        [$driver] = $this->buildDriver(100.00);
        Http::fake();

        $driver->createWebhooks();

        Http::assertNothingSent();
        $this->assertSame(self::WEBHOOK_SECRET, $driver->company_gateway->getConfigField('webhookSecret'));
    }

    public function testWebhookRegistrationDoesNotSendIdempotencyKey(): void
    {
        [$driver] = $this->buildDriver(100.00);
        $driver->company_gateway->setConfigField('webhookSecret', '');
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/webhooks/v1/webhooks' => Http::response(['id' => 'wh-1', 'secret' => 'issued-secret']),
        ]);

        $driver->createWebhooks();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/webhooks/v1/webhooks')
            && ! $request->hasHeader('Idempotency-Key')
            && $request->hasHeader('Authorization')
            && $request->hasHeader('Ocp-Apim-Subscription-Key')
            && $request->hasHeader('Merchant-Serial-Number'));
    }

    public function testRegisterWebhookCommandRegistersAndStoresSecret(): void
    {
        [$driver] = $this->buildDriver(100.00);
        $driver->company_gateway->setConfigField('webhookSecret', '');
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/webhooks/v1/webhooks' => Http::response(['id' => 'wh-1', 'secret' => 'issued-secret']),
        ]);

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => $driver->company_gateway->hashed_id])
            ->assertExitCode(0);

        $this->assertSame('issued-secret', $driver->company_gateway->fresh()->getConfigField('webhookSecret'));
    }

    public function testRegisterWebhookCommandRefusesWhenSecretAlreadyStored(): void
    {
        [$driver] = $this->buildDriver(100.00);
        Http::fake();

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => $driver->company_gateway->hashed_id])
            ->assertExitCode(1);

        Http::assertNothingSent();
        $this->assertSame(self::WEBHOOK_SECRET, $driver->company_gateway->fresh()->getConfigField('webhookSecret'));
    }

    public function testRegisterWebhookCommandFailsForUnknownGateway(): void
    {
        Http::fake();

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => 'doesnotexist'])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function testRegisterWebhookCommandRequiresDatabaseOnMultiDatabaseInstallations(): void
    {
        config(['ninja.db.multi_db_enabled' => true]);
        Http::fake();

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => 'unused'])
            ->expectsOutput('Specify --database when using multiple databases.')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function testRegisterWebhookCommandUsesSpecifiedDatabase(): void
    {
        [$driver] = $this->buildDriver(100.00);
        $driver->company_gateway->setConfigField('webhookSecret', '');
        $database = config('database.default');
        config(['ninja.db.multi_db_enabled' => true, 'database.default' => 'unconfigured']);
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/webhooks/v1/webhooks' => Http::response(['id' => 'wh-1', 'secret' => 'issued-secret']),
        ]);

        try {
            $this->artisan('ninja:vipps-register-webhook', [
                'company_gateway_id' => $driver->company_gateway->hashed_id,
                '--database' => $database,
            ])->assertExitCode(0);

            $this->assertSame('issued-secret', $driver->company_gateway->fresh()->getConfigField('webhookSecret'));
        } finally {
            config(['database.default' => $database]);
        }
    }

    public function testRegisterWebhookCommandRejectsDeletedGateways(): void
    {
        [$driver] = $this->buildDriver(100.00);
        $driver->company_gateway->is_deleted = true;
        $driver->company_gateway->save();
        Http::fake();

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => $driver->company_gateway->hashed_id])
            ->assertExitCode(1);

        $driver->company_gateway->is_deleted = false;
        $driver->company_gateway->save();
        $driver->company_gateway->delete();

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => $driver->company_gateway->hashed_id])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function testRegisterWebhookCommandFailsWhenSecretIsMissingFromResponse(): void
    {
        [$driver] = $this->buildDriver(100.00);
        $driver->company_gateway->setConfigField('webhookSecret', '');
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/webhooks/v1/webhooks' => Http::response(['id' => 'wh-1']),
        ]);

        $this->artisan('ninja:vipps-register-webhook', ['company_gateway_id' => $driver->company_gateway->hashed_id])
            ->assertExitCode(1);

        $this->assertEmpty($driver->company_gateway->fresh()->getConfigField('webhookSecret'));
    }

    public function testRefundFailureIsReportedNotThrown(): void
    {
        $this->setClientCurrency('NOK');
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeAuthorized($hash->hash, 10000, 400);
        $payment = $driver->processPaymentState($hash);

        $result = $driver->refund($payment, 12.30);

        $this->assertFalse($result['success']);
        $this->assertNull($result['transaction_reference']);
    }

    public function testRefundWithoutReferenceFailsWithoutCallingVipps(): void
    {
        $this->setClientCurrency('NOK');
        [$driver] = $this->buildDriver(100.00);
        Http::fake();

        $payment = new Payment();
        $payment->transaction_reference = '';

        $result = $driver->refund($payment, 10.00);

        $this->assertFalse($result['success']);
        Http::assertNothingSent();
    }

    private function setClientCurrency(string $code): void
    {
        $settings = $this->client->settings;
        $settings->currency_id = (string) Currency::where('code', $code)->firstOrFail()->id;
        $this->client->settings = $settings;
        $this->client->save();
        $this->client->refresh();
    }

    /**
     * @return array{0: VippsPaymentDriver, 1: PaymentHash}
     */
    private function buildDriver(float $amount_with_fee): array
    {
        $gateway = Gateway::find(70);

        if (! $gateway) {
            $this->markTestSkipped('Vipps gateway (id 70) is not seeded in the test database.');
        }

        $cg = new CompanyGateway();
        $cg->company_id = $this->company->id;
        $cg->user_id = $this->user->id;
        $cg->gateway_key = $gateway->key;
        $cg->setConfig([
            'clientId' => 'test-client',
            'clientSecret' => 'test-secret',
            'subscriptionKey' => 'test-sub',
            'merchantSerialNumber' => '123456',
            'webhookSecret' => self::WEBHOOK_SECRET,
            'testMode' => true,
        ]);
        $cg->save();

        $invoice = InvoiceFactory::create($this->company->id, $this->user->id);
        $invoice->client_id = $this->client->id;
        $invoice->number = 'VIPPS-' . str()->random(12);
        $invoice->status_id = Invoice::STATUS_SENT;
        $invoice->amount = $amount_with_fee;
        $invoice->balance = $amount_with_fee;
        $invoice->save();

        $hash = PaymentHash::create([
            'hash' => str()->random(32),
            'fee_total' => 0,
            'fee_invoice_id' => $invoice->id,
            'data' => [
                'amount_with_fee' => $amount_with_fee,
                'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $amount_with_fee]],
            ],
        ]);

        $driver = new VippsPaymentDriver($cg, $this->client, null);
        $driver->setPaymentHash($hash);
        $driver->setPaymentMethod(GatewayType::MOBILE_PAYMENT);

        return [$driver, $hash];
    }

    private function fakeCreatePayment(string $reference): void
    {
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/epayment/v1/payments' => Http::response(['reference' => $reference, 'redirectUrl' => 'https://pay-mt.vipps.no/redirect']),
        ]);
    }

    private function fakeAuthorized(string $reference, int $minor, int $refund_status = 200): void
    {
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/capture' => Http::response(['aggregate' => ['capturedAmount' => ['currency' => 'NOK', 'value' => $minor]]]),
            '*/refund' => Http::response(['reference' => $reference], $refund_status),
            '*/epayment/v1/payments/*' => Http::response([
                'reference' => $reference,
                'state' => 'AUTHORIZED',
                'amount' => ['currency' => 'NOK', 'value' => $minor],
                'aggregate' => [
                    'authorizedAmount' => ['currency' => 'NOK', 'value' => $minor],
                    'capturedAmount' => ['currency' => 'NOK', 'value' => 0],
                ],
            ]),
        ]);
    }

    /**
     * Builds a webhook request signed the way Vipps documents it, independently of VippsApi.
     */
    private function signedWebhookRequest(array $payload, string $secret = self::WEBHOOK_SECRET, string $url = 'https://ninja.example.test/api/v1/payment_webhook/key/gw'): PaymentWebhookRequest
    {
        $body = json_encode($payload + ['name' => 'epayments.payment.authorized.v1']);
        $path = parse_url($url, PHP_URL_PATH);
        $host = parse_url($url, PHP_URL_HOST);
        if ($port = parse_url($url, PHP_URL_PORT)) {
            $host .= ':' . $port;
        }
        $date = 'Tue, 01 Dec 2026 10:00:00 GMT';
        $content_hash = base64_encode(hash('sha256', $body, true));

        $signed = "POST\n{$path}\n{$date};{$host};{$content_hash}";
        $signature = base64_encode(hash_hmac('sha256', $signed, $secret, true));

        return PaymentWebhookRequest::create(
            $url,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_MS_DATE' => $date,
                'HTTP_X_MS_CONTENT_SHA256' => $content_hash,
                'HTTP_AUTHORIZATION' => 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=' . $signature,
            ],
            $body
        );
    }
}
