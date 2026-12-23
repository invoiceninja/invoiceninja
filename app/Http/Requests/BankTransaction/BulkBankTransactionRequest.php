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

namespace App\Http\Requests\BankTransaction;

use App\Http\Requests\Request;
use Illuminate\Validation\Rule;

class BulkBankTransactionRequest extends Request
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'bail', 'array', 'min:1', Rule::exists('bank_transactions', 'id')->where('company_id', auth()->user()->company()->id)],
            'action' => 'required|in:archive,restore,delete,convert_matched,unlink',
        ];
    }

    public function prepareForValidation(): void
    {
        if (is_array($this->input('ids'))) {
            $this->merge(['ids' => $this->transformKeys($this->input('ids'))]);
        }
    }
}
