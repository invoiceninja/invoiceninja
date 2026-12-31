<?php

namespace App\Services\Email;

use App\Libraries\MultiDB;
use App\Models\Company;
use App\Models\CreditInvitation;
use App\Models\InvoiceInvitation;
use App\Models\PurchaseOrderInvitation;
use App\Models\QuoteInvitation;
use App\Models\RecurringInvoiceInvitation;
use App\Utils\Ninja;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

final class MailWebhook
{
    public static function company(string $key, ?string $method = null): ?Company
    {
        if (blank($key) || strlen($key) > 64) {
            return null;
        }

        // Look up the account on its connection without changing the request's database.
        $connections = config('ninja.db.multi_db_enabled') ? MultiDB::getDbs() : [config('database.default')];

        foreach ($connections as $connection) {
            $company = Company::on($connection)->with('account')->where('company_key', $key)->first();

            if (!$company || $company->company_key !== $key) {
                continue;
            }

            if ($method !== null && ($company->getSetting('email_sending_method') !== $method
                || (Ninja::isHosted() && $company->account->isFreeHostedClient()))) {
                return null;
            }

            return $company;
        }

        return null;
    }

    public static function process(
        string $method,
        ?string $customer_key,
        mixed $tag,
        mixed $message_id,
        Closure $process
    ): void {
        if (!is_string($tag) || ($customer_key !== null && $customer_key !== $tag) || !is_string($message_id)) {
            return;
        }

        $message_id = trim($message_id, '<>');
        $company = self::company($customer_key ?? $tag, $customer_key === null ? null : $method);
        if (!$company || blank($message_id)) {
            return;
        }

        $previous_db = config('database.default');
        try {
            MultiDB::setDB($company->getConnectionName());
            $process($company, $message_id);
        } finally {
            MultiDB::setDB($previous_db);
        }
    }

    public static function invitation(Company $company, string $message_id): array
    {
        // Free hosted accounts can trigger platform spam alerts but do not store delivery history.
        if (Ninja::isHosted() && $company->account->isFreeHostedClient()) {
            return [null, null];
        }

        foreach ([
            'invoice' => InvoiceInvitation::class,
            'quote' => QuoteInvitation::class,
            'recurring_invoice' => RecurringInvoiceInvitation::class,
            'credit' => CreditInvitation::class,
            'purchase_order' => PurchaseOrderInvitation::class,
        ] as $entity => $model) {
            $invitation = $model::on($company->getConnectionName())
                ->where('company_id', $company->id)
                ->where('message_id', $message_id)
                ->first();

            if ($invitation) {
                return [$invitation, $entity];
            }
        }

        return [null, null];
    }

    public static function dispatchOnce(ShouldQueue $job, string $company_key, string $event_id, ?string $token = null): void
    {
        $prefix = 'mail_webhook:' . get_class($job) . ':' . $company_key . ':';
        $event = $prefix . hash('sha256', $event_id);
        $nonce = $token === null ? null : $prefix . 'token:' . hash('sha256', $token);

        if ($nonce && !Cache::add($nonce, true, now()->addMinutes(10))) {
            return;
        }

        if (!Cache::add($event, true, now()->addDay())) {
            return;
        }

        try {
            Bus::dispatch($job);
        } catch (\Throwable $e) {
            Cache::forget($event);
            if ($nonce) {
                Cache::forget($nonce);
            }
            throw $e;
        }
    }
}
