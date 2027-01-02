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
use App\Utils\Traits\ChecksEntityStatus;
use Illuminate\Validation\Rule;

class UpdateLocationRequest extends Request
{
    use ChecksEntityStatus;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {

        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->can('edit', $this->location);
    }

    public function rules()
    {

        /** @var \App\Models\User $user */
        $user = auth()->user();

        $rules = [];

        if ($this->input('name') && $this->location->client_id) {
            $rules['name'] = Rule::unique('locations')->where('client_id', $this->location->client_id)->ignore($this->location->id);
        } elseif ($this->input('name') && $this->location->vendor_id) {
            $rules['name'] = Rule::unique('locations')->where('vendor_id', $this->location->vendor_id)->ignore($this->location->id);
        }

        $rules['country_id'] = 'integer|exists:countries,id';

        $rules = $this->globalRules($rules);

        return $rules;
    }

    public function prepareForValidation()
    {
        $input = $this->all();

        $input = $this->decodePrimaryKeys($input);

        unset($input['client_id'], $input['vendor_id']);

        if (!isset($input['country_id'])) {
            $input['country_id'] = (int) auth()->user()->company()->settings->country_id;
        }

        $this->replace($input);
    }
}
