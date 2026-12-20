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

namespace App\Http\Controllers\ClientPortal;

use App\Events\Contact\ContactLoggedIn;
use App\Events\Credit\CreditWasViewed;
use App\Events\Invoice\InvoiceWasViewed;
use App\Events\Misc\InvitationWasViewed;
use App\Events\Quote\QuoteWasViewed;
use App\Http\Controllers\Controller;
use App\Jobs\Entity\CreateRawPdf;
use App\Libraries\MultiDB;
use App\Models\ClientContact;
use App\Models\CreditInvitation;
use App\Models\InvoiceInvitation;
use App\Models\Payment;
use App\Models\PurchaseOrderInvitation;
use App\Models\QuoteInvitation;
use App\Models\RecurringInvoiceInvitation;
use App\Services\ClientPortal\InstantPayment;
use App\Services\ClientPortal\InvitationOtp;
use App\Utils\Ninja;
use App\Utils\Traits\MakesDates;
use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Class InvitationController.
 */
class InvitationController extends Controller
{
    use MakesHash;
    use MakesDates;

    public function router(string $entity, string $invitation_key)
    {
        return $this->genericRouter($entity, $invitation_key);
    }

    public function recurringRouter(string $invitation_key)
    {
        return $this->genericRouter('recurring_invoice', $invitation_key);
    }

    public function invoiceRouter(string $invitation_key)
    {
        return $this->genericRouter('invoice', $invitation_key);
    }

    public function quoteRouter(string $invitation_key)
    {
        return $this->genericRouter('quote', $invitation_key);
    }

    public function creditRouter(string $invitation_key)
    {
        return $this->genericRouter('credit', $invitation_key);
    }

    private function genericRouter(string $entity, string $invitation_key)
    {
        if (!in_array($entity, ['invoice', 'credit', 'quote', 'recurring_invoice'])) {
            return response()->json(['message' => 'Invalid resource request']);
        }

        $is_silent = 'false';
        $session_is_silent = session()->get('is_silent') ?? false;
        $key = $entity . '_id';

        $entity_obj = 'App\Models\\' . ucfirst(Str::camel($entity)) . 'Invitation';

        /** @var \App\Models\InvoiceInvitation | \App\Models\QuoteInvitation | \App\Models\CreditInvitation | \App\Models\RecurringInvoiceInvitation $invitation */
        $invitation = $entity_obj::withTrashed()
                                    ->with($entity)
                                    ->where('key', $invitation_key)
                                    ->with('contact.client')
                                    ->firstOrFail();

                                    // Ensure the contact/client record is in a good state
        if ($invitation->trashed() || $invitation->{$entity}->is_deleted || $invitation->{$entity}->client->is_deleted || $invitation->company->is_disabled) {
            return $this->render('generic.not_available', ['passed_account' => $invitation->company->account, 'passed_company' => $invitation->company]);
        }

        $return_url = request()->fullUrl();
        if ($response = app(InvitationOtp::class)->gate($invitation, $return_url)) {
            return $response;
        }

        if ($invitation->contact->trashed()) {
            $invitation->contact->restore();
        }

        $client_contact = $invitation->contact;
        event(new ContactLoggedIn($client_contact, $client_contact->company, Ninja::eventVars()));

        if (empty($client_contact->email)) {
            $client_contact->email = Str::random(15) . "@example.com";
            $client_contact->save();
        }

        if ($response = $this->passwordResponse($invitation, $return_url)) {
            return $response;
        }

        if (!(bool) $invitation->contact->client->getSetting('enable_client_portal_password')) {
            $verified_invitations = array_filter(
                request()->session()->get('portal_invitation_otp_verified', []),
                static fn ($expires_at) => $expires_at > now()->timestamp
            );
            request()->session()->invalidate();
            request()->session()->regenerate(true);
            request()->session()->regenerateToken();
            request()->session()->put('portal_invitation_otp_verified', $verified_invitations);
            auth()->guard('contact')->loginUsingId($client_contact->id, true);
            request()->session()->put('contact_auth_db', config('database.default'));
        }

        if (auth()->guard('contact')->user() && ! request()->has('silent') && ! $invitation->viewed_date) {
            $invitation->markViewed();

            if (! $session_is_silent) {
                event(new InvitationWasViewed($invitation->{$entity}, $invitation, $invitation->{$entity}->company, Ninja::eventVars()));
            }

            if (! $session_is_silent) {
                $this->fireEntityViewedEvent($invitation, $entity);
            }
        } else {
            $is_silent = 'true';

            return redirect()->route('client.' . $entity . '.show', array_merge(request()->query(), [$entity => $this->encodePrimaryKey($invitation->{$key}), 'silent' => $is_silent]));

        }

        return redirect()->route('client.' . $entity . '.show', array_merge(request()->query(), [$entity => $this->encodePrimaryKey($invitation->{$key})]));

    }

