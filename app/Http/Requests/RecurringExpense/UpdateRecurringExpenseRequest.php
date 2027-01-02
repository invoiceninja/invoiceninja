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

namespace App\Http\Requests\RecurringExpense;

use App\Http\Requests\Request;
use App\Models\RecurringExpense;
use App\Utils\Traits\ChecksEntityStatus;
use App\Utils\Traits\MakesHash;
use Illuminate\Validation\Rule;

class UpdateRecurringExpenseRequest extends Request
{
    use MakesHash;
    use ChecksEntityStatus;

    /** @var class-string */
    protected ?string $tag_entity_type = RecurringExpense::class;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return auth()->user()->can('edit', $this->recurring_expense);
    }

    public function rules()
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        /* Ensure we have a client name, and that all emails are unique*/
        $rules = [];

        $rules['country_id'] = 'integer|nullable';
        $rules['contacts.*.email'] = 'nullable|distinct';

        if (isset($this->number)) {
            $rules['number'] = Rule::unique('recurring_expenses')->where('company_id', auth()->user()->company()->id)->ignore($this->recurring_expense->id);
        }

        $rules['tax_amount1'] = 'numeric';
        $rules['tax_amount2'] = 'numeric';
        $rules['tax_amount3'] = 'numeric';
        $rules['category_id'] = 'bail|nullable|sometimes|exists:expense_categories,id,company_id,' . auth()->user()->company()->id . ',is_deleted,0';
        $rules['file'] = 'bail|sometimes|array';
        $rules['file.*'] = $this->fileValidation();
        $rules['documents'] = 'bail|sometimes|array';
        $rules['documents.*'] = $this->fileValidation();

        if ($this->client_id) {
            $rules['client_id'] = 'bail|sometimes|integer|exists:clients,id,company_id,' . $user->company()->id;
        }

        $client_id = $this->input('client_id', $this->recurring_expense->client_id);
        $rules['project_id'] = [
            'nullable', 'sometimes', 'bail', 'integer',
            Rule::exists('projects', 'id')
                ->where('company_id', $user->company()->id)
                ->when(is_scalar($client_id), fn ($rule) => $rule->where('client_id', $client_id)),
        ];

        return $this->globalRules($rules);
    }

    public function validationData(): array
    {
        $data = parent::validationData();

        // A client-only update must still match the retained project.
        if (isset($data['client_id']) && !array_key_exists('project_id', $data)) {
            $data['project_id'] = $this->recurring_expense->project_id;
        }

        return $data;
    }

    public function messages()
    {
        return [
            'unique' => ctrans('validation.unique', ['attribute' => 'email']),
            'email' => ctrans('validation.email', ['attribute' => 'email']),
            'name.required' => ctrans('validation.required', ['attribute' => 'name']),
            'required' => ctrans('validation.required', ['attribute' => 'email']),
        ];
    }

    public function prepareForValidation()
    {
        /** @var \App\Models\User $user*/
        $user = auth()->user();

        $input = $this->all();

        $input = $this->decodePrimaryKeys($input);

        if (isset($input['documents'])) {
            unset($input['documents']);
        }

        if ($this->file('file') instanceof \Illuminate\Http\UploadedFile) {
            $this->files->set('file', [$this->file('file')]);
        }

        if (array_key_exists('next_send_date', $input) && is_string($input['next_send_date'])) {
            $input['next_send_date_client'] = $input['next_send_date'];
        }

        if (! array_key_exists('currency_id', $input) || strlen($input['currency_id'] ?? '') == 0) {
            $input['currency_id'] = (string) $user->company()->settings->currency_id;
        }

        $this->replace($input);
    }
}
