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

namespace App\PaymentDrivers\Stripe\Jobs;

use App\Jobs\Util\SystemLogger;
use App\Libraries\MultiDB;
use App\Models\Client;
use App\Models\ClientGatewayToken;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\GatewayType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\Stripe\CardPresent;
use App\PaymentDrivers\Stripe\Utilities;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Stripe\PaymentIntent;

class PaymentIntentWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use Utilities;

    private const ASYNC_PAYMENT_TYPES = [
        'us_bank_account' => PaymentType::ACH,
        'bacs_debit' => PaymentType::BACS,
        'au_becs_debit' => PaymentType::BECS,
        'acss_debit' => PaymentType::ACSS,
        'sepa_debit' => PaymentType::SEPA,
        'customer_balance' => PaymentType::STRIPE_BANK_TRANSFER,
        'ideal' => PaymentType::IDEAL,
        'bancontact' => PaymentType::BANCONTACT,
        'eps' => PaymentType::EPS,
        'p24' => PaymentType::PRZELEWY24,
        'klarna' => PaymentType::KLARNA,
        'fpx' => PaymentType::FPX,
        'alipay' => PaymentType::ALIPAY,
    ];

    public $tries = 1; //number of retries

    public $deleteWhenMissingModels = true;

    public $stripe_request;

    public $company_key;

    private $company_gateway_id;

    public $payment_completed = false;

    public function __construct($stripe_request, $company_key, $company_gateway_id)
    {
        $this->stripe_request = $stripe_request;
        $this->company_key = $company_key;
        $this->company_gateway_id = $company_gateway_id;
    }

    public function handle()
    {
        /* In-person (Stripe Terminal): recovery only, for a payment the app did not complete.
         * Recorded from our own collection, before anything logs the payload */
        if (CardPresent::isCardPresent($this->stripe_request['object'] ?? [])) {
            MultiDB::findAndSetDbByCompanyKey($this->company_key);

            $payment_hash = PaymentHash::query()->where('hash', $this->stripe_request['object']['metadata']['payment_hash'] ?? '')->first();

            /* Ours, and taken on the gateway this webhook is for (so the company's) */
            if (($payment_hash?->data->terminal->payment_intent_id ?? null) != ($this->stripe_request['object']['id'] ?? '')
                || $payment_hash->data->terminal->company_gateway_id != $this->company_gateway_id) {
                return;
            }

            $invoice = $payment_hash->fee_invoice;

            $collection = CompanyGateway::withTrashed()->find($this->company_gateway_id)
                ->driver($invoice?->client)
                ->setPaymentHash($payment_hash)
                ->cardPresent();

            if (!$collection->isFinal()) {
                $collection->record($invoice);
            }

            return;
        }

        nlog($this->stripe_request);

        MultiDB::findAndSetDbByCompanyKey($this->company_key);

        $company = Company::query()->where('company_key', $this->company_key)->firstOrFail();

        foreach ($this->stripe_request as $transaction) {

            if (\App\Utils\Ninja::isHosted()) {
                $charge = data_get($transaction, 'charges.data.0') ?? [
                    'id' => data_get($transaction, 'latest_charge'),
                    'amount' => data_get($transaction, 'amount_received'),
                    'metadata' => data_get($transaction, 'metadata', []),
                ];

                $ninja_promo = data_get($charge, 'metadata.product', false);

                $upgrade_quote_key = data_get($charge, 'metadata.upgrade_quote_key')
                                        ?: data_get($transaction, 'metadata.upgrade_quote_key');


                if ($ninja_promo && class_exists(\Modules\Admin\Jobs\Stripe\CampaignCharge::class)) {
                    \Modules\Admin\Jobs\Stripe\CampaignCharge::dispatch($charge)->delay(5);
                    continue;
                } elseif ($upgrade_quote_key && class_exists(\Modules\Admin\Jobs\Stripe\UpgradeQuote::class)) {
                    \Modules\Admin\Jobs\Stripe\UpgradeQuote::dispatch($upgrade_quote_key, $transaction)->delay(5);
                    continue;
                }

            }

            $payment = self::findPaymentByStripeReference($company->id, $transaction);

            if ($payment) {
                $payment = $payment->service()->completePendingPayment();
                $this->payment_completed = true;
            }
        }


        if ($this->payment_completed) {
            return;
        }

        $company_gateway = CompanyGateway::query()->find($this->company_gateway_id);

        if (!$company_gateway) {
            return;
        }

        $stripe_driver = $company_gateway->driver()->init();

        $charge_id = false;


        if (isset($this->stripe_request['object']['charges']) && optional($this->stripe_request['object']['charges']['data'][0])['id']) {
            $charge_id = $this->stripe_request['object']['charges']['data'][0]['id'];
        } // API VERSION 2018
        elseif (isset($this->stripe_request['object']['latest_charge'])) {
            $charge_id = $this->stripe_request['object']['latest_charge'];
        } // API VERSION 2022-11-15


        if (!$charge_id) {
            nlog("could not resolve charge");
            return;
        }

        try {
            $pi = \Stripe\PaymentIntent::retrieve($this->stripe_request['object']['id'], $stripe_driver->stripe_connect_auth);
        } catch (\Throwable $e) {
            nlog("error retrieving payment intent");
            nlog($e->getMessage());
            return;
        }

        $charge = \Stripe\Charge::retrieve($charge_id, $stripe_driver->stripe_connect_auth);

        if (!$charge) {
            nlog("no charge found");
            nlog($this->stripe_request);
            return;
        }

        /** @var \App\Models\Company $company **/
        $company = Company::where('company_key', $this->company_key)->first();

        /** @var \App\Models\Payment $payment **/
        $payment = self::findPaymentByStripeReference($company->id, [
            'id' => $charge['id'] ?? null,
            'payment_intent' => $pi->id ?? null,
        ]);

        //return early
        if ($payment && $payment->status_id == Payment::STATUS_COMPLETED) {
            nlog(" payment found and status correct - returning ");
            return;
        } elseif ($payment) {
            $payment = $payment->service()->completePendingPayment();
        }

        $hash = $pi['metadata']['payment_hash'] ?? $charge['metadata']['payment_hash'] ?? false;

        if (!$hash) {
            return;
        }

        $payment_hash = PaymentHash::where('hash', $hash)->first();

        if (!$payment_hash) {
            return;
        }

        $stripe_driver->client = $payment_hash->fee_invoice->client;

        $meta = [
            'gateway_type_id' => $pi['metadata']['gateway_type_id'],
            'transaction_reference' => $charge['id'],
            'customer' => $charge['customer'],
            'payment_method' => $charge['payment_method'],
            'card_details' => $charge['payment_method_details']['card']['brand'] ?? PaymentType::CREDIT_CARD_OTHER,
        ];

        SystemLogger::dispatch(
            ['response' => $this->stripe_request, 'data' => []],
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_SUCCESS,
            SystemLog::TYPE_STRIPE,
            null,
            $company,
        );

        if (
            isset($pi['payment_method_types'])
            && array_intersect($pi['payment_method_types'], array_keys(self::ASYNC_PAYMENT_TYPES))
        ) {
            $invoice = Invoice::with('client')->withTrashed()->find($payment_hash->fee_invoice_id);
            $client = $invoice->client;

            if ($invoice->is_deleted) {
                return;
            }

            $this->updateAsyncPayment($payment_hash, $client, $meta, $pi);
        } elseif (isset($pi['allowed_source_types']) && in_array('card', $pi['allowed_source_types'])) {
            $invoice = Invoice::with('client')->withTrashed()->find($payment_hash->fee_invoice_id);
            $client = $invoice->client;

            if ($invoice->is_deleted) {
                return;
            }

            $this->updateCreditCardPayment($payment_hash, $client, $meta, $pi);
        } elseif (isset($pi['payment_method_types']) && in_array('card', $pi['payment_method_types'])) {
            $invoice = Invoice::with('client')->withTrashed()->find($payment_hash->fee_invoice_id);
            $client = $invoice->client;

            if ($invoice->is_deleted) {
                return;
            }

            $this->updateCreditCardPayment($payment_hash, $client, $meta, $pi);
        } elseif (isset($pi['payment_method_types']) && in_array('promptpay', $pi['payment_method_types'])) {
            $invoice = Invoice::with('client')->withTrashed()->find($payment_hash->fee_invoice_id);
            $client = $invoice->client;

            if ($invoice->is_deleted) {
                return;
            }

            $this->updatePromptPayPayment($payment_hash, $client, $meta, $pi);
        }
    }

    private function updateAsyncPayment(PaymentHash $payment_hash, Client $client, array $meta, PaymentIntent $pi): void
    {
        $stripe_payment_type = collect($pi->payment_method_types)
            ->first(fn(string $type): bool => isset(self::ASYNC_PAYMENT_TYPES[$type]));

        if (! $stripe_payment_type) {
            return;
        }

        $company_gateway = CompanyGateway::query()->find($this->company_gateway_id);
        $payment_method_type = $meta['gateway_type_id'];
        $driver = $company_gateway->driver($client)->init()->setPaymentMethod($payment_method_type);

        $payment_hash->data = array_merge((array) $payment_hash->data, Arr::except($this->stripe_request, PaymentHash::EXCLUDED_KEYS));
        $payment_hash->save();
        $driver->setPaymentHash($payment_hash);

        $data = [
            'payment_method' => $pi->payment_method,
            'payment_type' => self::ASYNC_PAYMENT_TYPES[$stripe_payment_type],
            'amount' => $payment_hash->amount_with_fee(),
            'transaction_reference' => array_values(array_filter([
                $pi->id,
                $meta['transaction_reference'],
                data_get($pi, 'latest_charge'),
                data_get($pi, 'charges.data.0.id'),
            ])),
            'gateway_type_id' => $payment_method_type,
        ];

        $driver->createPayment($data, Payment::STATUS_COMPLETED);

        SystemLogger::dispatch(
            ['response' => $this->stripe_request, 'data' => $data],
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_SUCCESS,
            SystemLog::TYPE_STRIPE,
            $client,
            $client->company,
        );

        if ($stripe_payment_type !== 'us_bank_account') {
            return;
        }

        try {
            $customer = $driver->getCustomer($meta['customer']);
            $method = $driver->getStripePaymentMethod($meta['payment_method']);
            $payment_method = $meta['payment_method'];

            $token_exists = ClientGatewayToken::where([
                'gateway_customer_reference' => $customer->id,
                'token' => $payment_method,
                'client_id' => $client->id,
                'company_id' => $client->company_id,
            ])->exists();

            /* Already exists return */
            if ($token_exists) {
                return;
            }

            $payment_meta = new \stdClass();
            $payment_meta->brand = (string) \sprintf('%s (%s)', $method->us_bank_account['bank_name'], ctrans('texts.ach'));
            $payment_meta->last4 = (string) $method->us_bank_account['last4'];
            $payment_meta->type = GatewayType::BANK_TRANSFER;
            $payment_meta->state = 'authorized';

            $data = [
                'payment_meta' => $payment_meta,
                'token' => $payment_method,
                'payment_method_id' => GatewayType::BANK_TRANSFER,
            ];

            $additional_data = ['gateway_customer_reference' => $customer->id];

            if ($customer->default_source === $method->id) {
                $additional_data = ['gateway_customer_reference' => $customer->id, 'is_default' => 1];
            }

            $driver->storeGatewayToken($data, $additional_data);
        } catch (\Exception $e) {
            nlog("failed to import payment methods");
            nlog($e->getMessage());
        }
    }

    private function updatePromptPayPayment($payment_hash, $client, $meta, $pi)
    {
        $company_gateway = CompanyGateway::query()->find($this->company_gateway_id);
        $payment_method_type = $meta['gateway_type_id'];
        $driver = $company_gateway->driver($client)->init()->setPaymentMethod($payment_method_type);

        $payment_hash->data = array_merge((array) $payment_hash->data, Arr::except($this->stripe_request, PaymentHash::EXCLUDED_KEYS));
        $payment_hash->save();
        $driver->setPaymentHash($payment_hash);

        $data = [
            'payment_method' => $payment_hash->data->object->payment_method ?? $meta['payment_method'], //@phpstan-ignore-line
            'payment_type' => PaymentType::PROMPTPAY,
            'amount' => $payment_hash->data->amount_with_fee, //@phpstan-ignore-line
            'transaction_reference' => array_values(array_filter([
                $pi->id,
                $meta['transaction_reference'],
                data_get($pi, 'latest_charge'),
                data_get($pi, 'charges.data.0.id'),
            ])),
            'gateway_type_id' => GatewayType::PROMPTPAY,
        ];

        $payment = $driver->createPayment($data, Payment::STATUS_COMPLETED);

        SystemLogger::dispatch(
            ['response' => $this->stripe_request, 'data' => $data],
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_SUCCESS,
            SystemLog::TYPE_STRIPE,
            $client,
            $client->company,
        );
    }

    private function updateCreditCardPayment($payment_hash, $client, $meta, PaymentIntent $pi)
    {
        $company_gateway = CompanyGateway::query()->find($this->company_gateway_id);
        $payment_method_type = $meta['gateway_type_id'];
        $driver = $company_gateway->driver($client)->init()->setPaymentMethod($payment_method_type);

        $payment_hash->data = array_merge((array) $payment_hash->data, Arr::except($this->stripe_request, PaymentHash::EXCLUDED_KEYS));
        $payment_hash->save();
        $driver->setPaymentHash($payment_hash);

        $data = [
            'payment_method' => $payment_hash->data->object->payment_method,
            'payment_type' => PaymentType::parseCardType(strtolower($meta['card_details'])) ?: PaymentType::CREDIT_CARD_OTHER,
            'amount' => $payment_hash->data->amount_with_fee,
            'transaction_reference' => array_values(array_filter([
                $meta['transaction_reference'],
                $pi->id,
                data_get($pi, 'latest_charge'),
                data_get($pi, 'charges.data.0.id'),
            ])),
            'gateway_type_id' => GatewayType::CREDIT_CARD,
        ];

        $payment = $driver->createPayment($data, Payment::STATUS_COMPLETED);

        SystemLogger::dispatch(
            ['response' => $this->stripe_request, 'data' => $data],
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_SUCCESS,
            SystemLog::TYPE_STRIPE,
            $client,
            $client->company,
        );
    }

    public function failed($exception = null)
    {
        if ($exception) {
            nlog($exception->getMessage());
        }

        config(['queue.failed.driver' => null]);
    }
}
