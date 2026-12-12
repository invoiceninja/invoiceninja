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
use App\Jobs\Mail\NinjaMailerJob;
use App\Jobs\Mail\NinjaMailerObject;
use App\Mail\Gateways\DatacapAchConfirmation;
use App\Models\ClientContact;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentType;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\DatacapPaymentDriver;
use App\Utils\Traits\MakesDates;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\Request;

class ACH implements LivewireMethodInterface
{
    use MakesHash;
    use MakesDates;

    public function __construct(public DatacapPaymentDriver $datacap)
    {
    }

    /**
     * Datacap has no zero-amount ACH verification, so bank accounts are only saved
     * from an approved payment.
     */
    public function authorizeView(array $data)
    {
        $data['gateway'] = $this->datacap;

        return render('gateways.datacap.ach.authorize', $data);
    }

    public function authorizeResponse(Request $request)
    {
        return redirect()->route('client.payment_methods.index');
    }

    public function paymentView(array $data)
    {
        return render('gateways.datacap.ach.pay', $this->paymentData($data));
    }

    public function livewirePaymentView(array $data): string
    {
        return 'gateways.datacap.ach.pay_livewire';
    }

    public function paymentData(array $data): array
    {
        $this->datacap->payment_hash->data = array_merge((array) $this->datacap->payment_hash->data, $data);
        $this->datacap->payment_hash->save();

        $data['gateway'] = $this->datacap;
        $data['ach_authorization'] = $this->authorizationText();
        $data['ach_authorization_save'] = $this->saveAuthorizationText();

        return $data;
    }

    /**
     * WEB/CCD consent wording required by Datacap's ACH processor (iStream) before a web debit.
     */
    public function authorizationText(): string
    {
        $client = $this->datacap->client;

        return ctrans('texts.datacap_ach_authorization', [
            'company' => $client->company->present()->name(),
            'date' => $this->today(),
            'button' => ctrans('texts.pay_now'),
            'contact' => $this->revocationContact(),
        ]);
    }

    /**
     * Extra consent for saved accounts, which are later debited by auto-bill.
     */
    public function saveAuthorizationText(): string
    {
        return ctrans('texts.datacap_ach_authorization_save', [
            'company' => $this->datacap->client->company->present()->name(),
        ]);
    }

    /**
     * How the customer can revoke the authorization, from the company's email and phone settings.
     */
    public function revocationContact(): string
    {
        $settings = $this->datacap->client->company->settings;

        $ways = array_filter([
            filled($settings->email ?? null) ? ctrans('texts.datacap_ach_revoke_email', ['email' => $settings->email]) : null,
            filled($settings->phone ?? null) ? ctrans('texts.datacap_ach_revoke_phone', ['phone' => $settings->phone]) : null,
        ]);

        return $ways ? implode(' ' . ctrans('texts.or') . ' ', $ways) : ctrans('texts.datacap_ach_revoke_writing');
    }

    private function today(): string
    {
        $client = $this->datacap->client;

        return $this->translateDate(
            now($client->timezone()->name ?? config('app.timezone')),
            $client->date_format(),
            $client->locale()
        );
    }

    /**
     * Keeps proof of the customer's consent with the payment (IP, time, the exact wording shown),
     * as required if the debit is disputed, and sends the required confirmation email.
     */
    private function recordAuthorization(Payment $payment, object $holder, bool $saved): void
    {
        $text = $this->authorizationText() . ($saved ? ' ' . $this->saveAuthorizationText() : '');

        $meta = $payment->meta ?? new \stdClass();
        $meta->authorization = (object) [
            'ip' => request()->ip(),
            'timestamp' => now()->toIso8601String(),
            'sec_code' => empty($holder->company_name) ? 'WEB' : 'CCD',
            'recurring' => $saved,
            'text' => $text,
        ];
        $payment->meta = $meta;
        $payment->save();

        $this->datacap->logResponse(['authorization' => (array) $meta->authorization], true, ['action' => 'ach_authorization', 'payment' => $payment->hashed_id]);

        $contact = auth()->guard('contact')->user() ?? $this->datacap->client->primary_contact()->first();

        if (! $contact instanceof ClientContact || blank($contact->email)) {
            return;
        }

        $company = $this->datacap->client->company;

        $mailer = new NinjaMailerObject();
        $mailer->mailable = new DatacapAchConfirmation($company, [
            'intro' => ctrans($saved ? 'texts.datacap_ach_confirmation_recurring' : 'texts.datacap_ach_confirmation_one_time', [
                'date' => $this->today(),
                'company' => $company->present()->name(),
                'holder' => strtolower(ctrans(empty($holder->company_name) ? 'texts.personal' : 'texts.business')),
            ]),
            'rows' => [
                ctrans('texts.transaction_reference') => $payment->transaction_reference,
                ctrans('texts.customer') => ($holder->company_name ?? null) ?: trim(($holder->first_name ?? '') . ' ' . ($holder->last_name ?? '')),
                ctrans('texts.datacap_ach_authorized_account') => trim(($meta->account_type ?? '') . ' ****' . ($meta->last4 ?? '')),
                ctrans('texts.datacap_ach_authorization_date') => $this->today(),
                ctrans('texts.payment_date') => $this->today(),
                ctrans('texts.amount') => \App\Utils\Number::formatMoney($payment->amount, $this->datacap->client),
            ],
            'notice' => ctrans('texts.datacap_ach_confirmation_notice', ['contact' => $this->revocationContact()]),
            'authorization' => $text,
        ]);
        $mailer->company = $company;
        $mailer->settings = $company->settings;
        $mailer->to_user = $contact;

        NinjaMailerJob::dispatch($mailer);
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

            $this->recordAuthorization($payment, $cgt->meta, false);

            return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
        }

