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
 * Reading the gallery's state and items: any signed-in user, so the dialog can say why Add is
 * blocked (not an admin, Pro required) instead of failing after the click.
 */
class ShowGalleryRequest extends Request
{
    public function authorize(): bool
    {
        return auth()->user() !== null;
    }

    public function rules()
    {
        return [
            'ids' => 'sometimes|string|max:700',
            'level' => 'sometimes|string|max:40',
        ];
    }
}
