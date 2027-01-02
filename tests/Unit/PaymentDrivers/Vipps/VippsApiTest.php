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

use App\PaymentDrivers\Vipps\VippsApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VippsApiTest extends TestCase
{
    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Http::preventStrayRequests();
    }

    private function api(bool $test_mode = true): VippsApi
    {
        return new VippsApi('client-id', 'client-secret', 'sub-key', '123456', $test_mode);
    }

    public function testAccessTokenIsRequestedWithCredentialHeadersAndCached(): void
    {
        Http::fake([
            'apitest.vipps.no/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
        ]);

        $this->assertSame('tok', $this->api()->getAccessToken());
        $this->assertSame('tok', $this->api()->getAccessToken());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://apitest.vipps.no/accesstoken/get'
                && $request->header('client_id')[0] === 'client-id'
                && $request->header('client_secret')[0] === 'client-secret'
                && $request->header('Ocp-Apim-Subscription-Key')[0] === 'sub-key'
                && $request->header('Merchant-Serial-Number')[0] === '123456';
        });
    }

    public function testProductionModeUsesProductionHost(): void
    {
        Http::fake([
            'api.vipps.no/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
        ]);

        $this->api(false)->getAccessToken();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.vipps.no/'));
    }

    public function testCreatePaymentSendsEpaymentPayload(): void
    {
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/epayment/v1/payments' => Http::response(['reference' => 'ref12345', 'redirectUrl' => 'https://pay-mt.vipps.no/x']),
        ]);

        $result = $this->api()->createPayment('ref12345', 12550, 'NOK', 'https://example.test/return', 'Invoice 1');

        $this->assertSame('https://pay-mt.vipps.no/x', $result['redirectUrl']);

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/epayment/v1/payments')) {
                return false;
            }

            $body = $request->data();

            return $request->header('Authorization')[0] === 'Bearer tok'
                && $request->header('Idempotency-Key')[0] === 'ref12345'
                && $body['amount'] === ['currency' => 'NOK', 'value' => 12550]
                && $body['reference'] === 'ref12345'
                && $body['userFlow'] === 'WEB_REDIRECT'
                && $body['paymentMethod'] === ['type' => 'WALLET']
                && $body['returnUrl'] === 'https://example.test/return';
        });
    }

    public function testFailedRequestThrows(): void
    {
        Http::fake([
            '*/accesstoken/get' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/epayment/v1/payments/*' => Http::response(['title' => 'Not found'], 404),
        ]);

        $this->expectException(\Exception::class);

        $this->api()->getPayment('missing');
    }

    public function testFailedTokenRequestThrows(): void
    {
        Http::fake(['*/accesstoken/get' => Http::response([], 401)]);

        $this->expectException(\Exception::class);

        $this->api()->getAccessToken();
    }

    public function testVerifyConnectionReflectsTokenOutcome(): void
    {
        Http::fake(['*/accesstoken/get' => Http::response([], 401)]);

        $this->assertFalse($this->api()->verifyConnection());
    }

    public function testValidWebhookSignatureIsAccepted(): void
    {
        [$args] = $this->signedWebhook();

        $this->assertTrue(VippsApi::verifyWebhookSignature(...$args));
    }

    public function testTamperedBodyIsRejected(): void
    {
        [$args] = $this->signedWebhook();
        $args['body'] = '{"reference":"other"}';

        $this->assertFalse(VippsApi::verifyWebhookSignature(...$args));
    }

    public function testWrongSecretIsRejected(): void
    {
        [$args] = $this->signedWebhook();
        $args['secret'] = 'wrong-secret';

        $this->assertFalse(VippsApi::verifyWebhookSignature(...$args));
    }

    public function testTamperedPathIsRejected(): void
    {
        [$args] = $this->signedWebhook();
        $args['path_and_query'] = '/other/path';

        $this->assertFalse(VippsApi::verifyWebhookSignature(...$args));
    }

    public function testEmptySecretIsRejected(): void
    {
        [$args] = $this->signedWebhook('');

        $this->assertFalse(VippsApi::verifyWebhookSignature(...$args));
    }

    /**
     * Builds a webhook request the way Vipps documents it, independently of VippsApi.
     *
     * @return array{0: array<string, string>}
     */
    private function signedWebhook(string $secret = self::SECRET): array
    {
        $body = '{"reference":"ref12345","name":"epayments.payment.authorized.v1"}';
        $path = '/api/v1/payment_notification_webhook/key/gw/client';
        $host = 'ninja.example.test';
        $date = 'Tue, 01 Dec 2026 10:00:00 GMT';
        $content_hash = base64_encode(hash('sha256', $body, true));

        $signed = "POST\n{$path}\n{$date};{$host};{$content_hash}";
        $signature = base64_encode(hash_hmac('sha256', $signed, $secret, true));

        return [[
            'secret' => $secret,
            'method' => 'POST',
            'path_and_query' => $path,
            'host' => $host,
            'date' => $date,
            'content_hash' => $content_hash,
            'authorization' => 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=' . $signature,
            'body' => $body,
        ]];
    }
}
