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
use App\Jobs\Util\SystemLogger;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\Datacap\ACH;
use App\PaymentDrivers\Datacap\CreditCard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class DatacapPaymentDriver extends BaseDriver
{
    public $refundable = true;

    public $token_billing = true;

    public $can_authorise_credit_card = true;

    public $payment_method;

    public static $methods = [
        GatewayType::CREDIT_CARD => CreditCard::class,
        GatewayType::BANK_TRANSFER => ACH::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_DATACAP;

    private const CERT_BASE_URL = 'https://pay-cert.dcap.com/v2';

    private const PROD_BASE_URL = 'https://pay.dcap.com/v2';

    private const CERT_TOKEN_HOST = 'https://token-cert.dcap.com';

    private const PROD_TOKEN_HOST = 'https://token.dcap.com';

    public const CREDIT = 'credit';

    public const ACH = 'ach';

    public const KEY_VERIFIED = 'verified';

    public const KEY_REJECTED = 'rejected';

    public const KEY_MISSING = 'missing';

    public const KEY_UNKNOWN = 'unknown';

    /** Response fields that must never be written to the system log. */
    private const REDACTED_FIELDS = ['Token', 'ApiKey', 'RecurringData', 'CardHolderID'];

    public function gatewayTypes(): array
    {
        return $this->achEnabled() ? [GatewayType::CREDIT_CARD, GatewayType::BANK_TRANSFER] : [GatewayType::CREDIT_CARD];
    }

    public function setPaymentMethod($payment_method_id)
    {
        $class = self::$methods[$payment_method_id];
        $this->payment_method = new $class($this);

        return $this;
    }

    public function authorizeView(array $data)
    {
        $this->requireSecureContext();

        return $this->payment_method->authorizeView($data);
    }

    public function authorizeResponse($request)
    {
        return $this->payment_method->authorizeResponse($request);
    }

    public function processPaymentView(array $data)
    {
        $this->requireSecureContext();

        return $this->payment_method->paymentView($data);
    }

    public function processPaymentViewData(array $data): array
    {
        $this->requireSecureContext();

        return $this->payment_method->paymentData($data);
    }

    /**
     * Datacap's hosted scripts read card and bank numbers from the page itself, so the
     * page must be served over HTTPS. Loopback hosts are allowed, as browsers treat
     * them as secure contexts.
     */
    public function requireSecureContext(): void
    {
        $request = request();

        if ($request->isSecure() || in_array($request->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            return;
        }

        throw new PaymentFailed(ctrans('texts.datacap_https_required'), 400);
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request);
    }

    public function isTestMode(): bool
    {
        return (bool) $this->company_gateway->getConfigField('testMode');
    }

    /**
     * Datacap issues ACH on its own MID, with its own Token Key and API key.
     */
    public function achEnabled(): bool
    {
        return $this->company_gateway->getConfigField('achMid') && $this->company_gateway->getConfigField('achTokenKey');
    }

    /**
     * @return array{mid: string, token_key: string, api_key_field: string}
     */
    public function credentials(string $channel): array
    {
        $config = fn (string $field): string => (string) $this->company_gateway->getConfigField($field);

        if ($channel === self::ACH) {
            return [
                'mid' => $config('achMid'),
                'token_key' => $config('achTokenKey'),
                'api_key_field' => 'achApiKey',
            ];
        }

        return [
            'mid' => $config('ecommerceMid'),
            'token_key' => $config('tokenKey'),
            'api_key_field' => 'apiKey',
        ];
    }

    public function tokenKey(string $channel = self::CREDIT): string
    {
        return $this->credentials($channel)['token_key'];
    }

    public function hasApiKey(string $channel = self::CREDIT): bool
    {
        return (string) $this->company_gateway->getConfigField($this->credentials($channel)['api_key_field']) !== '';
    }

    public function cardTokenScriptUrl(): string
    {
        return ($this->isTestMode() ? self::CERT_TOKEN_HOST : self::PROD_TOKEN_HOST) . '/v1/client';
    }

    public function achTokenScriptUrl(): string
    {
        return ($this->isTestMode() ? self::CERT_TOKEN_HOST : self::PROD_TOKEN_HOST) . '/v1/client/clientACHToken';
    }

    public function creditRequest(string $endpoint, array $payload = [], string $method = 'post', bool $notify = false): Response
    {
        return $this->request($endpoint, $payload, self::CREDIT, $method, notify: $notify);
    }

    public function achRequest(string $endpoint, array $payload = [], string $method = 'post', bool $notify = false): Response
    {
        return $this->request($endpoint, $payload, self::ACH, $method, notify: $notify);
    }

    /**
     * @param bool $notify Send the payment failure mail when Datacap can't be reached. Only for charges: the mail needs a payment hash.
     */
    private function request(string $endpoint, array $payload, string $channel, string $method = 'post', ?string $authorization = null, bool $notify = false): Response
    {
        $url = ($this->isTestMode() ? self::CERT_BASE_URL : self::PROD_BASE_URL) . '/' . ltrim($endpoint, '/');

        $credentials = $this->credentials($channel);

        $authorization ??= 'Basic ' . base64_encode($credentials['mid'] . ':' . $this->company_gateway->getConfigField($credentials['api_key_field']));

        try {
            return Http::withHeaders([
                'Authorization' => $authorization,
                'User-Agent' => 'InvoiceNinja/' . config('ninja.app_version'),
            ])
                ->acceptJson()
                ->asJson()
                ->timeout(30)
                ->{$method}($url, $payload);
        } catch (ConnectionException $e) {
            $this->logResponse(['error' => $e->getMessage()], false, ['action' => $endpoint]);

            if ($notify) {
                $this->sendFailureMail(ctrans('texts.payment_error'));
            }

            throw new PaymentFailed('Unable to reach Datacap. Please try again.', 502);
        }
    }

    public function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /**
     * Datacap requires a numeric InvoiceNo of at most 8 digits that is unique per transaction.
     */
    public function invoiceNumber(?PaymentHash $payment_hash = null): string
    {
        if ($payment_hash?->id) {
            return (string) ($payment_hash->id % 100000000);
        }

        return (string) random_int(10000000, 99999999);
    }

    /**
     * What the customer sees when a request fails. Declines from the processor or bank (ResponseOrigin
     * "Processor") are meaningful to the customer; anything else is a technical or setup error, which the
     * merchant gets in full through the system log. The failure mail also goes to the client, so it uses this too.
     */
    public function customerMessage(Response $response): string
    {
        $message = (string) $response->json('Message');

        return $response->json('ResponseOrigin') === 'Processor' && $message !== '' ? $message : ctrans('texts.payment_error');
    }

    public function isApproved(Response $response): bool
    {
        return $response->successful() && $response->json('Status') === 'Approved';
    }

    public function logResponse(Response|array $response, bool $success, array $context = []): void
    {
        if ($response instanceof Response) {
            $context['http_status'] = $response->status();
            $body = $response->json() ?? ['body' => $response->body()];
        } else {
            $body = $response;
        }

        SystemLogger::dispatch(
            array_merge($context, ['server_response' => collect($body)->except(self::REDACTED_FIELDS)->toArray()]),
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            $success ? SystemLog::EVENT_GATEWAY_SUCCESS : SystemLog::EVENT_GATEWAY_FAILURE,
            self::SYSTEM_LOG_TYPE,
            $this->client,
            $this->company_gateway->company,
        );
    }

    /**
     * Maps Datacap brand codes (VISA, M/C, DCVR, AMEX, DCLB, JCB, OTHER) to payment types.
     */
    public function paymentTypeFromBrand(?string $brand): int
    {
        return match (strtoupper((string) $brand)) {
            'VISA' => PaymentType::VISA,
            'M/C' => PaymentType::MASTERCARD,
            'AMEX' => PaymentType::AMERICAN_EXPRESS,
            'DCVR' => PaymentType::DISCOVER,
            'DCLB' => PaymentType::DINERS,
            'JCB' => PaymentType::JCB,
            default => PaymentType::CREDIT_CARD_OTHER,
        };
    }

    /**
     * Saved card label shown at checkout, e.g. "Visa **** 0043".
     */
    public function cardLabel(object $meta): string
    {
        $brand = match (strtoupper((string) ($meta->brand ?? ''))) {
            'VISA' => 'Visa',
            'M/C' => 'Mastercard',
            'AMEX' => 'American Express',
            'DCVR' => 'Discover',
            'DCLB' => 'Diners Club',
            'JCB' => 'JCB',
            default => ctrans('texts.credit_card'),
        };

        return "{$brand} **** " . ($meta->last4 ?? '');
    }

    /**
     * Health check: verifies the card key, and the ACH key when ACH is configured.
     */
    public function auth(): string
    {
        $results = [self::CREDIT => $this->verifyApiKey(self::CREDIT)];

        if ($this->achEnabled()) {
            $results[self::ACH] = $this->verifyApiKey(self::ACH);
        }

        if (collect($results)->every(fn (array $result) => $result['status'] === self::KEY_VERIFIED)) {
            return 'ok';
        }

        return implode(', ', array_map(
            fn (string $channel, array $result) => ctrans("texts.datacap_key_{$result['status']}", [
                'mid' => $channel === self::ACH ? ctrans('texts.ach') : ctrans('texts.credit_card'),
                'reason' => $result['reason'],
            ]),
            array_keys($results),
            $results,
        ));
    }

    /**
     * Asks Datacap whether the channel's MID and stored key work, using the read-only batch
     * summary request. Only an explicit success counts.
     *
     * @return array{status: string, reason: string}
     */
    public function verifyApiKey(string $channel): array
    {
        $credentials = $this->credentials($channel);

        if ($credentials['mid'] === '' || ! $this->hasApiKey($channel)) {
            return ['status' => self::KEY_MISSING, 'reason' => ''];
        }

        try {
            $response = $this->request('Admin/BatchSummary', [], $channel, 'get');
        } catch (PaymentFailed) {
            return ['status' => self::KEY_UNKNOWN, 'reason' => ''];
        }

        // An empty batch comes back as an error with 004044 ("No Transactions Found"). ACH MIDs don't
        // support batch summary and answer 100221 ("Invalid Field - TStream Type"), but only after the
        // MID and key pass authentication: a bad key gives 002760 and an unknown MID 002500 first.
        $return_code = $response->json('ReturnCode');

        if ($response->json('Status') === 'Success'
            || $return_code === '004044'
            || ($channel === self::ACH && $return_code === '100221')) {
            return ['status' => self::KEY_VERIFIED, 'reason' => ''];
        }

        if ($response->serverError()) {
            return ['status' => self::KEY_UNKNOWN, 'reason' => ''];
        }

        // The admin UI passes the health check result through i18next, which splits on ':' and '.'.
        $reason = str_replace([':', '.'], ['', ''], (string) ($response->json('Message') ?: "HTTP {$response->status()}"));

        return ['status' => self::KEY_REJECTED, 'reason' => trim($reason)];
    }

    /**
     * Acquire the initial API key for one MID. Uses V1 authentication (bare Merchant ID) and can
     * only be performed once per deployment; later rotations must use rotateApiKey().
     */
    public function acquireInitialApiKey(string $channel = self::CREDIT): array
    {
        $credentials = $this->credentials($channel);

        return $this->storeAcquiredKey(
            $this->request('Admin/AcquireInitialApiKey', ['PayAPIPublicKey' => $credentials['token_key']], $channel, 'post', $credentials['mid']),
            $channel
        );
    }

    /**
     * Rotate the API key for one MID. Datacap limits this to one request per hour.
     */
    public function rotateApiKey(string $channel = self::CREDIT): array
    {
        return $this->storeAcquiredKey(
            $this->request('Admin/AcquireApiKey', ['PayAPIPublicKey' => $this->tokenKey($channel)], $channel),
            $channel
        );
    }

    public function setApiKey(string $channel, string $api_key): void
    {
        $this->company_gateway->setConfigField($this->credentials($channel)['api_key_field'], $api_key);
        $this->company_gateway->save();
    }

    /**
     * The new key is stored encrypted in the gateway config and never returned to the caller.
     */
    private function storeAcquiredKey(Response $response, string $channel): array
    {
        $api_key = (string) $response->json('ApiKey');
        $success = $response->successful() && in_array($response->json('Status'), ['Success', 'Approved'], true) && $api_key !== '';

        $this->logResponse($response, $success, ['action' => 'acquire_api_key', 'channel' => $channel]);

        if ($success) {
            $this->setApiKey($channel, $api_key);
        }

        return [
            'success' => $success,
            'message' => $response->json('Message') ?? ($success ? 'API key stored.' : 'Unable to acquire API key.'),
        ];
    }

    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        $this->client ??= $payment->client;

        $token = $payment->meta->token ?? null;

        if (! $token || ! $payment->transaction_reference) {
            return $this->refundResult($payment, false, 'This payment has no stored Datacap token or reference and must be refunded in the Datacap portal.');
        }

        $amount = $this->formatAmount((float) $amount);

        if ($payment->gateway_type_id == GatewayType::BANK_TRANSFER) {
            $response = $this->achRequest("ach/return/{$payment->transaction_reference}", array_merge(ACH::accountHolder($payment->meta), [
                'Token' => $token,
                'Amount' => $amount,
                'InvoiceNo' => $this->invoiceNumber(),
            ]));
        } else {
            // Linked return: Datacap rejects amounts above the original authorization.
            $response = $this->creditRequest("credit/return/{$payment->transaction_reference}", [
                'Token' => $token,
                'Amount' => $amount,
                'InvoiceNo' => $this->invoiceNumber(),
            ]);
        }

        $success = $this->isApproved($response);

        $this->logResponse($response, $success, ['action' => 'refund', 'payment' => $payment->hashed_id]);

        return $this->refundResult(
            $payment,
            $success,
            $success ? ctrans('texts.refunded') : ($response->json('Message') ?? 'Refund failed'),
            $response->json('RefNo'),
            (string) $response->json('ReturnCode'),
        );
    }

    private function refundResult(Payment $payment, bool $success, string $description, ?string $reference = null, string $code = ''): array
    {
        return [
            'transaction_reference' => $reference ?? $payment->transaction_reference,
            'success' => $success,
            'description' => $description,
            'code' => $code,
        ];
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        $this->setPaymentHash($payment_hash);

        $amount = array_sum(array_column($payment_hash->invoices(), 'amount')) + $payment_hash->fee_total;
        $is_ach = $cgt->gateway_type_id == GatewayType::BANK_TRANSFER;

        $response = $is_ach
            ? $this->achRequest('ach/authorize', array_merge(ACH::accountHolder($cgt->meta), [
                'Token' => $cgt->token,
                'Amount' => $this->formatAmount($amount),
                'AcctType' => $cgt->meta->account_type ?? 'Checking',
                ...ACH::secCode($cgt->meta, true),
                'InvoiceNo' => $this->invoiceNumber($payment_hash),
            ]), notify: true)
            : $this->creditRequest('credit/sale', array_filter([
                'Token' => $cgt->token,
                'Amount' => $this->formatAmount($amount),
                'InvoiceNo' => $this->invoiceNumber($payment_hash),
                'PartialAuth' => 'Disallow',
                'RecurringData' => $cgt->meta->recurring_data ?? null,
            ]), notify: true);

        $success = $this->isApproved($response);

        $this->logResponse($response, $success, ['action' => 'token_billing', 'payment_hash' => $payment_hash->hash]);

        if (! $success) {
            $this->sendFailureMail($this->customerMessage($response));

            throw new PaymentFailed($this->customerMessage($response), 400);
        }

        // Card on file: each response carries the RecurringData value to send with the next charge.
        if (! $is_ach && $response->json('RecurringData')) {
            $meta = $cgt->meta;
            $meta->recurring_data = $response->json('RecurringData');
            $cgt->meta = $meta;
            $cgt->save();
        }

        $payment = $this->createPayment([
            'payment_type' => $is_ach ? PaymentType::ACH : $this->paymentTypeFromBrand($cgt->meta->brand ?? null),
            'amount' => $amount,
            'transaction_reference' => $response->json('RefNo'),
            'gateway_type_id' => $cgt->gateway_type_id,
        ], Payment::STATUS_COMPLETED);

        $payment->meta = $this->paymentMeta($cgt->meta, $response->json('Token') ?? $cgt->token);
        $payment->save();

        return $payment;
    }

    /**
     * Payment meta keeps the display fields plus the multi-use token Datacap needs for returns.
     */
    public function paymentMeta(?object $source, ?string $token): \stdClass
    {
        $meta = new \stdClass();

        foreach (['brand', 'last4', 'exp_month', 'exp_year', 'type', 'first_name', 'last_name', 'company_name', 'account_type'] as $field) {
            if (isset($source->{$field})) {
                $meta->{$field} = $source->{$field};
            }
        }

        $meta->token = $token;

        return $meta;
    }
}
