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

namespace Tests\Feature\Import;

use App\Import\Providers\BaseImport;
use App\Import\Providers\Csv;
use App\Import\Providers\Freshbooks;
use App\Import\Providers\Invoice2Go;
use App\Import\Providers\Invoicely;
use App\Import\Providers\Wave;
use App\Import\Providers\Zoho;
use App\Import\Transformer\Bank\BankTransformer;
use App\Import\Transformer\BaseTransformer;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Quote;
use App\Models\Task;
use App\Models\Timezone;
use App\Models\Vendor;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * The values of the imported records.
 */
class ImportValuesTest extends TestCase
{
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);

        config(['database.default' => config('ninja.db.default')]);

        $this->makeTestData();

        $this->withoutExceptionHandling();

        $this->setCountry(840);
    }

    #[DataProvider('dates')]
    public function testDates(int $country_id, string $date, string $expected): void
    {
        $this->setCountry($country_id);

        $this->assertEquals($expected, (new BaseTransformer($this->company))->parseDate($date));
    }

    public static function dates(): iterable
    {
        yield [826, '05/03/2026', '2026-03-05'];
        yield [826, '5/3/2026', '2026-03-05'];
        yield [826, '05/03/26', '2026-03-05'];
        yield [826, '12/25/2026', '2026-12-25'];
        yield [826, '05/03/2026 10:00', '2026-03-05'];
        yield [276, '05.03.26', '2026-03-05'];
        yield [826, '2026-03-05', '2026-03-05'];
        yield [840, '03/05/2026', '2026-03-05'];
        yield [840, '03/05/26', '2026-03-05'];
        yield [840, '13/05/2026', '2026-05-13'];
    }

    public function testNumbersOfACompanyWithADecimalComma(): void
    {
        $this->company->use_comma_as_decimal_place = true;

        $transformer = new BaseTransformer($this->company);

        foreach (['10.50' => 10.5, '1,234.56' => 1234.56, '1.234,56' => 1234.56, '1.234' => 1234, '10,5' => 10.5, '-10.50' => -10.5, 'kr. 50' => 50, '10.5000' => 10.5, '0.035' => 0.035, '(10,50)' => -10.5, '1,234,567' => 1234567] as $value => $expected) {
            $this->assertEquals($expected, $transformer->getFloat(['amount' => $value], 'amount'), $value);
        }

        $this->assertEquals(0.8912, $transformer->getFloatOrOne(['rate' => '0,8912'], 'rate'));
        $this->assertEquals(0.8912, $transformer->getFloatOrOne(['rate' => '0.8912'], 'rate'));
    }

    public function testRecurringInvoiceWords(): void
    {
        $transformer = new BaseTransformer($this->company);

        $this->assertEquals($transformer->getFrequency('weekly'), $transformer->getFrequency('Weekly'));
        $this->assertEquals(-1, $transformer->getRemainingCycles('Endless'));
        $this->assertEquals(-1, $transformer->getRemainingCycles(''));
        $this->assertEquals(5, $transformer->getRemainingCycles('5'));
        $this->assertEquals('always', $transformer->getAutoBillFlag('Yes'));
        $this->assertEquals('optout', $transformer->getAutoBillFlag('OptOut'));
    }

    #[DataProvider('bankTransactions')]
    public function testBankTransactions(array $columns, float $amount, string $type): void
    {
        $transaction = (new BankTransformer($this->company))->transform($columns + ['transaction.bank_integration_id' => 1]);

        $this->assertEquals($amount, $transaction['amount']);
        $this->assertEquals($type, $transaction['base_type']);
    }

    public static function bankTransactions(): iterable
    {
        yield [['transaction.payment_type_Credit' => '', 'transaction.payment_type_Debit' => '45.00'], 45, 'DEBIT'];
        yield [['transaction.payment_type_Credit' => '0.00', 'transaction.payment_type_Debit' => '45.00'], 45, 'DEBIT'];
        yield [['transaction.payment_type_Credit' => '1,200.00', 'transaction.payment_type_Debit' => ''], 1200, 'CREDIT'];
        yield [['transaction.amount' => '45.00', 'transaction.base_type' => 'Debit'], 45, 'DEBIT'];
    }

    public function testBlankCells(): void
    {
        $this->importCsv('invoice', ['client.name', 'invoice.number', 'invoice.due_date', 'item.cost', 'item.quantity'], [
            'A,,,10,1',
            'B,,,20,1',
            'C,,,30,1',
            'C,,,30,1',
        ]);

        $this->assertEquals(10, $this->client('A')->invoices()->sole()->amount);
        $this->assertEquals(20, $this->client('B')->invoices()->sole()->amount);
        $this->assertNull($this->client('A')->invoices()->sole()->due_date);
        $this->assertEquals([30, 30], $this->client('C')->invoices()->pluck('amount')->all());

        $this->importCsv('expense', ['expense.amount', 'expense.private_notes', 'expense.payment_date', 'expense.category'], ['12,Blank,,', ',,,']);

        $expense = $this->find(Expense::class, 'private_notes', 'Blank');

        $this->assertNull($expense->payment_date);
        $this->assertNull($expense->category_id);
        $this->assertFalse(Expense::query()->where('company_id', $this->company->id)->where('amount', 0)->exists());
    }

    public function testCancelledInvoice(): void
    {
        $this->importCsv('invoice', ['client.name', 'invoice.number', 'invoice.status', 'invoice.amount', 'invoice.balance', 'item.cost', 'item.quantity'], ['A,C-1,Cancelled,100,0,100,1', 'A,C-2,Void,100,0,100,1']);

        $invoice = $this->find(Invoice::class, 'number', 'C-1');

        $this->assertEquals(Invoice::STATUS_CANCELLED, $invoice->status_id);
        $this->assertEquals(0, $invoice->balance);
        $this->assertEquals(0, $invoice->paid_to_date);
        $this->assertEquals(0, $invoice->client->fresh()->balance);
        $this->assertEquals(Invoice::STATUS_CANCELLED, $this->find(Invoice::class, 'number', 'C-2')->status_id);
    }

    public function testCancelledInvoiceWithVerifactu(): void
    {
        $settings = $this->company->settings;
        $settings->e_invoice_type = 'VERIFACTU';
        $this->company->settings = $settings;
        $this->company->save();

        $importer = $this->importCsv('invoice', ['client.name', 'invoice.number', 'invoice.status', 'item.cost', 'item.quantity'], ['A,C-3,Cancelled,100,1']);

        $this->assertEquals('Cancelled invoice not imported', $importer->getErrors()['invoice'][0]['error']);
    }

    public function testQuoteWithAPercentageDiscount(): void
    {
        $this->importCsv('quote', ['client.name', 'quote.number', 'quote.discount', 'quote.is_amount_discount', 'item.cost', 'item.quantity'], ['A,Q-1,10,no,200,1', 'A,Q-2,10,0,200,1', 'A,Q-3,10,yes,200,1']);

        $this->assertEquals(180, $this->find(Quote::class, 'number', 'Q-1')->amount);
        $this->assertEquals(180, $this->find(Quote::class, 'number', 'Q-2')->amount);
        $this->assertEquals(190, $this->find(Quote::class, 'number', 'Q-3')->amount);

        $this->importCsv('purchase_order', ['vendor.name', 'purchase_order.number', 'purchase_order.discount', 'purchase_order.is_amount_discount', 'purchase_order.due_date', 'item.cost', 'item.quantity'], ['V,PO-1,10,no,,200,1']);

        $this->assertEquals(180, $this->find(PurchaseOrder::class, 'number', 'PO-1')->amount);
        $this->assertNull($this->find(PurchaseOrder::class, 'number', 'PO-1')->due_date);
    }

    public function testProductKeepsWhatIsNotInTheFile(): void
    {
        $this->importCsv('product', ['product.product_key', 'product.notes', 'product.cost', 'product.price'], ['Bolt,M8,2,5']);
        $this->importCsv('product', ['product.product_key', 'product.price'], ['Bolt,6']);

        $product = $this->find(Product::class, 'product_key', 'Bolt');

        $this->assertEquals(6, $product->price);
        $this->assertEquals(2, $product->cost);
        $this->assertEquals('M8', $product->notes);
    }

    public function testVendorsAndPaymentMethod(): void
    {
        $this->importCsv('expense', ['expense.amount', 'expense.private_notes', 'expense.vendor'], ['12,Bolts,Acme Supply']);

        $this->assertEquals('Acme Supply', $this->find(Expense::class, 'private_notes', 'Bolts')->vendor->name);

        $importer = $this->importCsv('vendor', ['vendor.name'], ['Acme Supply']);

        $this->assertEquals('Vendor already exists', $importer->getErrors()['vendor'][0]['error']);
        $this->assertEquals(1, Vendor::query()->where('company_id', $this->company->id)->where('name', 'Acme Supply')->count());

        $this->importCsv('vendor', ['vendor.name', 'contact.first_name', 'contact.email'], ['Bolt & Co,Ada,ada@example.com', 'Bolt & Co,Grace,grace@example.com']);

        $this->assertEquals(['Ada', 'Grace'], $this->find(Vendor::class, 'name', 'Bolt & Co')->contacts->pluck('first_name')->sort()->values()->all());

        $this->importCsv('client', ['client.name'], ['A']);
        $this->importCsv('payment', ['payment.client_id', 'payment.amount', 'payment.number', 'payment.method'], ['A,10,P-1,Bank Transfer']);

        $this->assertEquals(PaymentType::BANK_TRANSFER, $this->find(Payment::class, 'number', 'P-1')->type_id);
    }

    public function testTaskDateInSummerAndWinter(): void
    {
        $settings = $this->company->settings;
        $settings->timezone_id = (string) Timezone::query()->where('name', 'Europe/Berlin')->value('id');
        $this->company->settings = $settings;
        $this->company->save();

        $this->importCsv('task', ['task.number', 'task.start_date', 'task.duration'], ['T-3,2026-01-05,2', 'T-4,2026-07-05,2']);

        $this->assertEquals('2026-01-05', $this->find(Task::class, 'number', 'T-3')->calculated_start_date);
        $this->assertEquals('2026-07-05', $this->find(Task::class, 'number', 'T-4')->calculated_start_date);
    }

    #[DataProvider('durations')]
    public function testTaskDurations(string $duration, int $seconds): void
    {
        $this->setCountry(826);

        $this->importCsv('task', ['task.number', 'task.start_date', 'task.duration', 'task.due_date'], ["T-1,05/03/2026,{$duration},TBD"]);

        $task = $this->find(Task::class, 'number', 'T-1');

        $this->assertEquals($seconds, $task->calcDuration());
        $this->assertNull($task->due_date);
        $this->assertEquals('2026-03-05', now()->setTimestamp(json_decode($task->time_log)[0][0])->setTimezone($this->company->timezone()->name)->format('Y-m-d'));
    }

    public static function durations(): iterable
    {
        yield ['02:30:00', 9000];
        yield ['26:30', 95400];
        yield ['1.5', 5400];
        yield ['2h 30m', 9000];
        yield ['90 min', 5400];
        yield ['5400', 5400];
    }

    public function testTaskWithTwoDurationsOnOneDay(): void
    {
        $this->importCsv('task', ['task.number', 'task.start_date', 'task.duration'], ['T-2,2026-03-05,2', 'T-2,2026-03-05,1']);

        $this->assertEquals(3 * 3600, $this->find(Task::class, 'number', 'T-2')->calcDuration());
    }

    public function testDelimiter(): void
    {
        $importer = new Csv(['hash' => '', 'import_type' => 'csv', 'column_map' => []], $this->company);

        $this->assertEquals(';', $importer->detectDelimiter("Rechnungs-Nr.;Kunde Nr.;Betrag\n1;A;10,5\n"));
    }

    public function testFreshbooks(): void
    {
        $importer = $this->importFiles(Freshbooks::class, [
            'client' => "Organization,First Name,Last Name,Email\n,Ada,Lovelace,ada@example.com\n,Grace,Hopper,grace@example.com\n",
            'invoice' => "Client Name,Invoice #,Date Issued,Date Due,Invoice Status,Date Paid,Item Name,Item Description,Rate,Quantity,Discount Percentage,Line Subtotal,Tax 1 Type,Tax 1 Amount,Tax 2 Type,Tax 2 Amount,Line Total,Currency\n"
                ."Ada Lovelace,F-1,2026-01-28,2026-02-27,sent,,Work,,100,1,0,100,HST,13,,0,113,EUR\n"
                ."Ada Lovelace,F-1,2026-01-28,2026-02-27,sent,,Refund,,-20,1,0,-20,HST,-2.6,,0,-22.6,EUR\n"
                ."Ada Lovelace,F-2,2026-01-28,,sent,2026-02-01,Credit,,-5,1,0,-5,,,,,-5,EUR\n"
                ."Ada Lovelace,F-2,2026-01-28,,sent,2026-02-01,Work,,15,1,0,15,,,,,15,EUR\n"
                ."Ada Lovelace,F-3,2026-01-28,,sent,,Work,,10,1,0,10,,0,,0,10,USD\n"
                ."Alan Turing,F-4,2026-01-28,,sent,,Work,,10,1,0,10,,0,,0,10,GBP\n"
                ."Alan Turing,F-5,2026-01-28,,void,,Work,,10,1,0,10,,0,,0,10,GBP\n",
        ]);

        $invoice = $this->find(Invoice::class, 'number', 'F-1');

        $this->assertEquals(90.4, $invoice->amount);
        $this->assertEquals('2026-02-27', $invoice->due_date);
        $this->assertEquals(10, $this->find(Invoice::class, 'number', 'F-2')->amount);
        $this->assertStringContainsString("is not the client's currency", $importer->getErrors()['invoice'][0]['error']);
        $this->assertEquals(3, $this->client('Ada Lovelace')->settings->currency_id);
        $this->assertEquals(2, $this->client('Alan Turing')->settings->currency_id);
        $this->assertEquals('Void invoice not imported', $importer->getErrors()['invoice'][1]['error']);
        $this->assertEquals('grace@example.com', $this->client('Grace Hopper')->contacts->first()->email);
    }

    public function testRaggedRowsAndAMissingFile(): void
    {
        $this->company->update_products = false;
        $this->company->save();

        $importer = $this->importFiles(Freshbooks::class, ['client' => "Organization,Email\nShort\n\nLong,a@example.com,x\n,\nFull,b@example.com\n"]);

        $this->assertEquals(2, $importer->entity_count['clients']);
        $this->assertEquals('The row has 3 columns; expected 2.', $importer->getErrors()['client'][0]['error']);
        $this->assertFalse((bool) $this->company->fresh()->update_products);
    }

    public function testWaveInvoice(): void
    {
        $header = 'Transaction Date,Transaction Line Description,Amount (One column),Customer,Invoice Number,Amount Before Sales Tax,Sales Tax Amount,Sales Tax Name,Account Group,Account Type';

        $this->importFiles(Wave::class, ['invoice' => implode("\n", [
            $header,
            '2026-01-28,Design,200.00,A,W-1,200.00,26.00,HST,Income,Income',
            '2026-01-28,Discount,-20.00,A,W-1,-20.00,-2.60,HST,Income,Discount',
            '2026-01-28,HST,23.40,A,W-1,23.40,,,Liability,Sales Tax',
            '2026-01-28,,203.40,A,W-1,203.40,,,Asset,System Receivable Invoice',
            '2026-02-03,,-100.00,A,W-1,-100.00,,,Asset,System Receivable Invoice',
        ])."\n"]);

        $invoice = $this->find(Invoice::class, 'number', 'W-1');

        $this->assertEquals(203.4, $invoice->amount);
        $this->assertEquals(103.4, $invoice->balance);
        $this->assertCount(2, $invoice->line_items);
        $this->assertEquals('2026-02-03', $invoice->payments()->sole()->date);
    }

    public function testZohoInvoice(): void
    {
        $header = 'Invoice Date,Invoice Number,Invoice Status,Customer Name,Last Payment Date,Entity Discount Amount,Item Name,Quantity,Item Price,Discount Amount,Item Tax,Item Tax %,Is Inclusive Tax,Shipping Charge,Adjustment,Total,Balance,Is Discount Before Tax,SubTotal,Entity Discount Percent';

        $importer = $this->importFiles(Zoho::class, [
            'client' => "Display Name,Company Name,Currency Code,EmailID,Customer ID\nA,A,EUR,a@example.com,1\n",
            'invoice' => implode("\n", [
                $header,
                '2026-01-28,Z-1,Closed,A,2026-02-03,0,Parts,1000,0.035,0,VAT,20,false,10,-2,50,0,true,35,0',
                '2026-01-28,Z-2,Void,A,,0,Parts,1,100,0,,,false,0,0,100,0,true,100,0',
                '2026-01-28,Z-3,Closed,A,2026-02-03,10,Parts,1,100,0,VAT,20,false,10,0,118,0,true,100,10',
                '2026-01-28,Z-4,Closed,A,2026-02-03,10,Parts,1,100,0,VAT,20,false,0,0,110,0,false,100,10',
                '2026-01-28,Z-5,Closed,A,2026-02-03,0,Parts,1,100,0,VAT,20,false,0,0,300,0,true,100,0',
                '2026-01-28,Z-6,Closed,A,2026-02-03,0,Parts,1,100,0,VAT,20,false,0,0,108,0,true,100,10',
            ])."\n",
        ]);

        $invoice = $this->find(Invoice::class, 'number', 'Z-1');

        $this->assertEquals(50, $invoice->amount);
        $this->assertEquals(0, $invoice->balance);
        $this->assertEquals('2026-02-03', $invoice->payments()->sole()->date);
        $this->assertEquals(3, $this->client('A')->settings->currency_id);
        $this->assertEquals(118, $this->find(Invoice::class, 'number', 'Z-3')->amount);
        $this->assertEquals(0, $this->find(Invoice::class, 'number', 'Z-3')->balance);
        $this->assertEquals(110, $this->find(Invoice::class, 'number', 'Z-4')->amount);
        $this->assertEquals(108, $this->find(Invoice::class, 'number', 'Z-6')->amount);
        $this->assertEquals([
            'Void invoice not imported',
            'The lines add up to 120.00, the total of the invoice is 300.00',
        ], array_column($importer->getErrors()['invoice'], 'error'));
    }

    public function testTotalsWithTheSettingsOfTheCompany(): void
    {
        $settings = $this->company->settings;
        $settings->inclusive_taxes = true;
        $settings->enable_rappen_rounding = true;
        $this->company->settings = $settings;
        $this->company->save();

        $header = 'Client Name,Invoice #,Date Issued,Invoice Status,Date Paid,Item Name,Item Description,Rate,Quantity,Discount Percentage,Line Subtotal,Tax 1 Type,Tax 1 Amount,Tax 2 Type,Tax 2 Amount,Line Total,Currency';

        $importer = $this->importFiles(Freshbooks::class, ['invoice' => implode("\n", [
            $header,
            'A,S-1,2026-01-28,sent,2026-02-01,Work,,200,1,0,200,HST,26,,0,226,USD',
            'A,S-2,2026-01-28,sent,2026-02-01,Work,,100.02,1,0,100.02,,0,,0,100.02,USD',
            'B,S-3,2026-01-28,sent,2026-02-01,Work,,105,1,0,105,VAT,10,,0,115,JPY',
            'B,S-4,2026-01-28,sent,2026-02-01,Work,,100.4,1,0,100.4,,0,,0,103,JPY',
        ])."\n"]);

        $this->assertEquals(226, $this->find(Invoice::class, 'number', 'S-1')->amount);
        $this->assertEquals(115, $this->find(Invoice::class, 'number', 'S-3')->amount);
        $this->assertEquals(0, $this->find(Invoice::class, 'number', 'S-3')->balance);
        $this->assertEquals([
            'The lines add up to 100.05, the total of the invoice is 100.02',
            'The lines add up to 100, the total of the invoice is 103',
        ], array_column($importer->getErrors()['invoice'], 'error'));
    }

    public function testWaveExpense(): void
    {
        $this->importFiles(Wave::class, ['invoice' => "Transaction ID,Transaction Date,Transaction Date Added,Amount (One column),Sales Tax Amount,Sales Tax Name,Vendor,Bill Number,Notes / Memo,Account Name,Account Group,Account Type\n"
            ."1,2026-01-28,2026-03-01,\"1,234.56\",0,,Acme Supply,B-1,Desk,Office,Expense,Operating Expense\n"]);

        $expense = $this->find(Expense::class, 'public_notes', 'Desk');

        $this->assertEquals(1234.56, $expense->amount);
        $this->assertEquals('2026-01-28', $expense->date);
    }

    public function testUnpaidInvoice2GoInvoice(): void
    {
        $csv = str_replace(',unsent,unsent,', ',sent,sent,', file_get_contents(base_path().'/tests/Feature/Import/i2g_invoices.csv'));

        $this->importFiles(Invoice2Go::class, ['invoice' => $csv]);

        $invoice = $this->find(Invoice::class, 'number', '2');

        $this->assertEquals(Invoice::STATUS_SENT, $invoice->status_id);
        $this->assertFalse($invoice->payments()->exists());
    }

    #[DataProvider('invoice2GoInvoices')]
    public function testInvoice2GoTotals(array $changes, float $amount, float $total_taxes): void
    {
        $item = 'Design,2,parts,false,"rate,tax_id;10,1'.($changes['Tax 2'] ?? '').'",100,%s';
        $changes['Items'] = 'code,description,qty,unit_type,withholding_tax_applies,applied_taxes,unit_price,discount_percentage,discount_type,discount_amount;,'.sprintf($item, $changes['Items'] ?? '0,no_discount,0');

        $file = fopen(base_path().'/tests/Feature/Import/i2g_invoices.csv', 'r');
        $header = fgetcsv($file, escape: '');
        $row = array_merge(array_combine($header, fgetcsv($file, escape: '')), ['DocumentNumber' => 'I-1', 'DocumentStatus' => 'sent', 'CurrencyCode' => 'EUR', 'TotalAmount' => $amount], $changes);

        $file = fopen('php://memory', 'r+');
        fputcsv($file, $header, escape: '');
        fputcsv($file, array_intersect_key($row, array_flip($header)), escape: '');
        rewind($file);

        $this->importFiles(Invoice2Go::class, ['invoice' => stream_get_contents($file)]);

        $invoice = $this->find(Invoice::class, 'number', 'I-1');

        $this->assertEquals($amount, $invoice->amount);
        $this->assertEquals($total_taxes, round($invoice->total_taxes, 2));
        $this->assertCount(isset($changes['ShipAmount']) ? 2 : 1, $invoice->line_items);
        $this->assertEquals(3, $invoice->client->settings->currency_id);
    }

    public static function invoice2GoInvoices(): iterable
    {
        yield [[], 220, 20];
        yield [['DiscountType' => 'percentage', 'Discount' => 10, 'DiscountValue' => 10, 'DiscountAmount' => 20], 198, 18];
        yield [['Items' => '25,percentage,0'], 165, 15];
        yield [['Items' => '0,amount,3'], 216.7, 19.7];
        yield [['Tax 2' => ';5,2'], 230, 30];
        yield [['ShipAmount' => 15], 235, 20];
        yield [['Taxes' => 'name,auto_apply,inclusive,id,rates,accumulative_of;GST,true,true,1,"is_default,value;true,10",'], 200, 18.18];
    }

    public function testInvoicelyStatuses(): void
    {
        $importer = $this->importFiles(Invoicely::class, ['invoice' => "Date,Due,Details,Client,Status,Total\nJan 28 2026,Jan 28 2026,IN-1,A,Draft,\"1,020.00\"\nJan 28 2026,Jan 28 2026,IN-2,A,Cancelled,50.00\n"]);

        $this->assertEquals(Invoice::STATUS_DRAFT, $this->find(Invoice::class, 'number', 'IN-1')->status_id);
        $this->assertEquals('Void invoice not imported', $importer->getErrors()['invoice'][0]['error']);
    }

    private function setCountry(int $country_id): void
    {
        $settings = $this->company->settings;
        $settings->country_id = (string) $country_id;
        $settings->currency_id = '1';
        $this->company->settings = $settings;
        $this->company->save();
    }

    private function importCsv(string $entity, array $columns, array $rows): BaseImport
    {
        return $this->importFiles(Csv::class, [$entity => implode("\n", [implode(',', $columns), ...$rows])."\n"], [
            'import_type' => 'csv',
            'skip_header' => true,
            'column_map' => [$entity => ['mapping' => $columns]],
        ]);
    }

    private function importFiles(string $provider, array $files, array $request = ['import_type' => 'other']): BaseImport
    {
        $hash = Str::random(32);

        foreach ($files as $entity => $csv) {
            Cache::put("{$hash}-{$entity}", base64_encode($csv), 360);
        }

        $importer = new $provider($request + ['hash' => $hash], $this->company);

        foreach ($request['import_type'] === 'csv' ? array_keys($files) : ['client', 'invoice', 'expense'] as $entity) {
            $importer->import($entity);
        }

        return $importer;
    }

    private function client(string $name): Client
    {
        return $this->find(Client::class, 'name', $name);
    }

    private function find(string $model, string $column, string $value)
    {
        return $model::query()->where('company_id', $this->company->id)->where($column, $value)->firstOrFail();
    }
}
