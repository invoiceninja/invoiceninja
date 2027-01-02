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
use App\Models\Client;
use App\Models\Invoice;
use App\Services\Report\ARDetailReport;
use App\Services\Report\ARSummaryReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use League\Csv\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * The detailed and summary aged receivable reports describe the same invoices,
 * so the Age column of the first has to place each invoice in the column the
 * second adds it to. Every expected figure here is worked out by hand.
 */
class ArAgingTieOutTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private const SUMMARY_COLUMNS = ['current', '0-30', '31-60', '61-90', '91-120', '120+'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-30 15:45:00');

        $this->makeTestData();

        // Only the invoices each test adds are open.
        Invoice::withTrashed()->where('company_id', $this->company->id)->update(['is_deleted' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{?string, string, string}> due date, Age, summary column
     */
    public static function dueDates(): array
    {
        return [
            'due in 45 days' => ['2026-08-14', '-45', 'current'],
            'due tomorrow' => ['2026-07-01', '-1', 'current'],
            'due today' => ['2026-06-30', '0', '0-30'],
            '1 day overdue' => ['2026-06-29', '1', '0-30'],
            '30 days overdue' => ['2026-05-31', '30', '0-30'],
            '31 days overdue' => ['2026-05-30', '31', '31-60'],
            '60 days overdue' => ['2026-05-01', '60', '31-60'],
            '61 days overdue' => ['2026-04-30', '61', '61-90'],
            '90 days overdue' => ['2026-04-01', '90', '61-90'],
            '91 days overdue' => ['2026-03-31', '91', '91-120'],
            '120 days overdue' => ['2026-03-02', '120', '91-120'],
            '121 days overdue' => ['2026-03-01', '121', '120+'],
            'no due date' => [null, '', 'current'],
        ];
    }

    #[DataProvider('dueDates')]
    public function testAgeAgreesWithTheSummaryColumn(?string $due_date, string $age, string $column): void
    {
        $client = $this->makeClient('Aging client');
        $this->makeInvoice($client, 100, 100, $due_date);

        $this->assertSame([$age], array_column($this->detailRows(), 'age'));

        $expected = array_fill_keys(self::SUMMARY_COLUMNS, 0.0);
        $expected[$column] = 100.0;
        $this->assertSame(['Aging client' => $expected + ['total' => 100.0]], $this->summaryRows());
    }

    public function testDetailAddsUpToTheSummaryForEachClientAndCurrency(): void
    {
        $usd = $this->makeClient('Dollar client', '1');
        $this->makeInvoice($usd, 1000, 250.50, '2026-06-20', Invoice::STATUS_PARTIAL); // 749.50 paid, 10 days
        $this->makeInvoice($usd, 400, 400, '2026-07-15');                               // due in 15 days
        $this->makeInvoice($usd, 80, 80, '2026-02-10');                                 // 140 days
        $this->makeInvoice($usd, 75, 75, '2026-05-21');                                 // 40 days

        $gbp = $this->makeClient('Sterling client', '2');
        $this->makeInvoice($gbp, 60, 60, '2026-06-10'); // 20 days

        // None of these is an open receivable.
        $this->makeInvoice($usd, 11, 0, '2026-06-20', Invoice::STATUS_PAID);
        $this->makeInvoice($usd, 12, 12, '2026-06-20', Invoice::STATUS_DRAFT);
        $this->makeInvoice($usd, 13, 13, '2026-06-20', Invoice::STATUS_CANCELLED);
        $this->makeInvoice($usd, 14, 14, '2026-06-20', Invoice::STATUS_SENT, true);

        $expected = [
            'Dollar client' => ['current' => 400.0, '0-30' => 250.5, '31-60' => 75.0, '61-90' => 0.0, '91-120' => 0.0, '120+' => 80.0, 'total' => 805.5],
            'Sterling client' => ['current' => 0.0, '0-30' => 60.0, '31-60' => 0.0, '61-90' => 0.0, '91-120' => 0.0, '120+' => 0.0, 'total' => 60.0],
        ];

        $this->assertSame($expected, $this->summaryRows());

        $from_detail = [];

        foreach ($this->detailRows() as $row) {
            $from_detail[$row['client']] ??= array_fill_keys([...self::SUMMARY_COLUMNS, 'total'], 0.0);
            $from_detail[$row['client']][$this->columnForAge($row['age'])] += $row['balance'];
            $from_detail[$row['client']]['total'] += $row['balance'];
        }

        $this->assertSame($expected, $from_detail);
    }

    private function columnForAge(string $age): string
    {
        return match (true) {
            $age === '', (int) $age < 0 => 'current',
            (int) $age <= 30 => '0-30',
            (int) $age <= 60 => '31-60',
            (int) $age <= 90 => '61-90',
            (int) $age <= 120 => '91-120',
            default => '120+',
        };
    }

    private function makeClient(string $name, string $currency_id = '1'): Client
    {
        $settings = ClientSettings::defaults();
        $settings->currency_id = $currency_id;

        return Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'name' => $name,
            'settings' => $settings,
            'is_deleted' => false,
        ]);
    }

    private function makeInvoice(Client $client, float $amount, float $balance, ?string $due_date, int $status_id = Invoice::STATUS_SENT, bool $is_deleted = false): void
    {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
            'status_id' => $status_id,
            'amount' => $amount,
            'balance' => $balance,
            'date' => '2026-01-15',
            'due_date' => $due_date,
            'is_deleted' => $is_deleted,
        ]);
    }

    /**
     * @return list<array{client: string, age: string, balance: float}>
     */
    private function detailRows(): array
    {
        return array_map(
            fn (array $row): array => ['client' => $row[4], 'age' => $row[7], 'balance' => $this->money($row[9])],
            $this->clientRows(ARDetailReport::class, 10, 4)
        );
    }

    /**
     * @return array<string, array<string, float>>
     */
    private function summaryRows(): array
    {
        $rows = [];

        foreach ($this->clientRows(ARSummaryReport::class, 10, 0) as $row) {
            $rows[$row[0]] = array_combine([...self::SUMMARY_COLUMNS, 'total'], array_map($this->money(...), array_slice($row, 3)));
        }

        return $rows;
    }

    /**
     * Data rows of the exported CSV, without titles, currency lines and headers.
     *
     * @param class-string<ARDetailReport|ARSummaryReport> $report
     * @return list<list<string>>
     */
    private function clientRows(string $report, int $columns, int $name_column): array
    {
        $csv = (new $report($this->company, [
            'date_range' => 'all',
            'report_keys' => [],
            'user_id' => $this->user->id,
        ]))->run();

        $names = Client::query()->where('company_id', $this->company->id)->pluck('name')->all();

        return array_values(array_filter(
            iterator_to_array(Reader::fromString($csv)->getRecords(), false),
            fn (array $row): bool => count($row) === $columns && in_array($row[$name_column], $names, true)
        ));
    }

    private function money(string $value): float
    {
        return (float) preg_replace('/[^0-9.\-]/', '', $value);
    }
}
