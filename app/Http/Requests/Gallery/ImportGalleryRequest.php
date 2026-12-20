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

namespace App\Http\Requests\Gallery;

use App\Http\Requests\Request;
use App\Models\Account;

/**
 * Adding from the gallery creates designs, so it has the same gate as StoreDesignRequest.
 */
class ImportGalleryRequest extends Request
{
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->isAdmin() && $user->account->hasFeature(Account::FEATURE_API);
    }

    public function rules()
    {
        return [
            'id' => 'required|string|max:43',
        ];
    }
}
