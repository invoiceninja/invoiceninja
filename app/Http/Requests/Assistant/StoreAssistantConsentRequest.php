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

namespace App\Http\Requests\Assistant;

use App\Http\Requests\Request;

class StoreAssistantConsentRequest extends Request
{
    /**
     * Any user may record their own consent; whether the assistant is
     * available to them is checked by the controller.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules()
    {
        return [
            'version' => 'required|integer|min:1',
        ];
    }
}
