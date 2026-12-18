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

namespace Tests\Feature\PaymentDrivers\TensorustPay;

use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\TensorustPayPaymentDriver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\MockAccountData;
use Tests\TestCase;

class TensorustPayWebhookTest extends TestCase
{
    use MockAccountData;
    use DatabaseTransactions;

    private const GATEWAY_KEY = 'tnsrstpyi47qvgsjsycirkn91vp953hx';

    private const API_KEY = 'tpk_testtesttesttesttesttesttesttesttesttest';

    private const WEBHOOK_SECRET = 'whsec_testtesttesttesttesttesttesttesttesttest';

    private CompanyGateway $company_gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        if (! Gateway::find(70)) {
            $gateway = new Gateway();
            $gateway->id = 70;
            $gateway->name = 'Tensorust Pay';
            $gateway->key = self::GATEWAY_KEY;
            $gateway->provider = 'TensorustPay';
            $gateway->is_offsite = true;
            $gateway->fields = json_encode(['apiKey' => '', 'webhookSecret' => '']);
            $gateway->visible = 1;
            $gateway->default_gateway_type_id = GatewayType::CRYPTO;
            $gateway->save();
        }

        $this->company_gateway = new CompanyGateway();
        $this->company_gateway->company_id = $this->company->id;
        $this->company_gateway->user_id = $this->user->id;
        $this->company_gateway->gateway_key = self::GATEWAY_KEY;
        $this->company_gateway->config = encrypt(json_encode([
            'apiKey' => self::API_KEY,
            'webhookSecret' => self::WEBHOOK_SECRET,
        ]));
        $this->company_gateway->fees_and_limits = '';
        $this->company_gateway->save();
    }

    private function makePaymentHash(string $hash, float $amount = 100.00): PaymentHash
    {
        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
        ]);

        $payment_hash = new PaymentHash();
        $payment_hash->hash = $hash;
        $payment_hash->fee_invoice_id = $invoice->id;
        $payment_hash->fee_total = 0;
        $payment_hash->data = [
            'amount_with_fee' => $amount,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'invoice_number' => $invoice->number, 'amount' => $amount]],
        ];
        $payment_hash->save();

        return $payment_hash;
    }

    /** An invoice.paid event as Tensorust Pay sends it. */
    private function paidEvent(string $order_id, string $invoice_id, string $amount = '100'): string
    {
        return json_encode([
            'type' => 'invoice.paid',
            'created' => '2026-12-07T15:00:00.000Z',
            'invoice' => [
                'id' => $invoice_id,
                'status' => 'paid',
                'store' => 'st_AbCdEfGhIjKlMnOpQrSt',
                'order_id' => $order_id,
                'amount' => $amount,
                'currency' => $this->client->getCurrencyCode(),
                'payout' => ['asset' => 'usdc-base', 'amount_formatted' => $amount],
                'payment' => ['asset' => 'btc-bitcoin', 'in_tx' => 'txin', 'out_tx' => '0xout'],
                'pay_url' => 'https://qstate.tensorust.com/pay/'.$invoice_id,
            ],
        ]);
    }

    private function sign(string $body, string $secret = self::WEBHOOK_SECRET, ?int $t = null): string
    {
        $t ??= time();

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $secret);
    }

    private function postWebhook(string $body, string $signature)
    {
        return $this->call(
            'POST',
            route('payment_webhook', [
                'company_key' => $this->company->company_key,
                'company_gateway_id' => $this->encodePrimaryKey($this->company_gateway->id),
            ]),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TENSORUST_SIGNATURE' => $signature],
            $body,
        );
    }

    public function testSignatureMatchesTheTensorustPaySigner(): void
    {
        // Produced by Tensorust Pay's signer (service/lib/pay/core.js signWebhook) for this body and secret at t=1800000000.
        $body = '{"type":"invoice.paid","created":"2027-01-15T08:00:00.000Z","invoice":{"id":"inv_AbCdEfGhIjKlMnOpQrSt","status":"paid","store":"st_AbCdEfGhIjKlMnOpQrSt","order_id":"pay_123_1","amount":"49.99","currency":"USD","pay_url":"https://qstate.tensorust.com/pay/inv_AbCdEfGhIjKlMnOpQrSt","payment":{"asset":"btc-bitcoin","deposit_address":"bc1qexample","request_id":"0xabc","in_tx":"txin","out_tx":"0xout","receipt_sha256":null}}}';
        $header = 't=1800000000,v1=19feb5bedb4f3048495a887fc92d78f5941fd7b34a69d5d524088a7d14f4d387';

        $this->assertTrue(TensorustPayPaymentDriver::verifySignature(self::WEBHOOK_SECRET, $body, $header, 1800000000));
        $this->assertFalse(TensorustPayPaymentDriver::verifySignature(self::WEBHOOK_SECRET, str_replace('49.99', '4.99', $body), $header, 1800000000));
        $this->assertFalse(TensorustPayPaymentDriver::verifySignature('whsec_other', $body, $header, 1800000000));
        $this->assertFalse(TensorustPayPaymentDriver::verifySignature(self::WEBHOOK_SECRET, $body, $header, 1800000000 + 2 * 86400));
        $this->assertFalse(TensorustPayPaymentDriver::verifySignature(self::WEBHOOK_SECRET, $body, 'garbage', 1800000000));
        $this->assertFalse(TensorustPayPaymentDriver::verifySignature(self::WEBHOOK_SECRET, $body, null, 1800000000));
    }

    public function testSignedInvoicePaidCreatesOnePayment(): void
    {
        $hash = str_repeat('a', 32);
        $this->makePaymentHash($hash);

        $body = $this->paidEvent($hash, 'inv_aaaaaaaaaaaaaaaaaaaa');

        $this->postWebhook($body, $this->sign($body))->assertStatus(200);

        $payment = Payment::where('transaction_reference', 'inv_aaaaaaaaaaaaaaaaaaaa')->first();
        $this->assertNotNull($payment);
        $this->assertEquals(100.00, (float) $payment->amount);
        $this->assertEquals(Payment::STATUS_COMPLETED, $payment->status_id);
        $this->assertEquals(GatewayType::CRYPTO, $payment->gateway_type_id);

        $this->postWebhook($body, $this->sign($body))->assertStatus(200);
        $this->assertEquals(1, Payment::where('transaction_reference', 'inv_aaaaaaaaaaaaaaaaaaaa')->count());
    }

    public function testBadSignatureIsRejected(): void
    {
        $hash = str_repeat('b', 32);
        $this->makePaymentHash($hash);

        $body = $this->paidEvent($hash, 'inv_bbbbbbbbbbbbbbbbbbbb');

        $this->postWebhook($body, $this->sign($body, 'whsec_wrongwrongwrongwrongwrongwrongwrongwron'))->assertStatus(401);
        $this->postWebhook($body, '')->assertStatus(401);
        $this->assertNull(Payment::where('transaction_reference', 'inv_bbbbbbbbbbbbbbbbbbbb')->first());
    }

    public function testAmountMismatchIsRejected(): void
    {
        $hash = str_repeat('c', 32);
        $this->makePaymentHash($hash, 100.00);

        $body = $this->paidEvent($hash, 'inv_cccccccccccccccccccc', '50');

        $this->postWebhook($body, $this->sign($body))->assertStatus(422);
        $this->assertNull(Payment::where('transaction_reference', 'inv_cccccccccccccccccccc')->first());
    }

    public function testPaymentResponseCreatesAnInvoiceAndRedirectsToThePaymentPage(): void
    {
        $hash = str_repeat('d', 32);
        $payment_hash = $this->makePaymentHash($hash, 49.5);

        Http::fake([
            'qstate.tensorust.com/api/pay/invoice' => Http::response([
                'id' => 'inv_dddddddddddddddddddd',
                'status' => 'open',
                'pay_url' => 'https://qstate.tensorust.com/pay/inv_dddddddddddddddddddd',
            ], 201),
        ]);

        $driver = $this->company_gateway->driver($this->client);
        $driver->setPaymentHash($payment_hash);
        $driver->setPaymentMethod(GatewayType::CRYPTO);

        $request = PaymentResponseRequest::create('/client/payments/process/response', 'POST', ['payment_hash' => $hash]);
        $request->setContainer(app());

        $response = $driver->processPaymentResponse($request);

        $this->assertSame('https://qstate.tensorust.com/pay/inv_dddddddddddddddddddd', $response->getTargetUrl());

        Http::assertSent(function (Request $request) use ($hash) {
            return $request->url() === 'https://qstate.tensorust.com/api/pay/invoice'
                && $request->hasHeader('Authorization', 'Bearer '.self::API_KEY)
                && $request['order_id'] === $hash
                && $request['amount'] === '49.50'
                && $request['currency'] === $this->client->getCurrencyCode()
                && $request['partner'] === 'invoiceninja'
                && str_contains($request['webhook_url'], '/payment_webhook/'.$this->company->company_key.'/');
        });

        $this->assertSame('inv_dddddddddddddddddddd', $payment_hash->fresh()->data->tensorust_pay_invoice);
    }

    public function testAuthChecksTheStoreKey(): void
    {
        Http::fake([
            'qstate.tensorust.com/api/pay/stores' => Http::sequence()
                ->push(['store' => ['id' => 'st_AbCdEfGhIjKlMnOpQrSt']], 200)
                ->push(['error' => 'unknown API key'], 401),
        ]);

        $this->assertSame('ok', (new TensorustPayPaymentDriver($this->company_gateway))->auth());
        $this->assertSame('error', (new TensorustPayPaymentDriver($this->company_gateway))->auth());

        $unconfigured = new CompanyGateway();
        $unconfigured->setConfig(['apiKey' => self::API_KEY, 'webhookSecret' => '']);
        $this->assertSame('error', (new TensorustPayPaymentDriver($unconfigured))->auth());
    }
}
