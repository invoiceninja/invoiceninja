<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\PaymentDrivers\BinancePayPaymentDriver;
use Illuminate\Support\Facades\Http;
use IpSistemas\BinancePay\Client\BinancePayClient;
use Tests\TestCase;

class BinancePayTest extends TestCase
{
    public function test_sign_payload_matches_binance_hmac_sha512_spec(): void
    {
        $client = new BinancePayClient('test-api-key', 'test-secret-key');
        $timestamp = '1700000000000';
        $nonce = 'nonce1234567890';
        $body = '{"merchantContractCode":"hash_1"}';

        $expected = strtoupper(hash_hmac('sha512', "{$timestamp}\n{$nonce}\n{$body}\n", 'test-secret-key'));

        $this->assertSame($expected, $client->signPayload($timestamp, $nonce, $body));
    }

    public function test_verify_webhook_signature_validates_rsa_sha256_and_rejects_tampering(): void
    {
        $keyPair = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $details = openssl_pkey_get_details($keyPair);
        $publicKeyPem = $details['key'];

        $timestamp = '1700000000000';
        $nonce = 'abcdef123456';
        $rawBody = '{"bizType":"DIRECT_DEBIT_CONTRACT","bizStatus":"SIGNED"}';
        $payload = "{$timestamp}\n{$nonce}\n{$rawBody}\n";

        openssl_sign($payload, $rawSignature, $keyPair, OPENSSL_ALGO_SHA256);

        $headers = [
            'BinancePay-Timestamp' => $timestamp,
            'BinancePay-Nonce' => $nonce,
            'BinancePay-Signature-New' => base64_encode($rawSignature),
        ];

        $client = new BinancePayClient('test-api-key', 'test-secret-key');

        $this->assertTrue($client->verifyWebhookSignature($headers, $rawBody, $publicKeyPem));
        $this->assertFalse($client->verifyWebhookSignature($headers, '{"tampered":true}', $publicKeyPem));
    }

    public function test_create_contract_and_execute_direct_debit_payment_send_signed_headers(): void
    {
        Http::fake([
            'bpay.binanceapi.com/binancepay/openapi/direct-debit/contract' => Http::response([
                'status' => 'SUCCESS',
                'code' => '000000',
                'data' => [
                    'checkoutUrl' => 'https://pay.binance.com/en/checkout/abc',
                    'qrcodeLink' => 'https://pay.binance.com/qr/abc.png',
                ],
            ]),
            'bpay.binanceapi.com/binancepay/openapi/direct-debit/payment' => Http::response([
                'status' => 'SUCCESS',
                'code' => '000000',
                'data' => [
                    'transactionId' => 'tx_999',
                    'status' => 'PAID',
                ],
            ]),
        ]);

        $client = new BinancePayClient('my-api-key', 'my-secret-key');

        $contract = $client->createDirectDebitContract(['merchantContractCode' => 'ph_123']);
        $this->assertSame('https://pay.binance.com/en/checkout/abc', $contract['checkoutUrl']);

        $charge = $client->executeDirectDebitPayment(['contractId' => 'contract_1']);
        $this->assertSame('tx_999', $charge['transactionId']);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasHeader('BinancePay-Certificate-SN', 'my-api-key')
            && $request->hasHeader('BinancePay-Signature'));
    }

    public function test_company_gateway_resolves_binance_pay_driver(): void
    {
        $gateway = new Gateway();
        $gateway->provider = 'BinancePay';

        $companyGateway = new CompanyGateway();
        $companyGateway->setRelation('gateway', $gateway);

        $driver = $companyGateway->driver(new Client());

        $this->assertInstanceOf(BinancePayPaymentDriver::class, $driver);
        $this->assertTrue($driver->token_billing);
        $this->assertSame([GatewayType::CRYPTO], $driver->gatewayTypes());
    }
}
