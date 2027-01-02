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

namespace App\PaymentDrivers\Square;

use App\Jobs\Mail\PaymentFailedMailer;
use App\Jobs\Util\SystemLogger;
use App\Libraries\MultiDB;
use App\Models\CompanyGateway;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\SquarePaymentDriver;
use App\PaymentDrivers\Stripe\Utilities;
use App\Utils\Number;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;

class SquareWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use Utilities;

    public $tries = 1;

    public $deleteWhenMissingModels = true;

    public CompanyGateway $company_gateway;

    public SquarePaymentDriver $driver;

    public \Square\SquareClient $square;

    private array $source_type = [
        'CARD' => PaymentType::CREDIT_CARD_OTHER,
        'BANK_ACCOUNT' => PaymentType::ACH,
        'WALLET' => PaymentType::CREDIT_CARD_OTHER,
        'BUY_NOW_PAY_LATER' => PaymentType::CREDIT_CARD_OTHER,
        'SQUARE_ACCOUNT' => PaymentType::CREDIT_CARD_OTHER,
        'CASH' => PaymentType::CASH,
        'EXTERNAL' => PaymentType::CREDIT_CARD_OTHER,
    ];

    public function __construct(public array $webhook_array, public string $company_key, public int $company_gateway_id) {}

    public function handle()
    {
        nlog("Square Webhook");

        MultiDB::findAndSetDbByCompanyKey($this->company_key);

        $this->company_gateway = CompanyGateway::query()->withTrashed()->find($this->company_gateway_id);
        $this->driver = $this->company_gateway->driver()->init();
        $this->square = $this->driver->square;

        $status = $this->webhook_array['data']['object']['payment']['status'] ?? false;
        $payment_id = $this->webhook_array['data']['object']['payment']['id'] ?? null;

        $payment_status = false;

        match ($status) {
            'APPROVED' => $payment_status = false,
            'COMPLETED' => $payment_status = Payment::STATUS_COMPLETED,
            'PENDING' => $payment_status = Payment::STATUS_PENDING,
            'CANCELED' => $payment_status = Payment::STATUS_CANCELLED,
            'FAILED' => $payment_status = Payment::STATUS_FAILED,
            default => $payment_status = false,
        };

        if (!$payment_status) {
            nlog("Square Webhook - Payment Status Not Found or not worthy of processing");
            nlog($this->webhook_array);
        }

        $payment = $this->retrieveOrCreatePayment($payment_id, $payment_status);

        /** If the status was pending and now is reporting as Failed / Cancelled - process failure path */
        if ($payment->status_id == Payment::STATUS_PENDING && in_array($payment_status, [Payment::STATUS_CANCELLED, Payment::STATUS_FAILED])) {
            $payment_hash = $this->resolvePaymentHash($payment, $payment_id);

            $payment->service()->deletePayment();

            /**
             * A pending debit that will not settle ends as failed, whether Square reports
             * it cancelled or failed - the money never arrives either way. Without this the
             * payment kept the cancelled state DeletePayment leaves behind, and the gateway
             * fee stayed on the invoice.
             *
             * @see \App\Services\Invoice\ReverseGatewayFee
             */
            $payment->status_id = Payment::STATUS_FAILED;
            $payment->save();

            /**
             * The driver only carries a client and a hash when it had to rebuild the
             * payment from Square. For a payment we already hold - every state change on
             * one we created - both are null, and reading the client off the driver was
             * fatal, so the failure notification never went out.
             */
            $client = $payment->client;

            if ($payment_hash) {
                $error = ctrans('texts.client_payment_failure_body', [
                    'invoice' => implode(',', $payment->invoices->pluck('number')->toArray()),
                    'amount' => Number::formatMoney($payment_hash->amount_with_fee(), $client),
                ]);
            } else {
                $error = 'Payment for ' . $client->present()->name() . " for {$payment->amount} failed";
            }

            PaymentFailedMailer::dispatch(
                $payment_hash,
                $client->company,
                $client,
                $error
            );

        } elseif ($payment->status_id === Payment::STATUS_PENDING && $payment_status === Payment::STATUS_COMPLETED) {
            $payment = $payment->service()->completePendingPayment();
        }

    }

    private function retrieveOrCreatePayment(?string $payment_reference, int $payment_status): ?\App\Models\Payment
    {

        $payment = Payment::withTrashed()->where('transaction_reference', $payment_reference)->first();

        if ($payment) {
            nlog("payment found, returning");
            return $payment;
        }

        /** Handles the edge case where for some reason the payment has not yet been recorded in Invoice Ninja */
        $apiResponse = $this->square->getPaymentsApi()->getPayment($payment_reference);

        nlog("searching square for payment");

        if ($apiResponse->isSuccess()) {

            nlog("Searching by payment hash");

            $square_payment_object = $apiResponse->getResult()->getPayment();
            $square_payment = $square_payment_object->jsonSerialize();
            $payment_hash = PaymentHash::query()
                ->where('hash', $square_payment_object->getReferenceId())
                ->firstOrFail();

            $payment_hash->data = array_merge((array) $payment_hash->data, Arr::except((array) $square_payment, PaymentHash::EXCLUDED_KEYS));
            $payment_hash->save();

            $this->driver->setPaymentHash($payment_hash);
            $this->driver->setClient($payment_hash->fee_invoice->client);

            $data = [
                'payment_type' => $this->source_type[$square_payment->source_type],
                'amount' => $payment_hash->amount_with_fee(),
                'transaction_reference' => $square_payment->id,
                'gateway_type_id' => GatewayType::BANK_TRANSFER,
            ];

            $payment = $this->driver->createPayment($data, $payment_status);

            nlog("Creating payment");

            SystemLogger::dispatch(
                ['response' => $this->webhook_array, 'data' => $square_payment],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_SUCCESS,
                SystemLog::TYPE_SQUARE,
                $this->driver->client,
                $this->driver->client->company,
            );

            return $payment;

        } else {
            nlog("Square Webhook - Payment not found: {$payment_reference}");
            nlog($apiResponse->getErrors());
            return null;
        }
    }

    private function resolvePaymentHash(Payment $payment, ?string $square_payment_id): ?PaymentHash
    {
        if ($payment_hash = PaymentHash::query()->where('payment_id', $payment->id)->first()) {
            return $payment_hash;
        }

        $payment_hash = $this->paymentHashFromReferenceId($this->referenceId($square_payment_id));

        if ($payment_hash) {
            return $this->linkPaymentHashToPayment($payment_hash, $payment);
        }

        return null;
    }

    private function referenceId(?string $square_payment_id): ?string
    {
        $reference_id = $this->webhook_array['data']['object']['payment']['reference_id'] ?? null;

        if ($reference_id || ! $square_payment_id) {
            return $reference_id;
        }

        $api_response = $this->square->getPaymentsApi()->getPayment($square_payment_id);

        if (! $api_response->isSuccess()) {
            return null;
        }

        return $api_response->getResult()->getPayment()->getReferenceId();
    }

    private function paymentHashFromReferenceId(?string $reference_id): ?PaymentHash
    {
        if (! $reference_id) {
            return null;
        }

        return PaymentHash::query()->where('hash', $reference_id)->first();
    }

    private function linkPaymentHashToPayment(PaymentHash $payment_hash, Payment $payment): PaymentHash
    {
        if (! $payment_hash->payment_id) {
            $payment_hash->payment_id = $payment->id;
            $payment_hash->save();
        }

        return $payment_hash;
    }
}
