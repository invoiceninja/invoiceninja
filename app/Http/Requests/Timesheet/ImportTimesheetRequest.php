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

namespace App\Http\Requests\Timesheet;

use App\Http\Requests\Request;
use App\Models\Task;

class ImportTimesheetRequest extends Request
{
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->can('create', Task::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:512'],
            'client_id' => ['required', 'string'],
            'rate' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }
}
