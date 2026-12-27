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

use App\Factory\UserFactory;
use App\Http\Requests\Request;
use App\Http\ValidationRules\Ninja\CanAddUserRule;
use App\Http\ValidationRules\User\AttachableUser;
use App\Http\ValidationRules\User\HasValidPhoneNumber;
use App\Http\ValidationRules\ValidUserForCompany;
use App\Libraries\MultiDB;
use App\Models\User;
use App\Utils\Ninja;

class StoreUserRequest extends Request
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

        return $user->isAdmin();
    }

    public function rules()
    {
        $rules = [];

        $rules['first_name'] = 'required|bail|string|max:100';
        $rules['last_name'] = 'required|bail|string|max:100';

        if (config('ninja.db.multi_db_enabled')) {
            $rules['email'] = ['required', 'bail', 'email', new ValidUserForCompany(), new AttachableUser()];
        } else {
            $rules['email'] = ['required', 'bail', 'email', new AttachableUser()];
        }

        if (Ninja::isHosted()) {
            $rules['id'] = new CanAddUserRule();

            if ($this->phone && isset($this->phone)) {
                $rules['phone'] = ['bail', 'string', 'sometimes', new HasValidPhoneNumber()];
            }
        }

        $rules['language_id'] = 'bail|nullable|sometimes|exists:languages,id';

        return $rules;
    }

    public function prepareForValidation()
    {
        $input = $this->all();

        if (array_key_exists('email', $input)) {
            $input['email'] = trim($input['email']);
        }

        if (isset($input['company_user'])) {
            if (! isset($input['company_user']['is_admin'])) {
                $input['company_user']['is_admin'] = false;
            }

            if (! isset($input['company_user']['permissions'])) {
                $input['company_user']['permissions'] = '';
            }

            if (! isset($input['company_user']['settings'])) {
                $input['company_user']['settings'] = null;
            }
        } else {
            $input['company_user'] = [
                'settings' => null,
                'permissions' => '',
            ];
        }

        $input['company_user']['account_id'] = auth()->user()->account_id;

        if (array_key_exists('first_name', $input)) {
            $input['first_name'] = strip_tags($input['first_name']);
        }

        if (array_key_exists('last_name', $input)) {
            $input['last_name'] = strip_tags($input['last_name']);
        }
        
        if (array_key_exists('signature', $input) && is_string($input['signature'])) {
            $input['signature'] = \App\Services\Pdf\Purify::clean($input['signature'], true);
        }

        $input['id'] = null;

        $this->replace($input);
    }

    public function fetchUser(): User
    {
        $user = MultiDB::hasUser(['email' => $this->input('email')]);

        if (! $user) {
            $user = UserFactory::create(auth()->user()->account_id);
        }

        return $user;
    }
}
