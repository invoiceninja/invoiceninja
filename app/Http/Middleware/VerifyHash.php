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
        $paymentHash = $request->input('payment_hash');

        if (is_string($paymentHash) && $paymentHash !== '') {
            $ph = PaymentHash::query()->with('fee_invoice')->where('hash', $paymentHash)->firstOrFail();

            $guard = auth()->guard('contact');
            $invoice = $ph->fee_invoice;

            if ($guard->check()) {
                abort_unless(
                    (int) $guard->user()->client_id === (int) $invoice->client_id
                    && (int) $guard->user()->company_id === (int) $invoice->company_id,
                    403
                );
            }
            else {
                // CHANGES HERE: old hashes cannot establish a new portal login.
                abort_if(
                    !$ph->created_at || $ph->created_at->lte(now()->subMinutes(30)),
                    403,
                    'Checkout session expired. Please sign in.'
                );
            

                auth()->guard('contact')->loginUsingId($ph->fee_invoice->invitations->first()->contact->id, true);

                
            }

            return $next($request);
        }

        abort(404, 'Unable to verify payment hash');
    }
}
