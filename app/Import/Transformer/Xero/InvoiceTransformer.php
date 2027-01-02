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

namespace App\Import\Transformer\Xero;

use App\Import\ImportException;
use App\Import\Transformer\BaseTransformer;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use Carbon\Carbon;

/**
 * Class InvoiceTransformer.
 */
class InvoiceTransformer extends BaseTransformer
{
    protected bool $has_decimal_point = true;

    private const DATE_PATTERN = '#^(\d{1,2})/(\d{1,2})/\d{4}$#';

    private string $date_format;

    /** @var array<string, float> the rate of each tax type, from its largest line */
    private array $tax_rates = [];

    /**
     * @param Company $company
     * @param array<int, array<string, string>> $rows every row of the export
     */
    public function __construct(Company $company, array $rows)
    {
        parent::__construct($company);

        $this->date_format = $this->findDateFormat($rows);

        $largest = [];

        foreach (collect($rows)->groupBy('InvoiceNumber') as $records) {
            $inclusive = $this->usesInclusiveTaxes($records->all());

            foreach ($records as $record) {
                $tax_type = $this->getString($record, 'TaxType');
                $tax = abs($this->getFloat($record, 'TaxAmount'));

                if ($tax > ($largest[$tax_type] ?? 0)) {
                    $largest[$tax_type] = $tax;
                    $this->tax_rates[$tax_type] = 0;
                    $this->tax_rates[$tax_type] = $this->calcTaxRate($record, $inclusive);
                }
            }
        }
    }

    /**
     * @param $line_items_data
     *
     * @return bool|array
     */
    public function transform($line_items_data)
    {
        $invoice_data = reset($line_items_data);

        $type = strtolower($this->getString($invoice_data, 'Type'));
        $status = strtolower($this->getString($invoice_data, 'Status'));

        /** Credit notes are in the same export */
        if (! in_array($type, ['', 'sales invoice'])) {
            throw new ImportException("{$invoice_data['Type']} not imported");
        }

        if (in_array($status, ['voided', 'deleted'])) {
            throw new ImportException("{$invoice_data['Status']} invoice not imported");
        }

        if (empty($invoice_data['InvoiceNumber'])) {
            throw new ImportException('No InvoiceNumber');
        }

        if ($this->hasInvoice($invoice_data['InvoiceNumber'])) {
            throw new ImportException('Invoice number already exists');
        }

        $client_name = $this->getString($invoice_data, 'ContactName');

        if ($client_name === '') {
            throw new ImportException('No contact name');
        }

        $client_id = $this->getClientId($client_name);

        $this->checkCurrency($client_id, $this->getString($invoice_data, 'Currency'));

        $total = $this->getFloat($invoice_data, 'Total');
        $inclusive = $this->usesInclusiveTaxes($line_items_data);
        $line_items = [];

        foreach ($line_items_data as $record) {
            $tax_rate = $this->calcTaxRate($record, $inclusive);

            $line_items[] = [
                'product_key' => $this->getString($record, 'InventoryItemCode'),
                'notes' => $this->getString($record, 'Description'),
                'cost' => $this->getFloat($record, 'UnitAmount'),
                'quantity' => $this->getFloat($record, 'Quantity'),
                'discount' => $this->calcDiscount($record),
                'is_amount_discount' => false,
                'tax_name1' => $tax_rate ? $this->formatTaxName($record) : '',
                'tax_rate1' => $tax_rate,
            ];
        }

        $transformed = [
            'company_id' => $this->company->id,
            'client_id' => $client_id,
            'number' => $this->getString($invoice_data, 'InvoiceNumber'),
            'po_number' => $this->getString($invoice_data, 'Reference'),
            'date' => $this->parseDate($invoice_data['InvoiceDate'] ?? ''),
            'due_date' => empty($invoice_data['DueDate']) ? null : $this->parseDate($invoice_data['DueDate']),
            'amount' => $total,
            'is_amount_discount' => false,
            'uses_inclusive_taxes' => $inclusive,
            'status_id' => in_array($status, ['draft', 'awaiting approval']) ? Invoice::STATUS_DRAFT : Invoice::STATUS_SENT,
            'line_items' => $line_items,
        ];

        /** The client is created with its invoice, getClient() would leave out its currency and address */
        if (! $client_id) {
            $this->checkClientLimit();

            $transformed['client'] = (new ClientTransformer($this->company))->transform([$invoice_data]);
        }

        $transformed = $this->matchTotal($transformed, $total);

        if ($transformed['status_id'] == Invoice::STATUS_DRAFT) {
            return $transformed;
        }

        $due = $this->getAmountDue($invoice_data, $total, $status);

        /** InvoiceAmountPaid leaves out what a credit note paid, which is not a payment */
        if (($invoice_data['InvoiceAmountPaid'] ?? '') !== '') {
            $credit = round($total - $due - $this->getFloat($invoice_data, 'InvoiceAmountPaid'), 2);

            if ($credit > 0) {
                throw new ImportException(sprintf('Invoice with a credit of %.2f not imported', $credit));
            }
        }

        if ($due <= 0) {
            $transformed['status_id'] = Invoice::STATUS_PAID;
        }

        if ($due < $total) {
            /** The export has no payment dates. An amount of 0 pays a paid invoice in full. */
            $transformed['payments'] = [[
                'date' => $transformed['date'],
                'amount' => $due <= 0 ? 0 : round($total - $due, 2),
            ]];
        }

        return $transformed;
    }

