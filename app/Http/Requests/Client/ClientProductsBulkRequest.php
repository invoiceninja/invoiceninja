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

namespace App\Http\Requests\Client;

use App\Http\Requests\Request;
use App\Models\Invoice;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ClientProductsBulkRequest extends Request
{
    /**
     * Line item properties that may be changed through the bulk action.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = [
        'product_key',
        'notes',
        'cost',
        'quantity',
        'discount',
        'tax_name1',
        'tax_rate1',
        'tax_name2',
        'tax_rate2',
        'tax_name3',
        'tax_rate3',
        'custom_value1',
        'custom_value2',
        'custom_value3',
        'custom_value4',
    ];

    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $this->client->company_id == $user->companyId();
    }

    public function rules()
    {
        $rules = [
            'action' => ['required', 'bail', Rule::in(['update', 'delete'])],
            'ids' => ['required', 'bail', 'array', 'min:1'],
            'ids.*' => ['required', 'array:invoice_id,line_hash'],
            'ids.*.invoice_id' => ['required', 'string'],
            'ids.*.line_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'fields' => ['required_if:action,update', 'array'],
        ];

        foreach (self::EDITABLE_FIELDS as $field) {
            $rules['fields.' . $field] = match ($field) {
                'cost', 'quantity', 'discount', 'tax_rate1', 'tax_rate2', 'tax_rate3' => ['sometimes', 'numeric', 'max:99999999999999'],
                'product_key' => ['sometimes', 'string', 'min:1'],
                default => ['sometimes', 'nullable', 'string'],
            };
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $ids = collect($this->input('ids'))->pluck('invoice_id')->unique();
            $invoice_ids = $ids->map(fn ($id) => $this->decodePrimaryKey($id, true))
                ->filter(fn ($id) => is_int($id))->all();

            $invoices = Invoice::query()->company()
                ->where('client_id', $this->client->id)
                ->whereIn('id', $invoice_ids)->get();

            if ($invoices->count() != $ids->count()) {
                $validator->errors()->add('ids', ctrans('texts.not_found'));

                return;
            }

            foreach ($invoices as $invoice) {
                if (!auth()->user()->can('edit', $invoice)) {
                    abort(403, ctrans('texts.authorization_failure'));
                }
            }

            if ($this->input('action') !== 'update') {
                return;
            }

            $fields = $this->input('fields', []);

            if (!is_array($fields) || count($fields) == 0) {
                $validator->errors()->add('fields', 'No fields supplied');

                return;
            }

            foreach (array_keys($fields) as $key) {
                if (!in_array($key, self::EDITABLE_FIELDS)) {
                    $validator->errors()->add('fields.' . $key, 'Field cannot be edited');
                }
            }
        });
    }
}
