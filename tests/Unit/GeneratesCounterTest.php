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

namespace Tests\Unit;

use Tests\TestCase;
use App\Models\Quote;
use App\Models\Task;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Timezone;
use App\Models\Vendor;
use Tests\MockAccountData;
use App\Models\GroupSetting;
use App\Models\PurchaseOrder;
use App\Models\RecurringExpense;
use App\Factory\ClientFactory;
use App\Factory\ExpenseFactory;
use App\Factory\ProjectFactory;
use App\Factory\PurchaseOrderFactory;
use App\Factory\RecurringExpenseFactory;
use App\Factory\TaskFactory;
use App\Factory\VendorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Utils\Traits\MakesHash;
use App\Models\RecurringInvoice;
use App\DataMapper\ClientSettings;
use App\DataMapper\CompanySettings;
use App\Utils\Traits\GeneratesCounter;
use App\Repositories\InvoiceRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Session;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 *
 *   App\Utils\Traits\GeneratesCounter
 */
class GeneratesCounterTest extends TestCase
{
    use GeneratesCounter;
    use DatabaseTransactions;
    use MakesHash;
    use MockAccountData;
    protected function setUp(): void
    {
        parent::setUp();

        Session::start();
        Model::reguard();

        $this->makeTestData();
    }

    private function resetCompany(string $pattern = '{$client_id_number}/{$year}-{$client_counter}'): Company
    {
        $settings = CompanySettings::defaults();
        $settings->reset_counter_frequency_id = '10';
        $settings->reset_counter_date = '2026-01-01';
        $settings->invoice_number_pattern = $pattern;
        $settings->invoice_number_counter = 25;

        return Company::factory()->create([
            'account_id' => $this->account->id,
            'settings' => $settings,
        ]);
    }

    private function resetGroup(Company $company, array $settings): GroupSetting
    {
        $group = new GroupSetting();
        $group->name = 'Counter group';
        $group->company_id = $company->id;
        $group->settings = (object) $settings;
        $group->save();

        return $group;
    }

    private function resetClient(Company $company, string $id, ?GroupSetting $group = null, array $settings = []): Client
    {
        return Client::factory()->create([
            'company_id' => $company->id,
            'user_id' => $this->user->id,
            'id_number' => $id,
            'group_settings_id' => $group?->id,
            'settings' => (object) ($settings + (array) ClientSettings::defaults()),
        ]);
    }

    public function testCompanyResetRestartsEachClientOnce(): void
    {
        $company = $this->resetCompany();
        $a = $this->resetClient($company, 'A');
        $b = $this->resetClient($company, 'B');

        $this->travelTo('2025-02-01');
        $this->assertSame('A/2025-0001', $this->getNextInvoiceNumber($a->fresh(), null));
        $this->assertSame('A/2025-0002', $this->getNextInvoiceNumber($a->fresh(), null));
        $this->assertSame('B/2025-0001', $this->getNextInvoiceNumber($b->fresh(), null));

        $this->travelTo('2026-02-01');
        $this->assertSame('A/2026-0001', $this->getNextInvoiceNumber($a->fresh(), null));
        $this->assertSame('B/2026-0001', $this->getNextInvoiceNumber($b->fresh(), null));
        $this->assertSame('A/2026-0002', $this->getNextInvoiceNumber($a->fresh(), null));
        $this->assertSame('2027-01-01', $company->fresh()->settings->reset_counter_date);
    }

    public static function resetScopeProvider(): iterable
    {
        foreach (['company', 'group', 'client'] as $schedule) {
            foreach (['company' => 'counter', 'group' => 'group_counter', 'client' => 'client_counter', 'alias' => 'clientCounter'] as $scope => $token) {
                yield "$schedule schedule, $token" => [$schedule, $scope === 'alias' ? 'client' : $scope, $token];
            }
        }
    }

