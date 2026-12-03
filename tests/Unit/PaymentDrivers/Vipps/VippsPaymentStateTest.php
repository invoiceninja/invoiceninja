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
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\VippsPaymentDriver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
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

        $this->makeTestData();
        Cache::flush();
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

    public function testAbortedPaymentThrowsAndCreatesNoPayment(): void
    {
        [$driver, $hash] = $this->buildDriver(100.00);
        $this->fakeVipps($hash->hash, 'ABORTED', 0, 0);

        try {
            $driver->processPaymentState($hash);
            $this->fail('Expected PaymentFailed was not thrown.');
        } catch (PaymentFailed $e) {
            $this->assertSame(0, Payment::where('transaction_reference', $hash->hash)->count());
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

        $hash = PaymentHash::create([
            'company_id' => $this->company->id,
            'hash' => str()->random(32),
            'data' => json_decode(json_encode([
                'amount_with_fee' => $amount_with_fee,
                'invoices' => [],
            ])),
        ]);

        $driver = new VippsPaymentDriver($cg, $this->client, null);
        $driver->setPaymentHash($hash);
        $driver->setPaymentMethod(GatewayType::MOBILE_PAYMENT);

        return [$driver, $hash];
    }

    private function fakeVipps(string $reference, string $state, int $authorized, int $captured): void
    {
        $currency = $this->client->getCurrencyCode();

        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/capture' => Http::response(['reference' => $reference]),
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
