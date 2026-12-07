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

namespace App\PaymentDrivers\TensorustPay;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Jobs\Util\SystemLogger;
use App\Models\SystemLog;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\Common\MethodInterface;
use App\PaymentDrivers\TensorustPayPaymentDriver;
use Illuminate\Http\Request;

class TensorustPay implements MethodInterface, LivewireMethodInterface
{
    public function __construct(public TensorustPayPaymentDriver $driver)
    {
        $this->driver->init();
    }

    public function authorizeView(array $data) {}

    public function authorizeResponse(Request $request) {}

    public function paymentView(array $data)
    {
        return render('gateways.tensorustpay.pay', $this->paymentData($data));
    }

    public function livewirePaymentView(array $data): string
    {
        return 'gateways.tensorustpay.pay_livewire';
    }

    public function paymentData(array $data): array
    {
        $data['gateway'] = $this->driver;
        $data['amount'] = $data['total']['amount_with_fee'];
        $data['currency'] = $this->driver->client->getCurrencyCode();

        return $data;
    }

    /** The amount as Tensorust Pay expects it: a decimal string in the client's currency, at most 2 decimals. */
    public function amountString($amount): string
    {
        $precision = min(2, (int) ($this->driver->client->currency()->precision ?? 2));

        return number_format((float) $amount, $precision, '.', '');
    }

    /**
     * Creates a Tensorust Pay invoice for the payment hash and sends the client to its payment page.
     * The payment is recorded when the signed invoice.paid webhook arrives.
     */
    public function paymentResponse(PaymentResponseRequest $request)
    {
        $request->validate([
            'payment_hash' => ['required'],
        ]);

        if ($this->driver->api_key === '' || $this->driver->webhook_secret === '') {
            throw new PaymentFailed('Tensorust Pay is not configured: add the store API key and webhook secret.', 400);
        }

        $invoices = collect($this->driver->payment_hash->data->invoices);
        $numbers = $invoices->pluck('invoice_number')->filter()->implode(', ');
        $invoice_url = route('client.invoice.show', ['invoice' => $invoices->first()->invoice_id]);

        $body = [
            'amount' => $this->amountString($this->driver->payment_hash->amount_with_fee()),
            'currency' => $this->driver->client->getCurrencyCode(),
            'order_id' => $this->driver->payment_hash->hash,
            'reference' => substr($numbers, 0, 120) ?: null,
            'description' => substr(ctrans('texts.invoice_number').' '.$numbers, 0, 300),
            'merchant_name' => substr($this->driver->client->company->present()->name(), 0, 120),
            'webhook_url' => $this->driver->company_gateway->webhookUrl(),
            'return_url' => $invoice_url,
            'cancel_url' => $invoice_url,
            'partner' => TensorustPayPaymentDriver::PARTNER_ID,
        ];

        try {
            $response = $this->driver->api()->post('/api/pay/invoice', $body);
        } catch (\Throwable $e) {
            $this->driver->sendFailureMail('Tensorust Pay: '.$e->getMessage());

            throw new PaymentFailed('Tensorust Pay: '.$e->getMessage(), 500);
        }

        if (! $response->successful() || ! is_string($response->json('pay_url')) || ! is_string($response->json('id'))) {
            $error = (string) ($response->json('error') ?? 'HTTP '.$response->status());

            SystemLogger::dispatch(
                ['error' => $error, 'request' => $body],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                TensorustPayPaymentDriver::SYSTEM_LOG_TYPE,
                $this->driver->client,
                $this->driver->client->company
            );

            $this->driver->sendFailureMail('Tensorust Pay: '.$error);

            throw new PaymentFailed('Tensorust Pay: '.$error, $response->status() ?: 500);
        }

        $this->driver->payment_hash->withData('tensorust_pay_invoice', $response->json('id'));

        return redirect()->away($response->json('pay_url'));
    }
}
