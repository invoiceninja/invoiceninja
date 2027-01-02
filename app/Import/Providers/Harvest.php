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

namespace App\Import\Providers;

use App\Factory\ClientFactory;
use App\Factory\ExpenseFactory;
use App\Factory\ProjectFactory;
use App\Http\Requests\Client\StoreClientRequest;
use App\Http\Requests\Expense\StoreExpenseRequest;
use App\Http\Requests\Invoice\StoreInvoiceRequest;
use App\Http\Requests\Project\StoreProjectRequest;
use App\Http\Requests\Quote\StoreQuoteRequest;
use App\Http\Requests\Task\StoreTaskRequest;
use App\Import\Harvest\CsvTransformer;
use App\Import\Harvest\Entity;
use App\Import\Transformer\BaseTransformer;
use App\Import\Transformer\Harvest\InvoiceTransformer;
use App\Import\Transformer\Harvest\RecordTransformer;
use App\Repositories\ClientRepository;
use App\Repositories\ExpenseRepository;
use App\Repositories\ProjectRepository;
use Illuminate\Support\Facades\Cache;

/**
 * Imports the files of ninja:import-harvest from an upload.
 */
class Harvest extends BaseImport
{
    /** The uploaded files, and what CsvTransformer calls their rows */
    private const FILES = [
        'client' => 'clients',
        'contact' => 'contacts',
        'project' => 'projects',
        'invoice' => 'invoices',
        'invoice_line' => 'invoice_lines',
        'payment' => 'invoice_payments',
        'quote' => 'estimates',
        'quote_line' => 'estimate_lines',
        'expense' => 'expenses',
        'task' => 'time_entries',
    ];

    public array $entity_count = [];

    /** @var array<string, array<int, array<string, mixed>>>|null */
    private ?array $records = null;

    public function import(string $entity)
    {
        if (in_array($entity, ['client', 'invoice', 'quote', 'expense', 'task'])) {
            $this->{$entity}();
        }
    }

    /** Clients and projects are also found in the other files */
    public function client()
    {
        $this->request_name = StoreClientRequest::class;
        $this->repository_name = ClientRepository::class;
        $this->factory_name = ClientFactory::class;
        $this->ingestRecords(Entity::Clients, 'client');

        $this->request_name = StoreProjectRequest::class;
        $this->repository_name = ProjectRepository::class;
        $this->factory_name = ProjectFactory::class;
        $this->ingestRecords(Entity::Projects, 'project');
    }

    public function expense()
    {
        $this->request_name = StoreExpenseRequest::class;
        $this->repository_name = ExpenseRepository::class;
        $this->factory_name = ExpenseFactory::class;
        $this->ingestRecords(Entity::Expenses, 'expense');
    }

    public function invoice()
    {
        $invoices = $this->getRecords(Entity::Invoices);
        $payments = [];

        foreach ($this->getRecords(Entity::InvoicePayments) as $payment) {
            $payments[$payment['references']['invoices.0.invoice_id']['key']][] = $payment['payload'];
        }

        foreach (array_diff_key($payments, array_column($invoices, null, 'key')) as $payment) {
            $this->error_array['payment'][] = ['payment' => $payment, 'error' => 'Invoice not found'];
        }

        $initial_update_products_value = $this->company->update_products;
        $this->company->update_products = false;
        $this->company->save();

        $this->request_name = StoreInvoiceRequest::class;
        $this->transformer = new InvoiceTransformer($this->company, $payments);
        $this->entity_count['invoices'] = $this->ingestInvoices($invoices, '');

        foreach ($this->transformer->errors as $error) {
            $this->error_array['payment'][] = $error;
        }

        $this->company->update_products = $initial_update_products_value;
        $this->company->save();
    }

    public function quote()
    {
        $this->request_name = StoreQuoteRequest::class;
        $this->transformer = new RecordTransformer($this->company);
        $this->entity_count['quotes'] = $this->ingestQuotes($this->getRecords(Entity::Estimates), '');
    }

    public function task()
    {
        $this->request_name = StoreTaskRequest::class;
        $this->transformer = new RecordTransformer($this->company);
        $this->entity_count['tasks'] = $this->ingestTasks($this->getRecords(Entity::TimeEntries), '');
    }

    private function ingestRecords(Entity $entity, string $entity_type): void
    {
        $this->transformer = new RecordTransformer($this->company);
        $this->repository = app()->make($this->repository_name);
        $this->repository->import_mode = true;

        $records = $this->getRecords($entity);
        $existing = array_intersect_key(array_column($records, null, 'key'), $this->transformer->getIds($entity->value));

        $this->entity_count["{$entity_type}s"] = $this->ingest(
            array_filter($records, fn($record) => ! isset($existing[$record['key']])),
            $entity_type
        );

        foreach (Cache::has("{$this->hash}-{$entity_type}") ? $existing : [] as $record) {
            $this->error_array[$entity_type][] = [
                $entity_type => $record['label'],
                'error' => ucfirst($entity_type).' already exists',
            ];
        }
    }

    private function getRecords(Entity $entity): array
    {
        if ($this->records === null) {
            $rows = [];
            $transformer = new BaseTransformer($this->company);

            foreach (self::FILES as $file => $name) {
                if ($data = $this->getCsvData($file)) {
                    $data[0] = array_map(fn($header) => strtolower(trim($header)), $data[0]);
                    /** Harvest writes 2026-03-05, a spreadsheet can change that */
                    $rows[$name] = array_map(fn($row) => array_map(
                        fn($cell) => preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', (string) $cell) ? $transformer->parseDate($cell) : $cell,
                        $row
                    ), $this->preTransform($data, $file));
                }
            }

            $result = app(CsvTransformer::class)
                ->setTimezone($this->company->timezone()->name)
                ->transform($rows, Entity::importOrder(), false);

            foreach ($result['skipped'] + ['contacts' => $result['unmatched_contacts']] as $name => $skipped) {
                $file = array_search($name, self::FILES);

                foreach ($skipped as $row) {
                    $this->error_array[$file][] = [$file => $row, 'error' => 'The row is incomplete or a duplicate'];
                }
            }

            $this->records = $result['records'];
        }

        return $this->records[$entity->value];
    }
}
