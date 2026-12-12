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

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ClientProductFilters extends InvoiceFilters
{
    protected array $line_sortable = [
        'product_key', 'notes', 'cost', 'quantity', 'discount', 'line_total',
    ];

    protected array $invoice_sortable = ['number', 'date', 'status_id', 'created_at', 'updated_at'];

    public function filters()
    {
        // Collection processing is not an HTTP query filter.
        return array_diff_key(parent::filters(), ['filterLines' => true]);
    }

    public function filter(string $filter = ''): Builder
    {
        if (strlen($filter) == 0) {
            return $this->builder;
        }

        return $this->builder->where(function ($query) use ($filter) {
            $query->where('number', 'like', '%' . $filter . '%')
                ->orWhereRaw(
                    "JSON_SEARCH(LOWER(line_items), 'one', ?, NULL, '$[*].product_key', '$[*].notes') IS NOT NULL",
                    ['%' . mb_strtolower($filter) . '%']
                );
        });
    }

    public function sort(string $sort = ''): Builder
    {
        if (in_array(explode('|', $sort)[0], $this->line_sortable)) {
            return $this->builder;
        }

        return parent::sort($sort);
    }

    /** Filter and sort individual lines before paginating the flattened collection. */
    public function filterLines(Collection $lines): Collection
    {
        $filter = $this->request->input('filter', '');

        if (is_string($filter) && strlen($filter)) {
            $filter = $this->cleanFilterString($filter);
            $lines = $lines->filter(fn (array $row) => strlen($filter) && (
                mb_stripos($row['number'], $filter) !== false
                || mb_stripos((string) data_get($row, 'line.product_key', ''), $filter) !== false
                || mb_stripos((string) data_get($row, 'line.notes', ''), $filter) !== false
            ));
        }

        $sorts = [];
        $has_line_sort = false;

        foreach ((array) $this->request->input('sort', []) as $sort) {
            if (!is_string($sort)) {
                continue;
            }

            $parts = explode('|', $sort);

            if (count($parts) != 2) {
                continue;
            }

            if (in_array($parts[0], $this->line_sortable)) {
                $has_line_sort = true;
                $sorts[] = ['line.' . $parts[0], $parts[1] === 'asc' ? 'asc' : 'desc'];
            } elseif (in_array($parts[0], $this->invoice_sortable)) {
                $column = $parts[0];
                $direction = $parts[1] === 'asc' ? 1 : -1;
                $sorts[] = fn (array $a, array $b) => $direction * (
                    $this->invoiceSortValue($a['_invoice'], $column) <=> $this->invoiceSortValue($b['_invoice'], $column)
                );
            }
        }

        return ($has_line_sort ? $lines->sortBy($sorts) : $lines)->values();
    }

    /** Match the invoice list's numeric number and sent/seen/overdue ordering in mixed sorts. */
    private function invoiceSortValue(Invoice $invoice, string $column)
    {
        if ($column === 'number') {
            return (float) preg_replace('/[^0-9]+/', '', $invoice->number);
        }

        if ($column === 'status_id' && $invoice->status_id == Invoice::STATUS_SENT) {
            $now = now()->toDateTimeString();
            $due_date = $invoice->getRawOriginal('due_date');
            $partial_due_date = $invoice->getRawOriginal('partial_due_date');

            if ($due_date !== null && ($due_date < $now || ($partial_due_date !== null && $partial_due_date < $now))) {
                return 2.9;
            }

            return $invoice->last_viewed !== null ? 2.5 : 2.2;
        }

        return $invoice->getRawOriginal($column);
    }

    protected function ensureDefaultOrder(): Builder
    {
        if (!empty($this->builder->getQuery()->orders)) {
            return $this->builder;
        }

        return $this->builder->orderByDesc('date')->orderByDesc('id');
    }
}
