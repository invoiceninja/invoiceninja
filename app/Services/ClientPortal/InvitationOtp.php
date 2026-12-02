<?php

namespace App\Services\ClientPortal;

use App\Jobs\Mail\NinjaMailerJob;
use App\Jobs\Mail\NinjaMailerObject;
use App\Libraries\MultiDB;
use App\Mail\Subscription\OtpCode;
use App\Models\CreditInvitation;
use App\Models\InvoiceInvitation;
use App\Models\PurchaseOrderInvitation;
use App\Models\QuoteInvitation;
use App\Models\RecurringInvoiceInvitation;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvitationOtp
{
    public function requiresVerification(InvoiceInvitation|QuoteInvitation|CreditInvitation|RecurringInvoiceInvitation|PurchaseOrderInvitation $invitation): bool
    {
        $days = (int) $invitation->company->getSetting('portal_link_otp_after_days');

        if ($days === 0) {
            return false;
        }

        return !$invitation->sent_date
            || now()->greaterThanOrEqualTo(Carbon::parse($invitation->sent_date)->addDays($days));
    }

    public function gate(InvoiceInvitation|QuoteInvitation|CreditInvitation|RecurringInvoiceInvitation|PurchaseOrderInvitation $invitation, string $return_url): ?RedirectResponse
    {
        if (!$this->requiresVerification($invitation)) {
            return null;
        }

        $binding = $this->binding($invitation);
        $verified_until = request()->session()->get('portal_invitation_otp_verified.' . $binding, 0);

        if ($verified_until > now()->timestamp) {
            return null;
        }

        $payload = [
            'company_key' => $invitation->company->company_key,
            'entity' => $invitation->getEntityString(),
            'key' => $invitation->key,
            'binding' => $binding,
            'recipient_binding' => $this->recipientBinding($invitation),
            'mailbox_binding' => hash_hmac('sha256', Str::lower(trim($invitation->contact->email)), config('app.key')),
            'return_url' => $return_url,
            'expires_at' => now()->addMinutes(30)->timestamp,
        ];

        // Opening a link allocates no cache records and never sends email.
        $challenge = rtrim(strtr(Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return redirect()->route('portal.invitation_otp.show', ['challenge' => $challenge]);
    }

    public function resolve(string $challenge): array
    {
        $payload = $this->challengePayload($challenge);
        if (config('ninja.db.multi_db_enabled')) {
            abort_unless(MultiDB::findAndSetDbByCompanyKey($payload['company_key']), 404);
        }

        $invitation_class = match ($payload['entity']) {
            'invoice' => InvoiceInvitation::class,
            'quote' => QuoteInvitation::class,
            'credit' => CreditInvitation::class,
            'recurring_invoice' => RecurringInvoiceInvitation::class,
            'purchase_order' => PurchaseOrderInvitation::class,
            default => abort(404),
        };

        $invitation = $invitation_class::withTrashed()
            ->where('key', $payload['key'])
            ->whereHas('company', fn ($query) => $query->where('company_key', $payload['company_key']))
            ->firstOrFail();

        $entity = $invitation->{$payload['entity']};
        $party = $payload['entity'] === 'purchase_order' ? $invitation->contact->vendor : $invitation->contact->client;

        abort_if($invitation->trashed() || !$entity || $entity->is_deleted || $party->is_deleted || $invitation->company->is_disabled, 404);
        abort_unless(hash_equals($payload['binding'], $this->binding($invitation)), 403);

        return [$payload, $invitation];
    }

    public function send(string $challenge): void
    {
        $payload = $this->challengePayload($challenge);
        // Reject exhausted cached budgets before any tenant database lookup.
        $retry_after = max($this->verificationRetryAfter($payload), $this->retryAfter($this->sendLimits($payload)));
        if ($retry_after > 0) {
            $this->rejectRateLimit($retry_after);
        }

        $mail_object = $this->withRecipientLock($payload, function () use ($challenge): NinjaMailerObject {
            [$payload, $invitation] = $this->resolve($challenge);
            $contact = $invitation->contact;
            abort_unless(filter_var($contact->email, FILTER_VALIDATE_EMAIL), 403);

            $verify_after = $this->verificationRetryAfter($payload);
            if ($verify_after > 0) {
                $this->rejectRateLimit(max($verify_after, $this->retryAfter($this->sendLimits($payload))));
            }
            $this->reserveSend($payload);

            $previous_otp = Cache::get($this->otpKey($payload));
            do {
                $code = (string) random_int(100000, 999999);
            } while ($previous_otp && Hash::check($code, $previous_otp['code_hash']));

            // One active OTP per company/contact, across every challenge.
            // A successful resend replaces the previous code and challenge binding.
            $code_expires_at = min(now()->addMinutes(10)->timestamp, $payload['expires_at']);
            Cache::put($this->otpKey($payload), [
                'challenge' => hash('sha256', $challenge),
                'code_hash' => Hash::make($code),
                'expires_at' => $code_expires_at,
            ], Carbon::createFromTimestamp($code_expires_at));

            $mail_object = new NinjaMailerObject();
            $mail_object->company = $invitation->company;
            $mail_object->settings = $invitation->company->settings;
            $mail_object->to_user = $contact;
            $mail_object->mailable = new OtpCode($invitation->company, $contact, $code);

            return $mail_object;
        });

        // Release locks before dispatching, including when the queue runs synchronously.
        NinjaMailerJob::dispatch($mail_object);
    }

    public function verify(string $challenge, string $code): string
    {
        $payload = $this->challengePayload($challenge);
        if ($retry_after = $this->verificationRetryAfter($payload)) {
            $this->rejectRateLimit($retry_after);
        }

        return $this->withRecipientLock($payload, function () use ($challenge, $code): string {
            [$payload] = $this->resolve($challenge);
            $retry_after = $this->verificationRetryAfter($payload);
            if ($retry_after > 0) {
                $this->rejectRateLimit($retry_after);
            }

            $otp = Cache::get($this->otpKey($payload));
            if (!$otp || $otp['expires_at'] <= now()->timestamp
                || !hash_equals($otp['challenge'], hash('sha256', $challenge))
                || !preg_match('/^[0-9]{6}$/D', $code)
                || !Hash::check($code, $otp['code_hash'])) {
                RateLimiter::hit($this->attemptKey($payload), 600);
                throw ValidationException::withMessages(['code' => ctrans('texts.invalid_code')]);
            }

            Cache::forget($this->otpKey($payload));
            RateLimiter::clear($this->attemptKey($payload));
            request()->session()->regenerate(true);
            request()->session()->put('portal_invitation_otp_verified.' . $payload['binding'], now()->addMinutes(10)->timestamp);

            return $payload['return_url'];
        });
    }

    public function status(string $challenge, array $payload): array
    {
        $otp = Cache::get($this->otpKey($payload));
        $is_current = $otp && hash_equals($otp['challenge'], hash('sha256', $challenge));
        $verify_after = $this->verificationRetryAfter($payload);

        return [
            'sent' => $otp !== null,
            'is_current' => (bool) $is_current,
            'superseded' => $otp && !$is_current,
            'resend_after' => max($verify_after, $this->retryAfter($this->sendLimits($payload))),
            'verify_after' => $verify_after,
            'code_expires_in' => $is_current ? max(0, $otp['expires_at'] - now()->timestamp) : 0,
            'challenge_expires_in' => max(0, $payload['expires_at'] - now()->timestamp),
        ];
    }

    public function challengePayload(string $challenge): array
    {
        abort_if(strlen($challenge) > 4096, 404);
        try {
            $payload = json_decode(Crypt::decryptString(strtr($challenge, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException $exception) {
            abort(404);
        }
        abort_unless($payload && $payload['expires_at'] > now()->timestamp, 403, ctrans('texts.portal_otp_expired'));

        return $payload;
    }

    private function sendLimits(array $payload): array
    {
        return [
            ['key' => 'portal-otp:mailbox-minute:' . $payload['mailbox_binding'], 'max' => 1, 'seconds' => 60],
            ['key' => 'portal-otp:mailbox-hour:' . $payload['mailbox_binding'], 'max' => 5, 'seconds' => 3600],
        ];
    }

    private function reserveSend(array $payload): void
    {
        try {
            // Serialize mailbox admission across contacts, companies and IP addresses.
            Cache::lock('portal-otp:mailbox-lock:' . $payload['mailbox_binding'], 5)->block(1, function () use ($payload): void {
                $limits = $this->sendLimits($payload);
                $retry_after = $this->retryAfter($limits);
                if ($retry_after > 0) {
                    $this->rejectRateLimit($retry_after);
                }
                foreach ($limits as $limit) {
                    RateLimiter::hit($limit['key'], $limit['seconds']);
                }
            });
        } catch (LockTimeoutException $exception) {
            $this->rejectRateLimit(1);
        }
    }

    private function retryAfter(array $limits): int
    {
        $retry_after = 0;
        foreach ($limits as $limit) {
            if (RateLimiter::tooManyAttempts($limit['key'], $limit['max'])) {
                $retry_after = max($retry_after, RateLimiter::availableIn($limit['key']));
            }
        }

        return $retry_after;
    }

    private function verificationRetryAfter(array $payload): int
    {
        return RateLimiter::tooManyAttempts($this->attemptKey($payload), 5)
            ? max(1, RateLimiter::availableIn($this->attemptKey($payload)))
            : 0;
    }

    private function withRecipientLock(array $payload, Closure $callback): mixed
    {
        try {
            return Cache::lock('portal-otp-lock:' . $payload['recipient_binding'], 10)->block(1, $callback);
        } catch (LockTimeoutException $exception) {
            $this->rejectRateLimit(1);
        }
    }

    private function rejectRateLimit(int $retry_after): never
    {
        abort(429, ctrans('texts.portal_otp_rate_limited'), ['Retry-After' => (string) max(1, $retry_after)]);
    }

    private function otpKey(array $payload): string
    {
        return 'portal-otp:active:' . $payload['recipient_binding'];
    }

    private function attemptKey(array $payload): string
    {
        return 'portal-otp-attempts:' . $payload['recipient_binding'];
    }

    private function binding(InvoiceInvitation|QuoteInvitation|CreditInvitation|RecurringInvoiceInvitation|PurchaseOrderInvitation $invitation): string
    {
        return hash('sha256', implode('|', [
            $invitation->company->company_key,
            $invitation->getEntityString(),
            $invitation->key,
            $invitation->contact->id,
            $invitation->contact->email,
        ]));
    }

    private function recipientBinding(InvoiceInvitation|QuoteInvitation|CreditInvitation|RecurringInvoiceInvitation|PurchaseOrderInvitation $invitation): string
    {
        return hash('sha256', implode('|', [
            $invitation->company->company_key,
            get_class($invitation->contact),
            $invitation->contact->id,
            $invitation->contact->email,
        ]));
    }
}
