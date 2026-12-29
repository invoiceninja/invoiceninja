<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Utils\Ninja;
use App\Models\Client;
use App\Models\Account;
use App\Models\Company;
use App\Models\Invoice;
use Tests\MockAccountData;
use App\Models\CompanyToken;
use App\Models\ClientContact;
use App\Jobs\Entity\EmailEntity;
use App\Jobs\Util\ReminderJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use App\Utils\Traits\MakesHash;
use App\DataMapper\CompanySettings;
use App\DataMapper\InvoiceItem;
use App\Factory\CompanyUserFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\TestWith;

/**
 *
 *  App\Jobs\Util\ReminderJob
 */
class ReminderTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(
            ThrottleRequests::class
        );
        Model::reguard();

        $this->makeTestData();

        $this->withoutExceptionHandling();
    }
    public $company;

    public $user;

    public $payload;

    public $account;

    public $client;

    public $token;

    public $cu;

    public $invoice;

    private function buildData($settings = null)
    {
        $this->account = Account::factory()->create([
            'hosted_client_count' => 1000,
            'hosted_company_count' => 1000,
        ]);

        $this->account->num_users = 3;
        $this->account->save();

        $this->user = User::factory()->create([
            'account_id' => $this->account->id,
            'confirmation_code' => 'xyz123',
            'email' => \Illuminate\Support\Str::random(32)."@gmail.com",
        ]);

        if (!$settings) {
            $settings = CompanySettings::defaults();
            $settings->client_online_payment_notification = false;
            $settings->client_manual_payment_notification = false;
        }

        $this->company = Company::factory()->create([
            'account_id' => $this->account->id,
            'settings' => $settings,
        ]);

        $this->company->settings = $settings;
        $this->company->save();

        $this->cu = CompanyUserFactory::create($this->user->id, $this->company->id, $this->account->id);
        $this->cu->is_owner = true;
        $this->cu->is_admin = true;
        $this->cu->is_locked = false;
        $this->cu->save();

        $this->token = \Illuminate\Support\Str::random(64);

        $company_token = new CompanyToken();
        $company_token->user_id = $this->user->id;
        $company_token->company_id = $this->company->id;
        $company_token->account_id = $this->account->id;
        $company_token->name = 'test token';
        $company_token->token = $this->token;
        $company_token->is_system = true;

        $company_token->save();

        $this->client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'is_deleted' => 0,
            'name' => 'bob',
            'address1' => '1234',
            'balance' => 100,
            'paid_to_date' => 50,
        ]);

        ClientContact::factory()->create([
                'user_id' => $this->user->id,
                'client_id' => $this->client->id,
                'company_id' => $this->company->id,
                'is_primary' => 1,
                'first_name' => 'john',
                'last_name' => 'doe',
                'email' => 'john@doe.com',
                'send_email' => true,
            ]);

        $this->invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'date' => now()->addSeconds($this->client->timezone_offset())->format('Y-m-d'),
            'next_send_date' => null,
            'due_date' => Carbon::now()->addSeconds($this->client->timezone_offset())->addDays(5)->format('Y-m-d'),
            'last_sent_date' => now()->addSeconds($this->client->timezone_offset()),
            'reminder_last_sent' => null,
            'status_id' => 2,
            'amount' => 10,
            'balance' => 10,
        ]);

    }

    #[TestWith([25])]
    #[TestWith([0])]
    public function testLockedInvoiceReceivesItsNextReminderAfterTheLookbackWindow(int $late_fee): void
    {
        config(['ninja.environment' => 'selfhost', 'ninja.db.multi_db_enabled' => false]);
        Queue::fake([EmailEntity::class]);

        $settings = CompanySettings::defaults();
        $settings->lock_invoices = 'when_paid';
        $settings->entity_send_time = 0;
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_due_date';
        $settings->num_days_reminder1 = 1;
        $settings->late_fee_amount1 = $late_fee;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'after_due_date';
        $settings->num_days_reminder2 = 45;
        $this->buildData($settings);

        $deposit_due = now()->startOfDay()->addDays(7);
        $invoice = $this->invoice;
        $invoice->status_id = Invoice::STATUS_PARTIAL;
        $invoice->paid_to_date = 2;
        $invoice->balance = 8;
        $invoice->partial = 3;
        $invoice->partial_due_date = $deposit_due;
        $invoice->due_date = $deposit_due->copy()->addDays(90)->toDateString();
        $invoice->service()->createInvitations()->setReminder()->save();

        $this->travelTo($deposit_due->copy()->addDay()->addHour());
        (new ReminderJob())->handle();
        $invoice->refresh();

        $this->assertNotNull($invoice->reminder1_sent);
        $this->assertEquals(8, $invoice->balance);
        $fee_invoices = $this->client->invoices()->whereKeyNot($invoice->id)->get();
        if ($late_fee > 0) {
            $fee_invoice = $fee_invoices->sole();
            $this->assertEquals($late_fee, $fee_invoice->balance);
            $this->assertSame($deposit_due->copy()->addDays(2)->toDateTimeString(), $fee_invoice->next_send_date);
        } else {
            $this->assertCount(0, $fee_invoices);
        }

        // The job only selects next_send_date values from the last month.
        $second_reminder = $deposit_due->copy()->addDays(45);
        $this->assertSame($second_reminder->toDateTimeString(), $invoice->next_send_date);
        $this->travelTo($second_reminder->copy()->addHour());
        (new ReminderJob())->handle();

        $this->assertNotNull($invoice->fresh()->reminder2_sent);
        Queue::assertPushed(EmailEntity::class, fn (EmailEntity $job) =>
            $job->entity->is($invoice) && $job->reminder_template === 'reminder2'
        );
    }

    public function testReminderScheduleIssue11160()
    {

        $settings = CompanySettings::defaults();
        $settings->timezone_id = '42';
        $settings->entity_send_time = 6;
        $settings->payment_terms = '14';
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->enable_reminder2 = true;
        $settings->enable_reminder3 = true;
        $settings->enable_reminder_endless = true;
        $settings->schedule_reminder1 = 'before_due_date';
        $settings->schedule_reminder2 = 'before_due_date';
        $settings->schedule_reminder3 = 'before_due_date';
        $settings->num_days_reminder1 = 14;
        $settings->num_days_reminder2 = 7;
        $settings->num_days_reminder3 = 1;
        $settings->endless_reminder_frequency_id = '2';

        $this->buildData($settings);

        $this->travelTo(Carbon::parse('2024-09-01')->startOfDay()->addHours(1));

        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => 10,
            'balance' => 10,
            'date' => '2024-09-01',
            'number' => 'JJJ1-11-2024',
            'due_date' => '2024-09-15',
            'status_id' => 2,
            'last_sent_date' => '19-09-2024',
        ]);

        $this->assertEquals(14, $invoice->company->settings->num_days_reminder1);

        $invoice->service()->setReminder($settings)->save();

        $this->assertEquals(10, $invoice->balance);
        $this->assertEquals('2024-09-01', $invoice->next_send_date->format('Y-m-d'));


        $x = false;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder1_sent;
        } while ($x === false);

        $this->assertNotNull($invoice->reminder_last_sent);
        $this->assertEquals(now()->addDays(7)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $this->assertNotNull($invoice->reminder1_sent);
        $this->assertEquals('2024-09-01', \Carbon\Carbon::parse($invoice->reminder_last_sent)->format('Y-m-d'));
        $this->assertEquals('2024-09-08', \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $this->travelTo(now()->addDays(7));

        $x = false;
        // $x = 0;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder2_sent;

        } while ($x === false);

        $this->assertNotNull($invoice->reminder2_sent);

        $this->assertEquals('2024-09-08', \Carbon\Carbon::parse($invoice->reminder_last_sent)->format('Y-m-d'));
        $this->assertEquals(now()->addDays(6)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));


        $this->travelTo(now()->addDays(6));

        $x = false;
        // $x = 0;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder3_sent;

        } while ($x === false);


        $this->assertNotNull($invoice->reminder3_sent);

        $this->assertEquals('2024-09-14', \Carbon\Carbon::parse($invoice->reminder_last_sent)->format('Y-m-d'));
        $this->assertEquals(now()->addWeek()->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $this->travelTo(now()->addDays(6));

        // $x = false;
        $x = 0;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x++;
        } while ($x < 24);

        $this->assertEquals('2024-09-21', \Carbon\Carbon::parse($invoice->reminder_last_sent)->format('Y-m-d'));
        $this->assertEquals(now()->addWeek()->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

    }



    public function testReminderLogic()
    {

        $account = Account::factory()->create([
            'hosted_client_count' => 1000,
            'hosted_company_count' => 1000,
        ]);

        $account->num_users = 3;
        $account->save();

        $user = User::factory()->create([
            'account_id' => $this->account->id,
            'confirmation_code' => 'xyz123',
            'email' => \Illuminate\Support\Str::random(32)."@gmail.com",
        ]);

        $settings = CompanySettings::defaults();
        $settings->client_online_payment_notification = false;
        $settings->client_manual_payment_notification = false;
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->enable_reminder2 = true;
        $settings->enable_reminder3 = true;
        $settings->enable_reminder_endless = false;
        $settings->num_days_reminder1 = 1;
        $settings->num_days_reminder2 = 14;
        $settings->num_days_reminder3 = 21;
        $settings->schedule_reminder1 = 'after_due_date';
        $settings->schedule_reminder2 = 'after_due_date';
        $settings->schedule_reminder3 = 'after_due_date';
        $settings->reminder_send_time = 0;
        $settings->late_fee_amount1 = 0;
        $settings->late_fee_amount2 = 49;
        $settings->late_fee_amount3 = 0;
        $settings->late_fee_percent1 = 0;
        $settings->late_fee_percent2 = 0;
        $settings->late_fee_percent3 = 1.01;
        $settings->endless_reminder_frequency_id = '0';

        $company = Company::factory()->create([
            'account_id' => $this->account->id,
            'settings' => $settings,
        ]);

        $company->settings = $settings;
        $company->save();

        $cu = CompanyUserFactory::create($user->id, $company->id, $account->id);
        $cu->is_owner = true;
        $cu->is_admin = true;
        $cu->is_locked = false;
        $cu->save();

        $token = \Illuminate\Support\Str::random(64);

        $c_settings = \App\DataMapper\ClientSettings::defaults();
        $c_settings->send_reminders = false;
        $c_settings->currency_id = '1';

        $client = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'is_deleted' => 0,
            'name' => 'bob',
            'address1' => '1234',
            'balance' => 100,
            'paid_to_date' => 50,
            'settings' => $c_settings,
        ]);

        $this->assertTrue($client->getSetting('enable_reminder1'));
        $this->assertFalse($client->getSetting('send_reminders'));

        $account->delete();
    }

    public function testReminderScheduleNy()
    {

        $settings = CompanySettings::defaults();
        $settings->timezone_id = '15';
        $settings->entity_send_time = 6;
        $settings->payment_terms = '14';
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->enable_reminder2 = false;
        $settings->enable_reminder3 = false;
        $settings->enable_reminder_endless = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->schedule_reminder2 = '';
        $settings->schedule_reminder3 = '';
        $settings->num_days_reminder1 = 1;
        $settings->num_days_reminder2 = 0;
        $settings->num_days_reminder3 = 0;
        $settings->endless_reminder_frequency_id = '1';

        $this->buildData($settings);

        $this->travelTo(Carbon::parse('2024-09-20')->startOfDay()->addHours(1));

        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => 10,
            'balance' => 10,
            'date' => '2024-09-19',
            'number' => 'JJJ1-11-2024',
            'due_date' => '2024-09-19',
            'status_id' => 2,
            'last_sent_date' => '19-09-2024',
        ]);

        $this->assertEquals(1, $invoice->company->settings->num_days_reminder1);

        $invoice->service()->setReminder($settings)->save();

        $this->assertEquals(10, $invoice->balance);
        $this->assertEquals('2024-09-20', $invoice->next_send_date->format('Y-m-d'));


        $x = false;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder1_sent;
        } while ($x === false);

        $this->assertNotNull($invoice->reminder_last_sent);
        $this->assertEquals(now()->addDays(1)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $x = 0;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x++;
        } while ($x < 24);

        $this->assertEquals(now()->addDays(1)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));



    }

    public function testDKRemindersNotSending()
    {

        //Schedule
        // Settings:
        // Payment terms: 14 days
        // 1st reminder: after 5 days
        // 2st reminder: after 10 days
        // 3rd reminder: after 15 days
        // Endless reminder: all 2 weeks
        // Email settings: 9:00
        // Timezone: UTC+1

        $settings = CompanySettings::defaults();
        $settings->timezone_id = '40';
        $settings->entity_send_time = 9;
        $settings->payment_terms = '14';
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->enable_reminder2 = true;
        $settings->enable_reminder3 = true;
        $settings->enable_reminder_endless = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->schedule_reminder2 = 'after_invoice_date';
        $settings->schedule_reminder3 = 'after_invoice_date';
        $settings->lock_invoices = true;
        $settings->num_days_reminder1 = 5;
        $settings->num_days_reminder2 = 10;
        $settings->num_days_reminder3 = 15;
        $settings->endless_reminder_frequency_id = '3';

        $this->buildData($settings);

        $this->travelTo(Carbon::parse('2024-03-01')->startOfDay());

        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => 10,
            'balance' => 10,
            'date' => '2024-03-01',
            'number' => 'X-11-2024',
            'due_date' => null,
            'status_id' => 1,
            'last_sent_date' => '2024-03-01',
        ]);

        //baseline checks pass
        $invoice->service()->createInvitations()->markSent()->save();
        $this->assertGreaterThan(0, $invoice->balance);
        $this->assertEquals(5, $this->invoice->company->settings->num_days_reminder1);
        $this->assertEquals('2024-03-01', now()->format('Y-m-d'));
        $this->assertEquals('2024-03-15', $invoice->due_date);
        $this->assertEquals('2024-03-06', $invoice->next_send_date->format('Y-m-d'));

        // //day five:  schedule send time 7am UTC
        $this->travelTo(now()->addDays(5)->startOfDay());
        $this->assertEquals('2024-03-06', now()->format('Y-m-d'));


        $x = false;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder1_sent;
        } while ($x === false);

        $this->assertNotNull($invoice->reminder_last_sent);

        //check next send date is on day "10"
        $this->assertEquals(now()->addDays(5)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $this->travelTo(now()->copy()->addDays(5)->startOfDay());
        $this->assertEquals('2024-03-11', now()->format('Y-m-d'));

        $x = false;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder2_sent;
        } while ($x === false);

        $this->assertGreaterThan(0, $invoice->balance);

        $this->assertNotNull($invoice->reminder2_sent);
        $this->assertEquals($invoice->reminder2_sent, $invoice->reminder_last_sent);

        $this->assertEquals(now()->addDays(5)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        //check next send date is on day "15"
        $this->assertEquals(now()->addDays(5)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $this->travelTo(now()->copy()->addDays(5)->startOfDay());
        $this->assertEquals('2024-03-16', now()->format('Y-m-d'));

        $x = false;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)$invoice->reminder3_sent;
        } while ($x === false);

        $this->assertGreaterThan(0, $invoice->balance);

        $this->assertNotNull($invoice->reminder3_sent);
        $this->assertEquals($invoice->reminder3_sent, $invoice->reminder_last_sent);

        //endless reminders
        $this->assertEquals(now()->addDays(14)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        $this->travelTo(now()->addDays(14)->startOfDay());

        $this->assertEquals('2024-03-30', now()->format('Y-m-d'));

        $x = false;
        do {

            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();

            $x = (bool)Carbon::parse($invoice->next_send_date)->gt(now()->addDays(2));

        } while ($x === false);


        $this->assertEquals(now()->addDays(14)->format('Y-m-d'), \Carbon\Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

    }

    public function testForUtcEdgeCaseOnTheFirstOfMonth()
    {

        $this->travelTo(Carbon::parse('2024-03-01')->startOfDay());

        $this->invoice->status_id = 2;
        $this->invoice->amount = 10;
        $this->invoice->balance = 10;
        $this->invoice->next_send_date = null;
        $this->invoice->date = '2024-03-01';
        $this->invoice->last_sent_date = now();
        $this->invoice->due_date = Carbon::parse('2024-03-01')->addDays(30)->format('Y-m-d');
        $this->invoice->reminder_last_sent = null;
        $this->invoice->save();

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'before_due_date';
        $settings->num_days_reminder1 = 14;
        $settings->enable_reminder2 = false;
        $settings->schedule_reminder2 = '';
        $settings->num_days_reminder2 = 0;
        $settings->enable_reminder3 = false;
        $settings->schedule_reminder3 = '';
        $settings->num_days_reminder3 = 0;
        $settings->timezone_id = '15';
        $settings->entity_send_time = 6;
        $settings->endless_reminder_frequency_id = '';
        $settings->enable_reminder_endless = false;

        $this->invoice->service()->setReminder($settings)->save();

        $this->invoice = $this->invoice->fresh();

        $this->assertEquals('2024-03-17', \Carbon\Carbon::parse($this->invoice->next_send_date)->startOfDay()->format('Y-m-d'));

    }

    public function testReminderInThePast()
    {

        $translations = new \stdClass();
        $translations->late_fee_added = "Fee added :date";

        $settings = $this->company->settings;
        $settings->enable_reminder1 = false;
        $settings->schedule_reminder1 = '';
        $settings->num_days_reminder1 = 1;
        $settings->enable_reminder2 = false;
        $settings->schedule_reminder2 = '';
        $settings->num_days_reminder2 = 2;
        $settings->enable_reminder3 = false;
        $settings->schedule_reminder3 = '';
        $settings->num_days_reminder3 = 3;
        $settings->timezone_id = '29';
        $settings->entity_send_time = 0;
        $settings->endless_reminder_frequency_id = '5';
        $settings->enable_reminder_endless = true;
        $settings->translations = $translations;
        $settings->late_fee_amount1 = '0';
        $settings->late_fee_amount2 = '0';
        $settings->late_fee_amount3 = '0';

        $this->buildData(($settings));

        $this->invoice->date = now()->subMonths(2)->format('Y-m-d');
        $this->invoice->due_date = now()->subMonth()->format('Y-m-d');
        $this->invoice->last_sent_date = now();

        $this->invoice->service()->setReminder($settings)->save();

        $this->invoice = $this->invoice->fresh();

        $this->assertEquals(now()->startOfDay()->addMonthNoOverflow()->format('Y-m-d'), \Carbon\Carbon::parse($this->invoice->next_send_date)->startOfDay()->format('Y-m-d'));
    }

    public function testsForTranslationsInReminders()
    {

        $translations = new \stdClass();
        $translations->late_fee_added = "Fee added :date";

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->num_days_reminder1 = 1;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'after_invoice_date';
        $settings->num_days_reminder2 = 2;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_invoice_date';
        $settings->num_days_reminder3 = 3;
        $settings->timezone_id = '29';
        $settings->entity_send_time = 0;
        $settings->endless_reminder_frequency_id = '';
        $settings->enable_reminder_endless = false;
        $settings->translations = $translations;
        $settings->late_fee_amount1 = '101';
        $settings->late_fee_amount2 = '102';
        $settings->late_fee_amount3 = '103';

        $this->buildData(($settings));

        $this->assertEquals("Fee added :date", $this->company->settings->translations->late_fee_added);
        $fetched_settings = $this->client->getMergedSettings();
        $this->assertEquals("Fee added :date", $fetched_settings->translations->late_fee_added);

        $this->invoice->service()->setReminder($settings)->save();

        $this->invoice = $this->invoice->fresh();

        $this->assertEquals(now()->addSeconds($this->client->timezone_offset())->format('Y-m-d'), $this->invoice->date);
        $this->assertNotNull($this->invoice->next_send_date);
        $this->assertEquals(now()->addDay()->addSeconds($this->client->timezone_offset())->format('Y-m-d 00:00:00'), $this->invoice->next_send_date);

        $this->travelTo(now()->addDay()->startOfDay()->addHour());

        (new ReminderJob())->handle();
        $this->invoice = $this->invoice->fresh();
        $this->assertNotNull($this->invoice->reminder1_sent);
        $this->assertNotNull($this->invoice->reminder_last_sent);

        $fee = collect($this->invoice->line_items)->where('type_id', 5)->first();

        $this->assertEquals(101, $fee->cost);
        $this->assertEquals('Fee added '.now()->format('d/M/Y'), $fee->notes);

        $this->travelTo(now()->addDay()->startOfDay()->addHour());

        (new ReminderJob())->handle();
        $this->invoice = $this->invoice->fresh();
        $this->assertNotNull($this->invoice->reminder2_sent);
        $this->assertNotNull($this->invoice->reminder_last_sent);

        $fee = collect($this->invoice->line_items)
            ->where('type_id', 5)
            ->firstWhere('cost', 102);

        $this->assertEquals(102, $fee->cost);
        $this->assertEquals('Fee added '.now()->format('d/M/Y'), $fee->notes);

        $this->travelTo(now()->addDay()->startOfDay()->addHour());

        (new ReminderJob())->handle();
        $this->invoice = $this->invoice->fresh();
        $this->assertNotNull($this->invoice->reminder3_sent);
        $this->assertNotNull($this->invoice->reminder_last_sent);

        $fee = collect($this->invoice->line_items)
            ->where('type_id', 5)
            ->firstWhere('cost', 103);

        $this->assertEquals(103, $fee->cost);
        $this->assertEquals('Fee added '.now()->format('d/M/Y'), $fee->notes);

        $this->travelBack();

    }

    public function testForReminderFiringCorrectly()
    {
        $this->invoice->status_id = 2;
        $this->invoice->amount = 10;
        $this->invoice->balance = 10;
        $this->invoice->next_send_date = null;
        $this->invoice->date = now()->format('Y-m-d');
        $this->invoice->last_sent_date = now();
        $this->invoice->due_date = Carbon::now()->addDays(5)->format('Y-m-d');
        $this->invoice->reminder_last_sent = null;
        $this->invoice->save();

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->num_days_reminder1 = 2;
        $settings->enable_reminder2 = false;
        $settings->schedule_reminder2 = '';
        $settings->num_days_reminder2 = 0;
        $settings->enable_reminder3 = false;
        $settings->schedule_reminder3 = '';
        $settings->num_days_reminder3 = 0;
        $settings->timezone_id = '109';
        $settings->entity_send_time = 6;
        $settings->endless_reminder_frequency_id = '';
        $settings->enable_reminder_endless = false;

        $this->client->company->settings = $settings;
        $this->client->push();

        $client_settings = $settings;
        $client_settings->timezone_id = '109';
        $client_settings->entity_send_time = 6;

        $this->invoice->client->settings = $client_settings;
        $this->invoice->push();

        $this->invoice = $this->invoice->service()->markSent()->save();
        $this->invoice->service()->setReminder($client_settings)->save();

        $this->invoice = $this->invoice->fresh();

        //due to UTC server time, we actually send the "day before"
        $this->assertEquals(now()->addDays(1)->format('Y-m-d'), Carbon::parse($this->invoice->next_send_date)->format('Y-m-d'));

        $this->travelTo(now()->startOfDay());

        $travel_date = Carbon::parse($this->invoice->next_send_date);
        $y = false;

        for ($x = 0; $x < 50; $x++) {

            (new ReminderJob())->handle();

            if (now()->gte($travel_date) && !$y) {

                $this->invoice = $this->invoice->fresh();
                $this->assertNotNull($this->invoice->reminder1_sent);
                $this->assertNotNull($this->invoice->reminder_last_sent);
                $y = true;
            }


            if (!$y) {
                $this->invoice = $this->invoice->fresh();
                $this->assertNull($this->invoice->reminder1_sent);
                $this->assertNull($this->invoice->reminder_last_sent);
            }

            $this->travelTo(now()->addHours(1));

        }

        (new ReminderJob())->handle();
        $this->invoice = $this->invoice->fresh();
        $this->assertNotNull($this->invoice->reminder1_sent);

    }

    public function testForSingleEndlessReminder()
    {
        $this->invoice->next_send_date = null;
        $this->invoice->date = now()->format('Y-m-d');
        $this->invoice->last_sent_date = now();
        $this->invoice->due_date = Carbon::now()->addDays(5)->format('Y-m-d');
        $this->invoice->save();

        $settings = $this->company->settings;
        $settings->enable_reminder1 = false;
        $settings->schedule_reminder1 = '';
        $settings->num_days_reminder1 = 0;
        $settings->enable_reminder2 = false;
        $settings->schedule_reminder2 = '';
        $settings->num_days_reminder2 = 0;
        $settings->enable_reminder3 = false;
        $settings->schedule_reminder3 = '';
        $settings->num_days_reminder3 = 0;
        $settings->timezone_id = '5';
        $settings->entity_send_time = 8;
        $settings->endless_reminder_frequency_id = '5';
        $settings->enable_reminder_endless = true;

        $this->client->company->settings = $settings;
        $this->client->push();

        $client_settings = $settings;
        $client_settings->timezone_id = '5';
        $client_settings->entity_send_time = 8;

        $this->invoice->client->settings = $client_settings;
        $this->invoice->push();

        $this->invoice = $this->invoice->service()->markSent()->save();
        $this->invoice->service()->setReminder($client_settings)->save();

        $this->invoice = $this->invoice->fresh();

        $this->assertEquals(now()->addMonthNoOverflow()->format('Y-m-d'), Carbon::parse($this->invoice->next_send_date)->format('Y-m-d'));

    }


    public function testForClientTimezoneEdges()
    {
        $this->invoice->next_send_date = null;
        $this->invoice->date = now()->format('Y-m-d');
        $this->invoice->due_date = Carbon::now()->addDays(5)->format('Y-m-d');
        $this->invoice->save();

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'before_due_date';
        $settings->num_days_reminder1 = 4;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'before_due_date';
        $settings->num_days_reminder2 = 2;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_due_date';
        $settings->num_days_reminder3 = 3;
        $settings->timezone_id = '15';
        $settings->entity_send_time = 8;

        $this->client->company->settings = $settings;
        $this->client->push();

        $client_settings = $settings;
        $client_settings->timezone_id = '15';
        $client_settings->entity_send_time = 8;

        $this->invoice->client->settings = $client_settings;
        $this->invoice->push();

        $this->invoice = $this->invoice->service()->markSent()->save();
        $this->invoice->service()->setReminder($client_settings)->save();

        $next_send_date = Carbon::parse($this->invoice->next_send_date);
        $calculatedReminderDate = Carbon::parse($this->invoice->due_date)->subDays(4)->addSeconds($this->invoice->client->timezone_offset());

        // nlog($next_send_date->format('Y-m-d h:i:s'));
        // nlog($calculatedReminderDate->format('Y-m-d h:i:s'));

        $this->travelTo($calculatedReminderDate);

        $reminder_template = $this->invoice->calculateTemplate('invoice');

        $this->assertEquals('reminder1', $reminder_template);

        $this->assertTrue($next_send_date->eq($calculatedReminderDate));

        $this->invoice->service()->touchReminder($reminder_template)->save();

        $this->assertNotNull($this->invoice->last_sent_date);
        $this->assertNotNull($this->invoice->reminder1_sent);
        $this->assertNotNull($this->invoice->reminder_last_sent);

        //calc next send date
        $this->invoice->service()->setReminder()->save();

        $next_send_date = Carbon::parse($this->invoice->next_send_date);

        // nlog($next_send_date->format('Y-m-d h:i:s'));

        $calculatedReminderDate = Carbon::parse($this->invoice->due_date)->subDays(2)->addSeconds($this->invoice->client->timezone_offset());
        $this->assertTrue($next_send_date->eq($calculatedReminderDate));

        $this->travelTo(now()->addDays(2));

        $reminder_template = $this->invoice->calculateTemplate('invoice');

        $this->assertEquals('reminder2', $reminder_template);
        $this->invoice->service()->touchReminder($reminder_template)->save();
        $this->assertNotNull($this->invoice->reminder2_sent);

        $this->invoice->service()->setReminder()->save();

        $next_send_date = Carbon::parse($this->invoice->next_send_date);
        $calculatedReminderDate = Carbon::parse($this->invoice->due_date)->addDays(3)->addSeconds($this->invoice->client->timezone_offset());
        $this->assertTrue($next_send_date->eq($calculatedReminderDate));

        // nlog($next_send_date->format('Y-m-d h:i:s'));
    }

    // public function testReminderQueryCatchesDate()
    // {
    //     $this->invoice->next_send_date = now()->format('Y-m-d');
    //     $this->invoice->save();

    //     $invoices = Invoice::where('next_send_date', Carbon::today())->get();

    //     $this->assertEquals(1, $invoices->count());
    // }

    public function testReminderHits()
    {
        $this->invoice->date = now()->format('Y-m-d');
        $this->invoice->due_date = Carbon::now()->addDays(30)->format('Y-m-d');

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->num_days_reminder1 = 7;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'before_due_date';
        $settings->num_days_reminder2 = 1;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_due_date';
        $settings->num_days_reminder3 = 1;

        $this->company->settings = $settings;
        $this->invoice->service()->markSent();
        $this->invoice->service()->setReminder($settings)->save();

        $this->assertEquals(Carbon::parse($this->invoice->next_send_date)->format('Y-m-d'), Carbon::now()->addDays(7)->format('Y-m-d'));

    }

    public function testReminderHitsScenarioH1()
    {
        $this->invoice->date = now()->format('Y-m-d');
        $this->invoice->due_date = Carbon::now()->addDays(30)->format('Y-m-d');

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'before_due_date';
        $settings->num_days_reminder1 = 2;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'after_due_date';
        $settings->num_days_reminder2 = 14;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_due_date';
        $settings->num_days_reminder3 = 30;

        $this->company->settings = $settings;
        $this->invoice->service()->markSent();
        $this->invoice->service()->setReminder($settings)->save();

        $this->assertEquals(Carbon::parse($this->invoice->next_send_date)->format('Y-m-d'), Carbon::now()->addDays(30)->subDays(2)->format('Y-m-d'));

    }

    /* Cant set a reminder in the past so need to skip reminder 2 and go straigh to reminder 3*/
    public function testReminderNextSendRecalculation()
    {
        $this->invoice->date = now()->subDays(2)->format('Y-m-d');
        $this->invoice->due_date = now()->addDays(30)->format('Y-m-d');
        $this->invoice->reminder1_sent = now()->subDays(1)->format('Y-m-d');
        $this->invoice->last_sent_date = now()->subDays(1)->format('Y-m-d');
        $this->invoice->next_send_date = now()->subDays(1)->format('Y-m-d');
        $this->invoice->reminder2_sent = null;

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->num_days_reminder1 = 1;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'after_invoice_date';
        $settings->num_days_reminder2 = 2;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_invoice_date';
        $settings->num_days_reminder3 = 3;

        $this->company->settings = $settings;
        $this->invoice->service()->markSent();
        $this->invoice->service()->setReminder($settings)->save();

        $this->invoice->fresh();

        $this->assertEquals(Carbon::parse($this->invoice->next_send_date)->format('Y-m-d'), now()->addDay()->format('Y-m-d'));
    }

    public function testReminder3NextSendRecalculation()
    {
        $this->invoice->date = now()->subDays(3)->format('Y-m-d');
        $this->invoice->due_date = Carbon::now()->addDays(30)->format('Y-m-d');
        $this->invoice->reminder1_sent = now()->subDays(2)->format('Y-m-d');
        $this->invoice->reminder2_sent = now()->subDays(1)->format('Y-m-d');

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->num_days_reminder1 = 1;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'after_invoice_date';
        $settings->num_days_reminder2 = 2;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_invoice_date';
        $settings->num_days_reminder3 = 3;

        $this->company->settings = $settings;
        $this->invoice->service()->markSent();
        $this->invoice->service()->setReminder($settings)->save();

        $this->invoice->fresh();

        $this->assertEquals(Carbon::parse($this->invoice->next_send_date)->format('Y-m-d'), now()->format('Y-m-d'));
    }

    public function testReminderIsSet()
    {
        $this->invoice->next_send_date = null;
        $this->invoice->date = now()->format('Y-m-d');
        $this->invoice->due_date = Carbon::now()->addDays(30)->format('Y-m-d');
        $this->invoice->save();

        $settings = $this->company->settings;
        $settings->enable_reminder1 = true;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->num_days_reminder1 = 7;
        $settings->enable_reminder2 = true;
        $settings->schedule_reminder2 = 'before_due_date';
        $settings->num_days_reminder2 = 1;
        $settings->enable_reminder3 = true;
        $settings->schedule_reminder3 = 'after_due_date';
        $settings->num_days_reminder3 = 1;

        $this->company->settings = $settings;
        $this->invoice = $this->invoice->service()->markSent()->save();
        $this->invoice->service()->setReminder($settings)->save();

        $this->assertNotNull($this->invoice->next_send_date);
    }

    /**
     * Scenario: Chicago timezone (ID 14, UTC-6 CST / UTC-5 CDT)
     * Invoice Date: 2025-12-26
     * Due Date: 2028-12-25
     * Reminder1: 91 days after invoice date  => 2026-03-27
     * Reminder2: 183 days after invoice date => 2026-06-27
     * Reminder3: 366 days after invoice date => 2026-12-27
     *
     * Tests that reminder1 fires on the correct date and is not missed.
     */
    public function testReminderChicagoTimezone91DaysAfterInvoiceDate(): void
    {
        // Ensure server is running in UTC (as production does)
        $this->assertEquals('UTC', config('app.timezone'));
        $this->assertContains(date_default_timezone_get(), ['UTC', 'GMT']);

        $settings = CompanySettings::defaults();
        $settings->timezone_id = '14'; // America/Chicago
        $settings->entity_send_time = 1; // 1am Chicago time
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->enable_reminder2 = true;
        $settings->enable_reminder3 = true;
        $settings->enable_reminder_endless = false;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->schedule_reminder2 = 'after_invoice_date';
        $settings->schedule_reminder3 = 'after_invoice_date';
        $settings->num_days_reminder1 = 91;
        $settings->num_days_reminder2 = 183;
        $settings->num_days_reminder3 = 366;
        $settings->endless_reminder_frequency_id = '0';
        $settings->late_fee_amount1 = 25;
        $settings->late_fee_amount2 = 0;
        $settings->late_fee_amount3 = 0;
        $settings->late_fee_percent1 = 0;
        $settings->late_fee_percent2 = 0;
        $settings->late_fee_percent3 = 0;

        $this->buildData($settings);

        // Invoice created 2025-12-26 10:00 UTC (CST winter, UTC-6)
        $this->travelTo(Carbon::parse('2025-12-26 10:00:00'));
        $this->assertContains(now()->timezoneName, ['UTC', 'GMT']);

        $line_item = new InvoiceItem();
        $line_item->quantity = 1;
        $line_item->cost = 100;
        $line_item->product_key = 'Test';
        $line_item->notes = 'Test service';

        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => 100,
            'balance' => 100,
            'date' => '2025-12-26',
            'number' => 'REMINDER-CHICAGO-91',
            'due_date' => '2028-12-25',
            'status_id' => Invoice::STATUS_SENT,
            'last_sent_date' => '2025-12-26',
            'line_items' => [$line_item],
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
            'discount' => 0,
        ]);

        $initial_line_item_count = count($invoice->line_items);

        // Set the reminder — this calculates next_send_date using timezone_offset()
        // At this point (2025-12-26), Chicago is in CST (UTC-6)
        // timezone_offset() = -(-21600) + (1 * 3600) = 21600 + 3600 = 25200 seconds
        // next_send_date = 2026-03-27 00:00:00 + 25200 = 2026-03-27 07:00:00 UTC
        // 1am Chicago CST = 07:00 UTC, but on 2026-03-27 Chicago is CDT so true 1am = 06:00 UTC
        $invoice->service()->setReminder($settings)->save();
        $invoice = $invoice->fresh();

        $this->assertNotNull($invoice->next_send_date);
        $this->assertEquals('2026-03-27', Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        // Verify the stored next_send_date UTC hour
        // Offset calculated during CST (UTC-6): 1am + 6h = 07:00 UTC
        // True 1am CDT (UTC-5) = 06:00 UTC — DST drift of 1 hour
        $next_send_utc_hour = (int) Carbon::parse($invoice->next_send_date)->format('H');
        $this->assertGreaterThanOrEqual(6, $next_send_utc_hour, 'next_send_date should be >= 06:00 UTC (1am CDT)');
        $this->assertLessThanOrEqual(7, $next_send_utc_hour, 'next_send_date should be <= 07:00 UTC (1am CST offset)');

        // Travel to 2026-03-27 00:00 UTC — start of the target day
        // DST started March 8 2026, so Chicago is now CDT (UTC-5)
        // At 00:00 UTC it's 7pm CDT on March 26 — too early for the reminder
        $this->travelTo(Carbon::parse('2026-03-27 00:00:00'));
        $this->assertContains(now()->timezoneName, ['UTC', 'GMT']);

        $balance_before_reminder = $invoice->balance;

        $reminder1_fired = false;
        $hours_checked = 0;
        $fired_at_utc_hour = null;

        do {
            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();
            $reminder1_fired = (bool) $invoice->reminder1_sent;
            if ($reminder1_fired) {
                $fired_at_utc_hour = (int) now()->format('H');
            }
            $hours_checked++;
        } while (!$reminder1_fired && $hours_checked < 24);

        // Reminder1 MUST have fired within 24 hours of the target date
        $this->assertTrue($reminder1_fired, "Reminder1 should have fired on 2026-03-27 but did not fire within 24 hourly cron runs");
        $this->assertNotNull($invoice->reminder1_sent);
        $this->assertEquals('2026-03-27', Carbon::parse($invoice->reminder_last_sent)->format('Y-m-d'));

        // Verify the reminder fired at the expected UTC hour
        // entity_send_time=1 (1am Chicago). On 2026-03-27 (CDT, UTC-5), 1am CDT = 06:00 UTC
        // But offset was calculated during CST (UTC-6), so it fires at 07:00 UTC (2am CDT)
        $this->assertNotNull($fired_at_utc_hour);
        $this->assertGreaterThanOrEqual(6, $fired_at_utc_hour, 'Should fire no earlier than 06:00 UTC (1am CDT)');
        $this->assertLessThanOrEqual(8, $fired_at_utc_hour, 'Should fire no later than 08:00 UTC');

        // Late fee must have been added to the invoice as a line item
        $this->assertCount($initial_line_item_count + 1, $invoice->line_items, 'Late fee line item should have been added');

        $late_fee_item = collect($invoice->line_items)->firstWhere('type_id', '5');
        $this->assertNotNull($late_fee_item, 'A late fee line item (type_id=5) must exist');
        $this->assertEquals(25, $late_fee_item->cost, 'Late fee amount should be $25');

        // Invoice balance should have increased by exactly the late fee amount
        $this->assertEquals($balance_before_reminder + 25, $invoice->balance, 'Balance should have increased by $25 late fee');

        // next_send_date should now point to reminder2 (2026-06-27)
        $this->assertNotNull($invoice->next_send_date);
        $this->assertEquals('2026-06-27', Carbon::parse($invoice->next_send_date)->format('Y-m-d'));
    }

    /**
     * Same scenario as above, but tests whether recalculating the reminder
     * AFTER the reminder date has passed (but before the cron fires) causes
     * the reminder to be permanently missed.
     *
     * If something triggers setReminder() after the next_send_date has elapsed
     * (e.g. invoice update, payment, partial payment), the ->gt(now()) check
     * in UpdateReminder would skip the past-due reminder date.
     */
    public function testReminderMissedWhenRecalculatedAfterDueDate(): void
    {
        // Ensure server is running in UTC (as production does)
        $this->assertEquals('UTC', config('app.timezone'));
        $this->assertContains(date_default_timezone_get(), ['UTC', 'GMT']);

        $settings = CompanySettings::defaults();
        $settings->timezone_id = '14'; // America/Chicago
        $settings->entity_send_time = 1; // 1am Chicago time
        $settings->send_reminders = true;
        $settings->enable_reminder1 = true;
        $settings->enable_reminder2 = true;
        $settings->enable_reminder3 = true;
        $settings->enable_reminder_endless = false;
        $settings->schedule_reminder1 = 'after_invoice_date';
        $settings->schedule_reminder2 = 'after_invoice_date';
        $settings->schedule_reminder3 = 'after_invoice_date';
        $settings->num_days_reminder1 = 91;
        $settings->num_days_reminder2 = 183;
        $settings->num_days_reminder3 = 366;
        $settings->endless_reminder_frequency_id = '0';
        $settings->late_fee_amount1 = 25;
        $settings->late_fee_amount2 = 0;
        $settings->late_fee_amount3 = 0;
        $settings->late_fee_percent1 = 0;
        $settings->late_fee_percent2 = 0;
        $settings->late_fee_percent3 = 0;

        $this->buildData($settings);

        // Invoice created 2025-12-26 10:00 UTC (CST winter, UTC-6)
        $this->travelTo(Carbon::parse('2025-12-26 10:00:00'));
        $this->assertContains(now()->timezoneName, ['UTC', 'GMT']);

        $line_item = new InvoiceItem();
        $line_item->quantity = 1;
        $line_item->cost = 100;
        $line_item->product_key = 'Test';
        $line_item->notes = 'Test service';

        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => 100,
            'balance' => 100,
            'date' => '2025-12-26',
            'number' => 'REMINDER-MISSED-91',
            'due_date' => '2028-12-25',
            'status_id' => Invoice::STATUS_SENT,
            'last_sent_date' => '2025-12-26',
            'line_items' => [$line_item],
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
            'discount' => 0,
        ]);

        $initial_line_item_count = count($invoice->line_items);

        $invoice->service()->setReminder($settings)->save();
        $invoice = $invoice->fresh();

        $this->assertNotNull($invoice->next_send_date);
        $this->assertEquals('2026-03-27', Carbon::parse($invoice->next_send_date)->format('Y-m-d'));

        // Travel PAST the reminder1 date on the UTC server — 2026-03-28 10:00 UTC
        // In Chicago this is 2026-03-28 05:00 CDT (DST active since March 8)
        $this->travelTo(Carbon::parse('2026-03-28 10:00:00'));
        $this->assertContains(now()->timezoneName, ['UTC', 'GMT']);

        // Simulate something triggering a recalculation (e.g. invoice update)
        // The reminder date is now in the past from the UTC server's perspective
        $invoice->service()->setReminder($settings)->save();
        $invoice = $invoice->fresh();

        // reminder1_sent is still null — it was never sent
        $this->assertNull($invoice->reminder1_sent, 'Reminder1 has not been sent yet');

        // No late fee should have been added yet — reminder hasn't actually fired
        $this->assertCount($initial_line_item_count, $invoice->line_items, 'No late fee should exist before reminder fires');
        $this->assertEquals(100, $invoice->balance, 'Balance should be unchanged — no late fee applied');

        // CONFIRMED BUG: next_send_date jumps to reminder2 (2026-06-27) because
        // UpdateReminder::run() uses ->gt(now()) which skips past-due reminder dates.
        // Reminder1 is skipped in the schedule even though reminder1_sent is null.
        $this->assertNotNull($invoice->next_send_date, 'next_send_date should not be null');
        $this->assertEquals(
            '2026-06-27',
            Carbon::parse($invoice->next_send_date)->format('Y-m-d'),
            'next_send_date jumped to reminder2 — reminder1 date was discarded because it is in the past'
        );

        // When the cron fires on 2026-06-27 (UTC server), calculateTemplate() returns
        // 'reminder1' (since reminder1_sent is null and inReminderWindow uses <=).
        // Reminder1 fires 3 months late, and reminder2 gets cascaded further out.
        $this->travelTo(Carbon::parse('2026-06-27 00:00:00'));
        $this->assertContains(now()->timezoneName, ['UTC', 'GMT']);

        // Capture balance before the late reminder fires
        $balance_before_late_reminder = $invoice->balance;

        $reminder1_fired = false;
        $hours_checked = 0;

        do {
            $this->travelTo(now()->addHour());
            (new ReminderJob())->handle();
            $invoice = $invoice->fresh();
            $reminder1_fired = (bool) $invoice->reminder1_sent;
            $hours_checked++;
        } while (!$reminder1_fired && $hours_checked < 24);

        // Reminder1 fires 3 months late — on 2026-06-27 instead of 2026-03-27
        $this->assertTrue($reminder1_fired, 'Reminder1 eventually fires but on the wrong date');
        $this->assertEquals(
            '2026-06-27',
            Carbon::parse($invoice->reminder_last_sent)->format('Y-m-d'),
            'Reminder1 fired on 2026-06-27 (3 months late)'
        );

        // Late fee MUST have been added — proves the reminder actually processed, not just updated the column
        $late_fee_item = collect($invoice->line_items)->firstWhere('type_id', '5');
        $this->assertNotNull($late_fee_item, 'Late fee line item (type_id=5) must exist — proves reminder actually sent');
        $this->assertEquals(25, $late_fee_item->cost, 'Late fee should be $25');
        $this->assertEquals($balance_before_late_reminder + 25, $invoice->balance, 'Balance should have increased by $25 late fee');

        // And now reminder2 is pushed to reminder3's slot
        $this->assertNull($invoice->reminder2_sent, 'Reminder2 has not fired — it was displaced by late reminder1');
    }
}
