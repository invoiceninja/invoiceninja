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

namespace Tests\Feature\Export;

use App\DataMapper\ClientSettings;
use App\DataMapper\CompanySettings;
use App\Factory\InvoiceItemFactory;
use App\Models\Account;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyToken;
use App\Models\Expense;
use App\Models\GroupSetting;
use App\Models\Invoice;
use App\Models\Timezone;
use App\Models\User;
use App\Services\Chart\ChartService;
use App\Services\Report\ProfitLoss;
use App\Services\Report\UserSalesReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use League\Csv\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The company reports in USD. An invoice's exchange rate is the number of client
 * currency units per USD, so the USD value is amount / rate. An expense's rate is
 * the other way round: amount * rate.
 *
 * Every expected figure is worked out by hand, and the clock is fixed.
 */
class ReportCurrencyTotalsTest extends TestCase
{
    use DatabaseTransactions;

    private const USD = '1';

    private const GBP = '2';

    private const EUR = '3';

    private Account $account;

    private Company $company;

    private User $anna;

    private User $ben;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 12:00:00');

        $this->account = Account::factory()->create();
        $this->company = $this->makeCompany();
        $this->anna = $this->makeUser('Anna', true);
        $this->ben = $this->makeUser('Ben', false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * June 2026, net + tax in the client's currency:
     *
     *  Anna  EUR  2 x 100.00 + 10%          200.00 + 20.00 at 0.8  = 250.00 + 25.00 USD
     *  Ben   EUR  110.00 including 10%      100.00 + 10.00 at 0.5  = 200.00 + 20.00 USD
     *  Ben   EUR  90.00, currency of group   90.00 +  0.00 at 0.9  = 100.00 +  0.00 USD
     *  Anna  USD  100.00 + 10%              100.00 + 10.00 at 1    = 100.00 + 10.00 USD
     *                                                         total = 650.00 + 55.00 USD
     */
    private function makeJune(): void
    {
        $euro = $this->makeClient(self::EUR);

        $this->makeInvoice($euro, 100, 0.8, ['date' => '2026-06-01'], ['quantity' => 2, 'tax_name1' => 'VAT', 'tax_rate1' => 10]);
        $this->makeInvoice($euro, 110, 0.5, ['date' => '2026-06-30', 'user_id' => $this->ben->id, 'uses_inclusive_taxes' => true], ['tax_name1' => 'VAT', 'tax_rate1' => 10]);
        $this->makeInvoice($this->makeClient(null, self::EUR), 90, 0.9, ['user_id' => $this->ben->id]);
        $this->makeInvoice($this->makeClient(), 100, 1, [], ['tax_name1' => 'GST', 'tax_rate1' => 10]);
    }

    public function testProfitAndLossConvertsEachInvoiceAtItsOwnRate(): void
    {
        $this->makeJune();

        $report = $this->profitAndLoss();

        $this->assertEqualsWithDelta(650, $report->getIncome(), 0.001);
        $this->assertEqualsWithDelta(55, $report->getIncomeTaxes(), 0.001);
    }

    public function testProfitAndLossListsEachCurrencyOnItsOwn(): void
    {
        $this->makeJune();

        $rows = $this->rows($this->profitAndLoss()->getCsv());

        $this->assertContains(['Total Revenue[Tax Exclusive]', '$650.00'], $rows);
        $this->assertContains(['Total Taxes', '$55.00'], $rows);
        // 200 + 100 + 90 and 20 + 10
        $this->assertContains(['Euro', 390.0, 30.0], $rows);
        $this->assertContains(['US Dollar', 100.0, 10.0], $rows);
    }

    public function testProfitAndLossAgreesWithTheDashboard(): void
    {
        $this->makeJune();

        $report = $this->profitAndLoss();
        $chart = (new ChartService($this->company, $this->anna, true))->getAggregateInvoiceChartQuery('2026-06-01', '2026-06-30');

        $this->assertEqualsWithDelta(705, collect($chart)->sum('total'), 0.001);
        $this->assertEqualsWithDelta(705, $report->getIncome() + $report->getIncomeTaxes(), 0.001);
    }

    public function testUserSalesAreInTheCompanyCurrency(): void
    {
        $this->makeJune();

        // Anna 275 + 110, taxes 25 + 10. Ben 220 + 100, taxes 20.
        $this->assertSame([
            'Anna' => [2.0, '$385.00', '$35.00'],
            'Ben' => [2.0, '$320.00', '$20.00'],
        ], $this->userSales());
    }

    /**
     * Controls: these were right before, and have to stay right.
     */
    public function testOneCurrencyAndOneRate(): void
    {
        $euro = $this->makeClient(self::EUR);
        $this->makeInvoice($euro, 100, 0.8);
        $this->makeInvoice($euro, 60, 0.8);

        $this->assertEqualsWithDelta(200, $this->profitAndLoss()->getIncome(), 0.001);
    }

    public function testCompanyCurrencyOnly(): void
    {
        $this->makeInvoice($this->makeClient(), 100, 1);
        $this->makeInvoice($this->makeClient(self::USD), 60, 1);

        $this->assertEqualsWithDelta(160, $this->profitAndLoss()->getIncome(), 0.001);
        $this->assertSame([2.0, '$160.00', '$0.00'], $this->userSales()['Anna']);
    }

    /**
     * The dashboard reads a rate of 0 as 1. So do the reports.
     */
    public function testARateOfZeroCountsAsOne(): void
    {
        $pound = $this->makeClient(self::GBP);
        $this->makeInvoice($pound, 40, 0);
        $this->makeInvoice($pound, 100, 0.8);

        $this->makeExpense(['amount' => 30, 'exchange_rate' => 0]);

        $report = $this->profitAndLoss();

        $this->assertEqualsWithDelta(165, $report->getIncome(), 0.001);
        $this->assertEqualsWithDelta(30, array_sum(array_column($report->getExpenseBreakDown(), 'total')), 0.001);
        $this->assertSame([2.0, '$165.00', '$0.00'], $this->userSales()['Anna']);
    }

    /**
     * Each record is added to one counted invoice: 100.00 EUR at 0.8 = 125.00 USD.
     * If it counts, 100.00 EUR at 0.5 adds 200.00 USD.
     *
     * @return array<string, array{array<string, mixed>, float}> invoice, revenue
     */
    public static function invoices(): array
    {
        return [
            'draft' => [['status_id' => Invoice::STATUS_DRAFT], 125],
            'sent' => [['status_id' => Invoice::STATUS_SENT], 325],
            'part paid' => [['status_id' => Invoice::STATUS_PARTIAL, 'balance' => 40, 'paid_to_date' => 60], 325],
            'paid' => [['status_id' => Invoice::STATUS_PAID, 'balance' => 0, 'paid_to_date' => 100], 325],
            'cancelled' => [['status_id' => Invoice::STATUS_CANCELLED], 125],
            'reversed' => [['status_id' => Invoice::STATUS_REVERSED], 125],
            'archived' => [['deleted_at' => '2026-07-01 00:00:00'], 325],
            'deleted' => [['is_deleted' => true, 'deleted_at' => '2026-07-01 00:00:00'], 125],
            'day before the period' => [['date' => '2026-05-31'], 125],
            'first day' => [['date' => '2026-06-01'], 325],
            'last day' => [['date' => '2026-06-30'], 325],
            'day after the period' => [['date' => '2026-07-01'], 125],
        ];
    }

    #[DataProvider('invoices')]
    public function testWhichInvoicesCount(array $invoice, float $revenue): void
    {
        $euro = $this->makeClient(self::EUR);
        $this->makeInvoice($euro, 100, 0.8);
        $this->makeInvoice($euro, 100, 0.5, $invoice);

        $this->assertEqualsWithDelta($revenue, $this->profitAndLoss()->getIncome(), 0.001);
        $this->assertSame('$' . number_format($revenue, 2), $this->userSales()['Anna'][1]);
    }

    public function testAPaymentAndItsRefundOnlyChangeCashRevenue(): void
    {
        $invoice = $this->makeInvoice($this->makeClient(), 300, 1);
        Carbon::setTestNow('2026-06-20 12:00:00');

        $invoice = $invoice->service()->applyPaymentAmount(120, 'part')->save();
        $this->assertEquals(Invoice::STATUS_PARTIAL, $invoice->fresh()->status_id);
        $this->assertEqualsWithDelta(300, $this->profitAndLoss()->getIncome(), 0.001);
        $this->assertEqualsWithDelta(120, $this->profitAndLoss(['is_income_billed' => false])->getIncome(), 0.001);

        $invoice->payments()->first()->refund([
            'amount' => 50,
            'date' => '2026-06-20',
            'gateway_refund' => false,
            'invoices' => [['invoice_id' => $invoice->id, 'amount' => 50]],
        ]);
        $this->assertEqualsWithDelta(300, $this->profitAndLoss()->getIncome(), 0.001);
        $this->assertEqualsWithDelta(70, $this->profitAndLoss(['is_income_billed' => false])->getIncome(), 0.001);
    }

    public function testClientsAndCompaniesThatMayNotCount(): void
    {
        $archived = $this->makeClient(self::EUR);
        $this->makeInvoice($archived, 100, 0.8);
        $archived->delete();

        $deleted = $this->makeClient(self::EUR);
        $this->makeInvoice($deleted, 100, 0.5);
        $deleted->is_deleted = true;
        $deleted->save();

        $other = $this->makeCompany();
        $stranger = Client::factory()->create(['company_id' => $other->id, 'user_id' => $this->anna->id]);
        $this->makeInvoice($stranger, 100, 0.5, ['company_id' => $other->id]);

        $this->assertEqualsWithDelta(125, $this->profitAndLoss()->getIncome(), 0.001);
    }

    /**
     * An invoice date has no time, so the zone of the company must not move it.
     * At 2026-06-30 23:30 UTC it is already July in Auckland.
     */
    public function testACustomPeriodDoesNotDependOnTheTimeZone(): void
    {
        $this->company = $this->makeCompany(['timezone_id' => (string) Timezone::query()->where('name', 'Pacific/Auckland')->value('id')]);
        $this->makeJune();
        Carbon::setTestNow('2026-06-30 23:30:00');

        $this->assertEqualsWithDelta(650, $this->profitAndLoss()->getIncome(), 0.001);
    }

    /**
     *  100.00 EUR + 10%          at 2   = 200.00 + 20.00 USD
     *  110.00 EUR including 10%  at 1.5 = 150.00 + 15.00 USD
     *  100.00 USD + 7.00 tax     at 1   = 100.00 +  7.00 USD
     *                             total = 450.00 + 42.00 USD
     */
    public function testExpenseLinesAddUpToTheExpenseTotal(): void
    {
        $this->makeExpense(['amount' => 100, 'currency_id' => self::EUR, 'exchange_rate' => 2, 'tax_rate1' => 10]);
        $this->makeExpense(['amount' => 110, 'currency_id' => self::EUR, 'exchange_rate' => 1.5, 'tax_rate1' => 10, 'uses_inclusive_taxes' => true]);
        $this->makeExpense(['amount' => 100, 'calculate_tax_by_amount' => true, 'tax_amount1' => 7]);
        $this->makeExpense(['amount' => 1000, 'is_deleted' => true]);
        $this->makeExpense(['amount' => 1000, 'date' => '2026-07-01']);

        $rows = $this->rows($this->profitAndLoss()->getCsv());

        $this->assertContains(['Total Expenses[Tax Exclusive]', '$450.00'], $rows);
        $this->assertContains(['Total Taxes', '$42.00'], $rows);
        $this->assertContains(['Total Profit', '-$450.00'], $rows);
        // Net and tax of each expense, in its own currency.
        $this->assertSame([['EUR', 100.0, 10.0], ['EUR', 100.0, 10.0], ['USD', 100.0, 7.0]], array_slice($rows, -3));
    }

    /**
     * The date ranges a report can be scheduled with. Today is 2026-12-15.
     *
     *     1.00 on 2026-12-11      16.00 on 2026-08-12
     *     2.00 on 2026-12-03      32.00 on 2026-02-10
     *     4.00 on 2026-11-20      64.00 on 2025-12-20
     *     8.00 on 2026-11-05     128.00 on 2025-03-10
     *
     * @return array<string, array{string, int}>
     */
    public static function scheduledRanges(): array
    {
        return [
            'last 7 days' => ['last7_days', 1],
            'last 30 days' => ['last30_days', 1 + 2 + 4],
            'last 365 days' => ['last365_days', 1 + 2 + 4 + 8 + 16 + 32 + 64],
            'this month' => ['this_month', 1 + 2],
            'last month' => ['last_month', 4 + 8],
            'this quarter' => ['this_quarter', 1 + 2 + 4 + 8],
            'last quarter' => ['last_quarter', 16],
            'this year' => ['this_year', 1 + 2 + 4 + 8 + 16 + 32],
            'last year' => ['last_year', 64 + 128],
            'all time' => ['all_time', 255],
            'all' => ['all', 255],
        ];
    }

    #[DataProvider('scheduledRanges')]
    public function testEveryScheduledDateRange(string $date_range, int $total): void
    {
        $client = $this->makeClient();

        foreach (['2026-12-11', '2026-12-03', '2026-11-20', '2026-11-05', '2026-08-12', '2026-02-10', '2025-12-20', '2025-03-10'] as $i => $date) {
            $this->makeInvoice($client, 2 ** $i, 1, ['date' => $date]);
        }

        $range = ['date_range' => $date_range, 'start_date' => '', 'end_date' => ''];

        $this->assertEqualsWithDelta($total, $this->profitAndLoss($range)->getIncome(), 0.001);
        $this->assertSame('$' . number_format($total, 2), $this->userSales($range)['Anna'][1]);
    }

    public function testBothReportsNeedPermission(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $payload = [
            'date_range' => 'this_year',
            'report_keys' => [],
            'send_email' => false,
            'is_income_billed' => true,
            'include_tax' => false,
        ];

        $anna = ['X-API-TOKEN' => $this->makeToken($this->anna)];
        $ben = ['X-API-TOKEN' => $this->makeToken($this->ben)];

        $this->withHeaders($anna)->postJson('/api/v1/reports/profitloss', $payload)->assertOk();
        $this->withHeaders($anna)->postJson('/api/v1/reports/user_sales_report', $payload)->assertOk();
        $this->withHeaders($ben)->postJson('/api/v1/reports/profitloss', $payload)
            ->assertUnauthorized()
            ->assertJson(['message' => ctrans('texts.authorization_failure')]);
        $this->withHeaders($ben)->postJson('/api/v1/reports/user_sales_report', $payload)->assertUnprocessable();
    }

    private function profitAndLoss(array $input = []): ProfitLoss
    {
        return (new ProfitLoss($this->company, array_merge([
            'date_range' => 'custom',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
            'is_income_billed' => true,
            'include_tax' => false,
        ], $input)))->build();
    }

    /**
     * @return array<string, array<int, string|float>> first name => invoices, amount, taxes
     */
    private function userSales(array $input = []): array
    {
        $csv = (new UserSalesReport($this->company->fresh(), array_merge([
            'date_range' => 'custom',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
            'client_id' => null,
            'report_keys' => [],
        ], $input)))->run();

        $sales = [];

        foreach (array_slice($this->rows($csv), 2) as $row) {
            $sales[Str::before($row[0], ' ')] = array_slice($row, 1);
        }

        ksort($sales);

        return $sales;
    }

    /**
     * Plain numbers are read as floats: the database decides how many zeros they carry.
     *
     * @return array<int, array<int, string|float>>
     */
    private function rows(string $csv): array
    {
        return array_map(
            fn (array $row): array => array_map(fn (string $cell): string|float => is_numeric($cell) ? (float) $cell : $cell, array_values($row)),
            iterator_to_array(Reader::fromString($csv)->getRecords(), false),
        );
    }

    private function makeCompany(array $settings = []): Company
    {
        $defaults = CompanySettings::defaults();
        $defaults->currency_id = self::USD;

        foreach ($settings as $key => $value) {
            $defaults->{$key} = $value;
        }

        $company = Company::factory()->create(['account_id' => $this->account->id]);
        $company->settings = $defaults;
        $company->save();

        return $company;
    }

    private function makeUser(string $first_name, bool $is_admin): User
    {
        $user = User::factory()->create([
            'account_id' => $this->account->id,
            'first_name' => $first_name,
            'last_name' => 'Tester',
            'email' => Str::random(32) . '@example.com',
        ]);

        $user->companies()->attach($this->company->id, [
            'account_id' => $this->account->id,
            'is_owner' => $is_admin,
            'is_admin' => $is_admin,
            'is_locked' => false,
            'permissions' => '',
            'notifications' => CompanySettings::notificationDefaults(),
            'settings' => null,
        ]);

        return $user;
    }

    private function makeToken(User $user): string
    {
        $token = new CompanyToken();
        $token->user_id = $user->id;
        $token->company_id = $this->company->id;
        $token->account_id = $this->account->id;
        $token->name = 'test token';
        $token->token = Str::random(64);
        $token->is_system = true;
        $token->save();

        return $token->token;
    }

    private function makeClient(?string $currency_id = null, ?string $group_currency_id = null): Client
    {
        $settings = ClientSettings::defaults();

        if ($currency_id) {
            $settings->currency_id = $currency_id;
        }

        $group = null;

        if ($group_currency_id) {
            $group = new GroupSetting();
            $group->company_id = $this->company->id;
            $group->user_id = $this->anna->id;
            $group->name = 'Group';
            $group->settings = (object) ['currency_id' => $group_currency_id];
            $group->save();
        }

        return Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->anna->id,
            'settings' => $settings,
            'group_settings_id' => $group?->id,
        ]);
    }

    private function makeInvoice(Client $client, float $cost, float $rate, array $invoice = [], array $item = []): Invoice
    {
        $line = InvoiceItemFactory::create();

        foreach (array_merge(['quantity' => 1, 'cost' => $cost], $item) as $key => $value) {
            $line->{$key} = $value;
        }

        $invoice = array_merge([
            'company_id' => $this->company->id,
            'user_id' => $this->anna->id,
            'client_id' => $client->id,
            'status_id' => Invoice::STATUS_SENT,
            'date' => '2026-06-15',
            'due_date' => null,
            'exchange_rate' => $rate,
            'discount' => 0,
            'uses_inclusive_taxes' => false,
            'tax_name1' => '',
            'tax_rate1' => 0,
            'tax_name2' => '',
            'tax_rate2' => 0,
            'line_items' => [$line],
        ], $invoice);

        $model = Invoice::factory()->create($invoice);
        $model = $model->calc()->getInvoice();

        // The calculator sets the balance, which a part paid or paid invoice overrides.
        $model->forceFill(array_intersect_key($invoice, array_flip(['balance', 'paid_to_date', 'status_id'])))->saveQuietly();

        return $model;
    }

    private function makeExpense(array $expense): Expense
    {
        return Expense::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'user_id' => $this->anna->id,
            'date' => '2026-06-15',
            'currency_id' => self::USD,
            'exchange_rate' => 1,
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
            'tax_amount1' => 0,
            'tax_amount2' => 0,
            'tax_amount3' => 0,
        ], $expense));
    }
}
