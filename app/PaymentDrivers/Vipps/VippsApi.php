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

namespace App\PaymentDrivers\Vipps;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Thin client for the Vipps MobilePay ePayment API.
 *
 * @see https://developer.vippsmobilepay.com/docs/APIs/epayment-api/
 */
class VippsApi
{
    private const TEST_URL = 'https://apitest.vipps.no';
    private const PRODUCTION_URL = 'https://api.vipps.no';

    // Refresh the cached access token this many seconds before it expires.
    private const TOKEN_EXPIRY_MARGIN = 60;

    private string $baseUrl;

    public function __construct(
        private string $clientId,
        private string $clientSecret,
        private string $subscriptionKey,
        private string $merchantSerialNumber,
        bool $testMode = false
    ) {
        $this->baseUrl = $testMode ? self::TEST_URL : self::PRODUCTION_URL;
    }

    /**
     * Fetch (and cache) an access token.
     *
     * @see https://developer.vippsmobilepay.com/api/access-token/
     *
     * @throws \Exception
     */
    public function getAccessToken(bool $fresh = false): string
    {
        $cache_key = $this->tokenCacheKey();

        if (! $fresh && ($token = Cache::get($cache_key))) {
            return $token;
        }

        $response = Http::withHeaders(array_merge($this->baseHeaders(), [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]))
            ->timeout(30)
            ->post($this->baseUrl . '/accesstoken/get');

        if ($response->failed() || empty($response->json('access_token'))) {
            throw new \Exception('Vipps access token request failed (HTTP ' . $response->status() . ')');
        }

        $token = $response->json('access_token');
        $ttl = max(1, (int) $response->json('expires_in', 3600) - self::TOKEN_EXPIRY_MARGIN);

        Cache::put($cache_key, $token, $ttl);

        return $token;
    }

