<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://clientninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Import\Transformer\Wave;

use App\Import\ImportException;
use App\Import\Transformer\BaseTransformer;
use App\Models\Invoice;

/**
 * Class InvoiceTransformer.
 */
class InvoiceTransformer extends BaseTransformer
{
    protected bool $has_decimal_point = true;

    /**
     * @param $line_items_data
     *
     * @return bool|array
     */
    public function transform($line_items_data)
    {
        // Handle both array of arrays and single array scenarios
        if (is_array($line_items_data) && isset($line_items_data[0]) && is_array($line_items_data[0])) {
            // Array of arrays - take the first invoice
            $invoice_data = reset($line_items_data);
        } else {
            // Single array - use as-is
            $invoice_data = $line_items_data;
            $line_items_data = [$line_items_data];
        }

        if ($this->hasInvoice($invoice_data['Invoice Number'])) {
            throw new ImportException('Invoice number already exists');
        }

        if (array_key_exists('Invoice Date', $invoice_data)) {
            $date_key = 'Invoice Date';
        } else {
            $date_key = 'Transaction Date';
        }

        if (array_key_exists('Customer Name', $invoice_data)) {
            $customer_key = 'Customer Name';
        } else {
            $customer_key = 'Customer';
        }

        $transformed = [
            'company_id'  => $this->company->id,
            'client_id'   => $this->getClient($customer_name = $this->getString($invoice_data, $customer_key), null),
            'number'      => $invoice_number = $this->getString($invoice_data, 'Invoice Number'),
            'date'        => $this->parseDate($invoice_data[$date_key]) ?: now()->format('Y-m-d'), //27-01-2022
            // 'currency_id' => $this->getCurrencyByCode($invoice_data, 'Currency'),
            'status_id'   => Invoice::STATUS_SENT,
            'uses_inclusive_taxes' => false,
            'due_date'	  => ! empty($invoice_data['Due Date']) ? $this->parseDate($invoice_data['Due Date']) : null,
        ];

        $line_items = [];
        $payments = [];
        $total = 0;

        foreach ($line_items_data as $record) {
            if (array_key_exists('Account Type', $record) && in_array('Income', [$record['Account Type'], $record['Account Group'] ?? ''])) {
                $description = $this->getString($record, 'Transaction Line Description');

                // Remove duplicate data from description
                if (substr($description, 0, strlen($customer_name) + 3) === $customer_name . ' - ') {
                    $description = substr($description, strlen($customer_name) + 3);
                }

                if (substr($description, 0, strlen($invoice_number) + 3) === $invoice_number . ' - ') {
                    $description = substr($description, strlen($invoice_number) + 3);
                }

                $cost = $this->getFloat($record, 'Amount Before Sales Tax');

                $line_items[] = [
                    'notes'     => $description,
                    'cost'      => $cost,
                    'tax_name1' => $this->getString($record, 'Sales Tax Name'),
                    'tax_rate1' => $cost != 0 ? round($this->getFloat($record, 'Sales Tax Amount') / $cost * 100, 3) : 0,

                    'quantity' => 1,
                ];
            } elseif (array_key_exists('Account Type', $record) && $record['Account Type'] === 'System Receivable Invoice') {
                // The invoice adds to the receivable, a payment takes from it
                $amount = $this->getFloat($record, 'Amount (One column)');

                if ($amount < 0) {
                    $payments[] = [
                        'date'   => $this->parseDate($record[$date_key]),
                        'amount' => abs($amount),
                    ];
                } else {
                    $total += $amount;
                }
            } elseif (! array_key_exists('Account Type', $record)) {
                //could be a generate invoices.csv file

                $calculated_tax_rate = 0;

                if ($this->getFloat($record, 'Invoice Tax Total') != 0 && $this->getFloat($record, 'Invoice Total') != 0) {
                    $calculated_tax_rate = round($this->getFloat($record, 'Invoice Tax Total') / $this->getFloat($record, 'Invoice Total') * 100, 2);
                }

                $line_items[] = [
                    'notes'     => 'Imported Invoice',
                    'cost'      => $this->getFloat($record, 'Invoice Total'),
                    'tax_name1' => 'Tax',
                    'tax_rate1' => $calculated_tax_rate,
                    'quantity' => 1,
                ];

                if (array_key_exists('Invoice Paid', $record) && $record['Invoice Paid'] > 0) {
                    $payments[] = [
                        'date'   => $this->parseDate($record['Last Payment Date']),
                        'amount' => $this->getFloat($record, 'Invoice Paid'),
                    ];
                }
            }
        }

        $transformed['line_items'] = $line_items;
        $transformed['payments'] = $payments;

        return $total ? $this->matchTotal($transformed, $total) : $transformed;
    }
}
