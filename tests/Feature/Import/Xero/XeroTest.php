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

namespace Tests\Feature\Import\Xero;

use App\Import\Providers\Xero;
use App\Jobs\Import\CSVIngest;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Product;
use App\Services\Report\ProfitLoss;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 *
 *  App\Import\Providers\Xero
 */
class XeroTest extends TestCase
{
    use MockAccountData;

    private const INVOICE_HEADER = 'ContactName,InvoiceNumber,InvoiceDate,DueDate,Total,InvoiceAmountPaid,InvoiceAmountDue,Description,Quantity,UnitAmount,LineAmount,TaxType,TaxAmount,Currency,Type,Status';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);

        config(['database.default' => config('ninja.db.default')]);

        $this->makeTestData();

        $this->withoutExceptionHandling();

        $this->setCompany(826, 2);
    }

    public function testClientImport()
    {
        $importer = $this->import(['client' => $this->fixture('contacts'), 'invoice' => $this->fixture('invoices')], ['client']);

        $this->assertEquals(3, $importer->entity_count['clients']);
        $this->assertEmpty($importer->getErrors());

        $client = $this->client('Ridgeway University');

        $this->assertEquals('RID-1', $client->id_number);
        $this->assertEquals('GB123456789', $client->vat_number);
        $this->assertEquals('44 113 4960000', $client->phone);
        $this->assertEquals('1 Main St', $client->address1);
        $this->assertEquals('Floor 2, North Wing', $client->address2);
        $this->assertEquals('LS1 4AP', $client->postal_code);
        $this->assertEquals(826, $client->country_id);
        $this->assertEquals('Dock 4', $client->shipping_address1);
        $this->assertEquals(250, $client->shipping_country_id);
        $this->assertEquals(2, $client->settings->currency_id);

        $this->assertEquals(
            ['ap@ridgeway.example.com', 'cal@ridgeway.example.com'],
            $client->contacts->pluck('email')->sort()->values()->all()
        );
        $this->assertEquals("O'Brien", $client->contacts->firstWhere('email', 'ap@ridgeway.example.com')->last_name);

        /** The currency comes from the contact's invoices */
        $this->assertEquals(3, $this->client('Euro Cafe')->settings->currency_id);

        $importer = $this->import(['client' => $this->fixture('contacts')], ['client']);

        $this->assertEquals(0, $importer->entity_count['clients']);
        $this->assertEquals('Client already exists', $importer->getErrors()['client'][0]['error']);
    }

    public function testInvoiceImport()
    {
        $importer = $this->import([
            'client' => $this->fixture('contacts'),
            'invoice' => $this->fixture('invoices'),
        ]);

        $this->assertEquals(5, $importer->entity_count['invoices']);

        /** Paid, with one taxed line */
        $invoice = $this->importedInvoice('INV-0001');

        $this->assertEquals($this->client('Ridgeway University')->id, $invoice->client_id);
        $this->assertEquals('2026-08-14', $invoice->date);
        $this->assertEquals('2026-08-28', $invoice->due_date);
        $this->assertEquals('PO-77', $invoice->po_number);
        $this->assertEquals(270, $invoice->amount);
        $this->assertEquals(30, $invoice->total_taxes);
        $this->assertEquals(0, $invoice->balance);
        $this->assertEquals(Invoice::STATUS_PAID, $invoice->status_id);
        $this->assertFalse((bool) $invoice->uses_inclusive_taxes);
        $this->assertEquals('VAT on Income', $invoice->line_items[0]->tax_name1);
        $this->assertEquals(20, $invoice->line_items[0]->tax_rate1);
        $this->assertEquals('', $invoice->line_items[1]->tax_name1);
        $this->assertEquals(0, $invoice->line_items[1]->tax_rate1);
        $this->assertEquals(1, $invoice->payments()->count());
        $this->assertEquals(270, $invoice->payments()->first()->amount);
        $this->assertEquals('2026-08-14', $invoice->payments()->first()->date);

        /** Unpaid, with a line discount and no due date */
        $invoice = $this->importedInvoice('INV-0002');

        $this->assertEquals('2026-09-05', $invoice->date);
        $this->assertEmpty($invoice->due_date);
        $this->assertEquals(10, $invoice->line_items[0]->discount);
        $this->assertEquals(1620, $invoice->amount);
        $this->assertEquals(1620, $invoice->balance);
        $this->assertEquals(Invoice::STATUS_SENT, $invoice->status_id);
        $this->assertFalse($invoice->payments()->exists());

        /** The amounts include tax, and the contact is not in the contacts file */
        $invoice = $this->importedInvoice('INV-0004');

        $this->assertTrue((bool) $invoice->uses_inclusive_taxes);
        $this->assertEquals(20, $invoice->line_items[0]->tax_rate1);
        $this->assertEquals(100, $invoice->amount);
        $this->assertEquals(16.67, $invoice->total_taxes);
        $this->assertEquals('Not In Contacts', $invoice->client->name);

        $this->assertEquals(3, $this->importedInvoice('INV-0005')->client->getSetting('currency_id'));
        $this->assertEquals(Invoice::STATUS_DRAFT, $this->importedInvoice('INV-0006')->status_id);

        /** Listed in the import's email, not imported */
        $this->assertNull($this->importedInvoice('INV-0003'));
        $this->assertNull($this->importedInvoice('INV-0007'));
        $this->assertNull($this->importedInvoice('CN-0001'));
        $this->assertEquals(
            ['Invoice with a credit of 100.00 not imported', 'Voided invoice not imported', 'Sales credit note not imported'],
            array_column($importer->getErrors()['invoice'], 'error')
        );

        $this->assertEquals(1620, $this->client('Bayside Club')->balance);
        $this->assertEquals(270, $this->client('Ridgeway University')->paid_to_date);
        $this->assertEquals(0, $this->client('Ridgeway University')->balance);
    }

    /** A credit note is not a payment, it would be income in the cash reports */
    public function testInvoicesWithCreditsAreReported()
    {
        $importer = $this->importRows([
            'A,P-1,14/08/2026,,300,0,200,Credit,1,300,300,,0,GBP,Sales invoice,Awaiting Payment',
            'A,P-2,14/08/2026,,300,50,150,Payment and credit,1,300,300,,0,GBP,Sales invoice,Awaiting Payment',
            'A,P-3,14/08/2026,,300,0,0,Paid by a credit,1,300,300,,0,GBP,Sales invoice,Paid',
            'A,P-4,14/08/2026,,300,100,200,Payment,1,300,300,,0,GBP,Sales invoice,Awaiting Payment',
            'A,P-5,14/08/2026,,300,300,0,Paid,1,300,300,,0,GBP,Sales invoice,Paid',
        ]);

        $this->assertEquals(2, $importer->entity_count['invoices']);
        $this->assertEquals([
            'Invoice with a credit of 100.00 not imported',
            'Invoice with a credit of 100.00 not imported',
            'Invoice with a credit of 300.00 not imported',
        ], array_column($importer->getErrors()['invoice'], 'error'));

        $invoice = $this->importedInvoice('P-4');

        $this->assertEquals(200, $invoice->balance);
        $this->assertEquals(Invoice::STATUS_PARTIAL, $invoice->status_id);
        $this->assertEquals(100, $invoice->payments()->first()->amount);
        $this->assertEquals(0, $this->importedInvoice('P-5')->balance);
        $this->assertEquals(400, $this->client('A')->paid_to_date);

        $report = new ProfitLoss($this->company, [
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'date_range' => 'custom',
            'is_income_billed' => false,
            'include_tax' => true,
        ]);
        $report->build();

        $this->assertEquals(400, $report->getIncome());
    }

    public function testProductsKeepThePricesOfTheProductsFile()
    {
        $this->company->update_products = true;
        $this->company->save();

        $importer = $this->import([
            'product' => $this->fixture('items'),
            'invoice' => $this->fixture('invoices'),
        ]);

        $this->assertEquals(2, $importer->entity_count['products']);

        $product = $this->product('DEV');

        $this->assertEquals('Development hour', $product->notes);
        $this->assertEquals(95, $product->price);

        $product = $this->product('DES');

        $this->assertEquals('Design', $product->notes);
        $this->assertEquals(1290, $product->price);
        $this->assertEquals(40, $product->cost);
        $this->assertEquals(12, $product->in_stock_quantity);

        $this->assertTrue((bool) $this->company->fresh()->update_products);
    }

    public function testNumbersAreReadWithADecimalPointWhateverTheCompanyUses()
    {
        $this->company->use_comma_as_decimal_place = true;
        $this->company->save();

        $this->import(['product' => $this->fixture('items'), 'invoice' => $this->fixture('invoices')]);

        $this->assertEquals(1290, $this->product('DES')->price);
        $this->assertEquals(270, $this->importedInvoice('INV-0001')->amount);
    }

    public function testClientMissingFromTheContactsIsCreatedFromItsInvoice()
    {
        $header = 'ContactName,EmailAddress,POCity,POCountry,InvoiceNumber,InvoiceDate,Total,InvoiceAmountDue,Quantity,UnitAmount,LineAmount,Currency';
        $importer = $this->import(['invoice' => $header."\n"
            ."Rive Gauche,rive@example.com,Paris,France,N-1,14/08/2026,10,10,1,10,10,EUR\n"
            ."Rive Gauche,rive@example.com,Paris,France,N-2,15/08/2026,20,20,1,20,20,EUR\n"
            .",,,,N-3,15/08/2026,20,20,1,20,20,EUR\n"]);

        $client = $this->client('Rive Gauche');

        $this->assertEquals(2, $importer->entity_count['invoices']);
        $this->assertEquals(2, $client->invoices()->count());
        $this->assertEquals(30, $client->balance);
        $this->assertEquals(3, $client->getSetting('currency_id'));
        $this->assertEquals('Paris', $client->city);
        $this->assertEquals(250, $client->country_id);
        $this->assertEquals('rive@example.com', $client->contacts->first()->email);
        $this->assertEquals(['No contact name'], array_column($importer->getErrors()['invoice'], 'error'));
    }

    public function testDateFormatIsReadFromTheFile()
    {
        /** 14/08 can only be day first, so 05/09 is too, even for a US company */
        $this->setCompany(840, 1);
        $this->importRows([
            'A,D-1,05/09/2026,14/09/2026,10,0,10,,1,10,10,,0,USD,Sales invoice,Awaiting Payment',
        ]);
        $this->assertEquals('2026-09-05', $this->importedInvoice('D-1')->date);

        $this->setCompany(826, 1);
        $this->importRows([
            'A,D-2,05/09/2026,05/20/2026,10,0,10,,1,10,10,,0,USD,Sales invoice,Awaiting Payment',
        ]);
        $this->assertEquals('2026-05-09', $this->importedInvoice('D-2')->date);

        /** No day above 12 in the file: the company's country decides */
        $this->importRows(['A,D-3,05/09/2026,,10,0,10,,1,10,10,,0,USD,Sales invoice,Awaiting Payment']);
        $this->assertEquals('2026-09-05', $this->importedInvoice('D-3')->date);

        $this->setCompany(840, 1);
        $this->importRows(['A,D-4,05/09/2026,,10,0,10,,1,10,10,,0,USD,Sales invoice,Awaiting Payment']);
        $this->assertEquals('2026-05-09', $this->importedInvoice('D-4')->date);
    }

    public function testTaxRateOfASmallLineComesFromTheLargestLineOfItsTaxType()
    {
        $this->importRows([
            'A,T-1,14/08/2026,,10.88,0,10.88,Small,1,10,10,City Tax,0.88,GBP,Sales invoice,Awaiting Payment',
            'A,T-2,14/08/2026,,1087.5,0,1087.5,Large,1,1000,1000,City Tax,87.5,GBP,Sales invoice,Awaiting Payment',
        ]);

        $this->assertEquals(8.75, $this->importedInvoice('T-1')->line_items[0]->tax_rate1);
        $this->assertEquals(10.88, $this->importedInvoice('T-1')->amount);
        $this->assertEquals('City Tax', $this->importedInvoice('T-1')->line_items[0]->tax_name1);
    }

    /** Xero rounds the discount of a line in another way, and its tax can be changed by hand */
    public function testTotalsAreKeptToTheCent()
    {
        $importer = $this->import(['invoice' => "ContactName,InvoiceNumber,InvoiceDate,Total,InvoiceAmountDue,Quantity,UnitAmount,Discount,LineAmount,TaxType,TaxAmount,Status\n"
            ."A,R-1,14/08/2026,1569.42,1569.42,4.68,343.24,2.3,1569.42,,0,Awaiting Payment\n"
            ."A,R-2,14/08/2026,119.99,0,1,100,,100,20% (VAT on Income),19.99,Paid\n"]);

        $this->assertEmpty($importer->getErrors());
        $this->assertEquals(1569.42, $this->importedInvoice('R-1')->amount);
        $this->assertEquals(119.99, $this->importedInvoice('R-2')->amount);
        $this->assertEquals(0, $this->importedInvoice('R-2')->balance);
        $this->assertEquals(20, $this->importedInvoice('R-2')->line_items[0]->tax_rate1);
        $this->assertEquals(119.99, $this->client('A')->paid_to_date);
    }

    public function testAnotherFileIsReported()
    {
        $importer = $this->import(['client' => "*ItemCode,ItemName\nA,B\n"]);

        $this->assertEquals('No ContactName', $importer->getErrors()['client'][0]['error']);
    }

    public function testLargeAmountsKeepTheirTotal()
    {
        $importer = $this->import(['invoice' => "ContactName,InvoiceNumber,InvoiceDate,Total,InvoiceAmountDue,Quantity,UnitAmount,Discount,LineAmount,TaxType,TaxAmount\n"
            ."A,B-1,14/08/2026,108812.50,108812.50,1,100000,,100000,Sales Tax,8812.50\n"
            ."A,B-2,14/08/2026,299000,299000,1,300000,1000,299000,,0\n"
            ."A,B-3,14/08/2026,6666.67,6666.67,1,10000,33.33,6666.67,,0\n"]);

        $this->assertEmpty($importer->getErrors());
        $this->assertEquals(8.8125, $this->importedInvoice('B-1')->line_items[0]->tax_rate1);
        $this->assertEquals(108812.50, $this->importedInvoice('B-1')->amount);
        $this->assertEquals(299000, $this->importedInvoice('B-2')->amount);
        $this->assertEquals(6666.67, $this->importedInvoice('B-3')->amount);
    }

    public function testDiscountIsReadAsAPercentageOrAnAmount()
    {
        $this->import(['invoice' => "ContactName,InvoiceNumber,InvoiceDate,Total,InvoiceAmountDue,Quantity,UnitAmount,Discount,LineAmount\n"
            ."A,L-1,14/08/2026,180,180,2,100,10.00,180\n"
            ."A,L-2,14/08/2026,190,190,2,100,10.00,190\n"]);

        $this->assertEquals(10, $this->importedInvoice('L-1')->line_items[0]->discount);
        $this->assertEquals(180, $this->importedInvoice('L-1')->amount);
        $this->assertEquals(5, $this->importedInvoice('L-2')->line_items[0]->discount);
        $this->assertEquals(190, $this->importedInvoice('L-2')->amount);
    }

    public function testInvoiceThatDoesNotAddUpIsReported()
    {
        $importer = $this->importRows([
            'A,S-1,14/08/2026,,300,0,200,One line of two,1,100,100,,0,GBP,Sales invoice,Awaiting Payment',
            'A,S-2,14/08/2026,,10,0,10,No unit amount,1,,10,,0,GBP,Sales invoice,Awaiting Payment',
            'A,S-3,14/08/2026,,10,0,10,,1,10,10,,0,LRD,Sales invoice,Awaiting Payment',
            'A,S-4,14/08/2026,,80,0,80,Work,1,100,100,,0,GBP,Sales invoice,Awaiting Payment',
            'A,S-4,14/08/2026,,80,0,80,Discount,1,-20,-20,,0,GBP,Sales invoice,Awaiting Payment',
        ]);

        $this->assertEquals([
            'The lines add up to 100.00, the total of the invoice is 300.00',
            'The lines add up to 0.00, the total of the invoice is 10.00',
            'Unknown currency LRD',
        ], array_column($importer->getErrors()['invoice'], 'error'));

        $this->assertEquals(1, $importer->entity_count['invoices']);
        $this->assertEquals(80, $this->importedInvoice('S-4')->amount);
    }

    public function testTaxRateWhenTheLargestLineIncludesTax()
    {
        $this->importRows([
            'A,G-1,14/08/2026,,111.1,0,111.1,Large,1,110,110,GST on Income,10,GBP,Sales invoice,Awaiting Payment',
            'A,G-1,14/08/2026,,111.1,0,111.1,Small,1,1.1,1.1,GST on Income,0.1,GBP,Sales invoice,Awaiting Payment',
            'A,G-2,14/08/2026,,1.1,0,1.1,Exclusive,1,1,1,GST on Income,0.1,GBP,Sales invoice,Awaiting Payment',
        ]);

        $invoice = $this->importedInvoice('G-1');

        $this->assertEquals([10, 10], array_column((array) $invoice->line_items, 'tax_rate1'));
        $this->assertEquals(111.1, $invoice->amount);
        $this->assertEquals(10.1, $invoice->total_taxes);
        $this->assertEquals(10, $this->importedInvoice('G-2')->line_items[0]->tax_rate1);
        $this->assertEquals(1.1, $this->importedInvoice('G-2')->amount);
    }

    public function testRaggedAndBlankRows()
    {
        $importer = $this->import([
            'client' => "*ContactName,EmailAddress,Person1FirstName,Person1Email\n"
                ."Short\n"
                .",,,\n"
                ." \n"
                ."Long,long@example.com,,,,extra\n"
                .",noname@example.com,,\n"
                ."Twice,ann@example.com,Ann,ANN@example.com\n",
            'product' => "ItemCode,SalesUnitPrice\n,\n,10\nP-1,10\n",
        ]);

        $this->assertEquals(2, $importer->entity_count['clients']);
        $this->assertNotNull($this->client('Short'));
        $this->assertEquals(['Ann'], $this->client('Twice')->contacts()->pluck('first_name')->all());
        $this->assertEquals(
            ['The row has 6 columns; expected 4.', 'No ContactName'],
            array_column($importer->getErrors()['client'], 'error')
        );

        $this->assertEquals(1, $importer->entity_count['products']);
        $this->assertEquals(['No ItemCode'], array_column($importer->getErrors()['product'], 'error'));
    }

    public function testBlankStockAndCostAreLeftAsTheyAre()
    {
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'product_key' => 'DEV',
            'cost' => 30,
            'in_stock_quantity' => 50,
        ]);

        $this->import(['product' => $this->fixture('items')]);

        $product = $product->fresh();

        $this->assertEquals(95, $product->price);
        $this->assertEquals(30, $product->cost);
        $this->assertEquals(50, $product->in_stock_quantity);
    }

    public function testClientsCreatedFromInvoicesRespectTheQuota()
    {
        config(['ninja.production' => true, 'ninja.environment' => 'hosted']);

        $this->account->plan = 'free';
        $this->account->hosted_client_count = $this->company->clients()->count();
        $this->account->save();
        $this->company->refresh();

        $importer = $this->importRows(['A,Q-1,14/08/2026,,10,0,10,,1,10,10,,0,GBP,Sales invoice,Awaiting Payment']);

        $this->assertEquals(0, $importer->entity_count['invoices']);
        $this->assertStringContainsString('more clients than your plan allows', $importer->getErrors()['invoice'][0]['error']);
    }

    public function testImportJob()
    {
        $hash = Str::random(32);

        foreach (['client' => 'contacts', 'product' => 'items', 'invoice' => 'invoices'] as $entity => $name) {
            Cache::put("{$hash}-{$entity}", base64_encode($this->fixture($name)), 360);
        }

        (new CSVIngest(['hash' => $hash, 'import_type' => 'xero'], $this->company))->handle();

        $this->assertEquals(270, $this->importedInvoice('INV-0001')->amount);
        $this->assertEquals(95, $this->product('DEV')->price);
        $this->assertEquals(1, $this->client('Ridgeway University')->contacts()->where('is_primary', true)->count());
    }

    public function testRowsThatCanNotBeImportedAreReported()
    {
        $this->importRows(['A,R-1,14/08/2026,,10,0,10,,1,10,10,,0,GBP,Sales invoice,Awaiting Payment']);

        $importer = $this->importRows([
            'A,R-1,14/08/2026,,10,0,10,,1,10,10,,0,GBP,Sales invoice,Awaiting Payment',
            'A,R-2,14/08/2026,,10,0,10,,1,10,10,,0,EUR,Sales invoice,Awaiting Payment',
            'A,,14/08/2026,,10,0,10,,1,10,10,,0,GBP,Sales invoice,Draft',
        ]);

        $this->assertEquals(0, $importer->entity_count['invoices']);
        $this->assertEquals([
            'Invoice number already exists',
            "The currency of the invoice (EUR) is not the client's currency",
            'No InvoiceNumber',
        ], array_column($importer->getErrors()['invoice'], 'error'));
    }

    private function setCompany(int $country_id, int $currency_id): void
    {
        $settings = $this->company->settings;
        $settings->country_id = (string) $country_id;
        $settings->currency_id = (string) $currency_id;
        $this->company->settings = $settings;
        $this->company->save();
    }

    private function fixture(string $name): string
    {
        return file_get_contents(base_path()."/tests/Feature/Import/xero_{$name}.csv");
    }

    private function importRows(array $rows): Xero
    {
        return $this->import(['invoice' => implode("\n", [self::INVOICE_HEADER, ...$rows])."\n"]);
    }

    private function import(array $files, array $entities = ['client', 'product', 'invoice']): Xero
    {
        $hash = Str::random(32);

        foreach ($files as $entity => $csv) {
            Cache::put("{$hash}-{$entity}", base64_encode($csv), 360);
        }

        $importer = new Xero(['hash' => $hash, 'import_type' => 'xero'], $this->company);

        foreach ($entities as $entity) {
            $importer->import($entity);
        }

        return $importer;
    }

    private function client(string $name): ?Client
    {
        return Client::query()->where('company_id', $this->company->id)->where('name', $name)->first();
    }

    private function importedInvoice(string $number): ?Invoice
    {
        return Invoice::query()->where('company_id', $this->company->id)->where('number', $number)->first();
    }

    private function product(string $product_key): ?Product
    {
        return Product::query()->where('company_id', $this->company->id)->where('product_key', $product_key)->first();
    }
}