    /**
     * Admin-initiated credential check.
     */
    public function verifyConnection(): bool
    {
        try {
            $this->getAccessToken(true);

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Create a payment, using the WEB_REDIRECT user flow.
     *
     * @see https://developer.vippsmobilepay.com/api/epayment/#tag/CreatePayments/operation/createPayment
     *
     * @param  int  $amount  Amount in minor units (e.g. øre).
     * @return array{reference: string, redirectUrl: string}
     *
     * @throws \Exception
     */
    public function createPayment(string $reference, int $amount, string $currency, string $return_url, string $description, ?string $phone_number = null): array
    {
        $payload = [
            'amount' => ['currency' => $currency, 'value' => $amount],
            'paymentMethod' => ['type' => 'WALLET'],
            'reference' => $reference,
            'returnUrl' => $return_url,
            'userFlow' => 'WEB_REDIRECT',
            'paymentDescription' => Str::limit($description, 100, ''),
        ];

        if ($phone_number) {
            $payload['customer'] = ['phoneNumber' => $phone_number];
        }

        $response = $this->request('post', '/epayment/v1/payments', $payload, $reference);

        return $response->json();
    }

    /**
     * @see https://developer.vippsmobilepay.com/api/epayment/#tag/QueryPayments/operation/getPayment
     *
     * @throws \Exception
     */
    public function getPayment(string $reference): array
    {
        return $this->request('get', '/epayment/v1/payments/' . rawurlencode($reference))->json();
    }

    /**
     * Capture an authorized payment.
     *
     * @throws \Exception
     */
    public function capturePayment(string $reference, int $amount, string $currency): array
    {
        return $this->request('post', '/epayment/v1/payments/' . rawurlencode($reference) . '/capture', [
            'modificationAmount' => ['currency' => $currency, 'value' => $amount],
        ], $reference . '-capture')->json();
    }

    /**
     * Refund a captured payment.
     *
     * @param  string  $idempotency_seed  Unique per refund request, so a retry of the same refund is safe.
     *
     * @throws \Exception
     */
    public function refundPayment(string $reference, int $amount, string $currency, string $idempotency_seed): array
    {
        return $this->request('post', '/epayment/v1/payments/' . rawurlencode($reference) . '/refund', [
            'modificationAmount' => ['currency' => $currency, 'value' => $amount],
        ], $idempotency_seed)->json();
    }

    /**
     * Register a webhook. The response contains the secret used to sign deliveries.
     *
     * @see https://developer.vippsmobilepay.com/api/webhooks/#tag/Webhook-v1/operation/registerWebhook
     *
     * @param  string[]  $events
     *
     * @throws \Exception
     */
    public function registerWebhook(string $url, array $events): array
    {
        return $this->request('post', '/webhooks/v1/webhooks', [
            'url' => $url,
            'events' => $events,
        ], null, false)->json();
    }

    /**
     * Verify the HMAC authentication of a webhook request.
     *
     * @see https://developer.vippsmobilepay.com/docs/APIs/webhooks-api/request-authentication/
     *
     * @param  string  $secret  The secret returned when the webhook was registered.
     * @param  string  $method  HTTP method of the received request.
     * @param  string  $path_and_query  Path and query of the received request.
     * @param  string  $host  Host header of the received request.
     * @param  string  $date  x-ms-date header.
     * @param  string  $content_hash  x-ms-content-sha256 header.
     * @param  string  $authorization  Authorization header.
     * @param  string  $body  Raw request body.
     */
    public static function verifyWebhookSignature(string $secret, string $method, string $path_and_query, string $host, string $date, string $content_hash, string $authorization, string $body): bool
    {
        if ($secret === '') {
            return false;
        }

        $expected_content_hash = base64_encode(hash('sha256', $body, true));

        if (! hash_equals($expected_content_hash, $content_hash)) {
            return false;
        }

        $signed_string = $method . "\n" . $path_and_query . "\n" . $date . ';' . $host . ';' . $content_hash;
        $signature = base64_encode(hash_hmac('sha256', $signed_string, $secret, true));

        $expected_authorization = 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=' . $signature;

        return hash_equals($expected_authorization, $authorization);
    }

    /**
     * @throws \Exception
     */
    private function request(string $method, string $path, array $payload = [], ?string $idempotency_key = null, bool $idempotent = true): Response
    {
        $headers = array_merge($this->baseHeaders(), [
            'Authorization' => 'Bearer ' . $this->getAccessToken(),
        ]);

        if ($method === 'post' && $idempotent) {
            $headers['Idempotency-Key'] = $this->idempotencyKey($idempotency_key ?? Str::uuid()->toString());
        }

        $pending = Http::withHeaders($headers)->acceptJson()->timeout(30);

        $response = $method === 'post'
            ? $pending->post($this->baseUrl . $path, $payload)
            : $pending->get($this->baseUrl . $path);

        if ($response->failed()) {
            throw new \Exception('Vipps API ' . strtoupper($method) . ' ' . $path . ' failed (HTTP ' . $response->status() . '): ' . $response->body());
        }

        return $response;
    }

    /**
     * Idempotency keys are limited in length, so long seeds are hashed.
     */
    private function idempotencyKey(string $seed): string
    {
        return strlen($seed) <= 50 ? $seed : substr(hash('sha256', $seed), 0, 50);
    }

    private function baseHeaders(): array
    {
        return [
            'Ocp-Apim-Subscription-Key' => $this->subscriptionKey,
            'Merchant-Serial-Number' => $this->merchantSerialNumber,
            'Vipps-System-Name' => 'invoiceninja',
            'Vipps-System-Version' => config('ninja.app_version'),
            'Vipps-System-Plugin-Name' => 'invoiceninja-vipps',
            'Vipps-System-Plugin-Version' => config('ninja.app_version'),
        ];
    }

    private function tokenCacheKey(): string
    {
        return 'vipps_access_token_' . md5($this->baseUrl . $this->clientId . $this->merchantSerialNumber . $this->clientSecret);
    }
}
