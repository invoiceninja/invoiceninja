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

namespace App\Http\Requests\User;

use App\Http\Requests\Request;

class DisconnectUserMailerRequest extends Request
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        $actioning_user = auth()->user();

        return ($actioning_user->id == $this->user->id || $actioning_user->isAdmin()) && $this->user->account_id == $actioning_user->account_id;
    }

    public function rules()
    {

        $rules = [
        ];

        return $rules;
    }

    public function prepareForValidation() {}
}
