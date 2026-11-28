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

namespace App\Jobs\Expense;

use App\Libraries\MultiDB;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Expense;
use App\Models\PaymentType;
use App\Models\VendorContact;
use App\Repositories\ActivityRepository;
use App\Services\Email\Email;
use App\Services\Email\EmailObject;
use App\Utils\Ninja;
use App\Utils\Number;
use App\Utils\Traits\MakesDates;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class VendorExpenseNotify implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use MakesDates;

    public $tries = 1;

    public function __construct(private Expense $expense, private string $db) {}

    public function handle()
    {
        MultiDB::setDB($this->db);

        if (!$this->expense->vendor) {
            return;
        }

        $this->expense->vendor->contacts->filter(function (VendorContact $contact) {
            return $contact->send_email && $contact->email;
        })->each(function (VendorContact $contact) {
            $this->notify($contact);
        });
    }

    private function notify(VendorContact $contact)
    {

        \Illuminate\Support\Facades\App::forgetInstance('translator');
        $t = app('translator');
        $t->replace(\App\Utils\Ninja::transformTranslations($this->expense->company->settings));
        \Illuminate\Support\Facades\App::setLocale($this->expense->vendor->locale());

        $payment_type = $this->expense->payment_type_id ? (new PaymentType())->name($this->expense->payment_type_id) : '';

        $variables = [
            ':amount' => Number::formatMoney($this->expense->amount, $contact->vendor),
            ':contact' => $contact->present()->name(),
            ':vendor' => $contact->vendor->present()->name(),
            ':payment_date' => $this->translateDate($this->expense->payment_date, $this->expense->company->date_format(), $this->expense->vendor->locale()),
            ':transaction_reference' => e($this->expense->transaction_reference ?? ''),
            ':payment_type' => $payment_type,
            ':number' => $this->expense->number,
        ];

        $body = ctrans('texts.vendor_notification_body');

        // Leave out the bracketed line of a blank value, whatever the locale's wording around it.
        foreach ([':payment_type', ':transaction_reference'] as $key) {
            if (strlen($variables[$key]) == 0) {
                $body = preg_replace('/\s*<br\s*\/?>\s*\[[^\]]*' . $key . '\s*\]/', '', $body);
            }
        }

        $mo = new EmailObject();
        $mo->contact = $contact;
        $mo->vendor_contact_id = $contact->id;
        $mo->user_id = $this->expense->user_id;
        $mo->company_key = $this->expense->company->company_key;
        $mo->subject = ctrans('texts.vendor_notification_subject', [
            'amount' => $variables[':amount'],
            'vendor' => $variables[':vendor'],
        ]);
        // strtr, not ctrans(): ctrans() decodes HTML entities, which would undo the escaped reference.
        $mo->body = strtr($body, $variables);
        $mo->template = '';
        $mo->email_template_body = 'vendor_notification_subject';
        $mo->email_template_subject = 'vendor_notification_body';
        $mo->vendor_id = $contact->vendor_id ?? null;
        $mo->variables = $variables;

        if ($this->expense->company->settings->document_email_attachment && $this->expense->company->account->hasFeature(Account::FEATURE_DOCUMENTS)) {
            $mo->documents = $this->expense->documents()->where('is_public', true)->pluck('id')->toArray();
        }

        Email::dispatch($mo, $this->expense->company);

        $fields = new \stdClass();
        $fields->expense_id = $this->expense->id;
        $fields->vendor_id = $contact->vendor_id;
        $fields->vendor_contact_id = $contact->id;
        $fields->user_id = $this->expense->user_id;
        $fields->company_id = $contact->company_id;
        $fields->activity_type_id = Activity::VENDOR_NOTIFICATION_EMAIL;
        $fields->account_id = $this->expense->company->account_id;

        $activity_repo = new ActivityRepository();
        $activity_repo->save($fields, $this->expense, Ninja::eventVars());

    }
}
