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

namespace App\Http\Requests\Login;

use App\Http\Requests\Request;
use App\Http\ValidationRules\Turnstile\Turnstile;

class SendPasswordResetLinkRequest extends Request
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'email' => ['required', 'string', 'email:rfc,dns'],
        ];

        if ($this->is('api/v1/reset_password')) {
            $rules['cf-turnstile'] = Turnstile::apiEnabled() ? 'required|string' : 'nullable|string';
        }

        return $rules;
    }

    public function after(): array
    {
        return $this->is('api/v1/reset_password') ? [Turnstile::verifyApi(...)] : [];
    }
}
