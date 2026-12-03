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

/**
 * Adding, undoing and restoring: admins, like creating a design (StoreDesignRequest). The
 * plan check (Pro on hosted) is answered with its own code, 402 pro_required.
 */
class ImportGalleryRequest extends Request
{
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->isAdmin();
    }

    public function rules()
    {
        return [
            'ids' => 'required_without:data|array|max:50',
            'ids.*' => 'string|max:12',
            'data' => 'required_without:ids',
            'kind' => 'sometimes|nullable|string|in:design,template,email_style,portal_style',
            'set_id' => 'sometimes|nullable|string|max:42',
            'level' => 'sometimes|string|max:40',
            'use_for' => 'sometimes|array',
            'acknowledged' => 'sometimes|array',
            'acknowledged.*' => 'string|max:60',
        ];
    }
}
