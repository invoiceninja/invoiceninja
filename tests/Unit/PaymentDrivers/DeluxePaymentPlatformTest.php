<?php

namespace Tests\Unit\PaymentDrivers;

use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\Currency;
use App\Models\Payment;
use App\PaymentDrivers\DeluxePaymentPlatform\Jobs\DeluxeWebhook;
use App\PaymentDrivers\DeluxePaymentPlatformPaymentDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeluxePaymentPlatformTest extends TestCase
{
    public function testAuthRequestsSandboxClientCredentialsToken(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'bearer-token'], 200)]);

        $this->assertSame('ok', $this->driver()->auth());

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://sandbox.api.deluxe.com/secservices/oauth2/v2/token'
                && $request['grant_type'] === 'client_credentials'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-id:client-secret'));
        });
    }

    public function testAuthUsesProductionTokenUrlOutsideTestMode(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'bearer-token'], 200)]);

        $this->assertSame('ok', $this->driver(['testMode' => false])->auth());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.deluxe.com/secservices/oauth2/v2/token');
    }

    public function testAuthFailsWhenDeluxeRejectsCredentials(): void
    {
        Http::fake(['*' => Http::response(['error' => 'invalid_client'], 401)]);

        $this->assertNotSame('ok', $this->driver()->auth());
    }

    public function testAuthFailsWithoutCredentials(): void
    {
        Http::fake();

        $this->assertSame('error', $this->driver(['clientSecret' => ''])->auth());

        Http::assertNothingSent();
    }

    public function testWebhookIgnoresUnknownEventsWithoutCallingDeluxe(): void
    {
        Http::fake();

        $response = $this->driver()->processWebhookRequest($this->webhook(['EventType' => 'SOMETHING_ELSE', 'TransactionId' => 'abc']));

        $this->assertSame(200, $response->getStatusCode());
        Http::assertNothingSent();
    }

    public function testAchRejectWebhooksAreIgnored(): void
    {
        // Deluxe does not send ACH rejections; failed ACH debits are found by CheckACHStatus.
        Http::fake();

        $response = $this->driver()->processWebhookRequest($this->webhook(['EventType' => 'ACH REJECT', 'TransactionId' => 'abc']));

        $this->assertSame(200, $response->getStatusCode());
        Http::assertNothingSent();
    }

    public function testWebhookQueuesJobAndRespondsWithoutCallingDeluxe(): void
    {
        Http::fake();
        Bus::fake();

        $response = $this->driver()->processWebhookRequest($this->webhook([
            'EventType' => 'Transaction',
            'TransactionId' => 'abc-123',
            'Status' => 'APPROVED',
            'TransactionAmount' => '100.00',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Webhook queued', $response->getData(true)['message']);
        Http::assertNothingSent();

        Bus::assertDispatched(DeluxeWebhook::class, function (DeluxeWebhook $job) {
            return $job->transaction_id === 'abc-123'
                && $job->company_key === 'company-key'
                && $job->company_gateway_id === 1;
        });
    }

    public function testIgnoredWebhooksQueueNothing(): void
    {
        Bus::fake();

        $this->driver()->processWebhookRequest($this->webhook(['EventType' => 'Transaction']));

        Bus::assertNotDispatched(DeluxeWebhook::class);
    }

    public function testNotificationVerifiesTransactionWithDeluxeBeforeRecording(): void
    {
        Http::fake([
            '*/oauth2/v2/token' => Http::response(['access_token' => 'bearer-token'], 200),
            '*/payments/search' => Http::response(['data' => ['payments' => []]], 200),
        ]);

        $this->assertSame('Transaction not found', $this->driver()->processTransactionNotification('forged-transaction'));

        Http::assertSent(function (Request $request) {
            return str_ends_with($request->url(), '/dpp/v1/payments/search')
                && $request['paymentId'] === 'forged-transaction'
                && $request->hasHeader('Authorization', 'Bearer bearer-token')
                && $request->hasHeader('partnerToken', 'partner-token');
        });
    }

    public function testNotificationThrowsWhenDeluxeApiFailsSoTheJobRetries(): void
    {
        Http::fake([
            '*/oauth2/v2/token' => Http::response(['access_token' => 'bearer-token'], 200),
            '*/payments/search' => Http::response(['message' => 'Service unavailable'], 503),
        ]);

        $this->expectException(RequestException::class);

        $this->driver()->processTransactionNotification('abc-123');
    }

    public function testApprovedRefundSucceedsForTheApprovedAmount(): void
    {
        Bus::fake();
        $this->fakeRefund(['amountApproved' => 100.00, 'responseCode' => 0, 'authResponse' => 'APPROVED', 'responseMessage' => null]);

        $result = $this->driver()->refund($this->payment(), 100);

        $this->assertTrue($result['success']);
        $this->assertSame(100.0, $result['amount']);
        $this->assertSame('refund-payment-id', $result['transaction_reference']);

        Http::assertSent(function (Request $request) {
            return str_ends_with($request->url(), '/dpp/v1/refunds')
                && $request['paymentId'] === 'original-payment-id'
                && $request['amount'] === ['amount' => 100.0, 'currency' => 'USD'];
        });
    }

    public function testDeclinedRefundFails(): void
    {
        Bus::fake();
        $this->fakeRefund(['amountApproved' => 0, 'responseCode' => 5, 'authResponse' => 'DECLINED', 'responseMessage' => 'Refund declined']);

        $result = $this->driver()->refund($this->payment(), 100);

        $this->assertFalse($result['success']);
        $this->assertSame('Refund declined', $result['description']);
        $this->assertArrayNotHasKey('amount', $result);
    }

    public function testRefundWithoutResponseCodeFails(): void
    {
        Bus::fake();
        $this->fakeRefund(['amountApproved' => 100.00]);

        $this->assertFalse($this->driver()->refund($this->payment(), 100)['success']);
    }

    public function testPartiallyApprovedRefundReturnsTheApprovedAmount(): void
    {
        Bus::fake();
        $this->fakeRefund(['amountApproved' => 25.00, 'responseCode' => 0, 'authResponse' => 'APPROVED', 'responseMessage' => null]);

        $result = $this->driver()->refund($this->payment(), 100);

        $this->assertTrue($result['success']);
        $this->assertSame(25.0, $result['amount']);
    }

    public function testRefundNeverReportsMoreThanRequested(): void
    {
        Bus::fake();
        $this->fakeRefund(['amountApproved' => 150.00, 'responseCode' => 0, 'authResponse' => 'APPROVED', 'responseMessage' => null]);

        $this->assertSame(100.0, $this->driver()->refund($this->payment(), 100)['amount']);
    }

    public function testTransactionStatusMapping(): void
    {
        $driver = $this->driver();

        $this->assertSame('completed', $driver->transactionStatus(['isAch' => false, 'payment' => ['isSuccessful' => true, 'authResponse' => 'APPROVED 123456']]));
        $this->assertSame('failed', $driver->transactionStatus(['isAch' => false, 'payment' => ['isSuccessful' => false, 'authResponse' => 'DECLINED']]));
        $this->assertSame('pending', $driver->transactionStatus(['isAch' => true, 'payment' => ['isSuccessful' => false, 'authResponse' => 'PENDING']]));
        $this->assertSame('completed', $driver->transactionStatus(['isAch' => true, 'payment' => ['isSuccessful' => false, 'settled' => true, 'authResponse' => 'PENDING']]));
        $this->assertSame('failed', $driver->transactionStatus(['isAch' => true, 'payment' => ['isSuccessful' => false, 'authResponse' => 'REJECTED']]));
        $this->assertSame('voided', $driver->transactionStatus(['isAch' => false, 'payment' => ['isSuccessful' => false, 'authResponse' => 'VOIDED 123456']]));
        $this->assertSame('failed', $driver->transactionStatus(['isAch' => false, 'payment' => ['isSuccessful' => false, 'authResponse' => 'REQUEST DECLINED!']]));
    }

    private function driver(array $config = []): DeluxePaymentPlatformPaymentDriver
    {
        $gateway = new CompanyGateway();
        $gateway->id = 1;
        $gateway->setConfig(array_merge([
            'partnerToken' => 'partner-token',
            'clientId' => 'client-id',
            'clientSecret' => 'client-secret',
            'testMode' => true,
        ], $config));

        $company = new Company();
        $company->company_key = 'company-key';
        $gateway->setRelation('company', $company);

        return new DeluxePaymentPlatformPaymentDriver($gateway);
    }

    private function payment(): Payment
    {
        $currency = new Currency();
        $currency->code = 'USD';

        $payment = new Payment();
        $payment->transaction_reference = 'original-payment-id';
        $payment->setRelation('currency', $currency);
        $payment->setRelation('client', null);
        $payment->setRelation('company', new Company());

        return $payment;
    }

    private function fakeRefund(array $response): void
    {
        Http::fake([
            '*/oauth2/v2/token' => Http::response(['access_token' => 'bearer-token'], 200),
            '*/refunds' => Http::response(array_merge([
                'paymentId' => 'refund-payment-id',
                'parentPaymentId' => 'original-payment-id',
                'orderId' => 'order-1',
                'batchNumber' => 1234,
                'requestId' => 'a2406639-8692-4e1c-978d-1805eb13efdf',
            ], $response), 200),
        ]);
    }

    private function webhook(array $payload): HttpRequest
    {
        return HttpRequest::create('/payment_webhook/company/gateway', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
    }
}
