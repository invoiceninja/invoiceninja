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

namespace Tests\Feature\Import\Harvest;

use App\DataMapper\Schedule\EmailStatement;
use App\Import\Providers\Harvest;
use App\Jobs\Import\CSVIngest;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Scheduler;
use App\Models\Task;
use App\Services\Scheduler\InvoiceOutstandingTasksService;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 *
 *  App\Import\Providers\Harvest
 */
class HarvestTest extends TestCase
{
    use MockAccountData;

    private const INVOICE_HEADER = 'Issue Date,Last Payment Date,ID,PO Number,Client,Subject,Invoice Amount,Paid Amount,Balance,Subtotal,Discount,Tax,Tax2,Currency,Currency Symbol,Document Type';

    private const LINE_HEADER = 'Invoice ID,Client,Project,Item Type,Item Description,Item Quantity,Item Unit Price,Item Amount,Item Discount,Item Tax,Item Tax2,Currency,Invoice Type,Issue Date';

    private const TIME_HEADER = 'Date,Client,Project,Project Code,Task,Notes,Hours,Started At,Ended At,Billable?,Invoiced?,Approved?,First Name,Last Name,Roles,Employee?,Billable Rate,Billable Amount,Cost Rate,Cost Amount,Currency,External Reference URL';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);

        config(['database.default' => config('ninja.db.default')]);

        $this->makeTestData();

        $this->withoutExceptionHandling();

        $settings = $this->company->settings;
        $settings->country_id = '276';
        $settings->currency_id = '3';
        $settings->timezone_id = '40';
        $this->company->settings = $settings;
        $this->company->save();
    }

    public function testImportJob()
    {
        $hash = Str::random(32);

        foreach ($this->files() as $entity => $csv) {
            Cache::put("{$hash}-{$entity}", base64_encode($csv), 360);
        }

        (new CSVIngest(['hash' => $hash, 'import_type' => 'harvest'], $this->company))->handle();

        $client = $this->record(Client::class, 'name', 'Hafen GmbH');

        $this->assertEquals('Kai 1', $client->address1);
        $this->assertEquals('20457 Hamburg', $client->address2);
        $this->assertEquals(276, $client->country_id);
        $this->assertEquals(['ada@hafen.example.com', 'grace@hafen.example.com'], $client->contacts->pluck('email')->sort()->values()->all());

        $project = $this->record(Project::class, 'name', 'Website');

        $this->assertEquals($client->id, $project->client_id);
        $this->assertEquals(95.5, $project->task_rate);
        $this->assertEquals(1, Project::query()->where('company_id', $this->company->id)->where('name', 'Website')->count());

        $invoice = $this->record(Invoice::class, 'number', 'H-1');

        $this->assertEquals($client->id, $invoice->client_id);
        $this->assertEquals(1190, $invoice->amount);
        $this->assertEquals(0, $invoice->balance);
        $this->assertEquals(Invoice::STATUS_PAID, $invoice->status_id);
        $this->assertEquals(19, $invoice->tax_rate1);
        $this->assertEquals('2026-03-20', $invoice->payments()->first()->date);

        $quote = $this->record(Quote::class, 'number', 'E-1');

        $this->assertEquals(500, $quote->amount);
        $this->assertEquals(Quote::STATUS_APPROVED, $quote->status_id);

        $expense = $this->record(Expense::class, 'private_notes', 'Train');

        $this->assertEquals(45.5, $expense->amount);
        $this->assertEquals('Travel', $expense->category->name);
        $this->assertEquals($project->id, $expense->project_id);
        $this->assertTrue((bool) $expense->should_be_invoiced);
        $this->assertFalse((bool) $this->record(Expense::class, 'private_notes', 'Hotel')->should_be_invoiced);
    }

    public function testTimeImport()
    {
        $importer = $this->import($this->files(), ['client', 'task']);

        $this->assertEquals(2, $importer->entity_count['tasks']);

        $open = $this->record(Task::class, 'custom_value1', 'Design');

        $this->assertEquals(95.5, $open->rate);
        $this->assertEquals('Website', $open->project->name);
        $this->assertNull($open->deleted_at);

        /** The times are in the timezone of the company */
        $log = json_decode($open->time_log)[0];
        $timezone = $this->company->timezone()->name;

        $this->assertEquals('2026-02-02 10:30', now()->setTimestamp($log[0])->setTimezone($timezone)->format('Y-m-d H:i'));
        $this->assertEquals('2026-02-02 13:00', now()->setTimestamp($log[1])->setTimezone($timezone)->format('Y-m-d H:i'));

        /** Time that was invoiced in Harvest is archived, and not billable */
        $invoiced = $this->record(Task::class, 'custom_value1', 'Development');

        $this->assertNotNull($invoiced->deleted_at);
        $this->assertFalse((bool) $invoiced->is_deleted);
        $this->assertEquals(1.5 * 3600, $invoiced->calcDuration());
        $this->assertEquals(0, $invoiced->calcDuration(true));
    }

    public function testInvoicedTimeIsNotBilledAgain()
    {
        $this->import($this->files(), ['client', 'task']);

        $client = $this->record(Client::class, 'name', 'Hafen GmbH');

        $scheduler = new Scheduler();
        $scheduler->company_id = $this->company->id;
        $scheduler->user_id = $this->user->id;
        $scheduler->template = 'invoice_outstanding_tasks';
        $scheduler->frequency_id = RecurringInvoice::FREQUENCY_MONTHLY;
        $scheduler->next_run = now();
        $scheduler->next_run_client = now();
        $scheduler->parameters = [
            'clients' => [$client->hashed_id],
            'include_project_tasks' => true,
            'auto_send' => false,
            'date_range' => EmailStatement::CUSTOM_RANGE,
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
        ];
        $scheduler->save();

        (new InvoiceOutstandingTasksService($scheduler))->run();

        $this->assertEquals([238.75], $client->invoices()->pluck('amount')->map(fn($amount) => (float) $amount)->all());
    }

    public function testInvoicesWithoutTheOtherFiles()
    {
        $importer = $this->importInvoices([
            '2026-03-02,2026-03-20,W-1,,Blue Fern,Retainer,100.0,40.0,60.0,100.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice',
            '2026-03-02,,W-2,,Blue Fern,Discounted,107.1,0.0,107.1,100.0,10.0,17.1,0.0,Euro - EUR,€,Standard Invoice',
            '2026-03-02,,W-3,,Blue Fern,Written off,100.0,0.0,0.0,100.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice',
            '2026-03-02,,W-4,,Maple,Canadian,100.0,0.0,100.0,100.0,0.0,0.0,0.0,Canadian Dollar - CAD,$,Standard Invoice',
            '2026-03-02,,W-5,,Maple,Other currency,100.0,0.0,100.0,100.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice',
        ]);

        $this->assertEquals(3, $importer->entity_count['invoices']);
        $this->assertEqualsCanonicalizing([
            'Written off invoice not imported',
            "The currency of the invoice (EUR) is not the client's currency",
        ], array_column($importer->getErrors()['invoice'], 'error'));

        $partial = $this->record(Invoice::class, 'number', 'W-1');

        $this->assertEquals(60, $partial->balance);
        $this->assertEquals(40, $partial->paid_to_date);

        $discounted = $this->record(Invoice::class, 'number', 'W-2');

        $this->assertEquals(107.1, $discounted->amount);
        $this->assertEquals(9, $this->record(Client::class, 'name', 'Maple')->settings->currency_id);
    }

    public function testPaymentsKeepTheirDates()
    {
        $row = '2025-12-01,2026-01-15,%s,,Blue Fern,,300.0,%s,%s,300.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice';
        $files = [
            'invoice' => implode("\n", [
                self::INVOICE_HEADER,
                sprintf($row, 'P-1', '300.0', '0.0'),
                sprintf($row, 'P-2', '300.0', '0.0'),
                sprintf($row, 'P-3', '250.0', '50.0'),
                sprintf($row, 'P-4', '300.0', '0.0'),
                sprintf($row, 'P-5', '100.0', '200.0'),
                sprintf($row, 'P-6', '300.0', '0.0'),
                sprintf($row, 'P-7', '', '300.0'),
            ])."\n",
            'payment' => "Payment Date,Invoice ID,Client,Payment Amount\n"
                ."2025-12-10,P-1,Blue Fern,200.0\n2026-01-15,P-1,Blue Fern,100.0\n"
                ."2025-12-10,P-2,Blue Fern,200.0\n"
                ."2025-12-10,P-3,Blue Fern,200.0\n"
                ."2025-12-10,P-5,Blue Fern,200.0\n"
                ."2026-01-15,P-6,Blue Fern,100.0\n"
                ."2025-12-10,P-7,Blue Fern,200.0\n",
        ];
        $importer = $this->import($files);

        $expected = [
            'P-1' => [0, ['2025-12-10 200', '2026-01-15 100']],
            /** The rest of the paid amount gets the date of the last payment */
            'P-2' => [0, ['2025-12-10 200', '2026-01-15 100']],
            'P-3' => [50, ['2025-12-10 200', '2026-01-15 50']],
            'P-4' => [0, ['2026-01-15 300']],
            'P-6' => [0, ['2026-01-15 100', '2026-01-15 200']],
            /** No paid amount to compare with */
            'P-7' => [100, ['2025-12-10 200']],
        ];

        foreach ($expected as $number => [$balance, $payments]) {
            $invoice = $this->record(Invoice::class, 'number', $number);

            $this->assertEquals($balance, $invoice->balance);
            $this->assertEquals($balance > 0 ? Invoice::STATUS_PARTIAL : Invoice::STATUS_PAID, $invoice->status_id);
            $this->assertEquals($payments, $invoice->payments()->get()->map(fn($payment) => $payment->date.' '.(float) $payment->amount)->sort()->values()->all());
        }

        $this->assertEquals([
            '100.00 of the paid amount is not in the payments file, it was imported with the date 2026-01-15',
            '50.00 of the paid amount is not in the payments file, it was imported with the date 2026-01-15',
            '300.00 of the paid amount is not in the payments file, it was imported with the date 2026-01-15',
            '200.00 of the paid amount is not in the payments file, it was imported with the date 2026-01-15',
        ], array_column($importer->getErrors()['payment'], 'error'));
        $this->assertEquals(
            ['The payments add up to 200.00, the paid amount of the invoice is 100.00'],
            array_column($importer->getErrors()['invoice'], 'error')
        );

        $this->assertArrayNotHasKey('payment', $this->import($files)->getErrors());
    }

    public function testLinesThatDoNotAddUpToTheInvoiceAreReported()
    {
        $importer = $this->importInvoices(
            [
                '2026-03-02,,L-1,,Blue Fern,,300.0,0.0,300.0,300.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice',
                '2026-03-02,,L-2,,Blue Fern,,0.0,0.0,0.0,100.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice',
                '2026-03-02,,,,Blue Fern,,50.0,0.0,50.0,50.0,0.0,0.0,0.0,Euro - EUR,€,Standard Invoice',
            ],
            ['L-1,Blue Fern,,Service,Design,1.0,100.0,100.0,0.0,0.0,0.0,Euro - EUR,Standard Invoice,2026-03-02'],
        );

        $this->assertEquals(0, $importer->entity_count['invoices']);
        $this->assertEqualsCanonicalizing([
            'The row is incomplete or a duplicate',
            'The lines add up to 100.00, the total of the invoice is 300.00',
            'The lines add up to 100.00, the total of the invoice is 0.00',
        ], array_column($importer->getErrors()['invoice'], 'error'));
    }

    /** The tax of each line is rounded, and 7.5% of 3.33 is not 7.51% */
    public function testTotalsAreKeptToTheCent()
    {
        $this->importInvoices(
            [
                '2026-03-02,2026-03-20,R-1,,Blue Fern,,10.75,10.75,0.0,10.0,0.0,0.75,0.0,Euro - EUR,€,Standard Invoice',
                '2026-03-02,,R-2,,Blue Fern,,17.06,0.0,17.06,15.0,0.0,2.06,0.0,Euro - EUR,€,Standard Invoice',
            ],
            [
                'R-1,Blue Fern,,Service,One,1.0,3.33,3.33,0.0,0.25,0.0,Euro - EUR,Standard Invoice,2026-03-02',
                'R-1,Blue Fern,,Service,Two,1.0,3.33,3.33,0.0,0.25,0.0,Euro - EUR,Standard Invoice,2026-03-02',
                'R-1,Blue Fern,,Service,Three,1.0,3.34,3.34,0.0,0.25,0.0,Euro - EUR,Standard Invoice,2026-03-02',
                'R-2,Blue Fern,,Service,Taxed,1.0,10.0,10.0,0.0,2.05,0.0,Euro - EUR,Standard Invoice,2026-03-02',
                'R-2,Blue Fern,,Service,Not taxed,1.0,5.0,5.0,0.0,0.0,0.0,Euro - EUR,Standard Invoice,2026-03-02',
            ],
        );

        $invoice = $this->record(Invoice::class, 'number', 'R-1');

        $this->assertEquals(10.75, $invoice->amount);
        $this->assertEquals(7.5, $invoice->tax_rate1);
        $this->assertEquals(0, $invoice->line_items[0]->tax_rate1);
        $this->assertCount(3, $invoice->line_items);
        $this->assertEquals(Invoice::STATUS_PAID, $invoice->status_id);
        $this->assertEquals(10.75, $invoice->client->fresh()->paid_to_date);

        $invoice = $this->record(Invoice::class, 'number', 'R-2');

        $this->assertEquals(17.06, $invoice->amount);
        $this->assertEquals('Rounding', $invoice->line_items[2]->notes);
        $this->assertEquals(0.01, $invoice->line_items[2]->cost);
    }

    public function testImportingTwice()
    {
        $settings = $this->company->settings;
        $settings->task_round_to_nearest = 7200;
        $this->company->settings = $settings;
        $this->company->save();

        $this->import($this->files());

        $importer = $this->import($this->files());

        $this->assertEquals(0, $importer->entity_count['clients']);
        $this->assertEquals(0, $importer->entity_count['projects']);
        $this->assertEquals(0, $importer->entity_count['invoices']);
        $this->assertEquals(0, $importer->entity_count['quotes']);
        $this->assertEquals(0, $importer->entity_count['expenses']);
        $this->assertEquals(0, $importer->entity_count['tasks']);
        $this->assertEquals('Client already exists', $importer->getErrors()['client'][0]['error']);
        $this->assertEquals('Task already exists', $importer->getErrors()['task'][0]['error']);
        $this->assertEquals('Expense already exists', $importer->getErrors()['expense'][0]['error']);

        /** Time that was invoiced in Harvest since the last import */
        $importer = $this->import(['task' => str_replace('13:00,Yes,No', '13:00,Yes,Yes', $this->files()['task'])], ['task']);

        $this->assertEquals(0, $importer->entity_count['tasks']);
    }

    public function testCreditLineWithTax()
    {
        $this->importInvoices(
            ['2026-03-02,,C-1,,Blue Fern,,990.0,0.0,990.0,900.0,0.0,90.0,0.0,Euro - EUR,€,Standard Invoice'],
            [
                'C-1,Blue Fern,,Service,Design,1.0,1000.0,1000.0,0.0,100.0,0.0,Euro - EUR,Standard Invoice,2026-03-02',
                'C-1,Blue Fern,,Service,Credit,1.0,-100.0,-100.0,0.0,-10.0,0.0,Euro - EUR,Standard Invoice,2026-03-02',
            ],
        );

        $this->assertEquals(990, $this->record(Invoice::class, 'number', 'C-1')->amount);
    }

    public function testRowsThatAreNotImportedAreReported()
    {
        $files = $this->files();
        $line = '2026-03-02,Blue Fern,App,,%s,,0.01,09:00,09:00,Yes,No,No,Ada,Lovelace,,Yes,0.0,0.0,0.0,0.0,Euro - EUR,';

        $importer = $this->import([
            'contact' => str_replace('Hafen GmbH', 'Nobody', $files['contact']),
            'invoice_line' => $files['invoice_line'],
            'payment' => str_replace('H-1', 'H-9', $files['payment']),
            'task' => self::TIME_HEADER."\n".sprintf($line, 'Short')."\n".str_replace('Blue Fern', '', sprintf($line, 'Internal'))."\n",
        ]);

        $errors = $importer->getErrors();

        $this->assertEquals(1, $importer->entity_count['tasks']);
        $this->assertEquals(36, $this->record(Task::class, 'custom_value1', 'Short')->calcDuration());
        $this->assertEquals('Internal', $errors['task'][0]['task']['task']);
        $this->assertCount(2, $errors['contact']);
        $this->assertEquals('No Invoice Amount', $errors['invoice'][0]['error']);
        $this->assertEquals('Invoice not found', $errors['payment'][0]['error']);
    }

    public function testDeclinedEstimateAndDatesOfASpreadsheet()
    {
        $this->import(['quote' => "Issue Date,ID,PO Number,Client,Subject,Estimate Amount,Subtotal,Discount,Tax,Tax2,Currency,Accepted Date,Declined Date\n"
            ."05/03/2026,E-9,,Blue Fern,Phase one,500.0,500.0,0.0,0.0,0.0,Euro - EUR,,25/03/2026\n"]);

        $quote = $this->record(Quote::class, 'number', 'E-9');

        $this->assertEquals(Quote::STATUS_REJECTED, $quote->status_id);
        $this->assertEquals('2026-03-05', $quote->date);
    }

    public function testUnreadableStartTime()
    {
        $this->import(['task' => self::TIME_HEADER."\n2026-03-02,Blue Fern,App,,Review,,0.5,25:99,,Yes,No,No,Ada,Lovelace,,Yes,100.0,50.0,0.0,0.0,Euro - EUR,\n"]);

        $this->assertEquals(1800, $this->record(Task::class, 'custom_value1', 'Review')->calcDuration());
        $this->assertEquals(1, $this->record(Project::class, 'name', 'App')->current_hours);
    }

    private function files(): array
    {
        return [
            'client' => "Client Name,Address\nHafen GmbH,\"Kai 1\n20457 Hamburg\nGermany\"\n",
            'contact' => "Client,Title,First Name,Last Name,Email,Office Phone,Mobile Phone,Fax\n"
                ."Hafen GmbH,,Grace,Hopper,grace@hafen.example.com,040 123,,\nHafen GmbH,CTO,Ada,Lovelace,ada@hafen.example.com,,,\n",
            'project' => "Client,Project,Project Code,Start Date,End Date,Project Notes,Hourly Rate,Budgeted Hours\n"
                ."Hafen GmbH,Website,WEB,2026-01-01,,,\"95,5\",\"1.000,0\"\n",
            'invoice' => self::INVOICE_HEADER."\n"
                ."2026-03-02,2026-03-20,H-1,PO-1,Hafen GmbH,February,\"1.190,0\",\"1.190,0\",\"0,0\",\"1.000,0\",\"0,0\",\"190,0\",\"0,0\",Euro - EUR,€,Standard Invoice\n",
            'invoice_line' => self::LINE_HEADER."\n"
                ."H-1,Hafen GmbH,Website,Service,Design,\"10,0\",\"100,0\",\"1.000,0\",\"0,0\",\"190,0\",\"0,0\",Euro - EUR,Standard Invoice,2026-03-02\n",
            'payment' => "Payment Date,Invoice ID,Invoice Issue Date,Client,Invoice Amount,Payment Amount,Tax,Tax2,Currency,Currency Symbol,Document Type\n"
                ."2026-03-20,H-1,2026-03-02,Hafen GmbH,\"1.190,0\",\"1.190,0\",\"0,0\",\"0,0\",Euro - EUR,€,Standard Invoice\n",
            'quote' => "Issue Date,ID,PO Number,Client,Subject,Estimate Amount,Subtotal,Discount,Tax,Tax2,Currency,Accepted Date,Declined Date\n"
                ."2026-01-05,E-1,,Hafen GmbH,Phase one,\"500,0\",\"500,0\",\"0,0\",\"0,0\",\"0,0\",Euro - EUR,2026-01-09,\n",
            'expense' => "Date,Client,Project,Project Code,Category,Notes,Cost,Currency,Billable?,Invoiced?,First Name,Last Name\n"
                ."2026-02-03,Hafen GmbH,Website,WEB,Travel,Train,\"45,5\",Euro - EUR,Yes,No,Ada,Lovelace\n"
                ."2026-02-04,Hafen GmbH,Website,WEB,Travel,Hotel,\"120,0\",Euro - EUR,Yes,Yes,Ada,Lovelace\n",
            'task' => self::TIME_HEADER."\n"
                ."2026-02-02,Hafen GmbH,Website,WEB,Design,Moodboard,\"2,5\",10:30,13:00,Yes,No,No,Ada,Lovelace,,Yes,\"95,5\",\"238,75\",\"0,0\",\"0,0\",Euro - EUR,\n"
                ."2026-02-01,Hafen GmbH,Website,WEB,Development,Login page,\"1,5\",,,Yes,Yes,No,Ada,Lovelace,,Yes,\"95,5\",\"143,25\",\"0,0\",\"0,0\",Euro - EUR,\n",
        ];
    }

    private function importInvoices(array $invoices, array $lines = []): Harvest
    {
        return $this->import(array_filter([
            'invoice' => implode("\n", [self::INVOICE_HEADER, ...$invoices])."\n",
            'invoice_line' => $lines ? implode("\n", [self::LINE_HEADER, ...$lines])."\n" : null,
        ]));
    }

    private function import(array $files, array $entities = ['client', 'invoice', 'expense', 'quote', 'task']): Harvest
    {
        $hash = Str::random(32);

        foreach ($files as $entity => $csv) {
            Cache::put("{$hash}-{$entity}", base64_encode($csv), 360);
        }

        $importer = new Harvest(['hash' => $hash, 'import_type' => 'harvest'], $this->company);

        foreach ($entities as $entity) {
            $importer->import($entity);
        }

        return $importer;
    }

    private function record(string $model, string $column, string $value)
    {
        return $model::withTrashed()->where('company_id', $this->company->id)->where($column, $value)->firstOrFail();
    }
}
