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

namespace Tests\Feature;

use App\Jobs\Expense\VendorExpenseNotify;
use App\Models\PaymentType;
use App\Services\Email\Email;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\MockAccountData;
use Tests\TestCase;

class VendorExpenseNotifyTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();

        $this->makeTestData();
    }

    public function testVendorNotificationIncludesPaymentType()
    {
        Queue::fake();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_type_id = PaymentType::CASH;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->transaction_reference = 'REF-123';
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            return str_contains($job->email_object->body, '[Payment Type: Cash]')
                && str_contains($job->email_object->body, 'REF-123');
        });
    }

    public function testVendorNotificationLeavesOutABlankPaymentType()
    {
        Queue::fake();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_type_id = null;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->transaction_reference = 'REF-123';
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            return ! str_contains($job->email_object->body, 'Payment Type')
                && str_contains($job->email_object->body, '[Transaction Reference: REF-123]');
        });
    }

    public function testVendorNotificationLeavesOutBlankLines()
    {
        Queue::fake();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_type_id = null;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->transaction_reference = null;
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            return ! str_contains($job->email_object->body, '[')
                && ! str_contains($job->email_object->body, '<br>');
        });
    }

    public function testVendorNotificationLeavesOutABlankLineInAnotherLocale()
    {
        Queue::fake();

        $this->vendor->language_id = 3; // German
        $this->vendor->save();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->transaction_reference = null;
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            return str_starts_with($job->email_object->body, 'Zahlung')
                && ! str_contains($job->email_object->body, 'Transaktionsreferenz')
                && ! str_contains($job->email_object->body, '<br>');
        });
    }

    public function testVendorNotificationEscapesTransactionReference()
    {
        Queue::fake();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->transaction_reference = '<img src=x onerror=alert(1)>';
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            $job->initModels()->setDefaults();

            return str_contains($job->email_object->body, '[Transaction Reference: &lt;img src=x onerror=alert(1)&gt;]')
                && ! str_contains($job->email_object->body, '<img');
        });
    }

    public function testVendorNotificationVariablesOnlyReplacePlaceholders()
    {
        Queue::fake();

        $this->vendor->name = 'the vendor co';
        $this->vendor->save();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            $job->initModels()->setDefaults();

            return str_ends_with($job->email_object->subject, 'sent to the vendor co');
        });
    }

    public function testVendorNotificationReplacesPlaceholdersOnce()
    {
        Queue::fake();

        $this->expense->vendor_id = $this->vendor->id;
        $this->expense->payment_date = now()->format('Y-m-d');
        $this->expense->transaction_reference = 'Ref :number';
        $this->expense->save();

        (new VendorExpenseNotify($this->expense->fresh(), $this->company->db))->handle();

        Queue::assertPushed(Email::class, function (Email $job) {
            $job->initModels()->setDefaults();

            return str_contains($job->email_object->body, '[Transaction Reference: Ref :number]');
        });
    }
}
