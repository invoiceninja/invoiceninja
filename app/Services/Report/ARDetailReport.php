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

namespace App\Services\Report;

use Carbon\Carbon;
use App\Utils\Ninja;
use App\Utils\Number;
use App\Models\Client;
use League\Csv\Writer;
use App\Models\Company;
use App\Models\Invoice;
use App\Libraries\MultiDB;
use App\Export\CSV\BaseExport;
use App\Models\User;
use App\Utils\Traits\MakesDates;
use Illuminate\Support\Facades\App;
use Illuminate\Database\Eloquent\Builder;
use App\Services\Template\TemplateService;

class ARDetailReport extends BaseExport
{
    use MakesDates;

    public Writer $csv;

    // 2026-01-16: Changed from created_at to date to match the invoice date
    public string $date_key = 'date';

    private string $template = '/views/templates/reports/ar_detail_report.html';

    private array $invoices = [];

    private array $invoice_groups = [];

    public array $report_keys = [
        'date',
        'due_date',
        'invoice_number',
        'status',
        'client_name',
        'client_number',
        'id_number',
        'age',
        'amount',
        'balance',
    ];

    /**
        @param array $input
        [
            'date_range',
            'start_date',
            'end_date',
            'clients',
            'client_id',
        ]
    */
    public function __construct(public Company $company, public array $input) {}

    public function run()
    {
        MultiDB::setDb($this->company->db);
        App::forgetInstance('translator');
        App::setLocale($this->company->locale());
        $t = app('translator');
        $t->replace(Ninja::transformTranslations($this->company->settings));

        $this->csv = Writer::fromString();
        \League\Csv\CharsetConverter::addTo($this->csv, 'UTF-8', 'UTF-8');

        $this->csv->insertOne([]);
        $this->csv->insertOne([]);
        $this->csv->insertOne([]);
        $this->csv->insertOne([]);
        $this->csv->insertOne([ctrans('texts.aged_receivable_detailed_report')]);
        $this->csv->insertOne([ctrans('texts.created_on'),' ',$this->translateDate(now()->format('Y-m-d'), $this->company->date_format(), $this->company->locale())]);

        if (count($this->input['report_keys']) == 0) {
            $this->input['report_keys'] = $this->report_keys;
        }

        $query = Invoice::query()
                ->whereIn('invoices.status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
                ->withTrashed()
                ->whereHas('client', function ($query) {
                    $query->where('is_deleted', 0);
                })
                ->where('invoices.company_id', $this->company->id)
                ->where('invoices.is_deleted', 0)
                ->where('invoices.balance', '>', 0);

        $query = $this->addDateRange($query, 'invoices');

        $query = $this->filterByClients($query);
        $query = $this->filterByUserPermissions($query);
        $query = $this->sortByClientAndDate($query);

        $query->cursor()
            ->each(function ($invoice) {
                /** @var \App\Models\Invoice $invoice */
                $this->buildRow($invoice);
            });

        $this->writeCsvTables();

        return $this->csv->toString();
    }

    private function sortByClientAndDate(Builder $query): Builder
    {
        return $query
            ->reorder()
            ->orderBy(
                Client::query()
                    ->select('name')
                    ->whereColumn('clients.id', 'invoices.client_id')
                    ->limit(1),
                'ASC'
            )
            ->orderBy('invoices.date', 'ASC')
            ->orderBy('invoices.id', 'ASC');
    }

    public function getPdf()
    {
        $user = isset($this->input['user_id']) ? User::withTrashed()->find($this->input['user_id']) : $this->company->owner();

        $user_name = $user ? $user->present()->name() : '';

        $data = [
            'invoices' => $this->invoices,
            'invoice_groups' => array_values($this->invoice_groups),
            'company_logo' => $this->company->present()->logo(),
            'company_name' => $this->company->present()->name(),
            'created_on' => $this->translateDate(now()->format('Y-m-d'), $this->company->date_format(), $this->company->locale()),
            'created_by' => $user_name,
        ];

        $ts = new TemplateService();

        $ts_instance = $ts->setCompany($this->company)
                    ->setData($data)
                    ->setRawTemplate(file_get_contents(resource_path($this->template)))
                    ->parseNinjaBlocks()
                    ->save();

        return $ts_instance->getPdf();
    }

    private function buildRow(Invoice $invoice): array
    {
        $client = $invoice->client;

        $item = [
            $this->translateDate($invoice->date, $this->company->date_format(), $this->company->locale()),
            $this->translateDate($invoice->due_date, $this->company->date_format(), $this->company->locale()),
            $invoice->number,
            $invoice->stringStatus($invoice->status_id),
            $client->present()->name(),
            $client->number,
            $client->id_number,
            $this->daysPastDue($invoice),
            Number::formatMoney($invoice->amount, $client),
            Number::formatMoney($invoice->balance, $client),
        ];

        $this->storeInvoiceRow($client->currency()->code, $item);

        return $item;
    }

    /**
     * Whole days past the due date, counted as the summary report counts them.
     * Negative while the invoice is not due yet, null when it has no due date:
     * the summary puts both in its Current column.
     */
    private function daysPastDue(Invoice $invoice): ?int
    {
        if (!$invoice->due_date) {
            return null;
        }

        return (int) Carbon::parse($invoice->due_date)->startOfDay()->diffInDays(now()->startOfDay());
    }

    private function storeInvoiceRow(string $currency_code, array $row): void
    {
        $this->invoices[] = $row;

        if (!isset($this->invoice_groups[$currency_code])) {
            $this->invoice_groups[$currency_code] = [
                'currency' => $currency_code,
                'invoices' => [],
            ];
        }

        $this->invoice_groups[$currency_code]['invoices'][] = $row;
    }

    private function writeCsvTables(): void
    {
        if (count($this->invoice_groups) <= 1) {
            $this->csv->insertOne($this->buildHeader());

            foreach ($this->invoices as $row) {
                $this->csv->insertOne($row);
            }

            return;
        }

        foreach (array_values($this->invoice_groups) as $index => $group) {
            if ($index > 0) {
                $this->csv->insertOne([]);
            }

            $this->csv->insertOne([ctrans('texts.currency'), $group['currency']]);
            $this->csv->insertOne($this->buildHeader());

            foreach ($group['invoices'] as $row) {
                $this->csv->insertOne($row);
            }
        }
    }

    public function buildHeader(): array
    {
        $header = [];

        foreach ($this->input['report_keys'] as $value) {

            $header[] = ctrans("texts.{$value}");
        }

        return $header;
    }

}