    private function passwordResponse(Model $invitation, string $return_url): ?RedirectResponse
    {
        if (!(bool) $invitation->contact->client->getSetting('enable_client_portal_password')) {
            return null;
        }

        if (empty($invitation->contact->password)) {
            session()->put('url.intended', $return_url);

            return redirect()->route('client.set_password_form', [
                'entity_type' => $invitation->getEntityString(),
                'invitation_key' => $invitation->key,
                'hash' => hash_hmac('sha256', $invitation->key, config('app.key')),
            ]);
        }

        $contact = auth()->guard('contact')->user();
        if (!$contact || (int) $contact->id !== (int) $invitation->contact->id) {
            session()->put('url.intended', $return_url);

            return redirect()->route('client.login', [
                'company_key' => $invitation->company->company_key,
                'intended' => $return_url,
            ]);
        }

        return null;
    }


    private function fireEntityViewedEvent($invitation, $entity_string)
    {
        switch ($entity_string) {
            case 'invoice':
                event(new InvoiceWasViewed($invitation, $invitation->company, Ninja::eventVars()));
                break;
            case 'quote':
                event(new QuoteWasViewed($invitation, $invitation->company, Ninja::eventVars()));
                break;
            case 'credit':
                event(new CreditWasViewed($invitation, $invitation->company, Ninja::eventVars()));
                break;
            default:
                // code...
                break;
        }
    }

    public function routerForDownload(string $entity, string $invitation_key)
    {
        return $this->withinTimeLimit(45, function () use ($entity, $invitation_key) {
            // if (Ninja::isHosted()) {
            return $this->returnRawPdf($entity, $invitation_key);
            // }

            // return redirect('client/'.$entity.'/'.$invitation_key.'/download_pdf');
        });
    }

    private function returnRawPdf(string $entity, string $invitation_key)
    {
        if (!in_array($entity, ['invoice', 'credit', 'quote', 'recurring_invoice'])) {
            return response()->json(['message' => 'Invalid resource request']);
        }

        $key = $entity . '_id';

        $entity_obj = 'App\Models\\' . ucfirst(Str::camel($entity)) . 'Invitation';

        $invitation = $entity_obj::withTrashed()
                                    ->where('key', $invitation_key)
                                    ->with('contact.client')
                                    ->firstOrFail();

        if (!$invitation) {
            return response()->json(["message" => "no record found"], 400);
        }

        $file_name = $invitation->{$entity}->getDownloadFileName();

        $file = (new CreateRawPdf($invitation))->handle();

        $headers = ['Content-Type' => 'application/pdf'];

        if (request()->input('inline') == 'true') {
            $headers = array_merge($headers, ['Content-Disposition' => 'inline']);
        }

        return response()->streamDownload(function () use ($file) {
            echo $file;
        }, $file_name, $headers);
    }

    public function routerForIframe(string $entity, string $client_hash, string $invitation_key) {}


    public function setPasswordForm(Request $request)
    {
        $invitationKey = $this->passwordInvitationKey($request);

        $entity_obj = 'App\Models\\' . ucfirst(Str::camel($request->entity_type)) . 'Invitation';

        $invitation = $entity_obj::where('key', $invitationKey)
                                    ->whereHas($request->entity_type, function ($query) {
                                        $query->where('is_deleted', 0);
                                    })
                                    ->with('contact')
                                    ->firstOrFail();

        if (!empty($invitation->contact->password) || $invitation->company->is_disabled) {
            abort(404);
        }

        $return_url = $request->session()->get('url.intended')
            ?: url('/client/' . $request->entity_type . '/' . $invitation->key);
        if ($response = app(InvitationOtp::class)->gate($invitation, $return_url)) {
            return $response;
        }

        \App::setLocale($invitation->contact->preferredLocale());

        return $this->render('view_entity.set_password', [
            'root' => 'themes',
            'entity_type' => $request->entity_type,
            'entity_translation' => ctrans('texts.' . $request->entity_type),
            'invitation_key' => $invitationKey,
            'hash' => $request->input('hash'),
        ]);
    }

