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

use Illuminate\Http\Request;
use App\Models\CreditInvitation;
use App\Models\InvoiceInvitation;
use App\Models\PurchaseOrderInvitation;
use App\Models\QuoteInvitation;
use App\Models\RecurringInvoiceInvitation;
use App\Jobs\Mail\NinjaMailer;
use App\Jobs\Mail\NinjaMailerJob;
use App\Http\Controllers\Controller;
use App\Jobs\Mail\NinjaMailerObject;
use Illuminate\Support\Facades\Cache;
use App\Mail\Admin\ClientUnsubscribedObject;

class EmailPreferencesController extends Controller
{
    public function index(string $entity, string $invitation_key, Request $request): \Illuminate\View\View
    {
        $invitation = $this->resolveInvitation($entity, $invitation_key);
        $guard = $entity === 'purchase_order' ? 'vendor' : 'contact';
        abort_unless(auth()->guard($guard)->onceUsingId($invitation->contact->id), 404);

        return view('public.email-preferences', [
            'receive_emails' => !$invitation->contact->is_locked,
            'company' => $invitation->company,
        ]);
    }

    public function update(string $entity, string $invitation_key, Request $request): \Illuminate\Http\RedirectResponse
    {
        $invitation = $this->resolveInvitation($entity, $invitation_key);
        $validated = $request->validate(['action' => ['required', 'in:subscribe,unsubscribe']]);

        $invitation->contact->is_locked = $validated['action'] === 'unsubscribe';
        $invitation->contact->push();

        if ($invitation->contact->is_locked && !Cache::has("unsubscribe_notification_suppression:{$invitation_key}")) {
            $nmo = new NinjaMailerObject();
            $nmo->mailable = new NinjaMailer((new ClientUnsubscribedObject($invitation->contact, $invitation->contact->company))->build());
            $nmo->company = $invitation->contact->company;
            $nmo->to_user = $invitation->contact->company->owner();
            $nmo->settings = $invitation->contact->company->settings;

            NinjaMailerJob::dispatch($nmo);

            Cache::put("unsubscribe_notification_suppression:{$invitation_key}", true, 3600);
        }

        return back()->with('message', ctrans('texts.updated_settings'));
    }

    private function resolveInvitation(string $entity, string $invitation_key): \Illuminate\Database\Eloquent\Model
    {
        $class = match ($entity) {
            'invoice' => InvoiceInvitation::class,
            'quote' => QuoteInvitation::class,
            'credit' => CreditInvitation::class,
            'recurring_invoice' => RecurringInvoiceInvitation::class,
            'purchase_order' => PurchaseOrderInvitation::class,
            default => abort(404),
        };
        $invitation = $class::where('key', $invitation_key)->firstOrFail();
        $contact = $invitation->contact;
        $document = $invitation->{$entity};
        $party = $entity === 'purchase_order' ? $contact?->vendor : $contact?->client;
        $party_id = $entity === 'purchase_order' ? 'vendor_id' : 'client_id';

        abort_unless($contact && !$contact->trashed() && $document && !$document->is_deleted
            && $party && !$party->is_deleted && $invitation->company && !$invitation->company->is_disabled, 404);
        abort_unless((int) $contact->company_id === (int) $invitation->company_id
            && (int) $document->company_id === (int) $invitation->company_id
            && (int) $party->company_id === (int) $invitation->company_id
            && (int) $document->{$party_id} === (int) $contact->{$party_id}, 404);

        return $invitation;
    }
}
