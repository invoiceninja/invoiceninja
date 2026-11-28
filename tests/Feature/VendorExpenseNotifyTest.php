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
}