    public function handlePasswordSet(Request $request)
    {
        $invitationKey = $this->passwordInvitationKey($request);
        $entity_obj = 'App\Models\\' . ucfirst(Str::camel($request->entity_type)) . 'Invitation';
        $key = $request->entity_type . '_id';

        $invitation = $entity_obj::where('key', $invitationKey)
                                    ->whereHas($request->entity_type, function ($query) {
                                        $query->where('is_deleted', 0);
                                    })
                                    ->whereHas('contact.client', function ($query) {
                                        $query->where('is_deleted', 0);
                                    })
                                    ->with('contact.client')
                                    ->firstOrFail();

        if (!empty($invitation->contact->password) || $invitation->company->is_disabled) {
            abort(404);
        }

        $return_url = $request->session()->get('url.intended')
            ?: url('/client/' . $request->entity_type . '/' . $invitation->key);
        if ($response = app(InvitationOtp::class)->gate($invitation, $return_url)) {
            return $response;
        }

        $contact = $invitation->contact;
        $contact->password = Hash::make($request->password);
        $contact->save();

        $is_silent = session()->get('is_silent') ?? false;

        $intended_url = $request->session()->pull('url.intended');
        $verified_invitations = array_filter(
            $request->session()->get('portal_invitation_otp_verified', []),
            static fn ($expires_at) => $expires_at > now()->timestamp
        );
        $request->session()->invalidate();
        request()->session()->regenerate(true);
        request()->session()->regenerateToken();
        $request->session()->put('portal_invitation_otp_verified', $verified_invitations);
        auth()->guard('contact')->loginUsingId($contact->id, true);
        $request->session()->put('contact_auth_db', config('database.default'));

        if (! $invitation->viewed_date) {
            $invitation->markViewed();

            if (! $is_silent) {
                event(new InvitationWasViewed($invitation->{$request->entity_type}, $invitation, $invitation->{$request->entity_type}->company, Ninja::eventVars()));
            }

            if (! $is_silent) {
                $this->fireEntityViewedEvent($invitation, $request->entity_type);
            }
        }

        return $intended_url
            ? redirect()->to($intended_url)
            : redirect()->route('client.' . $request->entity_type . '.show', [$request->entity_type => $this->encodePrimaryKey($invitation->{$key})]);
    }

    public function paymentRouter(string $contact_key, string $payment_id)
    {
        /** @var \App\Models\ClientContact $contact **/
        $contact = ClientContact::withTrashed()->where('contact_key', $contact_key)->firstOrFail();

        if ($contact->client->is_deleted) {
            return $this->render('generic.not_available', ['passed_account' => $contact->company->account, 'passed_company' => $contact->company]);
        }

        /** @var \App\Models\Payment $payment **/
        $payment = Payment::withTrashed()
                            ->where('id', $this->decodePrimaryKey($payment_id))
                            ->where('client_id', $contact->client_id)
                            ->where('is_deleted', 0)
                            ->firstOrFail();

        abort_unless(auth()->guard('contact')->onceUsingId($contact->id), 404);

        return app(PaymentController::class)->showPayment($payment);
    }
    
    /**
     * payInvoice
     *
     * @param  Request $request
     * @param  string $invitation_key
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\View\View
     */
    public function payInvoice(Request $request, string $invitation_key)
    {
        $invitation = InvoiceInvitation::withTrashed()
                                    ->where('key', $invitation_key)
                                    ->with('contact.client')
                                    ->firstOrFail();

        if ($invitation->trashed() || $invitation->invoice->is_deleted || $invitation->contact->client->is_deleted || $invitation->company->is_disabled) {
            return $this->render('generic.not_available', ['passed_account' => $invitation->company->account, 'passed_company' => $invitation->company]);
        }

        $return_url = $request->fullUrl();
        if ($response = app(InvitationOtp::class)->gate($invitation, $return_url)) {
            return $response;
        }

        $client_contact = $invitation->contact;

        if (empty($client_contact->email)) {
            $client_contact->email = Str::random(15) . "@example.com";
            $client_contact->save();
        }

        if ($response = $this->passwordResponse($invitation, $return_url)) {
            return $response;
        }

        if ($client_contact->trashed()) {
            $client_contact->restore();
        }

        $is_silent = session()->get('is_silent') ?? false;

        if (!(bool) $invitation->contact->client->getSetting('enable_client_portal_password')) {
            $verified_invitations = array_filter(
                $request->session()->get('portal_invitation_otp_verified', []),
                static fn ($expires_at) => $expires_at > now()->timestamp
            );
            request()->session()->invalidate();
            request()->session()->regenerate(true);
            request()->session()->regenerateToken();
            $request->session()->put('portal_invitation_otp_verified', $verified_invitations);
            auth()->guard('contact')->loginUsingId($invitation->contact->id, true);
            $request->session()->put('contact_auth_db', config('database.default'));
        }

        $invoice = $invitation->invoice;

        if (! $invitation->viewed_date) {
            $invitation->markViewed();

            if (! $is_silent) {
                event(new InvitationWasViewed($invitation->invoice, $invitation, $invitation->invoice->company, Ninja::eventVars()));
                $this->fireEntityViewedEvent($invitation, $invoice);
            }

        }

        if (! $is_silent) {
            event(new ContactLoggedIn($invitation->contact, $invitation->contact->company, Ninja::eventVars()));
        }

        if ($invoice->partial > 0) {
            $amount = round($invoice->partial, (int) $invoice->client->currency()->precision);
        } else {
            $amount = round($invoice->balance, (int) $invoice->client->currency()->precision);
        }

        $client = $invitation->contact->client;

        if (($client->requiresDocuNinjaSigning() || $client->requiresSignature()) && !$invoice->sync?->dn_completed) {
            return redirect()->route('client.invoice.show', ['invoice' => $this->encodePrimaryKey($invitation->invoice_id)]);
        }

        $gateways = $client->service()->getPaymentMethods($amount);

        if (is_array($gateways) && count($gateways) >= 1) {
            $data = [
                'company_gateway_id' => $gateways[0]['company_gateway_id'],
                'payment_method_id' => $gateways[0]['gateway_type_id'],
                'payable_invoices' => [
                    ['invoice_id' => $invitation->invoice->hashed_id, 'amount' => $amount],
                ],
                'signature' => false,
                'contact_first_name' => $invitation->contact->first_name ?? '',
                'contact_last_name' => $invitation->contact->last_name ?? '',
                'contact_email' => $invitation->contact->email ?? '',
                'client_city' => $invitation->client->city ?? '',
                'client_postal_code' => $invitation->client->postal_code ?? '',
            ];

            $request->replace($data);

            return (new InstantPayment($request))->run();
        }

        $entity = 'invoice';

        if (is_array($gateways) && count($gateways) == 0) {
            return redirect()->route('client.invoice.show', ['invoice' => $this->encodePrimaryKey($invitation->invoice_id)]);
        }

        abort(404, "Invoice not found");
    }

