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

namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;

/**
 * ClientProductFilters.
 *
 * Product lines are projected from invoices, so the invoice lifecycle (status)
 * and invoice status (client_status / status_id) filters are inherited
 * from InvoiceFilters and act on the parent invoice.
 */
class ClientProductFilters extends InvoiceFilters
{
    /**
     * Columns the list may be sorted by.
     *
     * @var array<int, string>
     */
    protected array $sortable = [
        'product_key',
        'notes',
        'cost',
        'quantity',
        'discount',
        'line_total',
        'invoice_number',
        'invoice_date',
        'status_id',
        'created_at',
        'updated_at',
    ];

    /**
     * Filter based on search text.
     *
     * @param string $filter
     * @return Builder
     */
    public function filter(string $filter = ''): Builder
    {
        if (strlen($filter) == 0) {
            return $this->builder;
        }

        return $this->builder->where(function ($query) use ($filter) {
            $query->where('product_key', 'like', '%' . $filter . '%')
                  ->orWhere('notes', 'like', '%' . $filter . '%')
                  ->orWhere('invoice_number', 'like', '%' . $filter . '%');
        });
    }

    public function number(string $number = ''): Builder
    {
        if (strlen($number) == 0) {
            return $this->builder;
        }

        return $this->builder->where('invoice_number', $number);
    }

    /**
     * Sorts the list based on $sort.
     *
     * @param string $sort formatted as column|asc
     * @return Builder
     */
    public function sort(string $sort = ''): Builder
    {
        $sort_col = explode('|', $sort);

        if (count($sort_col) != 2 || !in_array($sort_col[0], $this->sortable)) {
            return $this->builder;
        }

        $dir = ($sort_col[1] == 'asc') ? 'asc' : 'desc';

        return $this->builder->orderBy($sort_col[0], $dir);
    }

    /**
     * Company and client scoping is applied in ClientProduct::forClient().
     *
     * @return Builder
     */
    public function entityFilter(): Builder
    {
        return $this->builder;
    }

    /**
     * Newest invoice first, lines in invoice order.
     *
     * @return Builder
     */
    protected function ensureDefaultOrder(): Builder
    {
        $query = $this->builder->getQuery();

        if (! empty($query->orders) || ! empty($query->unionOrders)) {
            return $this->builder;
        }

        return $this->builder
            ->orderByDesc('invoice_date')
            ->orderByDesc('invoice_id')
            ->orderBy('line_number');
    }
}
