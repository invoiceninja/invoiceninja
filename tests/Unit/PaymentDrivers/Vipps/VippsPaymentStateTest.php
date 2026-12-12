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
use App\Models\Invoice;
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\VippsPaymentDriver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Tests for VippsPaymentDriver::processPaymentState, which is shared by the
 * customer return redirect and the webhook. All Vipps calls are faked.
 */
class VippsPaymentStateTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->makeTestData();
        Http::preventStrayRequests();
    }

    public function testCreatedStateReturnsNullAndCreatesNoPayment(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'CREATED', 0, 0);

        $this->assertNull($driver->processPaymentState($hash));
        $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
    }

    public function testAuthorizedPaymentIsCapturedAndRecorded(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 0);

        $payment = $driver->processPaymentState($hash);

        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertEquals(100.00, $payment->amount);
        $this->assertSame($hash->hash, $payment->transaction_reference);
        $this->assertSame(GatewayType::MOBILE_PAYMENT, (int) $payment->gateway_type_id);
        $this->assertSame('vipps-' . $hash->hash, $payment->idempotency_key);
        $this->assertEquals(0, $hash->fee_invoice->fresh()->balance);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/capture')
            && $request->data()['modificationAmount']['value'] === 10000);
    }

    public function testRepeatedProcessingDoesNotDuplicatePaymentOrCapture(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 0);

        $first = $driver->processPaymentState($hash);
        $second = $driver->processPaymentState($hash);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::where('transaction_reference', $hash->hash)->count());

        $captures = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/capture'));
        $this->assertCount(1, $captures);
    }

    public function testAmountMismatchIsRejectedWithoutCaptureOrPayment(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 1, 0);

        try {
            $driver->processPaymentState($hash);
            $this->fail('Expected PaymentFailed was not thrown.');
        } catch (PaymentFailed $e) {
            $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
            $this->assertCount(0, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/capture')));
        }
    }

    public function testAbortedPaymentCreatesNoPayment(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'ABORTED', 0, 0);

        $this->assertNull($driver->processPaymentState($hash));
        $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
    }

    public function testUnconfirmedCaptureDoesNotRecordPayment(): void
    {
        foreach ([[], ['value' => 9900, 'currency' => $this->client->getCurrencyCode()], ['value' => 10000, 'currency' => 'XXX']] as $captured) {
            [$driver, $hash] = $this->buildDriver(100.00);
            $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 0, $captured);

            try {
                $driver->processPaymentState($hash);
                $this->fail('Expected an unconfirmed capture to be rejected.');
            } catch (PaymentFailed $e) {
                $this->assertSame('Vipps capture was not confirmed.', $e->getMessage());
                $this->assertNull($hash->fresh()->payment_id);
                $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
                $this->assertEquals(100, $hash->fee_invoice->fresh()->balance);
            }
        }
    }

    public function testAlreadyCapturedPaymentIsRecordedWithoutAnotherCapture(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 10000);

        $this->assertInstanceOf(Payment::class, $driver->processPaymentState($hash));
        $this->assertCount(0, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/capture')));
    }

    public function testReconciliationUsesTheCompanyDatabaseOnMultiDatabaseInstallations(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 10000);
        $company_database = $driver->company_gateway->company->db;
        $previous_database = config('database.default');
        $previous_multi_db = config('ninja.db.multi_db_enabled');
        config(['ninja.db.multi_db_enabled' => true, 'database.default' => 'unconfigured-webhook-connection']);

        try {
            $payment = $driver->processPaymentState($hash);

            $this->assertSame($company_database, config('database.default'));
            $this->assertSame($company_database, $payment->getConnectionName());
            $this->assertSame($payment->id, $hash->fresh()->payment_id);
            $this->assertEquals(0, $hash->fee_invoice->fresh()->balance);
        } finally {
            config(['ninja.db.multi_db_enabled' => $previous_multi_db, 'database.default' => $previous_database]);
        }
    }

    public function testReconciliationKeepsTheConfiguredConnectionOnSingleDatabaseInstallations(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 10000);
        $database = config('database.default');
        $driver->company_gateway->company->db = 'unconfigured-company-connection';
        config(['ninja.db.multi_db_enabled' => false]);

        $payment = $driver->processPaymentState($hash);

        $this->assertSame($database, config('database.default'));
        $this->assertSame($database, $payment->getConnectionName());
        $this->assertEquals(0, $hash->fee_invoice->fresh()->balance);
    }

    public function testFailedLocalCompletionRollsBackAndCanBeRetried(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 0);
        $fail_once = true;

        Event::listen('eloquent.created: App\\Models\\Payment', function () use (&$fail_once) {
            if ($fail_once) {
                $fail_once = false;
                throw new \RuntimeException('Simulated completion failure.');
            }
        });

        try {
            $driver->processPaymentState($hash);
            $this->fail('Expected the local completion to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated completion failure.', $e->getMessage());
        }

        $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
        $this->assertNull($hash->fresh()->payment_id);
        $this->assertEquals(100, $hash->fee_invoice->fresh()->balance);

        $this->fakeVipps($hash->hash, 'AUTHORIZED', 10000, 10000);
        $payment = $driver->processPaymentState($hash);

        $this->assertSame($payment->id, $hash->fresh()->payment_id);
        $this->assertSame(1, Payment::where('transaction_reference', $hash->hash)->count());
        $this->assertEquals(0, $hash->fee_invoice->fresh()->balance);
    }

    public function testCompletionIsRecheckedAfterCapture(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $currency = $this->client->getCurrencyCode();
        $captured = false;
        $other_payment = null;

        Http::fake(function (Request $request) use ($driver, $hash, $currency, &$captured, &$other_payment) {
            if (str_ends_with($request->url(), '/accesstoken/get')) {
                return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
            }

            if (str_ends_with($request->url(), '/capture')) {
                $captured = true;
                $other_payment = $driver->company_gateway->driver()->processPaymentState($hash);
            }

            return Http::response([
                'state' => 'AUTHORIZED',
                'amount' => ['currency' => $currency, 'value' => 10000],
                'aggregate' => [
                    'authorizedAmount' => ['currency' => $currency, 'value' => 10000],
                    'capturedAmount' => ['currency' => $currency, 'value' => $captured ? 10000 : 0],
                ],
            ]);
        });

        $payment = $driver->processPaymentState($hash);

        $this->assertSame($other_payment->id, $payment->id);
        $this->assertSame(1, Payment::where('transaction_reference', $hash->hash)->count());
        $this->assertEquals(100, $hash->fee_invoice->fresh()->paid_to_date);
    }

    public function testPaymentFromAnotherCompanyIsRejectedBeforeCallingVipps(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $driver->company_gateway->load('company');
        $driver->company_gateway->company_id = 0;
        Http::fake();

        try {
            $driver->processPaymentState($hash);
            $this->fail('Expected the company mismatch to be rejected.');
        } catch (PaymentFailed $e) {
            Http::assertNothingSent();
        }
    }

    public function testWebhookWithInvalidSignatureIsRejected(): void
    {
        [$driver] = $this->buildDriver(100.00);

        $request = \App\Http\Requests\Payments\PaymentWebhookRequest::create(
            '/api/v1/payment_webhook/x/y',
            'POST',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=bad'],
            '{"reference":"abc"}'
        );

        $response = $driver->processWebhookRequest($request);

        $this->assertSame(401, $response->getStatusCode());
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
            'webhookSecret' => 'test-webhook-secret',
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

    private function fakeVipps(string $reference, string $state, int $authorized, int $captured, ?array $capture_result = null): void
    {
        $currency = $this->client->getCurrencyCode();

        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/capture' => Http::response(['aggregate' => ['capturedAmount' => $capture_result ?? ['currency' => $currency, 'value' => $authorized]]]),
            '*/epayment/v1/payments/*' => Http::response([
                'reference' => $reference,
                'state' => $state,
                'amount' => ['currency' => $currency, 'value' => $authorized],
                'aggregate' => [
                    'authorizedAmount' => ['currency' => $currency, 'value' => $authorized],
                    'capturedAmount' => ['currency' => $currency, 'value' => $captured],
                ],
            ]),
        ]);
    }
}
