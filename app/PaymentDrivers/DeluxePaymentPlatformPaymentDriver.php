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

use App\Exceptions\PaymentFailed;
use App\Jobs\Mail\PaymentFailedMailer;
use App\Jobs\Util\SystemLogger;
use App\Models\Client;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\DeluxePaymentPlatform\ACH;
use App\PaymentDrivers\DeluxePaymentPlatform\CreditCard;
use App\PaymentDrivers\DeluxePaymentPlatform\Jobs\DeluxeWebhook;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Deluxe Payment Platform (https://developer.deluxe.com).
 *
 * Uses the Deluxe hosted Payment Link flow: the client is redirected to a
 * Deluxe-hosted page and the payment is recorded when Deluxe posts a
 * TRANSACTION webhook to /payment_webhook/{company_key}/{company_gateway_id}
 * and the transaction is confirmed through the Deluxe API.
 */
class DeluxePaymentPlatformPaymentDriver extends BaseDriver
{
    public $refundable = true;

    public $token_billing = false;

    public $can_authorise_credit_card = false;

    public $payment_method;

    public static $methods = [
        GatewayType::CREDIT_CARD => CreditCard::class,
        GatewayType::BANK_TRANSFER => ACH::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_DELUXE;

    private const SANDBOX_API_URL = 'https://sandbox.api.deluxe.com/dpp/v1/';

    private const PRODUCTION_API_URL = 'https://api.deluxe.com/dpp/v1/';

    private const SANDBOX_TOKEN_URL = 'https://sandbox.api.deluxe.com/secservices/oauth2/v2/token';

    private const PRODUCTION_TOKEN_URL = 'https://api.deluxe.com/secservices/oauth2/v2/token';

    /**
     * Deluxe bearer tokens expire after 55 minutes; cache them for 50.
     */
    private const TOKEN_TTL = 3000;

    public function gatewayTypes(): array
    {
        return [
            GatewayType::CREDIT_CARD,
            GatewayType::BANK_TRANSFER,
        ];
    }

    public function setPaymentMethod($payment_method_id)
    {
        $class = self::$methods[$payment_method_id];
        $this->payment_method = new $class($this);

        return $this;
    }

    public function isTestMode(): bool
    {
        return (bool) $this->company_gateway->getConfigField('testMode');
    }

    public function getApiUrl(): string
    {
        return $this->isTestMode() ? self::SANDBOX_API_URL : self::PRODUCTION_API_URL;
    }

    private function getTokenUrl(): string
    {
        return $this->isTestMode() ? self::SANDBOX_TOKEN_URL : self::PRODUCTION_TOKEN_URL;
    }

    private function config(string $field): string
    {
        return trim((string) $this->company_gateway->getConfigField($field));
    }

    /**
     * OAuth2 client-credentials bearer token, cached per gateway and credential set.
     */
    public function getBearerToken(): string
    {
        $cache_key = 'deluxe_bearer_'.$this->company_gateway->id.'_'.md5($this->getTokenUrl().$this->config('clientId').$this->config('clientSecret'));

        return Cache::remember($cache_key, self::TOKEN_TTL, fn () => $this->fetchBearerToken());
    }

    private function fetchBearerToken(): string
    {
        $response = Http::asForm()
            ->withBasicAuth($this->config('clientId'), $this->config('clientSecret'))
            ->acceptJson()
            ->timeout(15)
            ->post($this->getTokenUrl(), ['grant_type' => 'client_credentials']);

        $token = $response->json('access_token');

        if (! $response->successful() || empty($token)) {
            throw new PaymentFailed('Deluxe authentication failed. Check the Client ID and Client Secret.', 401);
        }

        return $token;
    }

    /**
     * Make an authenticated request to the Deluxe Payment Platform API.
     */
    public function gatewayRequest(string $method, string $endpoint, array $payload = []): \Illuminate\Http\Client\Response
    {
        $request = Http::withToken($this->getBearerToken())
            ->withHeaders([
                'partnerToken' => $this->config('partnerToken'),
                'requestId' => (string) Str::uuid(),
            ])
            ->acceptJson()
            ->timeout(30);

        $url = $this->getApiUrl().ltrim($endpoint, '/');

        return strtoupper($method) === 'GET'
            ? $request->get($url, $payload)
            : $request->send(strtoupper($method), $url, ['json' => $payload]);
    }

    /**
     * Create a Deluxe hosted payment link for the current payment hash.
     *
     * @param  array  $accept_payment_method  ['Card'] or ['ACH']
     */
    public function createPaymentLink(array $accept_payment_method): string
    {
        $invoice_numbers = collect($this->payment_hash->invoices())->pluck('invoice_number')->filter()->implode(', ');

        $payload = [
            'amount' => [
                'amount' => round((float) $this->payment_hash->data->amount_with_fee, 2),
                'currency' => $this->client->currency()->code,
            ],
            'acceptPaymentMethod' => $accept_payment_method,
            'deliveryMethod' => [
                'type' => 'None',
                'email' => '',
                'sms' => '',
            ],
            'paymentLinkExpiry' => '1 DAYS',
            'firstName' => $this->client->present()->first_name() ?: $this->client->present()->name(),
            'lastName' => $this->client->present()->last_name() ?: '-',
            'orderData' => [
                'orderId' => $this->payment_hash->hash,
                'description' => $invoice_numbers !== '' ? ctrans('texts.invoice').' '.$invoice_numbers : ctrans('texts.payment'),
            ],
            'customData' => [
                ['name' => 'PaymentHash', 'value' => $this->payment_hash->hash],
            ],
        ];

        $response = $this->gatewayRequest('POST', 'paymentlinks', $payload);

        $url = $response->json('paymentLinkURL') ?? $response->json('paymentLinkUrl');

        if (! $response->successful() || empty($url)) {
            $message = $response->json('errors.message') ?? $response->json('message') ?? 'Unable to create Deluxe payment link';

            SystemLogger::dispatch(
                ['response' => $response->json() ?? $response->body()],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                SystemLog::TYPE_DELUXE,
                $this->client,
                $this->client->company,
            );

            throw new PaymentFailed(is_string($message) ? $message : json_encode($message), 400);
        }

        return $url;
    }

    public function authorizeView(array $data)
    {
        return $this->payment_method->authorizeView($data);
    }

    public function authorizeResponse($request)
    {
        return $this->payment_method->authorizeResponse($request);
    }

    public function processPaymentView(array $data)
    {
        return $this->payment_method->paymentView($data);
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request);
    }

    /**
     * Refund a payment through Deluxe.
     *
     * Deluxe returns HTTP 200 for declined refunds too, so the refund only
     * succeeds when the authorizer response code is 0 and an amount was
     * approved. A partial approval returns the approved amount so the refund
     * service records what Deluxe actually refunded.
     */
    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        $requested_amount = round((float) $amount, 2);

        $response = $this->gatewayRequest('POST', 'refunds', [
            'paymentId' => $payment->transaction_reference,
            'amount' => [
                'amount' => $requested_amount,
                'currency' => $payment->currency->code ?? $payment->client->currency()->code,
            ],
        ]);

        $response_code = $response->json('responseCode');
        $approved_amount = round(min((float) $response->json('amountApproved', 0), $requested_amount), 2);

        $success = $response->successful()
            && ! empty($response->json('paymentId'))
            && is_numeric($response_code)
            && (int) $response_code === 0
            && $approved_amount > 0;

        SystemLogger::dispatch(
            ['server_response' => $response->json() ?? $response->body()],
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            $success ? SystemLog::EVENT_GATEWAY_SUCCESS : SystemLog::EVENT_GATEWAY_FAILURE,
            SystemLog::TYPE_DELUXE,
            $payment->client,
            $payment->company,
        );

        $result = [
            'transaction_reference' => $response->json('paymentId') ?? $payment->transaction_reference,
            'success' => $success,
            'description' => $success ? ctrans('texts.refunded') : $this->refundFailureMessage($response),
            'code' => $response->status(),
        ];

        if ($success) {
            $result['amount'] = $approved_amount;
        }

        return $result;
    }

    private function refundFailureMessage(\Illuminate\Http\Client\Response $response): string
    {
        $message = $response->json('responseMessage')
            ?? $response->json('errors.message')
            ?? $response->json('message')
            ?? $response->json('authResponse');

        return is_string($message) && $message !== '' ? $message : 'Refund failed';
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        // Deluxe Payment Links do not create reusable tokens.
    }

    /**
     * Validate the credentials. Called by the "Check Credentials" button in the admin UI.
     */
    public function auth(): string
    {
        if ($this->config('clientId') === '' || $this->config('clientSecret') === '' || $this->config('partnerToken') === '') {
            return 'error';
        }

        try {
            $this->fetchBearerToken();

            return 'ok';
        } catch (\Throwable $e) {
            return $e->getMessage() ?: 'error';
        }
    }

    /**
     * Process a Deluxe webhook.
     *
     * Deluxe does not sign webhook requests, so the body is treated only as a
     * notification. Only the transaction ID is taken from it, and the
     * DeluxeWebhook job re-fetches the transaction from the Deluxe API and
     * records the payment from that server-to-server response. The job runs
     * on the queue so the request returns at once and failures are retried.
     */
    public function processWebhookRequest($request)
    {
        // Deluxe sends PascalCase keys; normalise them so lookups are case-insensitive.
        $payload = $this->lowercaseKeys($request->json()->all());

        $event_type = strtoupper((string) ($payload['eventtype'] ?? ''));
        $transaction_id = (string) ($payload['transactionid'] ?? $payload['paymentid'] ?? '');

        if ($event_type !== 'TRANSACTION' || $transaction_id === '') {
            return response()->json(['message' => 'Event ignored'], 200);
        }

        DeluxeWebhook::dispatch(
            $transaction_id,
            $this->company_gateway->company->company_key,
            $this->company_gateway->id,
        )->delay(now()->addSeconds(5));

        return response()->json(['message' => 'Webhook queued'], 200);
    }

    /**
     * Verify a webhook's transaction with Deluxe and record, complete or
     * cancel the matching payment. Called by the DeluxeWebhook job.
     *
     * @return string A short description of the outcome
     */
    public function processTransactionNotification(string $transaction_id): string
    {
        $transaction = $this->getTransaction($transaction_id);

        if (! $transaction) {
            nlog("Deluxe webhook: transaction {$transaction_id} could not be verified");

            return 'Transaction not found';
        }

        if ($this->transactionStatus($transaction) === 'voided') {
            return $this->reversePayment($transaction, Payment::STATUS_CANCELLED);
        }

        return $this->recordTransaction($transaction);
    }

    /**
     * Fetch a transaction from Deluxe by its payment ID.
     *
     * Throws when the Deluxe API call fails, so callers (the webhook job) can
     * retry; returns null only when Deluxe has no such transaction.
     */
    public function getTransaction(string $transaction_id): ?array
    {
        $response = $this->gatewayRequest('POST', 'payments/search', ['paymentId' => $transaction_id]);

        // A 404 means no such transaction; any other API error is thrown so the job retries.
        if ($response->status() !== 404) {
            $response->throw();
        }

        return collect($response->json('data.payments') ?? [])
            ->first(fn ($payment) => is_array($payment) && ($payment['paymentId'] ?? null) === $transaction_id);
    }

    /**
     * Map a Deluxe transaction to a payment status: completed, pending, voided or failed.
     */
    public function transactionStatus(array $transaction): string
    {
        $auth_response = strtoupper((string) data_get($transaction, 'payment.authResponse', ''));

        if (str_starts_with($auth_response, 'VOID')) {
            return 'voided';
        }

        if (data_get($transaction, 'payment.isSuccessful') === true || data_get($transaction, 'payment.settled') === true) {
            return 'completed';
        }

        if (($transaction['isAch'] ?? false) && str_starts_with($auth_response, 'PENDING')) {
            return 'pending';
        }

        return 'failed';
    }

    /**
     * Record (or complete) the Invoice Ninja payment for a verified Deluxe transaction.
     */
    private function recordTransaction(array $transaction): string
    {
        $transaction_id = (string) $transaction['paymentId'];
        $status = $this->transactionStatus($transaction);

        if (! in_array($status, ['completed', 'pending'], true)) {
            return 'Transaction not successful';
        }

        $hash = $this->findPaymentHash($transaction);

        if (! $hash) {
            return 'Payment hash not found';
        }

        $invoice = Invoice::withTrashed()
            ->where('company_id', $this->company_gateway->company_id)
            ->find($hash->fee_invoice_id);

        if (! $invoice) {
            return 'Invoice not found';
        }

        $this->setClient($invoice->client);
        $this->setPaymentHash($hash);

        $expected_amount = round((float) $hash->data->amount_with_fee, 2);
        $paid_amount = round((float) data_get($transaction, 'payment.amount', 0), 2);

        // Never record more than Deluxe actually collected.
        if ($paid_amount + 0.005 < $expected_amount) {
            $this->logWebhook(['transaction' => $transaction, 'message' => "Amount mismatch: expected {$expected_amount}, received {$paid_amount}"], SystemLog::EVENT_GATEWAY_FAILURE, $this->client);

            return 'Amount mismatch';
        }

        $is_ach = (bool) ($transaction['isAch'] ?? false);

        // Deluxe can deliver the same transaction more than once; serialise per payment hash.
        return Cache::lock("deluxe-payment-{$hash->hash}", 60)->block(10, function () use ($hash, $transaction, $transaction_id, $status, $is_ach) {
            $locked_hash = $hash->fresh();

            // ACH sends PENDING first, then a completed transaction for the same payment.
            if ($locked_hash->payment_id) {
                $payment = Payment::where('id', $locked_hash->payment_id)
                    ->where('company_gateway_id', $this->company_gateway->id)
                    ->first();

                if ($payment && $status === 'completed' && $payment->status_id === Payment::STATUS_PENDING && ! $payment->is_deleted) {
                    $payment->service()->completePendingPayment();
                }

                return 'Webhook processed';
            }

            $this->setPaymentHash($locked_hash);

            $this->createPayment([
                'amount' => $locked_hash->data->amount_with_fee,
                'payment_type' => $is_ach ? PaymentType::ACH : PaymentType::CREDIT_CARD_OTHER,
                'gateway_type_id' => $is_ach ? GatewayType::BANK_TRANSFER : GatewayType::CREDIT_CARD,
                'transaction_reference' => $transaction_id,
            ], $status === 'completed' ? Payment::STATUS_COMPLETED : Payment::STATUS_PENDING);

            $this->logWebhook(['transaction' => $transaction], SystemLog::EVENT_GATEWAY_SUCCESS, $this->client);

            return 'Webhook processed';
        });
    }

    /**
     * Re-check a recent payment with Deluxe. Called by the ReconcilePayments job.
     *
     * Deluxe sends no webhook when an ACH debit is rejected or a payment is
     * voided, so polling is how those changes reach Invoice Ninja.
     */
    public function reconcilePayment(Payment $payment): string
    {
        $transaction = $this->getTransaction((string) $payment->transaction_reference);

        if (! $transaction) {
            return 'not_found';
        }

        $status = $this->transactionStatus($transaction);

        if ($status === 'voided') {
            $this->reversePayment($transaction, Payment::STATUS_CANCELLED);
        } elseif ($status === 'failed') {
            $this->reversePayment($transaction, Payment::STATUS_FAILED);
        } elseif ($status === 'completed' && $payment->status_id === Payment::STATUS_PENDING) {
            $this->recordTransaction($transaction);
        }

        return $status;
    }

    /**
     * Reverse a payment Deluxe reports as voided (cancelled) or as a failed ACH debit (failed).
     * Failed payments also send the payment-failed notification.
     */
    private function reversePayment(array $transaction, int $status_id): string
    {
        $transaction_id = (string) $transaction['paymentId'];

        // A failed debit can only affect a pending ACH payment; a void can cancel a completed one too.
        $reversible = $status_id === Payment::STATUS_CANCELLED
            ? [Payment::STATUS_PENDING, Payment::STATUS_COMPLETED]
            : [Payment::STATUS_PENDING];

        return Cache::lock("deluxe-transaction-{$transaction_id}", 60)->block(10, function () use ($transaction, $transaction_id, $status_id, $reversible) {
            /** @var Payment|null $payment */
            $payment = Payment::where('company_id', $this->company_gateway->company_id)
                ->where('company_gateway_id', $this->company_gateway->id)
                ->where('transaction_reference', $transaction_id)
                ->whereIn('status_id', $reversible)
                ->where('is_deleted', false)
                ->first();

            if (! $payment) {
                return 'Payment not found';
            }

            $client = $payment->client;
            $payment_hash = PaymentHash::where('payment_id', $payment->id)->first();
            $reason = (string) data_get($transaction, 'payment.authResponse', 'unsuccessful');

            $payment->service()->deletePayment();
            $payment->status_id = $status_id;
            $payment->save();

            if ($status_id === Payment::STATUS_CANCELLED) {
                $this->logWebhook(['transaction' => $transaction, 'message' => "Payment voided in Deluxe: {$reason}"], SystemLog::EVENT_GATEWAY_SUCCESS, $client);
            } else {
                $this->logWebhook(['transaction' => $transaction, 'message' => "ACH payment failed: {$reason}"], SystemLog::EVENT_GATEWAY_FAILURE, $client);

                PaymentFailedMailer::dispatch(
                    $payment_hash,
                    $client->company,
                    $client,
                    "Deluxe ACH payment {$transaction_id} failed: {$reason}."
                );
            }

            return 'Webhook processed';
        });
    }

    /**
     * The payment hash is sent as the order ID and as customData when the
     * payment link is created; Deluxe returns both on the transaction.
     */
    private function findPaymentHash(array $transaction): ?PaymentHash
    {
        $hash = (string) data_get($transaction, 'payment.orderId', '');

        if ($hash === '') {
            foreach (($transaction['customData'] ?? []) as $field) {
                if (is_array($field) && strtolower((string) ($field['name'] ?? '')) === 'paymenthash') {
                    $hash = (string) ($field['value'] ?? '');
                    break;
                }
            }
        }

        return $hash === '' ? null : PaymentHash::where('hash', $hash)->first();
    }

    private function lowercaseKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalised = [];

        foreach ($value as $key => $item) {
            $normalised[is_string($key) ? strtolower($key) : $key] = $this->lowercaseKeys($item);
        }

        return $normalised;
    }

    private function logWebhook(array $data, int $event, ?Client $client): void
    {
        SystemLogger::dispatch(
            $data,
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            $event,
            SystemLog::TYPE_DELUXE,
            $client,
            $this->company_gateway->company,
        );
    }
}
