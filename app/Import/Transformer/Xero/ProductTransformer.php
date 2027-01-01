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

/**
 * Class ProductTransformer.
 */
class ProductTransformer extends BaseTransformer
{
    protected bool $has_decimal_point = true;

    /**
     * @param $data
     *
     * @return array
     */
    public function transform($data)
    {
        if (empty($data['ItemCode'])) {
            throw new ImportException('No ItemCode');
        }

        $product = [
            'company_id' => $this->company->id,
            'product_key' => $this->getString($data, 'ItemCode'),
            'notes' => $this->getString($data, 'SalesDescription') ?: $this->getString($data, 'ItemName'),
            'price' => $this->getFloat($data, 'SalesUnitPrice'),
        ];

        /** Xero leaves these blank for an item it does not buy or keep in stock */
        if ($this->getString($data, 'PurchasesUnitPrice') !== '') {
            $product['cost'] = $this->getFloat($data, 'PurchasesUnitPrice');
        }

        if ($this->getString($data, 'Quantity') !== '') {
            $product['in_stock_quantity'] = $this->getFloat($data, 'Quantity');
        }

        return $product;
    }
}
