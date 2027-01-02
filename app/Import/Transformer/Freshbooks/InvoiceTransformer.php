<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Import\Transformer\Freshbooks;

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
        if (!empty($line_items_data) && is_array(reset($line_items_data))) {
            $invoice_data = reset($line_items_data);
        } else {
            $invoice_data = $line_items_data;
            $line_items_data = [$invoice_data];
        }

        if (isset($invoice_data['Invoice #']) && $this->hasInvoice($invoice_data['Invoice #'])) {
            throw new ImportException('Invoice number already exists');
        }

        if (strtolower($this->getString($invoice_data, 'Invoice Status')) === 'void') {
            throw new ImportException('Void invoice not imported');
        }

        $invoiceStatusMap = [
            'sent'  => Invoice::STATUS_SENT,
            'draft' => Invoice::STATUS_DRAFT,
        ];

        $transformed = [
            'company_id'  => $this->company->id,
            'client_id'   => $this->getClient($this->getString($invoice_data, 'Client Name'), null, $this->getString($invoice_data, 'Currency')),
            'number'      => $this->getString($invoice_data, 'Invoice #', null),
            'date'        => isset($invoice_data['Date Issued']) ? $this->parseDate($invoice_data['Date Issued']) : null,
            'due_date'    => ! empty($invoice_data['Date Due']) ? $this->parseDate($invoice_data['Date Due']) : null,
            'amount'      => 0,
            'is_amount_discount' => false,
            'status_id'   => $invoiceStatusMap[$status
                    = strtolower($this->getString($invoice_data, 'Invoice Status'))] ?? Invoice::STATUS_SENT,
            // 'viewed'      => $status === 'viewed',
        ];

        $line_items = [];
        foreach ($line_items_data as $record) {
            $line_items[] = [
                'product_key'        => $this->getString($record, 'Item Name'),
                'notes'              => $this->getString($record, 'Item Description'),
                'cost'               => $this->getFreshbookQuantityFloat($record, 'Rate'),
                'quantity'           => $this->getFreshbookQuantityFloat($record, 'Quantity'),
                'discount'           => $this->getFreshbookQuantityFloat($record, 'Discount Percentage'),
                'is_amount_discount' => false,
                'tax_name1'          => $this->getString($record, 'Tax 1 Type'),
                'tax_rate1'          => $this->calcTaxRate($record, 'Tax 1 Amount'),
                'tax_name2'          => $this->getString($record, 'Tax 2 Type'),
                'tax_rate2'          => $this->calcTaxRate($record, 'Tax 2 Amount'),
            ];
            $transformed['amount'] += $this->getFreshbookQuantityFloat($record, 'Line Total');
        }
        $transformed['line_items'] = $line_items;

        $this->checkCurrency($transformed['client_id'], $this->getString($invoice_data, 'Currency'));
        $transformed = $this->matchTotal($transformed, $transformed['amount']);

        if (! empty($invoice_data['Date Paid'])) {
            $transformed['payments'] = [[
                'date'   => $this->parseDate($invoice_data['Date Paid']),
                'amount' => round($transformed['amount'], 2),
            ]];
        }

        return $transformed;
    }

    //Line Subtotal
    public function calcTaxRate($record, $field)
    {
        if ($this->getFloat($record, 'Line Subtotal') != 0) {
            return $this->getFloat($record, $field) / $this->getFloat($record, 'Line Subtotal') * 100;
        }

        $tax_amount1 = isset($record['Tax 1 Amount']) ? floatval($record['Tax 1 Amount']) : 0;

        $tax_amount2 = isset($record['Tax 2 Amount']) ? floatval($record['Tax 2 Amount']) : 0;

        $line_total = isset($record['Line Total']) ? floatval($record['Line Total']) : 0;

        $subtotal = $line_total - $tax_amount2 - $tax_amount1;

        if ($subtotal > 0) {
            return $this->getFloat($record, $field) / $subtotal * 100;
        }

        return 0;
    }

    /** @return float  */
    public function getFreshbookQuantityFloat($data, $field)
    {
        return $this->getFloat($data, $field);
    }
}