    public function unsubscribe(Request $request, string $entity, string $invitation_key)
    {
        if ($entity == 'invoice') {
            $invite = InvoiceInvitation::withTrashed()->where('key', $invitation_key)->first();
            $invite->contact->send_email = false;
            $invite->contact->save();
        } elseif ($entity == 'quote') {
            $invite = QuoteInvitation::withTrashed()->where('key', $invitation_key)->first();
            $invite->contact->send_email = false;
            $invite->contact->save();
        } elseif ($entity == 'credit') {
            $invite = CreditInvitation::withTrashed()->where('key', $invitation_key)->first();
            $invite->contact->send_email = false;
            $invite->contact->save();
        } elseif ($entity == 'purchase_order') {
            $invite = PurchaseOrderInvitation::withTrashed()->where('key', $invitation_key)->first();
            $invite->contact->send_email = false;
            $invite->contact->save();
        } else {
            return abort(404);
        }

        $data['logo'] = $invite->company->present()->logo();

        return $this->render('generic.unsubscribe', $data);
    }
    
    /**
     * signedUrlResover
     *
     * @param  Request $request
     * @param  string $hash
     */
    public function signedUrlResover(Request $request, string $hash)
    {
        $data = Cache::get($hash);

        if(!$data){
            return abort(404);
        }

        MultiDB::findAndSetDbByCompanyKey($data['company_key']);

        if($data['contact_key'] ?? false){
            $contact = ClientContact::withTrashed()->where('contact_key', $data['contact_key'])->firstOrFail();

            request()->session()->invalidate();
            request()->session()->regenerate(true);
            request()->session()->regenerateToken();
            auth()->guard('contact')->loginUsingId($contact->id, true);
            return $data['context'] == 'ninja_plan' ? redirect()->route('client.plan') : redirect()->route('client.dashboard');
        }

        $entity_type = $data['entity'] ?? null;
        $invitation_key = $data['key'] ?? null;

        $entity = match($entity_type) {
            'invoice' => InvoiceInvitation::class,
            'quote' => QuoteInvitation::class,
            'credit' => CreditInvitation::class,
            'recurring_invoice' => RecurringInvoiceInvitation::class,
            default => null,
        };

        $invitation = $entity::withTrashed()->with($entity_type)->where('key', $invitation_key)->firstOrFail();

        request()->session()->invalidate();
        request()->session()->regenerate(true);
        request()->session()->regenerateToken();
        auth()->guard('contact')->loginUsingId($invitation->client_contact_id, true);

        return redirect()->route('client.' . $entity_type . '.show', [$entity_type => $invitation->{$entity_type}->hashed_id, 'silent' => 'true']);
    }

    private function passwordInvitationKey(Request $request): string
    {
        if (! in_array($request->entity_type, ['invoice', 'quote', 'credit', 'recurring_invoice'], true)) {
            abort(404);
        }

        $invitationKey = $request->input('invitation_key');
        $hmac = $request->input('hash');

        if (! is_string($invitationKey) || $invitationKey === '' || ! is_string($hmac) || $hmac === '') {
            abort(404);
        }

        if (! hash_equals(hash_hmac('sha256', $invitationKey, (string) config('app.key')), $hmac)) {
            abort(403);
        }

        return $invitationKey;
    }
}
