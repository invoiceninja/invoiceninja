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

namespace App\Import\Transformer\Invoicely;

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
     * @param $data
     *
     * @return bool|array
     */
    public function transform($data)
    {
        if (isset($data['Details']) && $this->hasInvoice($data['Details'])) {
            throw new ImportException('Invoice number already exists');
        }

        $status = strtolower($this->getString($data, 'Status'));

        if (in_array($status, ['cancelled', 'canceled', 'void'])) {
            throw new ImportException('Void invoice not imported');
        }

        $transformed = [
            'company_id' => $this->company->id,
            'client_id'  => $this->getClient($this->getString($data, 'Client'), null),
            'number'     => $this->getString($data, 'Details', null),
            'date'       => isset($data['Date']) ? $this->parseDate($data['Date']) : null,
            'due_date'   => ! empty($data['Due']) ? $this->parseDate($data['Due']) : null,
            'status_id'  => $status === 'draft' ? Invoice::STATUS_DRAFT : Invoice::STATUS_SENT,
            'line_items' => [
                [
                    'cost'     => $amount = $this->getFloat($data, 'Total'),
                    'quantity' => 1,
                ],
            ],
        ];

        if ($status === 'paid') {
            $transformed['payments'] = [
                [
                    'date'   => isset($data['Date']) ? $this->parseDate($data['Date']) : date('Y-m-d'),
                    'amount' => $amount,
                ],
            ];
        }

        return $transformed;
    }
}
