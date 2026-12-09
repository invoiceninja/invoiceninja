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
namespace App\Http\Middleware;

use App\Models\PaymentHash;
use Closure;
use Illuminate\Http\Request;

class VerifyHash
{
    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $payment_hash = $request->input('payment_hash');

        if (is_string($payment_hash) && $payment_hash !== '') {
            $ph = PaymentHash::query()->with('fee_invoice')->where('hash', $payment_hash)->firstOrFail();

            $guard = auth()->guard('contact');
            $invoice = $ph->fee_invoice;
            abort_unless($invoice, 404, 'Unable to verify payment hash');

            if ($guard->check()) {
                abort_unless(
                    (int) $guard->user()->client_id === (int) $invoice->client_id
                    && (int) $guard->user()->company_id === (int) $invoice->company_id,
                    403
                );
            }
            else {
                // Old hashes cannot establish a new portal login.
                abort_if(
                    !$ph->created_at || $ph->created_at->lte(now()->subMinutes(30)),
                    403,
                    'Checkout session expired. Please sign in.'
                );
                $contact = $invoice->invitations->first()?->contact;
                abort_unless($contact, 404, 'Unable to verify payment hash');
                abort_unless($guard->loginUsingId($contact->id, true), 404, 'Unable to verify payment hash');
            }

            return $next($request);
        }

        abort(404, 'Unable to verify payment hash');
    }
}
