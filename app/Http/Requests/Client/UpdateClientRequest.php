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

namespace App\Http\Requests\Client;

use App\Http\Requests\Request;
use App\Models\Client;
use App\Utils\Traits\MakesHash;
use Illuminate\Validation\Rule;
use App\DataMapper\CompanySettings;
use Illuminate\Support\Facades\Cache;
use App\Utils\Traits\ChecksEntityStatus;
use App\Http\ValidationRules\EInvoice\ValidClientScheme;
use App\Http\ValidationRules\ValidClientGroupSettingsRule;

class UpdateClientRequest extends Request
{
    use MakesHash;
    use ChecksEntityStatus;

    /** @var class-string */
    protected ?string $tag_entity_type = Client::class;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        return $user->can('edit', $this->client);
    }

    public function rules()
    {
        /* Ensure we have a client name, and that all emails are unique*/
        /** @var  \App\Models\User $user */
        $user = auth()->user();


        $rules['file'] = 'bail|sometimes|array';
        $rules['file.*'] = $this->fileValidation();
        $rules['documents'] = 'bail|sometimes|array';
        $rules['documents.*'] = $this->fileValidation();

        $rules['company_logo'] = 'mimes:jpeg,jpg,png,gif|max:10000';
        $rules['industry_id'] = 'integer|nullable';
        $rules['size_id'] = ['bail', 'nullable', 'sometimes', 'exists:sizes,id'];
        $rules['industry_id'] = ['bail', 'nullable', 'sometimes', 'exists:industries,id'];
        $rules['country_id'] = 'integer|nullable|exists:countries,id';
        $rules['shipping_country_id'] = 'integer|nullable|exists:countries,id';
        $rules['classification'] = 'bail|sometimes|nullable|in:individual,business,company,partnership,trust,charity,government,other';
        $rules['id_number'] = ['sometimes', 'bail', 'nullable', Rule::unique('clients')->where('company_id', $user->company()->id)->ignore($this->client->id)];
        $rules['number'] = ['sometimes', 'bail', Rule::unique('clients')->where('company_id', $user->company()->id)->ignore($this->client->id)];
        $rules['group_settings_id'] = ['bail','nullable','sometimes', Rule::exists('group_settings', 'id')->where('company_id', $user->company()->id)];

        $rules['e_invoice'] = ['sometimes','nullable', new ValidClientScheme()];

        $rules['settings'] = new ValidClientGroupSettingsRule();
        $rules['settings.invoice_filename_pattern'] = 'sometimes|nullable|string|max:150';
        $rules['settings.quote_filename_pattern'] = 'sometimes|nullable|string|max:150';
        $rules['settings.credit_filename_pattern'] = 'sometimes|nullable|string|max:150';
        $rules['settings.purchase_order_filename_pattern'] = 'sometimes|nullable|string|max:150';
        $rules['contacts'] = 'array';
        $rules['contacts.*.id'] = ['bail','nullable','sometimes', Rule::exists('client_contacts', 'id')->where('client_id', $this->client->id)->where('company_id', $user->company()->id)];
        $rules['contacts.*.email'] = 'bail|nullable|distinct|sometimes|email';
        $rules['contacts.*.password'] = [
            'nullable',
            'sometimes',
            'string',
            'min:7',             // must be at least 10 characters in length
            'regex:/[a-z]/',      // must contain at least one lowercase letter
            'regex:/[A-Z]/',      // must contain at least one uppercase letter
            'regex:/[0-9]/',      // must contain at least one digit
            //'regex:/[@$!%*#?&.]/', // must contain a special character
        ];


        $rules['custom_value1'] = ['bail','nullable','sometimes',function ($attribute, $value, $fail) {
            if (is_array($value)) {
                $fail("The $attribute must not be an array.");
            }
        }];
        $rules['custom_value2'] = ['bail','nullable','sometimes',function ($attribute, $value, $fail) {
            if (is_array($value)) {
                $fail("The $attribute must not be an array.");
            }
        }];
        $rules['custom_value3'] = ['bail','nullable','sometimes',function ($attribute, $value, $fail) {
            if (is_array($value)) {
                $fail("The $attribute must not be an array.");
            }
        }];
        $rules['custom_value4'] = ['bail','nullable','sometimes',function ($attribute, $value, $fail) {
            if (is_array($value)) {
                $fail("The $attribute must not be an array.");
            }
        }];

        $rules['settings.currency_id'] = 'required|exists:currencies,id';
        $rules['settings.reset_counter_date'] = 'sometimes|nullable|date_format:Y-m-d';
        

        return $this->globalRules($rules);
    }

    public function withValidator($validator)
    {

        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = auth()->user();
            $company = $user->company();

            if (isset($this->settings['lock_invoices']) && $company->verifactuEnabled() && $this->settings['lock_invoices'] != 'when_sent') {
                $validator->errors()->add('settings.lock_invoices', 'Locked Invoices Cannot Be Disabled');
            }

        });
    }

    public function messages()
    {
        return [
            'email' => ctrans('validation.email', ['attribute' => 'email']),
            'name.required' => ctrans('validation.required', ['attribute' => 'name']),
            'required' => ctrans('validation.required', ['attribute' => 'email']),
            'contacts.*.password.min' => ctrans('texts.password_strength'),
            'contacts.*.password.regex' => ctrans('texts.password_strength'),
            'contacts.*.password.string' => ctrans('texts.password_strength'),
        ];
    }

    public function prepareForValidation()
    {
        $input = $this->all();

        /** @var  \App\Models\User $user */
        $user = auth()->user();

        if ($this->file('file') instanceof \Illuminate\Http\UploadedFile) {
            $this->files->set('file', [$this->file('file')]);
        }

        if (isset($input['documents'])) {
            unset($input['documents']);
        }

        if (empty($input['settings']['currency_id'])) {
            $input['settings']['currency_id'] = (string) $user->company()->settings->currency_id;
        }

        if (isset($input['language_code'])) {
            $input['settings']['language_id'] = $this->getLanguageId($input['language_code']);
        }

        $input = $this->decodePrimaryKeys($input);

        if (array_key_exists('settings', $input)) {
            $input['settings'] = $this->filterSaveableSettings($input['settings']);
        }

        if (array_key_exists('name', $input)) {
            $input['name'] = strip_tags($input['name'] ?? '');
        }

        // allow setting country_id by iso code
        if (isset($input['country_code'])) {
            $input['country_id'] = $this->getCountryCode($input['country_code']);
        }

        // allow setting country_id by iso code
        if (isset($input['shipping_country_code'])) {
            $input['shipping_country_id'] = $this->getCountryCode($input['shipping_country_code']);
        }

        if (isset($input['e_invoice']) && is_array($input['e_invoice'])) {
            //ensure it is normalized first!
            $input['e_invoice'] = $this->client->filterNullsRecursive($input['e_invoice']);
        }

        if (isset($input['public_notes']) && $this->hasHeader('X-REACT')) {
            $input['public_notes'] = str_replace("\n", "", $input['public_notes']);
        }
        if (isset($input['private_notes']) && $this->hasHeader('X-REACT')) {
            $input['private_notes'] = str_replace("\n", "", $input['private_notes']);
        }

        $this->replace($input);
    }

    private function getCountryCode($country_code)
    {

        /** @var \Illuminate\Support\Collection<\App\Models\Country> */
        $countries = app('countries');

        $country = $countries->first(function ($item) use ($country_code) {
            return $item->iso_3166_2 == $country_code || $item->iso_3166_3 == $country_code;
        });

        return $country ? (string) $country->id : '';
    }

    private function getLanguageId($language_code)
    {

        /** @var \Illuminate\Support\Collection<\App\Models\Language> */
        $languages = app('languages');

        $language = $languages->first(function ($item) use ($language_code) {
            return $item->locale == $language_code;
        });

        return $language ? (string) $language->id : '';
    }

    /**
     * For the hosted platform, we restrict the feature settings.
     *
     * This method will trim the company settings object
     * down to the free plan setting properties which
     * are saveable
     *
     * @param  mixed $settings
     * @return array $settings
     */
    private function filterSaveableSettings($settings)
    {
        $account = $this->client->company->account;

        // Do not allow a user to force pdf variables on the client settings.
        unset($settings['pdf_variables']);


        if (isset($settings['email_signature']) && is_string($settings['email_signature'])) {
            $settings['email_signature'] = \App\Services\Pdf\Purify::clean($settings['email_signature'], true);
        }

        if (! $account->isFreeHostedClient()) {
            return $settings;
        }

        $settings = is_array($settings) ? (object) $settings : $settings;

        $saveable_casts = CompanySettings::$free_plan_casts;

        foreach ($settings as $key => $value) {
            if (! array_key_exists($key, $saveable_casts)) {
                unset($settings->{$key});
            }

            if ($key == 'default_task_rate') {
                $settings->default_task_rate = floatval($value);
            }
        }

        return (array) $settings;
    }
}