        $request->validate([
            'payment_token' => 'required|string',
            'account_type' => 'required|in:Checking,Savings',
            'account_holder_type' => 'required|in:individual,company',
            'first_name' => 'required_if:account_holder_type,individual|nullable|string|max:50',
            'last_name' => 'required_if:account_holder_type,individual|nullable|string|max:50',
            'company_name' => 'required_if:account_holder_type,company|nullable|string|max:100',
            'last4' => 'nullable|digits:4',
        ]);

        $holder = (object) [
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'company_name' => $request->input('account_holder_type') === 'company' ? $request->input('company_name') : null,
        ];

        $amount = $this->datacap->payment_hash->data->amount_with_fee;

        $response = $this->datacap->achRequest('ach/authorize', array_merge(self::accountHolder($holder), [
            'Token' => $request->input('payment_token'),
            'Amount' => $this->datacap->formatAmount($amount),
            'AcctType' => $request->input('account_type'),
            ...self::secCode($holder, false),
            'InvoiceNo' => $this->datacap->invoiceNumber($this->datacap->payment_hash),
        ]), notify: true);

        $success = $this->datacap->isApproved($response);

        $this->datacap->logResponse($response, $success, ['action' => 'ach_authorize', 'payment_hash' => $this->datacap->payment_hash->hash]);

        if (! $success) {
            $this->datacap->sendFailureMail($this->datacap->customerMessage($response));

            throw new PaymentFailed($this->datacap->customerMessage($response), 400);
        }

        $meta = new \stdClass();
        $meta->brand = ctrans('texts.ach');
        $meta->last4 = substr((string) ($response->json('AcctNo') ?: $request->input('last4')), -4);
        $meta->type = GatewayType::BANK_TRANSFER;
        $meta->account_type = $request->input('account_type');
        $meta->first_name = $holder->first_name;
        $meta->last_name = $holder->last_name;
        $meta->company_name = $holder->company_name;

        // There are no ACH settlement notifications, so an approved debit is recorded as completed.
        $payment = $this->datacap->createPayment([
            'payment_type' => PaymentType::ACH,
            'amount' => $amount,
            'transaction_reference' => $response->json('RefNo'),
            'gateway_type_id' => GatewayType::BANK_TRANSFER,
        ], Payment::STATUS_COMPLETED);

        $payment->meta = $this->datacap->paymentMeta($meta, $response->json('Token'));
        $payment->save();

        $saved = $request->shouldStoreToken() && $response->json('Token');

        if ($saved) {
            $this->datacap->storeGatewayToken([
                'payment_meta' => $meta,
                'token' => $response->json('Token'),
                'payment_method_id' => GatewayType::BANK_TRANSFER,
            ]);
        }

        $this->recordAuthorization($payment, $holder, (bool) $saved);

        return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
    }

    /**
     * The NACHA SEC code is sent explicitly: debits authorized on a web page are WEB for personal
     * accounts and CCD for business accounts (never PPD, which requires a written authorization).
     *
     * @return array{StandardEntryClassCode: string, SingleOrRecurring: string}
     */
    public static function secCode(object $holder, bool $recurring): array
    {
        return [
            'StandardEntryClassCode' => empty($holder->company_name) ? 'WEB' : 'CCD',
            // Datacap's docs list S/R, but the API only accepts the full words.
            'SingleOrRecurring' => $recurring ? 'Recurring' : 'Single',
        ];
    }

    /**
     * Datacap ignores CustFirstName/CustLastName when FullName (business name) is sent.
     */
    public static function accountHolder(object $holder): array
    {
        if (! empty($holder->company_name)) {
            return ['FullName' => $holder->company_name];
        }

        return [
            'CustFirstName' => $holder->first_name ?? '',
            'CustLastName' => $holder->last_name ?? '',
        ];
    }
}
