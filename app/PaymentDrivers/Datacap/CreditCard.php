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

namespace App\PaymentDrivers\Datacap;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\DatacapPaymentDriver;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

class CreditCard implements LivewireMethodInterface
{
    use MakesHash;

    public function __construct(public DatacapPaymentDriver $datacap)
    {
    }

    public function authorizeView(array $data)
    {
        $data['gateway'] = $this->datacap;
        $data['payment_method_id'] = GatewayType::CREDIT_CARD;

        return render('gateways.datacap.credit_card.authorize', $data);
    }

    /**
     * Saves a card without charging it: a $0 verification exchanges the one-time
     * browser token for a multi-use token.
     */
    public function authorizeResponse(Request $request)
    {
        $request->validate(['payment_token' => 'required|string']);

        $response = $this->datacap->creditRequest('credit/authonly', [
            'Token' => $request->input('payment_token'),
            'Amount' => '0.00',
            'InvoiceNo' => $this->datacap->invoiceNumber(),
            'ReturnClearExpDate' => 'Allow',
            'RecurringData' => 'Unscheduled',
        ]);

        $success = $this->datacap->isApproved($response) && $response->json('Token');

        $this->datacap->logResponse($response, $success, ['action' => 'authorize']);

        if (! $success) {
            throw new PaymentFailed($response->json('ResponseOrigin') === 'Processor' && $response->json('Message') ? $response->json('Message') : ctrans('texts.payment_method_cannot_be_authorized_first'), 400);
        }

        $this->storeCard($response);

        return redirect()->route('client.payment_methods.index');
    }

    public function paymentView(array $data)
    {
        return render('gateways.datacap.credit_card.pay', $this->paymentData($data));
    }

    public function livewirePaymentView(array $data): string
    {
        return 'gateways.datacap.credit_card.pay_livewire';
    }

    public function paymentData(array $data): array
    {
        $this->datacap->payment_hash->data = array_merge((array) $this->datacap->payment_hash->data, $data);
        $this->datacap->payment_hash->save();

        $data['gateway'] = $this->datacap;

        return $data;
    }

    public function paymentResponse(PaymentResponseRequest $request)
    {
        if ($request->filled('token')) {
            $cgt = ClientGatewayToken::query()
                ->where('id', $this->decodePrimaryKey($request->input('token')))
                ->where('client_id', $this->datacap->client->id)
                ->where('company_gateway_id', $this->datacap->company_gateway->id)
                ->firstOrFail();

            $payment = $this->datacap->tokenBilling($cgt, $this->datacap->payment_hash);

            return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
        }

        $request->validate(['payment_token' => 'required|string']);

        $amount = $this->datacap->payment_hash->data->amount_with_fee;
        $store_card = $request->shouldStoreToken();

        $response = $this->datacap->creditRequest('credit/sale', array_filter([
            'Token' => $request->input('payment_token'),
            'Amount' => $this->datacap->formatAmount($amount),
            'InvoiceNo' => $this->datacap->invoiceNumber($this->datacap->payment_hash),
            'PartialAuth' => 'Disallow',
            'ReturnClearExpDate' => 'Allow',
            'RecurringData' => $store_card ? 'Unscheduled' : null,
        ]), notify: true);

        $success = $this->datacap->isApproved($response);

        $this->datacap->logResponse($response, $success, ['action' => 'sale', 'payment_hash' => $this->datacap->payment_hash->hash]);

        if (! $success) {
            $this->datacap->sendFailureMail($this->datacap->customerMessage($response));

            throw new PaymentFailed($this->datacap->customerMessage($response), 400);
        }

        $meta = $this->cardMeta($response);

        $payment = $this->datacap->createPayment([
            'payment_type' => $this->datacap->paymentTypeFromBrand($response->json('Brand')),
            'amount' => $amount,
            'transaction_reference' => $response->json('RefNo'),
            'gateway_type_id' => GatewayType::CREDIT_CARD,
        ], Payment::STATUS_COMPLETED);

        $payment->meta = $this->datacap->paymentMeta($meta, $response->json('Token'));
        $payment->save();

        if ($store_card && $response->json('Token')) {
            $this->storeCard($response);
        }

        return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
    }

    private function storeCard(Response $response): ?ClientGatewayToken
    {
        $meta = $this->cardMeta($response);

        if ($response->json('RecurringData')) {
            $meta->recurring_data = $response->json('RecurringData');
        }

        return $this->datacap->storeGatewayToken([
            'payment_meta' => $meta,
            'token' => $response->json('Token'),
            'payment_method_id' => GatewayType::CREDIT_CARD,
        ]);
    }

    /**
     * Account is masked (e.g. 476173XXXXXX0043) and Expiration is MMYY when ReturnClearExpDate is sent.
     */
    private function cardMeta(Response $response): \stdClass
    {
        $expiration = (string) $response->json('Expiration');
        $has_expiry = ctype_digit($expiration) && strlen($expiration) === 4;

        $meta = new \stdClass();
        $meta->brand = (string) $response->json('Brand');
        $meta->last4 = substr((string) $response->json('Account'), -4);
        $meta->exp_month = $has_expiry ? substr($expiration, 0, 2) : null;
        $meta->exp_year = $has_expiry ? '20' . substr($expiration, 2, 2) : null;
        $meta->type = GatewayType::CREDIT_CARD;

        return $meta;
    }
}