    #[DataProvider('resetScopeProvider')]
    public function testResetScheduleAndCounterScopes(string $schedule, string $scope, string $token): void
    {
        $this->travelTo('2026-02-01');
        $company = $this->resetCompany('{$year}-{$' . $token . '}');
        $annual = ['reset_counter_frequency_id' => '10', 'reset_counter_date' => '2026-01-01'];
        $counters = ['invoice_number_counter' => 25];
        $group = $this->resetGroup($company, $counters + ($schedule === 'group' ? $annual : []));
        $client = $this->resetClient($company, 'A', $group, $counters + ($schedule === 'client' ? $annual : []));
        $sibling = $this->resetClient($company, 'B', $group, $counters);
        $outside = $this->resetClient($company, 'C', null, $counters);

        $affected = match ($schedule) {
            'company' => ['company', 'group', 'client'],
            'group' => ['group', 'client'],
            'client' => ['client'],
        };
        $first = in_array($scope, $affected, true) ? 1 : 25;
        foreach ([$first, $first + 1] as $number) {
            $this->assertSame(sprintf('2026-%04d', $number), $this->getNextInvoiceNumber($client->fresh(), null));
        }

        foreach (compact('company', 'group', 'client') as $name => $model) {
            $settings = $model->fresh()->settings;
            $expected = in_array($name, $affected, true) ? 1 : 25;
            $this->assertEquals($expected + ($name === $scope ? 2 : 0), $settings->invoice_number_counter, $name);
            $date = $name === $schedule ? '2027-01-01' : ($name === 'company' ? '2026-01-01' : null);
            $this->assertSame($date, $settings->reset_counter_date ?? null, $name);
        }

        $this->assertEquals($schedule === 'client' ? 25 : 1, $sibling->fresh()->settings->invoice_number_counter);
        $this->assertEquals($schedule === 'company' ? 1 : 25, $outside->fresh()->settings->invoice_number_counter);
    }

    #[DataProvider('companyScopedEntityProvider')]
    public function testCompanyNumberFirstResetsInheritedCounters(string $entity, string $factory, string $patternKey): void
    {
        $this->travelTo('2026-02-01');
        $company = $this->resetCompany();
        $group = $this->resetGroup($company, ['invoice_number_counter' => 10]);
        $client = $this->resetClient($company, 'A', $group, ['invoice_number_counter' => 20]);

        $this->nextCompanyEntityNumber($entity, $factory::create($company->id, $this->user->id));

        $this->assertSame('2027-01-01', $company->fresh()->settings->reset_counter_date);
        $this->assertEquals(1, $group->fresh()->settings->invoice_number_counter);
        $this->assertEquals(1, $client->fresh()->settings->invoice_number_counter);
        $this->assertSame('A/2026-0001', $this->getNextInvoiceNumber($client->fresh(), null));
    }

    public function testInheritedResetRespectsOverridesAndOnlyChangesExistingCounters(): void
    {
        $this->travelTo('2026-02-01');
        $company = $this->resetCompany();
        $counters = array_fill_keys([
            'invoice_number_counter', 'quote_number_counter', 'credit_number_counter',
            'payment_number_counter', 'project_number_counter', 'recurring_invoice_number_counter',
            'recurring_quote_number_counter',
        ], 15);
        $settings = $counters + ['client_number_counter' => 8, 'payment_terms' => '30'];
        $schedules = [
            'inherited' => [],
            'disabled' => ['reset_counter_frequency_id' => '0'],
            'independent' => ['reset_counter_frequency_id' => '5', 'reset_counter_date' => '2026-03-01'],
        ];
        $cases = [];
        foreach (['ungrouped' => []] + $schedules as $name => $override) {
            $group = $name === 'ungrouped' ? null : $this->resetGroup($company, $settings + $override);
            if ($group) {
                $cases[] = [$group, !$override];
            }
            foreach ($schedules as $type => $local) {
                $client = $this->resetClient($company, "$name-$type", $group, $settings + $local);
                $cases[] = [$client, !$override && !$local];
            }
        }

        $archived = $this->resetClient($company, 'archived', null, $settings);
        $archived->deleteQuietly();
        $cases[] = [$archived, true];
        $other = $this->resetCompany();
        $otherGroup = $this->resetGroup($other, $settings);
        $cases[] = [$otherGroup, false];
        $cases[] = [$this->resetClient($other, 'other', $otherGroup, $settings), false];
        $unused = $this->resetClient($company, 'unused');
        $before = $unused->fresh()->settings;

        $this->getNextInvoiceNumber($this->resetClient($company, 'A'), null);

        $this->assertEquals($before, $unused->fresh()->settings);
        foreach ($cases as [$model, $inherits]) {
            $expected = clone $model->settings;
            if ($inherits) {
                foreach ($counters as $key => $value) {
                    $expected->{$key} = 1;
                }
            }
            $this->assertEquals($expected, $model->fresh()->settings, $model->getTable() . ' ' . $model->id);
        }
    }

