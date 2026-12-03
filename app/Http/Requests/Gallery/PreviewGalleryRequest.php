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
 * Previewing a gallery item: any signed-in user, so someone on a plan that can't add it still
 * sees it with their own company's details. Nothing is saved.
 */
class PreviewGalleryRequest extends Request
{
    public function authorize(): bool
    {
        return auth()->user() !== null;
    }

    public function rules()
    {
        return [
            'id' => 'required_without:data|string|max:12',
            'version' => 'sometimes|integer|min:1',
            'data' => 'required_without:id',
            'kind' => 'sometimes|nullable|string|in:design,template,email_style,portal_style',
            'entity' => 'sometimes|string|in:invoice,quote,credit,purchase_order',
        ];
    }
}
