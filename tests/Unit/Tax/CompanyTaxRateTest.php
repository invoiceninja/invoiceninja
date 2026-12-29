<?php

namespace Tests\Unit\Tax;

use App\DataMapper\CompanySettings;
use App\DataMapper\Tax\TaxModel;
use App\Factory\InvoiceItemFactory;
use App\Jobs\Company\CompanyTaxRate;
use App\Models\Client;
use App\Models\Company;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Invoice;
use App\Services\Report\TaxPeriod\SalesBreakdownCalculator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CompanyTaxRateTest extends TestCase
{
    private array $provider_response;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.company_tax_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
            'ninja.environment' => 'hosted',
            'ninja.production' => true,
            'queue.default' => 'sync',
            'cache.default' => 'array',
            'services.tax.zip_tax.key' => 'test-key',
        ]);
        DB::setDefaultConnection('company_tax_test');

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('plan');
            $table->date('plan_expires');
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('account_id');
            $table->string('company_key');
            $table->string('db');
            $table->boolean('calculate_taxes');
            $table->text('settings');
            $table->text('tax_data');
            $table->text('origin_tax_data')->nullable();
            $table->timestamps();
        });

        DB::table('accounts')->insert([
            'id' => 1,
            'plan' => 'pro',
            'plan_expires' => now()->addMonth()->toDateString(),
            'created_at' => now()->subMonths(2)->toDateTimeString(),
        ]);
        $this->app->instance('countries', collect([
            (new Country())->forceFill(['id' => 840, 'iso_3166_2' => 'US', 'name' => 'United States']),
        ]));
        Http::preventStrayRequests();
        $this->provider_response = ['rCode' => 100, 'results' => [$this->taxResponse()]];
        Http::fake(['api.zip-tax.com/*' => fn () => Http::response($this->provider_response)]);
    }

    public function testEnablingTaxesWhileClearingManualDefaultsRefreshesOrigin(): void
    {
        $company = $this->makeCompany(['calculate_taxes' => false, 'origin_tax_data' => null]);
        $settings = $company->settings;
        $settings->tax_name1 = 'Sales Tax';
        $settings->tax_rate1 = 7;
        $company->settings = $settings;
        $company->saveQuietly();

        $settings->tax_name1 = '';
        $settings->tax_rate1 = 0;
        $company->calculate_taxes = true;
        $company->saveSettings((array) $settings, $company);

        Http::assertSentCount(1);
        $this->assertTrue((bool) $company->fresh()->calculate_taxes);
        $this->assertEquals(0.07, $company->fresh()->origin_tax_data->taxSales);
    }

    public static function missingOriginCases(): iterable
    {
        yield 'null' => [null];
        yield 'empty object' => [(object) []];
    }

    #[DataProvider('missingOriginCases')]
    public function testSettingsSaveRepairsMissingOrigin(?object $origin_tax_data): void
    {
        $company = $this->makeCompany(['origin_tax_data' => $origin_tax_data]);
        $company->saveSettings((array) $company->settings, $company);

        Http::assertSentCount(1);
        $this->assertEquals(0.07, $company->fresh()->origin_tax_data->taxSales);
    }

    public static function addressCases(): iterable
    {
        yield 'street' => ['address1', '123 New Street'];
        yield 'unit' => ['address2', 'Unit 2'];
        yield 'city' => ['city', 'New City'];
        yield 'state' => ['state', 'NY'];
        yield 'postal code' => ['postal_code', '10001'];
        yield 'country' => ['country_id', '840'];
    }

    #[DataProvider('addressCases')]
    public function testTaxAddressChangesRefreshOrigin(string $field, string $value): void
    {
        $company = $this->makeCompany();
        if ($field === 'country_id') {
            $settings = $company->settings;
            $settings->country_id = '36';
            $company->settings = $settings;
            $company->saveQuietly();
        }

        $settings = (array) $company->settings;
        $settings[$field] = $value;
        $company->saveSettings($settings, $company);

        Http::assertSentCount(1);
        $this->assertSame($value, $company->fresh()->settings->{$field});
    }

    public static function skippedRefreshCases(): iterable
    {
        yield 'unchanged address' => ['unchanged'];
        yield 'unrelated settings' => ['unrelated'];
        yield 'disabled taxes' => ['disabled'];
        yield 'free hosted account' => ['free'];
        yield 'non-US company' => ['non_us'];
    }

    #[DataProvider('skippedRefreshCases')]
    public function testSettingsSaveSkipsUnnecessaryOrIneligibleRefreshes(string $scenario): void
    {
        $company = $this->makeCompany();
        $settings = (array) $company->settings;

        if ($scenario === 'unrelated') {
            $settings['invoice_terms'] = 'Updated terms';
        } elseif ($scenario === 'disabled') {
            $company->calculate_taxes = false;
        } elseif ($scenario === 'free') {
            DB::table('accounts')->where('id', 1)->update(['plan' => 'free']);
            $company->origin_tax_data = null;
        } elseif ($scenario === 'non_us') {
            $settings['country_id'] = '36';
        }

        $company->saveSettings($settings, $company);

        Http::assertNothingSent();
    }

    public function testRefreshWaitsForCommitAndUsesPersistedSettings(): void
    {
        $company = $this->makeCompany();
        $settings = (array) $company->settings;
        $settings['address1'] = '123 New Street';

        DB::beginTransaction();
        $company->saveSettings($settings, $company);
        Http::assertNothingSent();
        DB::commit();

        Http::assertSent(fn ($request) => str_contains($request['address'], '123 New Street'));
        Http::assertSentCount(1);
        $this->assertSame('123 New Street', $company->fresh()->settings->address1);
    }

    public function testRolledBackSettingsDoNotRefreshOrigin(): void
    {
        $company = $this->makeCompany();
        $settings = (array) $company->settings;
        $settings['postal_code'] = '10001';

        DB::beginTransaction();
        $company->saveSettings($settings, $company);
        DB::rollBack();

        Http::assertNothingSent();
        $this->assertSame('92582', $company->fresh()->settings->postal_code);
    }

    #[DataProvider('missingOriginCases')]
    public function testHostedLookupFailureLeavesMissingOriginUnchanged(?object $origin_tax_data): void
    {
        $this->assertHostedFailurePreservesOrigin($origin_tax_data);
    }

    public function testHostedLookupFailurePreservesExistingOrigin(): void
    {
        $this->assertHostedFailurePreservesOrigin((object) $this->taxResponse());
    }

    public function testSelfHostedLookupFailureRetainsExistingFallback(): void
    {
        config(['ninja.environment' => 'selfhost', 'ninja.production' => false, 'services.tax.zip_tax.key' => null]);
        $company = $this->makeCompany(['origin_tax_data' => null]);

        (new CompanyTaxRate($company))->handle();

        $this->assertSame('CA', $company->fresh()->origin_tax_data->geoState);
        $this->assertEquals(0, $company->fresh()->origin_tax_data->taxSales);
        Http::assertNothingSent();
    }

    public function testSuccessfulLookupAcceptsZeroTaxRates(): void
    {
        $company = $this->makeCompany(['origin_tax_data' => null]);
        $tax_response = array_replace($this->taxResponse(), ['taxSales' => 0, 'stateSalesTax' => 0]);
        $this->provider_response = ['rCode' => 100, 'results' => [$tax_response]];

        (new CompanyTaxRate($company))->handle();

        $this->assertSame('CA', $company->fresh()->origin_tax_data->geoState);
        $this->assertEquals(0, $company->fresh()->origin_tax_data->taxSales);
    }

    public function testOriginRefreshRestoresExclusiveInvoiceTax(): void
    {
        $company = $this->makeCompany(['origin_tax_data' => null]);
        $this->app->instance('currencies', collect([
            (new Currency())->forceFill(['id' => 1, 'precision' => 2, 'thousand_separator' => ',', 'decimal_separator' => '.']),
        ]));
        $client = (new Client())->forceFill(['id' => 1, 'tax_data' => (object) $this->taxResponse(), 'is_tax_exempt' => false]);
        $client->setRelation('company', $company);
        $client->setRelation('country', $company->country());
        $client->setRelation('group_settings', null);
        $line_items = [];
        foreach (['1', '2'] as $tax_id) {
            $item = InvoiceItemFactory::create();
            $item->cost = 100;
            $item->quantity = 1;
            $item->tax_id = $tax_id;
            $line_items[] = $item;
        }
        $invoice = (new Invoice())->forceFill([
            'status_id' => Invoice::STATUS_DRAFT, 'uses_inclusive_taxes' => false,
            'is_amount_discount' => true, 'discount' => 0, 'balance' => 0,
            'partial' => 0, 'line_items' => $line_items,
        ]);
        $invoice->setRelation('client', $client);
        $invoice->setRelation('company', $company);
        $invoice->setRelation('location', null);

        $invoice->calc()->getTempEntity();
        $this->assertEquals(200, $invoice->amount);
        $this->assertEquals(0, $invoice->total_taxes);

        (new CompanyTaxRate($company))->handle();
        $invoice->calc()->getTempEntity();

        $this->assertEquals(214, $invoice->amount);
        $this->assertEquals(14, $invoice->total_taxes);
        $this->assertEquals(200, array_sum(array_column(SalesBreakdownCalculator::calculate($invoice), 'taxable_sales')));
    }

    private function assertHostedFailurePreservesOrigin(?object $origin_tax_data): void
    {
        $company = $this->makeCompany(['origin_tax_data' => $origin_tax_data]);
        $stored_origin = $company->getRawOriginal('origin_tax_data');
        $this->provider_response = [];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to refresh company origin tax data.');

        try {
            (new CompanyTaxRate($company))->handle();
        } finally {
            $this->assertSame($stored_origin, $company->fresh()->getRawOriginal('origin_tax_data'));
        }
    }

    private function makeCompany(array $overrides = []): Company
    {
        $settings = CompanySettings::defaults();
        $settings->country_id = '840';
        $settings->state = 'CA';
        $settings->postal_code = '92582';
        $tax_data = new TaxModel();
        $tax_data->regions->US->tax_all_subregions = true;
        $company = (new Company())->forceFill(array_replace([
            'account_id' => 1, 'company_key' => 'tax-test-company', 'db' => 'company_tax_test',
            'calculate_taxes' => true, 'settings' => $settings, 'tax_data' => $tax_data,
            'origin_tax_data' => (object) $this->taxResponse(),
        ], $overrides));
        $company->saveQuietly();

        return $company;
    }

    private function taxResponse(): array
    {
        return [
            'geoState' => 'CA', 'geoPostalCode' => '92582', 'taxSales' => 0.07,
            'stateSalesTax' => 0.07, 'originDestination' => 'D', 'txbService' => 'Y',
        ];
    }
}
