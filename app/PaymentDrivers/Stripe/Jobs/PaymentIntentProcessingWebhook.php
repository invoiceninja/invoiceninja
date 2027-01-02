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

use App\PaymentDrivers\Stripe\CardPresent;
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
use App\PaymentDrivers\Stripe\Utilities;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Stripe\PaymentIntent;

class PaymentIntentProcessingWebhook implements ShouldQueue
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

    /* Stub processing payment intents with a pending payment */
    public function handle()
    {
        /* In-person (Stripe Terminal): recorded on payment_intent.succeeded, and nothing is logged */
        if (CardPresent::isCardPresent($this->stripe_request['object'] ?? [])) {
            return;
        }

        nlog($this->stripe_request);
        // The first payment will always be a PI payment - subsequent are PY

        MultiDB::findAndSetDbByCompanyKey($this->company_key);

        $company = Company::query()->where('company_key', $this->company_key)->first();

        foreach ($this->stripe_request as $transaction) {

            $payment = self::findPaymentByStripeReference($company->id, $transaction);

            if ($payment) {
                nlog("found payment");
                $this->payment_completed = true;
            }

            if (isset($transaction['payment_method'])) {
                /** @var \App\Models\ClientGatewayToken|null $cgt **/
                $cgt = ClientGatewayToken::where('token', $transaction['payment_method'])
                    ->where('company_id', $company->id)
                    ->where('company_gateway_id', $this->company_gateway_id)
                    ->first();

                if ($cgt && (int) $cgt->gateway_type_id !== GatewayType::BACS && isset($cgt->meta)) {
                    $meta = $cgt->meta;
                    $meta->state = 'authorized';

                    unset($meta->next_action);
                    $cgt->meta = $meta;
                    $cgt->save();
                }
            }
        }

        if ($this->payment_completed) {
            return;
        }
        $company_gateway = CompanyGateway::query()->find($this->company_gateway_id);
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

        $pi = \Stripe\PaymentIntent::retrieve($this->stripe_request['object']['id'], $stripe_driver->stripe_connect_auth);

        $charge = \Stripe\Charge::retrieve($charge_id, $stripe_driver->stripe_connect_auth);

        if (!$charge) {
            nlog("no charge found");
            nlog($this->stripe_request);
            return;
        }

        $company = Company::query()->where('company_key', $this->company_key)->first();

        $payment = self::findPaymentByStripeReference($company->id, [
            'id' => $charge['id'] ?? null,
            'payment_intent' => $pi->id,
        ]);

        //return early
        if ($payment && $payment->status_id == Payment::STATUS_PENDING) {
            nlog(" payment found and status correct - returning ");
            return;
        } elseif ($payment) {
            $payment->status_id = Payment::STATUS_PENDING;
            $payment->save();
        }

        $hash = $pi['metadata']['payment_hash'] ?? $charge['metadata']['payment_hash'] ?? false;

        if (!$hash) {
            return;
        }

        $payment_hash = PaymentHash::where('hash', $hash)->first();

        if (!$payment_hash) {
            return;
        }

        if ($payment_hash->payment) {
            nlog("payment found");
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

        $driver->createPayment($data, Payment::STATUS_PENDING);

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
}