    public function testGroupResetSkipsClientsWithIndependentOrDisabledSchedules(): void
    {
        $this->travelTo('2026-02-01');
        $company = $this->resetCompany();
        $group = $this->resetGroup($company, [
            'reset_counter_frequency_id' => '10',
            'reset_counter_date' => '2026-01-01',
        ]);
        $counters = ['invoice_number_counter' => 12];
        $inherits = $this->resetClient($company, 'A', $group, $counters);
        $disabled = $this->resetClient($company, 'B', $group, $counters + ['reset_counter_frequency_id' => '0']);
        $independent = $this->resetClient($company, 'C', $group, $counters + [
            'reset_counter_frequency_id' => '10',
            'reset_counter_date' => '2026-03-01',
        ]);

        $this->assertSame('A/2026-0001', $this->getNextInvoiceNumber($inherits->fresh(), null));
        $this->assertSame('B/2026-0012', $this->getNextInvoiceNumber($disabled->fresh(), null));
        $this->assertSame('C/2026-0012', $this->getNextInvoiceNumber($independent->fresh(), null));

        $this->travelTo('2026-03-15');
        $this->assertSame('C/2026-0001', $this->getNextInvoiceNumber($independent->fresh(), null));
        $this->assertSame('A/2026-0002', $this->getNextInvoiceNumber($inherits->fresh(), null));
        $this->assertSame('B/2026-0013', $this->getNextInvoiceNumber($disabled->fresh(), null));
        $this->assertSame('2027-01-01', $group->fresh()->settings->reset_counter_date);
        $this->assertSame('2026-01-01', $company->fresh()->settings->reset_counter_date);
    }

    public function testResetCounterFromClientCounter()
    {

        $settings = CompanySettings::defaults();

        $settings->reset_counter_date = "2026-01-01";
        $settings->reset_counter_frequency_id = "10";
        $settings->invoice_number_pattern = '{$client_id_number}/{$year}-{$client_counter}';

        $company = Company::factory()->create([
            'account_id' => $this->account->id,
        ]);

        $client = Client::factory()->create([
            'company_id' => $company->id,
            'user_id' => $this->user->id,
            'id_number' => 'IDNUMBER',
            'settings' => $settings,
        ]);

        $this->assertEquals("10", $client->getSetting('reset_counter_frequency_id'));
        $this->assertEquals("2026-01-01", $client->getSetting('reset_counter_date'));

        $invoice = Invoice::factory()->create([
            'client_id' => $client->id,
            'company_id' => $company->id,
            'user_id' => $this->user->id,
        ]);

        $this->travelTo('2025-02-01');

        $invoice->number = null;
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->save();
        $invoice->calc()->getInvoice();

        $this->travelTo('2025-02-01');

        $invoice->number = null;
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->save();

        $invoice = $invoice->service()->markSent()->save();

        $this->assertNotNull($invoice->number);

        $this->assertEquals("IDNUMBER/2025-0001", $invoice->number);

        $this->travelTo('2026-02-01');

        $invoice = Invoice::factory()->create([
                    'client_id' => $client->id,
                    'company_id' => $company->id,
                    'user_id' => $this->user->id,
                ]);

        $invoice->number = null;
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->save();

        $invoice->calc()->getInvoice();

        $invoice = $invoice->service()->markSent()->save();

        $this->assertEquals("IDNUMBER/2026-0001", $invoice->number);


    }

    public function testAnnualCounterResetLogic()
    {
        $settings = CompanySettings::defaults();

        $settings->reset_counter_date = "2026-01-01";
        $settings->reset_counter_frequency_id = "10";
        $settings->invoice_number_pattern = '{$year}-{$counter}';

        $company = Company::factory()->create([
            'account_id' => $this->account->id,
            'settings' => $settings,
        ]);

        $client = Client::factory()->create([
            'company_id' => $company->id,
            'user_id' => $this->user->id,
        ]);

        $this->assertEquals("10", $client->getSetting('reset_counter_frequency_id'));
        $this->assertEquals("2026-01-01", $client->getSetting('reset_counter_date'));

        $invoice = Invoice::factory()->create([
            'client_id' => $client->id,
            'company_id' => $company->id,
            'user_id' => $this->user->id,
        ]);

        $this->travelTo('2025-02-01');

        $invoice->number = null;
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->save();

        $invoice->calc()->getInvoice();

        $invoice = $invoice->service()->markSent()->save();

        $this->assertNotNull($invoice->number);

        $this->assertEquals("2025-0001", $invoice->number);

        $this->travelTo('2026-02-01');

        $invoice = Invoice::factory()->create([
                    'client_id' => $client->id,
                    'company_id' => $company->id,
                    'user_id' => $this->user->id,
                ]);

        $invoice->number = null;
        $invoice->status_id = Invoice::STATUS_DRAFT;
        $invoice->save();

        $invoice->calc()->getInvoice();

        $invoice = $invoice->service()->markSent()->save();

        $this->assertEquals("2026-0001", $invoice->number);

    }

