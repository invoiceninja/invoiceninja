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
use App\Export\CSV\ProductSalesExport;
use App\Factory\InvoiceItemFactory;
use App\Models\Account;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The company reports in USD. An invoice's exchange rate is the number of client
 * currency units per USD, so the USD value is amount / rate. A line item's
 * product cost is in USD and the report shows it in the client's currency.
 *
 * Every expected figure is worked out by hand.
 */
class ProductSalesTotalsTest extends TestCase
{
    use DatabaseTransactions;

    private const USD = '1';

    private const GBP = '2';

    private const EUR = '3';

    private Account $account;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create();

        $settings = CompanySettings::defaults();
        $settings->currency_id = self::USD;

        $this->company = Company::factory()->create(['account_id' => $this->account->id]);
        $this->company->settings = $settings;
        $this->company->save();

        $this->user = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => Str::random(32) . '@example.com',
        ]);
    }

    /**
     * Rows stay in the client's currency, net of the line discount:
     *
     *  EUR at 0.8  2 x 50.00, cost 30 USD = 24 EUR    net 100.00  profit 100 - 48 = 52.00
     *  GBP at 0.5  3 x 20.00 less 6.00, cost 10 USD = 5 GBP
     *                                                 net  54.00  profit  54 - 15 = 39.00
     *  USD at 1    1 x 100.00, cost 60 USD            net 100.00  profit 100 - 60 = 40.00
     */
    public function testRowsCountEveryUnitOnTheLine(): void
    {
        $this->makeSales();

        $rows = $this->itemRows();

        $this->assertCount(3, $rows);

        $this->assertRow(['currency' => 'EUR', 'quantity' => 2, 'price' => 50, 'cost' => 24, 'discount' => 0, 'line_total' => 100, 'net_total' => 100, 'profit' => 52, 'markup' => 108.33], $rows[0]);
        $this->assertRow(['currency' => 'GBP', 'quantity' => 3, 'price' => 20, 'cost' => 5, 'discount' => 6, 'line_total' => 54, 'net_total' => 54, 'profit' => 39, 'markup' => 260], $rows[1]);
        $this->assertRow(['currency' => 'USD', 'quantity' => 1, 'price' => 100, 'cost' => 60, 'discount' => 0, 'line_total' => 100, 'net_total' => 100, 'profit' => 40, 'markup' => 66.67], $rows[2]);
    }

    /**
     * The summary converts each line to USD at its invoice's rate:
     *
     *  net        100 / 0.8 +  54 / 0.5 + 100 = 125.0 + 108 + 100 = 333.0
     *  profit      52 / 0.8 +  39 / 0.5 +  40 =  65.0 +  78 +  40 = 183.0
     *  discount     0       +   6 / 0.5 +   0 =                       12.0
     *  tax         10 / 0.8                    =                       12.5
     *  gross      110 / 0.8 +  54 / 0.5 + 100 = 137.5 + 108 + 100 = 345.5
     */
    public function testSummaryConvertsEachLineToTheCompanyCurrency(): void
    {
        $this->makeSales();

        $summary = $this->summary('widget');

        $this->assertSame('widget', $summary['product']);
        $this->assertEqualsWithDelta(6, $summary['quantity'], 0.001);
        $this->assertEqualsWithDelta(333, $summary['line_total'], 0.001);
        $this->assertEqualsWithDelta(333, $summary['net_total'], 0.001);
        $this->assertEqualsWithDelta(183, $summary['profit'], 0.001);
        $this->assertEqualsWithDelta(12, $summary['discount'], 0.001);
        $this->assertEqualsWithDelta(12.5, $summary['tax_amount'], 0.001);
        $this->assertEqualsWithDelta(12.5, $summary['tax_amount1'], 0.001);
        $this->assertEqualsWithDelta(345.5, $summary['gross_line_total'], 0.001);
    }

    /**
     * One currency, one unit: the figures the report gave before stay the same.
     *
     *  USD at 1  1 x 80.00 less 5.00, cost 50   net 75.00  profit 25.00  markup 25 / 50 = 50%
     */
    public function testSingleUnitInTheCompanyCurrencyIsUnchanged(): void
    {
        $this->makeInvoice($this->makeClient(self::USD), 1, ['is_amount_discount' => true], ['product_key' => 'gadget', 'quantity' => 1, 'cost' => 80, 'product_cost' => 50, 'discount' => 5]);

        $rows = $this->itemRows();

        $this->assertCount(1, $rows);
        $this->assertRow(['currency' => 'USD', 'quantity' => 1, 'price' => 80, 'cost' => 50, 'discount' => 5, 'line_total' => 75, 'net_total' => 75, 'profit' => 25, 'markup' => 50], $rows[0]);

        $summary = $this->summary('gadget');

        $this->assertEqualsWithDelta(1, $summary['quantity'], 0.001);
        $this->assertEqualsWithDelta(75, $summary['line_total'], 0.001);
        $this->assertEqualsWithDelta(75, $summary['net_total'], 0.001);
        $this->assertEqualsWithDelta(25, $summary['profit'], 0.001);
        $this->assertEqualsWithDelta(5, $summary['discount'], 0.001);
    }

    private function makeSales(): void
    {
        $this->makeInvoice($this->makeClient(self::EUR), 0.8, [], ['product_key' => 'widget', 'quantity' => 2, 'cost' => 50, 'product_cost' => 30, 'tax_name1' => 'VAT', 'tax_rate1' => 10]);
        $this->makeInvoice($this->makeClient(self::GBP), 0.5, ['is_amount_discount' => true], ['product_key' => 'widget', 'quantity' => 3, 'cost' => 20, 'product_cost' => 10, 'discount' => 6]);
        $this->makeInvoice($this->makeClient(self::USD), 1, [], ['product_key' => 'widget', 'quantity' => 1, 'cost' => 100, 'product_cost' => 60]);
    }

    private function export(): ProductSalesExport
    {
        $export = new ProductSalesExport($this->company, [
            'date_range' => 'custom',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
            'report_keys' => [],
        ]);

        $export->captureRawRows();
        $export->run();

        return $export;
    }

    /** @return array<int, array<string, mixed>> */
    private function itemRows(): array
    {
        return array_values(array_filter($this->export()->rawRows(), fn (array $row): bool => array_key_exists('product_key', $row)));
    }

    /** @return array<string, mixed> */
    private function summary(string $product): array
    {
        $rows = array_values(array_filter($this->export()->rawRows(), fn (array $row): bool => ($row['product'] ?? null) === $product));

        $this->assertCount(1, $rows);

        return $rows[0];
    }

    private function assertRow(array $expected, array $row): void
    {
        foreach ($expected as $key => $value) {
            if (is_string($value)) {
                $this->assertSame($value, $row[$key], $key);
            } else {
                $this->assertEqualsWithDelta($value, $row[$key], 0.001, $key);
            }
        }
    }

    private function makeClient(string $currency_id): Client
    {
        $settings = ClientSettings::defaults();
        $settings->currency_id = $currency_id;

        return Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'settings' => $settings,
        ]);
    }

    private function makeInvoice(Client $client, float $rate, array $invoice, array $item): Invoice
    {
        $line = InvoiceItemFactory::create();

        foreach ($item as $key => $value) {
            $line->{$key} = $value;
        }

        $model = Invoice::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $client->id,
            'status_id' => Invoice::STATUS_SENT,
            'date' => '2026-06-15',
            'due_date' => null,
            'exchange_rate' => $rate,
            'discount' => 0,
            'is_amount_discount' => false,
            'uses_inclusive_taxes' => false,
            'tax_name1' => '',
            'tax_rate1' => 0,
            'tax_name2' => '',
            'tax_rate2' => 0,
            'tax_name3' => '',
            'tax_rate3' => 0,
            'line_items' => [$line],
        ], $invoice));

        $model = $model->calc()->getInvoice();
        $model->status_id = Invoice::STATUS_SENT;
        $model->saveQuietly();

        return $model;
    }
}
