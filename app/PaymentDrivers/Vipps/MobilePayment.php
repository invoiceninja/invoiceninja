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

namespace App\PaymentDrivers\Vipps;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Jobs\Util\SystemLogger;
use App\Models\GatewayType;
use App\Models\SystemLog;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\Common\MethodInterface;
use App\PaymentDrivers\VippsPaymentDriver;
use Illuminate\Http\Request;

class MobilePayment implements MethodInterface, LivewireMethodInterface
{
    public function __construct(protected VippsPaymentDriver $driver)
    {
        $this->driver->init();
    }

    public function authorizeView(array $data)
    {
        // Vipps does not support payment method authorization/tokenization
    }

    public function authorizeResponse(Request $request)
    {
        // Vipps does not support payment method authorization/tokenization
    }

    public function paymentView(array $data)
    {
        $data = $this->paymentData($data);

        return redirect()->away($data['redirect_url']);
    }

    public function paymentResponse(PaymentResponseRequest $request)
    {
        $payment = $this->driver->processPaymentState($this->driver->payment_hash);

        if (! $payment) {
            throw new PaymentFailed('Vipps: payment is not yet confirmed. Please check again shortly or contact support.');
        }

        return redirect()->route('client.payments.show', ['payment' => $this->driver->encodePrimaryKey($payment->id)]);
    }

    /**
     * @inheritDoc
     */
    public function livewirePaymentView(array $data): string
    {
        return 'gateways.vipps.pay_livewire';
    }

    /**
     * @inheritDoc
     */
    public function paymentData(array $data): array
    {
        $data['gateway'] = $this->driver;

        $hash = $this->driver->payment_hash;
        $hash_data = (array) $hash->data;

        // Reloading the page must not create a second Vipps payment for the same hash.
        if (! empty($hash_data['vipps_redirect_url'])) {
            $data['redirect_url'] = $hash_data['vipps_redirect_url'];

            return $data;
        }

        $currency = $this->driver->client->getCurrencyCode();

        if (! in_array($currency, ['NOK', 'DKK', 'EUR'], true)) {
            throw new PaymentFailed(ctrans('texts.gateway_temporarily_unavailable'));
        }

        $return_url = route('client.payments.response.get', [], true)
            . '?payment_hash=' . $hash->hash
            . '&company_gateway_id=' . $this->driver->company_gateway->id
            . '&payment_method_id=' . GatewayType::MOBILE_PAYMENT;

        try {
            $result = $this->driver->getApi()->createPayment(
                $hash->hash,
                (int) round($hash->amount_with_fee() * 100),
                $currency,
                $return_url,
                $this->driver->getDescription(false)
            );
        } catch (\Exception $e) {
            // Technical detail goes to the gateway log, never to the paying customer.
            SystemLogger::dispatch(
                ['error' => $e->getMessage(), 'context' => 'createPayment'],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_FAILURE,
                SystemLog::TYPE_VIPPS,
                $this->driver->client,
                $this->driver->client->company,
            );

            throw new PaymentFailed(ctrans('texts.gateway_temporarily_unavailable'));
        }

        $hash_data['vipps_redirect_url'] = $result['redirectUrl'];
        $hash->data = $hash_data;
        $hash->save();

        $data['redirect_url'] = $result['redirectUrl'];

        return $data;
    }
}