    public function testResetCounterGroup()
    {
        $timezone = Timezone::find(1);

        $date_formatted = now($timezone->name)->format('Ymd');

        $gs = new GroupSetting();
        $gs->name = 'Test';
        $gs->company_id = $this->client->company_id;
        $gs->settings = ClientSettings::buildClientSettings($this->company->settings, $this->client->settings);
        $gs->save();

        $this->client->group_settings_id = $gs->id;
        $this->client->save();

        $settings = $gs->settings;
        // $settings = $this->client->settings;
        $settings->invoice_number_pattern = '{$date:Ymd}-{$group_counter}';
        $settings->timezone_id = 1;
        $gs->settings = $settings;
        $gs->save();

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0002', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0003', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0004', $invoice_number);

        $settings->reset_counter_date = now($timezone->name)->format('Y-m-d');
        $settings->reset_counter_frequency_id = RecurringInvoice::FREQUENCY_DAILY;
        $gs->settings = $settings;
        $gs->save();

        $this->travel(5)->days();
        $date_formatted = now($timezone->name)->format('Ymd');

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);

        $this->invoice->number = $invoice_number;
        $this->invoice->save();

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0002', $invoice_number);

        $settings->reset_counter_date = now($timezone->name)->format('Y-m-d');
        $settings->reset_counter_frequency_id = RecurringInvoice::FREQUENCY_DAILY;
        $gs->settings = $settings;
        $gs->save();

