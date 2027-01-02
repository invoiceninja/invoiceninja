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
use App\Http\Requests\Payments\PaymentWebhookRequest;
use App\Jobs\Util\SystemLogger;
use App\Libraries\MultiDB;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\Vipps\MobilePayment;
use App\PaymentDrivers\Vipps\VippsApi;
use Illuminate\Support\Facades\DB;

class VippsPaymentDriver extends BaseDriver
{
    public $refundable = true;

    public static $methods = [
        GatewayType::MOBILE_PAYMENT => MobilePayment::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_VIPPS;

    private ?VippsApi $api = null;

    public function gatewayTypes(): array
    {
        return [
            GatewayType::MOBILE_PAYMENT,
        ];
    }

    public function setPaymentMethod($payment_method_id)
    {
        $class = self::$methods[$payment_method_id];
        $this->payment_method = new $class($this);

        return $this;
    }

    public function getApi(): VippsApi
    {
        if ($this->api === null) {
            $this->api = new VippsApi(
                $this->company_gateway->getConfigField('clientId') ?: '',
                $this->company_gateway->getConfigField('clientSecret') ?: '',
                $this->company_gateway->getConfigField('subscriptionKey') ?: '',
                $this->company_gateway->getConfigField('merchantSerialNumber') ?: '',
                (bool) $this->company_gateway->getConfigField('testMode'),
            );
        }

        return $this->api;
    }

    public function processPaymentView(array $data)
    {
        return $this->payment_method->paymentView($data);
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request);
    }

    public function auth(): string
    {
        return $this->getApi()->verifyConnection() ? 'ok' : 'error';
    }

    public function getClientRequiredFields(): array
    {
        return [];
    }

    /**
     * Refund a captured Vipps payment. $amount is in major units.
     *
     * @return array{transaction_reference: string|null, transaction_response: string, success: bool, description: string, code: int|string, amount?: float}
     */
    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        $this->init();

        $reference = $payment->transaction_reference;

        if (empty($reference)) {
            return [
                'transaction_reference' => null,
                'transaction_response' => '',
                'success' => false,
                'description' => 'Missing Vipps reference on payment.',
                'code' => 422,
            ];
        }

        $minor = (int) round($amount * 100);
        $already_refunded = (int) round($payment->refunded * 100);