    /** Xero writes dates in the format of the organisation's region */
    public function parseDate($date)
    {
        $date = trim((string) $date);

        if (preg_match(self::DATE_PATTERN, $date)) {
            return Carbon::createFromFormat($this->date_format, $date)->format('Y-m-d');
        }

        return parent::parseDate($date);
    }

    private function getAmountDue(array $invoice_data, float $total, string $status): float
    {
        if ($status == 'paid') {
            return 0;
        }

        if (isset($invoice_data['InvoiceAmountDue']) && $invoice_data['InvoiceAmountDue'] !== '') {
            return $this->getFloat($invoice_data, 'InvoiceAmountDue');
        }

        return $total - $this->getFloat($invoice_data, 'InvoiceAmountPaid');
    }

    private function checkClientLimit(): void
    {
        $limit = $this->company->account->hosted_client_count;

        if ($this->company->account->isFreeHostedClient() && $this->company->clients()->count() >= $limit) {
            throw new ImportException("Error, you are attempting to import more clients than your plan allows ({$limit})");
        }
    }

    /** The export does not say if the amounts include tax, but then the lines alone add up to the total */
    private function usesInclusiveTaxes(array $records): bool
    {
        $total = $this->getFloat(reset($records), 'Total');
        $line_total = array_sum(array_map(fn ($record) => $this->getFloat($record, 'LineAmount'), $records));
        $tax_total = array_sum(array_map(fn ($record) => $this->getFloat($record, 'TaxAmount'), $records));

        return round($tax_total, 2) != 0 && abs($total - $line_total) < abs($total - $line_total - $tax_total);
    }

    private function findDateFormat(array $rows): string
    {
        foreach ($rows as $row) {
            foreach (['InvoiceDate', 'DueDate'] as $field) {
                if (! preg_match(self::DATE_PATTERN, trim($row[$field] ?? ''), $matches)) {
                    continue;
                }

                if ($matches[1] > 12) {
                    return 'd/m/Y';
                }

                if ($matches[2] > 12) {
                    return 'm/d/Y';
                }
            }
        }

        return $this->company->settings->country_id == 840 ? 'm/d/Y' : 'd/m/Y';
    }

    /** A discount can be a rounded percentage or an amount, the line's total then gives the percentage */
    private function calcDiscount(array $record): float
    {
        $discount = $this->getFloat($record, 'Discount');
        $gross = $this->getFloat($record, 'Quantity') * $this->getFloat($record, 'UnitAmount');
        $line_total = $this->getFloat($record, 'LineAmount');

        if ($discount != 0 && $gross != 0 && round(abs($gross * (1 - $discount / 100) - $line_total), 2) > 0.01) {
            return round(($gross - $line_total) / $gross * 100, 8);
        }

        return $discount;
    }

    /**
     * The export has the tax of a line and the name of its tax rate, but not
     * the rate.
     */
    private function calcTaxRate(array $record, bool $inclusive): float
    {
        $tax = $this->getFloat($record, 'TaxAmount');
        $net = $this->getFloat($record, 'LineAmount') - ($inclusive ? $tax : 0);

        if ($tax == 0 || $net == 0) {
            return 0;
        }

        $tax_type = $this->getString($record, 'TaxType');
        $rates = [$this->tax_rates[$tax_type] ?? 0];

        /** 20% (VAT on Income) */
        if (preg_match('/(\d+(?:\.\d+)?)\s*%/', $tax_type, $matches)) {
            array_unshift($rates, (float) $matches[1]);
        }

        foreach ($rates as $rate) {
            if ($rate > 0 && round(abs($net * $rate / 100 - $tax), 2) <= 0.01) {
                return $rate;
            }
        }

        /** The roundest rate that gives the same tax */
        for ($precision = 0; $precision < 6; $precision++) {
            $rate = round($tax / $net * 100, $precision);

            if (round($net * $rate / 100, 2) == round($tax, 2)) {
                return $rate;
            }
        }

        return round($tax / $net * 100, 6);
    }

    /** The rate is shown next to the name: 20% (VAT on Income) becomes VAT on Income */
    private function formatTaxName(array $record): string
    {
        $name = trim(preg_replace('/\s*\(?\d+(\.\d+)?\s*%\)?/', '', $this->getString($record, 'TaxType')));

        return preg_replace('/^\((.*)\)$/', '$1', $name) ?: 'Tax';
    }
}
