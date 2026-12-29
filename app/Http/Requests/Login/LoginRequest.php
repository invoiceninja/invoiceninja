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
use App\Http\ValidationRules\Account\EmailBlackListRule;
use App\Http\ValidationRules\Turnstile\Turnstile;
use App\Utils\Ninja;

class LoginRequest extends Request
{
    protected $stopOnFirstFailure = true;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        if (Ninja::isHosted()) {
            $email_rules = ['required', 'bail', 'string',new EmailBlackListRule()];
        } else {
            $email_rules = 'required|bail|string';
        }

        return [
            'email' => $email_rules,
            'password' => 'required_without:passkey_challenge_token|string|nullable|max:1000',
            'passkey_challenge_token' => 'nullable|string|max:255',
            'passkey_authentication' => 'nullable|array',
            'passkey_authentication.id' => 'required_with:passkey_challenge_token|string',
            'passkey_authentication.clientDataJSON' => 'required_with:passkey_challenge_token|string',
            'passkey_authentication.authenticatorData' => 'required_with:passkey_challenge_token|string',
            'passkey_authentication.signature' => 'required_with:passkey_challenge_token|string',
            'cf-turnstile' => Turnstile::apiEnabled() ? 'required|string' : 'nullable|string',
        ];
    }

    public function after(): array
    {
        return [Turnstile::verifyApi(...)];
    }

    public function messages(): array
    {
        return [
            'password.required_without' => ctrans('texts.password') . ' ' . ctrans('texts.required'),
        ];
    }

    public function isPasskeyLogin(): bool
    {
        return !$this->filled('password') && $this->filled('passkey_challenge_token');
    }

}
