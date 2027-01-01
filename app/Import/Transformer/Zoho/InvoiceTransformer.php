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

namespace App\Import\Transformer\Zoho;

use App\DataMapper\ClientSettings;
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

        if (isset($invoice_data['Invoice Number']) && $this->hasInvoice($invoice_data['Invoice Number'])) {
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
            'company_id'   => $this->company->id,
            // 'client_id'    => $this->getClient($this->getString($invoice_data, 'Customer ID'), $this->getString($invoice_data, 'Primary Contact EmailID')),
            'client_id'    => $this->harvestClient($invoice_data),
            'number'       => $this->getString($invoice_data, 'Invoice Number', null),
            'date'         => isset($invoice_data['Invoice Date']) ? $this->parseDate($invoice_data['Invoice Date']) : null,
            'due_date'     => ! empty($invoice_data['Due Date']) ? $this->parseDate($invoice_data['Due Date']) : null,
            'po_number'    => $this->getString($invoice_data, 'PurchaseOrder'),
            'public_notes' => $this->getString($invoice_data, 'Notes'),
            // 'currency_id'  => $this->getCurrencyByCode($invoice_data, 'Currency'),
            'amount'       => $this->getFloat($invoice_data, 'Total'),
            'balance'      => $this->getFloat($invoice_data, 'Balance'),
            'status_id'    => $invoiceStatusMap[$status
                    = strtolower($this->getString($invoice_data, 'Invoice Status'))] ?? Invoice::STATUS_SENT,
            'terms'        => $this->getString($invoice_data, 'Terms & Conditions'),
            'is_amount_discount' => true,
            'uses_inclusive_taxes' => $this->toBoolean($invoice_data['Is Inclusive Tax'] ?? false),

            // 'viewed'       => $status === 'viewed',
        ];

        $line_items = [];
        foreach ($line_items_data as $record) {
            $item_notes_key = array_key_exists('Item Description', $record) ? 'Item Description' : 'Item Desc';

            $line_items[] = [
                'product_key'        => $this->getString($record, 'Item Name'),
                'notes'              => $this->getString($record, $item_notes_key),
                'cost'               => $this->getFloat($record, 'Item Price'),
                'quantity'           => $this->getFloat($record, 'Quantity'),
                'discount'           => $this->getFloat($record, 'Discount Amount'),
                'is_amount_discount' => true,
                'tax_name1'          => $this->getString($record, 'Item Tax') ?: $this->getString($record, 'Item Tax1'),
                'tax_rate1'          => $this->getFloat($record, 'Item Tax %') ?: $this->getFloat($record, 'Item Tax1 %'),
            ];
        }

        $extras = [
            'Shipping Charge' => $this->getFloat($invoice_data, 'Shipping Charge'),
            'Adjustment' => $this->getFloat($invoice_data, 'Adjustment'),
            'Round Off' => $this->getFloat($invoice_data, 'Round Off'),
        ];

        $discount = $this->getFloat($invoice_data, 'Entity Discount Amount')
            ?: $this->getFloat($invoice_data, 'SubTotal') * $this->getFloat($invoice_data, 'Entity Discount Percent') / 100;

        if ($this->toBoolean($invoice_data['Is Discount Before Tax'] ?? true)) {
            $line_items = $this->spreadDiscount($line_items, $discount);
        } else {
            $extras['Discount'] = -$discount;
        }

        /** These have no tax */
        foreach (array_filter($extras) as $name => $amount) {
            $line_items[] = ['notes' => $name, 'cost' => $amount, 'quantity' => 1];
        }

        $transformed['line_items'] = $line_items;

        $this->checkCurrency($transformed['client_id'], $this->getString($invoice_data, 'Currency Code'));
        $transformed = $this->matchTotal($transformed, $transformed['amount']);

        if ($transformed['balance'] < $transformed['amount']) {
            $transformed['payments'] = [[
                'date'   => ! empty($invoice_data['Last Payment Date']) ? $this->parseDate($invoice_data['Last Payment Date']) : date('Y-m-d'),
                'amount' => $transformed['amount'] - $transformed['balance'],
            ]];
        }

        return $transformed;
    }

    /** A discount of the invoice would also lower the tax for the lines without one */
    private function spreadDiscount(array $line_items, float $discount): array
    {
        $totals = array_map(fn ($item) => $item['cost'] * $item['quantity'] - $item['discount'], $line_items);
        $total = array_sum($totals);

        foreach ($total != 0 ? $totals : [] as $key => $line_total) {
            $share = round($discount * $line_total / $total, 2);
            $line_items[$key]['discount'] += $share;
            $discount -= $share;
            $total -= $line_total;

            if (round($total, 2) == 0) {
                break;
            }
        }

        return $line_items;
    }

    private function harvestClient($invoice_data)
    {

        $client_email = $this->getString($invoice_data, 'Primary Contact EmailID');

        if (strlen($client_email) > 2) {
            $contacts = \App\Models\ClientContact::whereHas('client', function ($query) {
                $query->where('is_deleted', false);
            })
            ->where('company_id', $this->company->id)
            ->where('email', $client_email);

            if ($contacts->count() >= 1) {
                return $contacts->first()->client_id;
            }
        }

        $client_name = $this->getString($invoice_data, 'Customer Name');

        if (strlen($client_name) >= 2) {
            $client_name_search = \App\Models\Client::query()->where('company_id', $this->company->id)
                ->where('is_deleted', false)
                ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                    strtolower(str_replace(' ', '', $client_name)),
                ]);

            if ($client_name_search->count() >= 1) {
                return $client_name_search->first()->id;
            }
        }

        $customer_id = $this->getString($invoice_data, 'Customer ID');

        $client_id_search = \App\Models\Client::query()->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->where('id_number', trim($customer_id));

        if ($client_id_search->count() >= 1) {
            return $client_id_search->first()->id;
        }

        $settings = ClientSettings::defaults();
        $settings->currency_id = (string) $this->getCurrencyByCode($invoice_data, 'Currency Code');

        $client_repository = app()->make(\App\Repositories\ClientRepository::class);
        $client_repository->import_mode = true;

        $client = $client_repository->save(
            [
                'name' => $client_name,
                'contacts' => [
                    [
                        'first_name' => $client_name,
                        'email' => $client_email,
                    ],
                ],
                'address1' => $this->getString($invoice_data, 'Billing Address'),
                'city' => $this->getString($invoice_data, 'Billing City'),
                'state' => $this->getString($invoice_data, 'Billing State'),
                'postal_code' => $this->getString($invoice_data, 'Billing Code'),
                'country_id' => $this->getCountryId($this->getString($invoice_data, 'Billing Country')),
                'settings' => $settings,
            ],
            \App\Factory\ClientFactory::create(
                $this->company->id,
                $this->company->owner()->id
            )
        );

        $client_repository = null;

        return $client->id;

    }
}
