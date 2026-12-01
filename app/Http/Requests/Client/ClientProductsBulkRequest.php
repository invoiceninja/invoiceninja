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
use Illuminate\Validation\Rule;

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
        'is_amount_discount',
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

        return $user->can('view', $this->client);
    }

    public function rules()
    {
        $rules = [
            'action' => ['required', 'bail', Rule::in(['update', 'delete'])],
            'ids' => ['required', 'bail', 'array', 'min:1'],
            'ids.*' => ['required', 'string', 'regex:/^[A-Za-z0-9]+-[0-9]+$/'],
            'fields' => ['required_if:action,update', 'array'],
        ];

        foreach (self::EDITABLE_FIELDS as $field) {
            $rules['fields.' . $field] = match ($field) {
                'cost', 'quantity', 'discount', 'tax_rate1', 'tax_rate2', 'tax_rate3' => ['sometimes', 'numeric', 'max:99999999999999'],
                'is_amount_discount' => ['sometimes', 'boolean'],
                'product_key' => ['sometimes', 'string', 'min:1'],
                default => ['sometimes', 'nullable', 'string'],
            };
        }

        return $rules;
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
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
