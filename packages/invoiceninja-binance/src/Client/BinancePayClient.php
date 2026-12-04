<?php

namespace IpSistemas\BinancePay\Client;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * HTTP client for the Binance Pay Merchant API.
 */
class BinancePayClient
{
    public const DEFAULT_BASE_URL = 'https://bpay.binanceapi.com';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $secretKey,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
    ) {}

    public function createOrder(array $payload): array
    {
        return $this->post('/binancepay/openapi/v3/order', $payload);
    }

    public function createDirectDebitContract(array $payload): array
    {
        return $this->post('/binancepay/openapi/direct-debit/contract', $payload);
    }

    public function queryDirectDebitContract(array $payload): array
    {
        return $this->post('/binancepay/openapi/direct-debit/contract/query', $payload);
    }

    public function terminateDirectDebitContract(array $payload): array
    {
        return $this->post('/binancepay/openapi/direct-debit/contract/termination', $payload);
    }

    public function executeDirectDebitPayment(array $payload): array
    {
        return $this->post('/binancepay/openapi/direct-debit/payment', $payload);
    }

    public function fetchCertificates(): array
    {
        return $this->post('/binancepay/openapi/certificates-new', []);
    }

    /**
     * Sign an outbound Binance Pay Merchant API payload using HMAC-SHA512.
     */
    public function signPayload(string $timestamp, string $nonce, string $body): string
    {
        $payload = "{$timestamp}\n{$nonce}\n{$body}\n";

        return strtoupper(hash_hmac('sha512', $payload, $this->secretKey));
    }

    /**
     * Verify an inbound Binance Pay webhook signature using RSA-SHA256.
     */
    public function verifyWebhookSignature(array $headers, string $rawBody, ?string $publicKeyPem = null): bool
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[strtolower((string) $key)] = is_array($value) ? ($value[0] ?? '') : (string) $value;
        }

        $timestamp = $normalized['binancepay-timestamp'] ?? '';
        $nonce = $normalized['binancepay-nonce'] ?? '';
        $signature = $normalized['binancepay-signature-new'] ?? ($normalized['binancepay-signature'] ?? '');
        $certSn = $normalized['binancepay-certificate-sn-new'] ?? ($normalized['binancepay-certificate-sn'] ?? '');

        if ($timestamp === '' || $nonce === '' || $signature === '') {
            return false;
        }

        if ($publicKeyPem === null) {
            $publicKeyPem = $this->resolveCertificatePublicKey($certSn);
            if ($publicKeyPem === null) {
                return false;
            }
        }

        $decodedSignature = base64_decode($signature, true);
        if ($decodedSignature === false) {
            return false;
        }

        $payload = "{$timestamp}\n{$nonce}\n{$rawBody}\n";

        return openssl_verify($payload, $decodedSignature, $publicKeyPem, OPENSSL_ALGO_SHA256) === 1;
    }

    private function resolveCertificatePublicKey(string $certSn): ?string
    {
        if ($certSn === '') {
            return null;
        }

        $certs = $this->fetchCertificates();
        foreach ($certs as $cert) {
            if (($cert['certSerial'] ?? '') === $certSn && ! empty($cert['certPublic'])) {
                return (string) $cert['certPublic'];
            }
        }

        return null;
    }

    private function post(string $endpoint, array $payload): array
    {
        $timestamp = (string) (int) round(microtime(true) * 1000);
        $nonce = Str::random(32);
        $body = empty($payload) ? '{}' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = $this->signPayload($timestamp, $nonce, $body);

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'BinancePay-Timestamp' => $timestamp,
            'BinancePay-Nonce' => $nonce,
            'BinancePay-Certificate-SN' => $this->apiKey,
            'BinancePay-Signature' => $signature,
        ])
            ->withBody($body, 'application/json')
            ->timeout(15)
            ->post(rtrim($this->baseUrl, '/') . $endpoint);

        $json = $response->json();

        if (! $response->successful() || ($json['status'] ?? '') !== 'SUCCESS') {
            $code = $json['code'] ?? $response->status();
            $message = $json['errorMessage'] ?? ($json['msg'] ?? 'Binance Pay API request failed');
            throw new RuntimeException("Binance Pay error ({$code}): {$message}");
        }

        return (array) ($json['data'] ?? []);
    }
}