        $this->travel(5)->days();
        $date_formatted = now($timezone->name)->format('Ymd');

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);

        $this->travelBack();
    }


    public function testResetCounterClient()
    {
        $timezone = Timezone::find(1);

        $date_formatted = now($timezone->name)->format('Ymd');

        $settings = $this->client->settings;
        $settings->invoice_number_pattern = '{$date:Ymd}-{$client_counter}';
        $settings->timezone_id = 1;
        $this->client->settings = $settings;
        $this->client->save();

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0002', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0003', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0004', $invoice_number);

        $settings->reset_counter_date = now($timezone->name)->format('Y-m-d');
        $settings->reset_counter_frequency_id = RecurringInvoice::FREQUENCY_DAILY;
        $this->client->settings = $settings;
        $this->client->save();

        $this->travel(5)->days();
        $date_formatted = now($timezone->name)->format('Ymd');

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);

        $this->invoice->number = $invoice_number;
        $this->invoice->save();

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0002', $invoice_number);

        $settings->reset_counter_date = now($timezone->name)->format('Y-m-d');
        $settings->reset_counter_frequency_id = RecurringInvoice::FREQUENCY_DAILY;
        $this->client->settings = $settings;
        $this->client->save();

        $this->travel(5)->days();
        $date_formatted = now($timezone->name)->format('Ymd');

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);

        $this->travelBack();
    }

    public function testResetCounter()
    {
        $timezone = Timezone::find(1);

        $date_formatted = now($timezone->name)->format('Ymd');

        $settings = $this->company->settings;
        $settings->invoice_number_pattern = '{$date:Ymd}-{$counter}';
        $settings->timezone_id = 1;
        $this->company->settings = $settings;
        $this->company->save();

        $this->client->settings = $settings;
        $this->client->save();

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0002', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0003', $invoice_number);
        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0004', $invoice_number);

        $settings->reset_counter_date = now($timezone->name)->format('Y-m-d');
        $settings->reset_counter_frequency_id = RecurringInvoice::FREQUENCY_DAILY;
        $this->company->settings = $settings;
        $this->company->save();

        // $this->client->settings = $settings;
        // $this->client->save();

        $this->travel(5)->days();
        $date_formatted = now($timezone->name)->format('Ymd');

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);

        $this->invoice->number = $invoice_number;
        $this->invoice->save();

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0002', $invoice_number);

        $settings->reset_counter_date = now($timezone->name)->format('Y-m-d');
        $settings->reset_counter_frequency_id = RecurringInvoice::FREQUENCY_DAILY;
        $this->company->settings = $settings;
        $this->company->save();

        $this->travel(5)->days();
        $date_formatted = now($timezone->name)->format('Ymd');

        $invoice_number = $this->getNextInvoiceNumber($this->client->fresh(), $this->invoice->fresh());
        $this->assertEquals($date_formatted.'-0001', $invoice_number);

        $this->travelBack();
    }

    public function testHasSharedCounter()
    {
        $this->assertFalse($this->hasSharedCounter($this->client, ));
    }

    public function testHasTrueSharedCounter()
    {
        $settings = $this->client->getMergedSettings();
        $settings->invoice_number_counter = 1;
        $settings->invoice_number_pattern = '{$year}-{$counter}';
        $settings->shared_invoice_quote_counter = 1;
        $this->company->settings = $settings;

        $this->company->save();

        $this->client->settings = $settings;
        $this->client->save();

        $gs = $this->client->group_settings;
        $gs->settings = $settings;
        $gs->save();

        $this->assertTrue($this->hasSharedCounter($this->client));
    }

    public function testNoCounterBeingSpecifiedInCounterStringStub()
    {
        $settings = $this->client->company->settings;
        $settings->invoice_number_counter = 1;
        $settings->invoice_number_pattern = 'test-{$counter}';
        $settings->shared_invoice_quote_counter = 1;
        $this->client->company->settings = $settings;
        $this->client->company->save();

        $this->client->settings = $settings;
        $this->client->save();
        $this->client->fresh();

        $invoice_number = $this->getNextInvoiceNumber($this->client, $this->invoice);

        $this->assertEquals('test-0001', $invoice_number);
    }

    public function testNoCounterBeingSpecifiedInCounterStringWithFix()
    {
        $settings = $this->client->company->settings;
        $settings->invoice_number_counter = 100;
        $settings->invoice_number_pattern = 'test-';
        $settings->shared_invoice_quote_counter = 100;
        $this->client->company->settings = $settings;
        $this->client->company->save();

        $this->client->settings = $settings;
        $this->client->save();
        $this->client->fresh();

        $invoice_number = $this->getNextInvoiceNumber($this->client, $this->invoice);

        $this->assertEquals('test-0100', $invoice_number);
    }

    public function testInvoiceNumberValue()
    {

        $invoice = $this->invoice->fresh();
        $invoice->load('client','company');

        $company = $invoice->company->fresh();
        $settings = $company->settings;
        $settings->invoice_number_counter = 3;
        $company->settings = $settings;
        $company->save();
        $invoice->load('client','company');

        $this->assertEquals('0002', $invoice->number);

        $invoice_number = $this->getNextInvoiceNumber($invoice->client, $invoice->fresh());
        $this->assertEquals(3, $invoice->company->settings->invoice_number_counter);
        $this->assertEquals($invoice_number, '0003');

        $invoice_number = $this->getNextInvoiceNumber($this->client->refresh(), $this->invoice->refresh());

        $this->assertEquals($invoice_number, '0004');
    }

    public function testQuoteNumberValue()
    {
        $quote = Quote::factory()->create([
            'user_id' => $this->client->user_id,
            'company_id' => $this->client->company_id,
            'client_id' => $this->client->id,
        ]);

        $quote_number = $this->getNextQuoteNumber($this->client->fresh(), $quote);

        $this->assertEquals($quote_number, 0002);
    }

    public function testInvoiceNumberPattern()
    {
        $settings = $this->client->company->settings;
        $settings->invoice_number_counter = 1;
        $settings->invoice_number_pattern = '{$year}-{$counter}';
        $settings->timezone_id = '31';

        $this->client->company->settings = $settings;
        $this->client->company->save();

        $this->client->settings = $settings;
        $this->client->save();
        $this->client->fresh();

        $invoice_number = $this->getNextInvoiceNumber($this->client, $this->invoice);
        $invoice_number2 = $this->getNextInvoiceNumber($this->client, $this->invoice);

        $this->assertEquals($invoice_number, date('Y').'-0001');
        $this->assertEquals($invoice_number2, date('Y').'-0002');
        $this->assertEquals($this->client->company->settings->invoice_number_counter, 3);
    }

    public function testQuoteNumberPattern()
    {
        $settings = $this->client->company->settings;
        $settings->quote_number_counter = 1;
        $settings->quote_number_pattern = '{$year}-{$counter}';
        $settings->timezone_id = '31';

        $this->client->company->settings = $settings;
        $this->client->company->save();

        $this->client->settings = $settings;
        $this->client->save();
        $this->client->fresh();

        $quote = Quote::factory()->create([
            'user_id' => $this->client->user_id,
            'company_id' => $this->client->company_id,
            'client_id' => $this->client->id,
        ]);

        $quote_number = $this->getNextQuoteNumber($this->client, $quote);
        $quote_number2 = $this->getNextQuoteNumber($this->client, $quote);

        $this->assertEquals($quote_number, date('Y').'-0001');
        $this->assertEquals($quote_number2, date('Y').'-0002');
        $this->assertEquals($this->client->company->settings->quote_number_counter, 3);
    }

    public function testQuoteNumberPatternWithSharedCounter()
    {
        $settings = $this->client->company->settings;
        $settings->quote_number_counter = 100;
        $settings->invoice_number_counter = 1000;
        $settings->quote_number_pattern = '{$year}-{$counter}';
        $settings->shared_invoice_quote_counter = true;

        $settings->timezone_id = '31';

        $this->client->company->settings = $settings;
        $this->client->company->save();

        $gs = $this->client->group_settings;
        $gs->settings = $settings;
        $gs->save();

        $quote = Quote::factory()->create([
            'user_id' => $this->client->user_id,
            'company_id' => $this->client->company_id,
            'client_id' => $this->client->id,
        ]);

        $quote_number = $this->getNextQuoteNumber($this->client, $quote);
        $quote_number2 = $this->getNextQuoteNumber($this->client, $quote);

        $this->assertEquals($quote_number, date('Y').'-1000');
        $this->assertEquals($quote_number2, date('Y').'-1001');
        $this->assertEquals($this->client->company->settings->quote_number_counter, 100);
    }

    public function testInvoiceClientNumberPattern()
    {
        $settings = $this->company->settings;
        $settings->client_number_pattern = '{$year}-{$client_counter}';
        $settings->client_number_counter = 10;

        $settings->timezone_id = '31';

        $this->company->settings = $settings;
        $this->company->save();

        $settings = $this->client->settings;
        $settings->client_number_pattern = '{$year}-{$client_counter}';
        $settings->client_number_counter = 10;
        $this->client->settings = $settings;
        $this->client->save();
        $this->client->fresh();

        $this->assertEquals($this->client->settings->client_number_counter, 10);
        $this->assertEquals($this->client->getSetting('client_number_pattern'), '{$year}-{$client_counter}');

        $invoice_number = $this->getNextClientNumber($this->client);

        $this->assertEquals($invoice_number, date('Y').'-0010');
        $this->client->number = $invoice_number;
        $this->client->save();

        $invoice_number = $this->getNextClientNumber($this->client);
        $this->assertEquals($invoice_number, date('Y').'-0011');
    }

    public function testInvoicePadding()
    {
        $settings = $this->company->settings;
        $settings->counter_padding = 5;
        $settings->invoice_number_counter = 7;
        //$this->client->settings = $settings;

        $settings->timezone_id = '31';

        $this->company->settings = $settings;
        $this->company->save();

        $cliz = ClientFactory::create($this->company->id, $this->user->id);
        $cliz->settings = ClientSettings::defaults();
        $cliz->save();
        $invoice_number = $this->getNextInvoiceNumber($cliz, $this->invoice);

        $this->assertEquals($cliz->getSetting('counter_padding'), 5);
        $this->assertEquals($invoice_number, '00007');
        $this->assertEquals(strlen($invoice_number), 5);

        $settings = $this->company->settings;
        $settings->counter_padding = 10;
        $this->company->settings = $settings;
        $this->company->save();

        $cliz = ClientFactory::create($this->company->id, $this->user->id);
        $cliz->settings = ClientSettings::defaults();
        $cliz->save();

        $invoice_number = $this->getNextInvoiceNumber($cliz, $this->invoice);

        $this->assertEquals($cliz->getSetting('counter_padding'), 10);
        $this->assertEquals(strlen($invoice_number), 10);
        $this->assertEquals($invoice_number, '0000000007');
    }

    public function testClientNumber()
    {
        $client_number = $this->getNextClientNumber($this->client);

        $this->assertEquals($client_number, '0001');

        $client_number = $this->getNextClientNumber($this->client);

        $this->assertEquals($client_number, '0002');
    }

    public function testClientNumberPrefix()
    {
        $settings = $this->company->settings;
        $this->company->settings = $settings;
        $this->company->save();

        $cliz = ClientFactory::create($this->company->id, $this->user->id);
        $cliz->settings = ClientSettings::defaults();
        $cliz->save();

        $client_number = $this->getNextClientNumber($cliz);

        $this->assertEquals($client_number, '0001');

        $client_number = $this->getNextClientNumber($cliz);

        $this->assertEquals($client_number, '0002');
    }

    public function testClientNumberPattern()
    {
        $settings = $this->company->settings;
        $settings->client_number_pattern = '{$year}-{$user_id}-{$counter}';

        $settings->timezone_id = '31';

        $this->company->settings = $settings;
        $this->company->save();

        $cliz = ClientFactory::create($this->company->id, $this->user->id);
        $cliz->settings = ClientSettings::defaults();
        $cliz->save();

        $client_number = $this->getNextClientNumber($cliz);

        $this->assertEquals($client_number, date('Y').'-'.str_pad($this->client->user_id, 2, '0', STR_PAD_LEFT).'-0001');

        $client_number = $this->getNextClientNumber($cliz);

        $this->assertEquals($client_number, date('Y').'-'.str_pad($this->client->user_id, 2, '0', STR_PAD_LEFT).'-0002');
    }

    public function testVendorNumberPattern()
    {
        $settings = $this->company->settings;
        $settings->vendor_number_pattern = '{$year}-{$user_id}-{$counter}';

        $settings->timezone_id = '31';

        $this->company->settings = $settings;
        $this->company->save();

        $vendor = VendorFactory::create($this->company->id, $this->user->id);
        $vendor->save();

        $vendor_number = $this->getNextVendorNumber($vendor);

        $this->assertEquals($vendor_number, date('Y').'-'.str_pad($vendor->user_id, 2, '0', STR_PAD_LEFT).'-0001');

        $vendor_number = $this->getNextVendorNumber($vendor);

        $this->assertEquals($vendor_number, date('Y').'-'.str_pad($vendor->user_id, 2, '0', STR_PAD_LEFT).'-0002');
    }

    private function clientWithCompanySettings(): Client
    {
        $client = ClientFactory::create($this->company->id, $this->user->id);
        $client->settings = ClientSettings::defaults();
        $client->save();

        return $client;
    }

    private function setCompanyClientNumberPattern(string $pattern): void
    {
        $settings = $this->company->settings;
        $settings->client_number_pattern = $pattern;
        $settings->timezone_id = '31';

        $this->company->settings = $settings;
        $this->company->save();
    }

    public function testClientNumberPatternWithEmptyUserVar()
    {
        $this->user->custom_value1 = '';
        $this->user->save();

        $this->setCompanyClientNumberPattern('{$user_custom1}');

        $client = $this->clientWithCompanySettings();

        $this->assertEquals('0001', $this->getNextClientNumber($client));
        $this->assertEquals('0002', $this->getNextClientNumber($client));
    }

    public function testClientNumberPatternUserVarCollisionIsDetected()
    {
        $this->user->custom_value1 = '';
        $this->user->save();

        $this->setCompanyClientNumberPattern('{$user_custom1}{$counter}');

        $existing = $this->clientWithCompanySettings();
        $existing->number = '0001';
        $existing->save();

        $client = $this->clientWithCompanySettings();

        $this->assertEquals('0002', $this->getNextClientNumber($client));
    }

    public function testClientNumberPatternWithPopulatedUserVar()
    {
        $this->user->custom_value1 = 'ACME';
        $this->user->save();

        $this->setCompanyClientNumberPattern('{$user_custom1}');

        $client = $this->clientWithCompanySettings();

        $this->assertEquals('ACME0001', $this->getNextClientNumber($client));
        $this->assertEquals('ACME0002', $this->getNextClientNumber($client));
    }

    public function testCounterlessPatternAppendsCounter()
    {
        $this->setCompanyClientNumberPattern('{$year}');

        $client = $this->clientWithCompanySettings();

        $this->assertEquals(date('Y').'0001', $this->getNextClientNumber($client));
        $this->assertEquals(date('Y').'0002', $this->getNextClientNumber($client));
    }

    public function testPatternWithoutACounterPlaceholderAppendsCounter()
    {
        $this->setCompanyClientNumberPattern('Counter-');

        $client = $this->clientWithCompanySettings();

        $this->assertEquals('Counter-0001', $this->getNextClientNumber($client));
        $this->assertEquals('Counter-0002', $this->getNextClientNumber($client));
    }

    public function testClientNumberCounterIncrementsOnCompany()
    {
        $settings = $this->company->settings;
        $settings->client_number_pattern = '';
        $settings->client_number_counter = 5;

        $this->company->settings = $settings;
        $this->company->save();

        $client = $this->clientWithCompanySettings();

        $this->assertEquals('0005', $this->getNextClientNumber($client));

        $this->assertEquals(6, $this->company->fresh()->settings->client_number_counter);
        $this->assertFalse(property_exists($client->fresh()->settings, 'client_number_counter'));
    }

    public static function companyScopedEntityProvider(): array
    {
        return [
            'vendor' => [Vendor::class, VendorFactory::class, 'vendor_number_pattern'],
            'task' => [Task::class, TaskFactory::class, 'task_number_pattern'],
            'project' => [Project::class, ProjectFactory::class, 'project_number_pattern'],
            'purchase_order' => [PurchaseOrder::class, PurchaseOrderFactory::class, 'purchase_order_number_pattern'],
            'recurring_expense' => [RecurringExpense::class, RecurringExpenseFactory::class, 'recurring_expense_number_pattern'],
            'expense' => [Expense::class, ExpenseFactory::class, 'expense_number_pattern'],
        ];
    }

    private function nextCompanyEntityNumber(string $entity, $model): string
    {
        return match ($entity) {
            Vendor::class => $this->getNextVendorNumber($model),
            Task::class => $this->getNextTaskNumber($model),
            Project::class => $this->getNextProjectNumber($model),
            PurchaseOrder::class => $this->getNextPurchaseOrderNumber($model),
            RecurringExpense::class => $this->getNextRecurringExpenseNumber($model),
            Expense::class => $this->getNextExpenseNumber($model),
        };
    }

    private function setCompanyNumberPattern(string $pattern_key, string $pattern): void
    {
        $settings = $this->company->settings;
        $settings->{$pattern_key} = $pattern;
        $settings->timezone_id = '31';

        $this->company->settings = $settings;
        $this->company->save();
    }

    #[DataProvider('companyScopedEntityProvider')]
    public function testCompanyScopedNumbersFollowTheCounterPattern(string $entity, string $factory, string $pattern_key)
    {
        $this->setCompanyNumberPattern($pattern_key, '{$year}-{$counter}');

        $model = $factory::create($this->company->id, $this->user->id);

        $this->assertEquals(date('Y').'-0001', $this->nextCompanyEntityNumber($entity, $model));
        $this->assertEquals(date('Y').'-0002', $this->nextCompanyEntityNumber($entity, $model));
    }

    #[DataProvider('companyScopedEntityProvider')]
    public function testCompanyScopedCounterlessPatternAppendsCounter(string $entity, string $factory, string $pattern_key)
    {
        $this->setCompanyNumberPattern($pattern_key, '{$year}');

        $model = $factory::create($this->company->id, $this->user->id);

        $this->assertEquals(date('Y').'0001', $this->nextCompanyEntityNumber($entity, $model));
        $this->assertEquals(date('Y').'0002', $this->nextCompanyEntityNumber($entity, $model));
    }

    #[DataProvider('companyScopedEntityProvider')]
    public function testCompanyScopedPatternWithoutACounterPlaceholderAppendsCounter(string $entity, string $factory, string $pattern_key)
    {
        $this->setCompanyNumberPattern($pattern_key, 'Counter-');

        $model = $factory::create($this->company->id, $this->user->id);

        $this->assertEquals('Counter-0001', $this->nextCompanyEntityNumber($entity, $model));
        $this->assertEquals('Counter-0002', $this->nextCompanyEntityNumber($entity, $model));
    }

    #[DataProvider('companyScopedEntityProvider')]
    public function testCompanyScopedUserVarPatternIsNeverEmpty(string $entity, string $factory, string $pattern_key)
    {
        $this->user->custom_value1 = '';
        $this->user->save();

        $this->setCompanyNumberPattern($pattern_key, '{$user_custom1}');

        $model = $factory::create($this->company->id, $this->user->id);

        $first = $this->nextCompanyEntityNumber($entity, $model);
        $second = $this->nextCompanyEntityNumber($entity, $model);

        $this->assertMatchesRegularExpression('/^\d{4}$/', $first);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $second);
        $this->assertNotEquals($first, $second);
    }

    /*

        public function testClientNextNumber()
        {
            $this->assertEquals($this->getNextNumber($this->client),1);
        }
        public function testRecurringInvoiceNumberPrefix()
        {
            //$this->assertEquals($this->getNextNumber(RecurringInvoice::class), 'R1');
            $this->assertEquals($this->getCounter($this->client), 1);

        }
        public function testClientIncrementer()
        {
            $this->incrementCounter($this->client);
            $this->assertEquals($this->getCounter($this->client), 2);
        }
    /*
        public function testCounterValues()
        {
            $this->assertEquals($this->getCounter(Invoice::class), 1);
            $this->assertEquals($this->getCounter(RecurringInvoice::class), 1);
            $this->assertEquals($this->getCounter(Credit::class), 1);
        }
        public function testClassIncrementers()
        {
            $this->client->incrementCounter(Invoice::class);
            $this->client->incrementCounter(RecurringInvoice::class);
            $this->client->incrementCounter(Credit::class);
            $this->assertEquals($this->getCounter(Invoice::class), 3);
            $this->assertEquals($this->getCounter(RecurringInvoice::class), 3);
            $this->assertEquals($this->getCounter(Credit::class), 2);
        }

        public function testClientNumberPattern()
        {
            $settings = $this->client->getSettingsByKey('client_number_pattern');
            $settings->client_number_pattern = '{$year}-{$counter}';
            $this->client->setSettingsByEntity(Client::class, $settings);
            $company = Company::find($this->client->company_id);
            $this->assertEquals($company->settings->client_number_counter,1);
            $this->assertEquals($this->getNextNumber($this->client), date('y').'-1');
            $this->assertEquals($this->getNextNumber($this->client), date('y').'-2');

            $company = Company::find($this->client->company_id);
            $this->assertEquals($company->settings->client_number_counter,2);
            $this->assertEquals($this->client->settings->client_number_counter,1);
        }
        public function testClientNumberPatternWithDate()
        {
            date_default_timezone_set('US/Eastern');
            $settings = $this->client->getSettingsByKey('client_number_pattern');
            $settings->client_number_pattern = '{$date:j}-{$counter}';
            $this->client->setSettingsByEntity(Client::class, $settings);

            $this->assertEquals($this->getNextNumber($this->client), date('j') . '-1');
        }
        public function testClientNumberPatternWithDate2()
        {
            date_default_timezone_set('US/Eastern');
            $settings = $this->client->getSettingsByKey('client_number_pattern');
            $settings->client_number_pattern = '{$date:d M Y}-{$counter}';
            $this->client->setSettingsByEntity(Client::class, $settings);

            $this->assertEquals($this->getNextNumber($this->client), date('d M Y') . '-1');
        }
     */
}