        try {
            $response = $this->getApi()->refundPayment(
                $reference,
                $minor,
                $payment->currency->code,
                $reference . '-refund-' . $minor . '-' . $already_refunded
            );

            SystemLogger::dispatch(
                ['server_response' => $response, 'payment_id' => $payment->id],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_SUCCESS,
                SystemLog::TYPE_VIPPS,
                $payment->client,
                $payment->client->company,
            );

            return [
                'transaction_reference' => $reference,
                'transaction_response' => json_encode($response),
                'success' => true,
                'description' => 'Refunded',
                'code' => 200,
                'amount' => (float) $amount,
            ];
        } catch (\Exception $e) {
            SystemLogger::dispatch(
                ['error' => $e->getMessage(), 'payment_id' => $payment->id],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                SystemLog::TYPE_VIPPS,
                $payment->client,
                $payment->client->company,
            );

            return [
                'transaction_reference' => null,
                'transaction_response' => $e->getMessage(),
                'success' => false,
                'description' => $e->getMessage(),
                'code' => 422,
            ];
        }
    }

    /**
     * Register this gateway's webhook URL with Vipps and store the returned secret.
     * Skipped when a secret is already stored.
     */
    public function createWebhooks(): void
    {
        if (! empty($this->company_gateway->getConfigField('webhookSecret'))) {
            return;
        }

        $this->init();

        $response = $this->getApi()->registerWebhook($this->company_gateway->webhookUrl(), [
            'epayments.payment.authorized.v1',
            'epayments.payment.aborted.v1',
            'epayments.payment.expired.v1',
            'epayments.payment.terminated.v1',
        ]);

        if (empty($response['secret'])) {
            throw new \RuntimeException('Vipps did not return a webhook secret.');
        }

        $this->company_gateway->setConfigField('webhookSecret', $response['secret']);
    }

    /**
     * Webhook entry point. The payload is only used to find the payment; the
     * authoritative state is always fetched from the Vipps API.
     *
     * @see https://developer.vippsmobilepay.com/docs/APIs/webhooks-api/request-authentication/
     */
    public function processWebhookRequest(PaymentWebhookRequest $request)
    {
        $secret = (string) $this->company_gateway->getConfigField('webhookSecret');

        $valid = VippsApi::verifyWebhookSignature(
            $secret,
            $request->method(),
            $request->getRequestUri(),
            $request->getHttpHost(),
            (string) $request->header('x-ms-date'),
            (string) $request->header('x-ms-content-sha256'),
            (string) $request->header('authorization'),
            $request->getContent()
        );

        if (! $valid) {
            nlog('vipps webhook signature verification failed');

            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $reference = $request->input('reference');

        if (! is_string($reference) || $reference === '') {
            return response()->json(['error' => 'Missing payment reference'], 400);
        }

        $payment_hash = PaymentHash::where('hash', $reference)
            ->whereHas('fee_invoice', fn ($query) => $query->where('company_id', $this->company_gateway->company_id))
            ->first();

        if (! $payment_hash) {
            return response()->json(['error' => 'Payment hash not found'], 404);
        }

        try {
            $this->processPaymentState($payment_hash);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Processing failed'], 500);
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Fetch the payment state from Vipps and reconcile it with Invoice Ninja.
     * Capture uses the provider's idempotency key. Local completion is
     * serialized on the payment hash and committed with the invoice updates.
     *
     * @return Payment|null The Invoice Ninja payment when the Vipps payment is authorized/captured.
     *
     * @throws PaymentFailed when the payment context or provider response is invalid.
     */
    public function processPaymentState(PaymentHash $payment_hash): ?Payment
    {
        $this->init();
        MultiDB::setDb($this->company_gateway->company->db);
        $payment_hash = PaymentHash::with('fee_invoice.client')->findOrFail($payment_hash->id);
        $client = $payment_hash->fee_invoice?->client;

        if (! $client || (int) $client->company_id !== (int) $this->company_gateway->company_id) {
            throw new PaymentFailed('Vipps payment does not belong to this company.');
        }

        $this->setClient($client)->setPaymentHash($payment_hash);

        if ($payment_hash->payment_id) {
            return $payment_hash->payment()->where('company_gateway_id', $this->company_gateway->id)->firstOrFail();
        }

        $reference = $payment_hash->hash;
        $api = $this->getApi();
        $vipps = $api->getPayment($reference);
        $state = $vipps['state'] ?? '';

        if ($state === 'CREATED') {
            return null;
        }

        if ($state !== 'AUTHORIZED') {
            SystemLogger::dispatch(
                ['response' => $vipps, 'data' => ['state' => $state]],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                SystemLog::TYPE_VIPPS,
                $this->client,
                $this->client->company,
            );

            if (in_array($state, ['ABORTED', 'EXPIRED', 'TERMINATED'], true)) {
                return null;
            }

            throw new PaymentFailed('Vipps returned an unexpected payment state (' . $state . ').');
        }

        $expected_minor = (int) round($payment_hash->amount_with_fee() * 100);
        $authorized = (int) ($vipps['aggregate']['authorizedAmount']['value'] ?? 0);
        $currency = $vipps['amount']['currency'] ?? null;

        if ($expected_minor <= 0 || $authorized !== $expected_minor || $currency !== $this->client->getCurrencyCode()) {
            SystemLogger::dispatch(
                ['message' => 'Vipps amount mismatch', 'expected' => $expected_minor, 'reported' => $authorized, 'payment_hash' => $reference],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                SystemLog::TYPE_VIPPS,
                $this->client,
                $this->client->company,
            );

            throw new PaymentFailed('Vipps returned a different amount than expected.');
        }

        $captured = (int) ($vipps['aggregate']['capturedAmount']['value'] ?? 0);

        if ($captured < $authorized) {
            $vipps = $api->capturePayment($reference, $authorized - $captured, $currency);
        }

        if ((int) ($vipps['aggregate']['capturedAmount']['value'] ?? 0) !== $expected_minor
            || ($vipps['aggregate']['capturedAmount']['currency'] ?? null) !== $currency) {
            throw new PaymentFailed('Vipps capture was not confirmed.');
        }

        return DB::transaction(function () use ($payment_hash, $reference, $vipps) {
            $payment_hash = PaymentHash::whereKey($payment_hash->id)->lockForUpdate()->firstOrFail();
            $this->setPaymentHash($payment_hash);

            if ($payment_hash->payment_id) {
                return $payment_hash->payment()->where('company_gateway_id', $this->company_gateway->id)->firstOrFail();
            }

            $data = [
                'payment_method' => GatewayType::MOBILE_PAYMENT,
                'payment_type' => PaymentType::MOBILE_PAYMENT,
                'amount' => $payment_hash->amount_with_fee(),
                'gateway_type_id' => GatewayType::MOBILE_PAYMENT,
                'transaction_reference' => $reference,
                'idempotency_key' => 'vipps-' . $reference,
            ];

            $payment = $this->createPayment($data, Payment::STATUS_COMPLETED);

            SystemLogger::dispatch(
                ['response' => $vipps, 'data' => $data],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_SUCCESS,
                SystemLog::TYPE_VIPPS,
                $this->client,
                $this->client->company,
            )->afterCommit();

            return $payment;
        });
    }
}
