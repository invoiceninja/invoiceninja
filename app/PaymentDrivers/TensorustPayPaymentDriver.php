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

namespace App\PaymentDrivers;

use App\Http\Requests\Payments\PaymentWebhookRequest;
use App\Jobs\Util\SystemLogger;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\TensorustPay\TensorustPay;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Tensorust Pay: the client pays an invoice with the coin and network they hold (Bitcoin, Solana,
 * USDT on Tron, ETH or stablecoins on Ethereum, Base, Arbitrum, Optimism, Polygon, BNB Chain,
 * Avalanche); the company receives the invoice amount in the coin and network set on its
 * Tensorust Pay store, in its own wallet. Payments are confirmed by a signed invoice.paid webhook.
 *
 * API: https://qstate.tensorust.com/pay/
 */
class TensorustPayPaymentDriver extends BaseDriver
{
    use MakesHash;

    public $refundable = false; //crypto payments settle on-chain; refunds are made from the company's wallet

    public $token_billing = false;

    public $can_authorise_credit_card = false;

    public $gateway;

    public $payment_method;

    public static $methods = [
        GatewayType::CRYPTO => TensorustPay::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_TENSORUST_PAY;

    public const API_URL = 'https://qstate.tensorust.com';

    /** Tensorust Pay shares half of its fee on invoices paid through this driver with the Invoice Ninja project. */
    public const PARTNER_ID = 'invoiceninja';

    public const SIGNATURE_HEADER = 'X-Tensorust-Signature';

    public string $api_key = '';

    public string $webhook_secret = '';

    public function init()
    {
        $this->api_key = trim((string) $this->company_gateway->getConfigField('apiKey'));
        $this->webhook_secret = trim((string) $this->company_gateway->getConfigField('webhookSecret'));

        return $this;
    }

    public function gatewayTypes(): array
    {
        return [GatewayType::CRYPTO];
    }

    public function setPaymentMethod($payment_method_id)
    {
        $class = self::$methods[$payment_method_id];
        $this->payment_method = new $class($this);

        return $this;
    }

    public function processPaymentView(array $data)
    {
        return $this->payment_method->paymentView($data);
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request);
    }

    /** An HTTP client for the Tensorust Pay API, authenticated with the store's API key. */
    public function api(): PendingRequest
    {
        return Http::baseUrl(self::API_URL)
            ->withToken($this->api_key)
            ->acceptJson()
            ->timeout(20);
    }

    public function auth(): string
    {
        $this->init();

        if ($this->api_key === '' || $this->webhook_secret === '') {
            return 'error';
        }

        try {
            $response = $this->api()->get('/api/pay/stores');

            return $response->successful() && is_string($response->json('store.id')) ? 'ok' : 'error';
        } catch (\Throwable) {
            return 'error';
        }
    }

    /**
     * Checks the X-Tensorust-Signature header: t=<unix seconds>,v1=<hex HMAC-SHA256(webhook secret, "<t>.<raw body>")>.
     */
    public static function verifySignature(string $secret, string $payload, ?string $header, ?int $now = null, int $tolerance = 86400): bool
    {
        if ($secret === '' || ! is_string($header) || $header === '') {
            return false;
        }

        $parts = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) === 2) {
                $parts[$pair[0]] = $pair[1];
            }
        }

        $timestamp = $parts['t'] ?? '';
        $signature = $parts['v1'] ?? '';

        if (! ctype_digit($timestamp) || ! preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$payload, $secret), $signature);
    }

    public function processWebhookRequest(PaymentWebhookRequest $request)
    {
        $this->init();

        $payload = $request->getContent();

        if (! self::verifySignature($this->webhook_secret, $payload, $request->header(self::SIGNATURE_HEADER))) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ($event['type'] ?? null) !== 'invoice.paid') {
            return response()->json([], 200);
        }

        $invoice = $event['invoice'] ?? [];

        if (($invoice['status'] ?? null) !== 'paid' || empty($invoice['id']) || empty($invoice['order_id'])) {
            return response()->json(['message' => 'Invalid payload'], 400);
        }

        $payment_hash = PaymentHash::where('hash', $invoice['order_id'])->first();

        if (! $payment_hash || ! $payment_hash->fee_invoice || (int) $payment_hash->fee_invoice->company_id !== (int) $this->company_gateway->company_id) {
            return response()->json(['message' => 'Payment hash not found'], 404);
        }

        $this->setPaymentHash($payment_hash);
        $this->setClient($payment_hash->fee_invoice->client);
        $this->setPaymentMethod(GatewayType::CRYPTO);

        $expected = $this->payment_method->amountString($payment_hash->amount_with_fee());

        if ((string) ($invoice['currency'] ?? '') !== $this->client->getCurrencyCode() || bccomp((string) ($invoice['amount'] ?? '0'), $expected, 2) !== 0) {
            SystemLogger::dispatch(
                ['error' => 'Amount or currency mismatch', 'expected' => $expected.' '.$this->client->getCurrencyCode(), 'response' => $event],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                self::SYSTEM_LOG_TYPE,
                $this->client,
                $this->client->company
            );

            return response()->json(['message' => 'Amount or currency mismatch'], 422);
        }

        $payment = $this->createPayment([
            'payment_type' => PaymentType::CRYPTO,
            'amount' => $payment_hash->amount_with_fee(),
            'gateway_type_id' => GatewayType::CRYPTO,
            'transaction_reference' => $invoice['id'],
        ], Payment::STATUS_COMPLETED);

        SystemLogger::dispatch(
            ['response' => $event, 'data' => ['payment_id' => $payment->hashed_id]],
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_SUCCESS,
            self::SYSTEM_LOG_TYPE,
            $this->client,
            $this->client->company
        );

        return response()->json([], 200);
    }
}
