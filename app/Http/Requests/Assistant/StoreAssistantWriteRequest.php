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
use App\Services\Assistant\AssistantTools;
use Illuminate\Validation\Rule;

class StoreAssistantWriteRequest extends Request
{
    /**
     * The change runs through the MCP endpoint, whose own policies decide
     * whether the user may make it; this only logs it.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules()
    {
        return [
            'tool' => ['required', 'string', Rule::in(AssistantTools::WRITE_TOOLS)],
            'ids' => 'present|array|max:25',
            'ids.*' => 'string|max:32',
            'tool_use_id' => 'required|string|max:100',
            'args_hash' => 'required|string|max:128',
        ];
    }
}
