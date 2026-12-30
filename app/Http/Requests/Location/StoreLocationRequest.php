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

namespace App\Http\Requests\Location;

use App\Http\Requests\Request;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Location;
use App\Models\Vendor;
use Illuminate\Validation\Validator;

class StoreLocationRequest extends Request
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->can('create', Location::class) || $user->can('create', Expense::class);
    }

    public function rules()
    {

        /** @var \App\Models\User $user */
        $user = auth()->user();

        $rules = [];

        if ($this->client_id) {
            $rules['name'] = 'required|unique:locations,name,null,null,client_id,' . $this->client_id;
        } elseif ($this->vendor_id) {
            $rules['name'] = 'required|unique:locations,name,null,null,vendor_id,' . $this->vendor_id;
        }

        $rules['client_id'] = 'required_without:vendor_id|prohibits:vendor_id|nullable|integer|bail|exists:clients,id,company_id,' . $user->companyId();

        $rules['country_id'] = 'integer|bail|exists:countries,id';

        $rules = $this->globalRules($rules);

        $rules['vendor_id'] = 'required_without:client_id|nullable|integer|bail|exists:vendors,id,company_id,' . $user->companyId();

        return $rules;
    }

    public function withValidator(Validator $validator)
    {


        $validator->after(function ($validator) {

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = auth()->user();            /** @var \App\Models\User $user */

            if ($this->client_id) {

                $client = Client::withTrashed()->where('id', $this->client_id)->where('company_id', $user->companyId())->firstOrFail();

                if ($user->cannot('edit', $client)) {
                    $validator->errors()->add('client_id', 'You are not authorized to edit this client.');
                }
            }

            if ($this->vendor_id) {
                $vendor = Vendor::withTrashed()->where('id', $this->vendor_id)->where('company_id', $user->companyId())->firstOrFail();

                if ($user->cannot('edit', $vendor)) {
                    $validator->errors()->add('vendor_id', 'You are not authorized to edit this vendor.');
                }
            }

        });
    }

    public function prepareForValidation()
    {
        $input = $this->all();

        $input = $this->decodePrimaryKeys($input);

        if (array_key_exists('color', $input) && is_null($input['color'])) {
            $input['color'] = '';
        }

        if(!isset($input['country_id'])) {
            $input['country_id'] = (int) auth()->user()->company()->settings->country_id;
        }

        $this->replace($input);
    }
}
