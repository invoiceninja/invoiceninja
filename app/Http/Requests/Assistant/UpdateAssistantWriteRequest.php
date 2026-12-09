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
use App\Models\AssistantWrite;
use Illuminate\Validation\Rule;

class UpdateAssistantWriteRequest extends Request
{
    /**
     * The controller only finds the user's own writes.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules()
    {
        return [
            'outcome' => ['required', 'string', Rule::in(AssistantWrite::STATUSES)],
            'executed_ids' => 'sometimes|array|max:25',
            'executed_ids.*' => 'string|max:32',
            'skipped_ids' => 'sometimes|array|max:25',
            'skipped_ids.*' => 'string|max:32',
        ];
    }
}
