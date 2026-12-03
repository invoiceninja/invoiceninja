<?php

namespace App\PaymentDrivers\BinancePay;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\PaymentDrivers\BinancePayPaymentDriver;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\Common\MethodInterface;
use Throwable;

class BinancePayMethod implements MethodInterface, LivewireMethodInterface
{
    public function __construct(
        public BinancePayPaymentDriver $driver,
    ) {
        $this->driver->init();
    }

    public function authorizeView($data) {}

    public function authorizeRequest($request) {}

    public function authorizeResponse($request) {}

    public function paymentView($data)
    {
        return render('gateways.binance.pay', $this->paymentData($data));
    }

    public function livewirePaymentView(array $data): string
    {
        return 'gateways.binance.pay_livewire';
    }

    public function paymentData(array $data): array
    {
        $data['gateway'] = $this->driver;
        $data['amount'] = $data['total']['amount_with_fee'];
        $data['currency'] = $this->driver->client->getCurrencyCode();
        $data['checkout_url'] = null;
        $data['qrcode_link'] = null;
        $data['binance_error'] = null;

        if ($this->driver->api_key === '' || $this->driver->secret_key === '') {
            $data['binance_error'] = 'Binance Pay is not configured.';

            return $data;
        }

        try {
            $session = $this->createPreAuthOrOrder($data);
            $data['checkout_url'] = $session['checkoutUrl'] ?? ($session['universalUrl'] ?? null);
            $data['qrcode_link'] = $session['qrcodeLink'] ?? null;
        } catch (Throwable $e) {
            $data['binance_error'] = $e->getMessage();
        }

        return $data;
    }

    public function paymentResponse(PaymentResponseRequest $request)
    {
        if (! empty($request->input('checkout_url'))) {
            return redirect()->away($request->input('checkout_url'));
        }

        if ($this->driver->api_key === '' || $this->driver->secret_key === '') {
            throw new PaymentFailed('Binance Pay is not configured.');
        }

        $session = $this->createPreAuthOrOrder([
            'amount' => $request->input('amount'),
            'currency' => $request->input('currency'),
            'payment_hash' => $request->input('payment_hash'),
        ]);

        $checkoutUrl = $session['checkoutUrl'] ?? ($session['universalUrl'] ?? null);
        if (! $checkoutUrl) {
            throw new PaymentFailed('Unable to initialize Binance Pay checkout URL.');
        }

        return redirect()->away($checkoutUrl);
    }

    private function createPreAuthOrOrder(array $data): array
    {
        $paymentHash = (string) ($data['payment_hash'] ?? ($this->driver->payment_hash->hash ?? ''));
        $returnUrl = route('client.invoices.index');

        if ($this->driver->payment_hash && $this->driver->payment_hash->fee_invoice) {
            $returnUrl = route('client.invoice.show', ['invoice' => $this->driver->payment_hash->fee_invoice->hashed_id]);
        }

        return $this->driver->client()->createDirectDebitContract([
            'merchantContractCode' => $paymentHash,
            'serviceName' => config('app.name', 'Invoice Ninja'),
            'returnUrl' => $returnUrl,
            'cancelUrl' => $returnUrl,
            'singleUpperLimit' => number_format((float) ($data['amount'] ?? 0), 2, '.', ''),
            'currency' => (string) ($data['currency'] ?? 'USDT'),
        ]);
    }
}
