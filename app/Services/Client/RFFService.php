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

namespace App\Services\Client;

use App\Libraries\MultiDB;
use App\Models\ClientContact;
use App\Models\CompanyGateway;
use Illuminate\Support\Str;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Validator;

class RFFService
{
    private const COUNTRY_FIELDS = ['client_country_id', 'client_shipping_country_id'];

    private const MAPPINGS = [
        'client_name' => 'name',
        'client_website' => 'website',
        'client_phone' => 'phone',

        'client_address_line_1' => 'address1',
        'client_address_line_2' => 'address2',
        'client_city' => 'city',
        'client_state' => 'state',
        'client_postal_code' => 'postal_code',
        'client_country_id' => 'country_id',

        'client_shipping_address_line_1' => 'shipping_address1',
        'client_shipping_address_line_2' => 'shipping_address2',
        'client_shipping_city' => 'shipping_city',
        'client_shipping_state' => 'shipping_state',
        'client_shipping_postal_code' => 'shipping_postal_code',
        'client_shipping_country_id' => 'shipping_country_id',

        'client_custom_value1' => 'custom_value1',
        'client_custom_value2' => 'custom_value2',
        'client_custom_value3' => 'custom_value3',
        'client_custom_value4' => 'custom_value4',

        'contact_first_name' => 'first_name',
        'contact_last_name' => 'last_name',
        'contact_email' => 'email',
    ];

    public function __construct(
        public array $fields,
        public string $database,
        public string $company_gateway_id,
    ) {}

    /**
     * Build Laravel validation rules from gateway required-field definitions.
     *
     * Drivers emit key "validation" (historically also "validation_rules").
     * Rule strings may be comma- or pipe-delimited.
     *
     * @param  array<int, array{name: string, validation?: string|array, validation_rules?: string|array, filled?: mixed}>  $fields
     * @return array<string, array<int, string|ConditionalRules|In>>
     */
    public static function rulesForFields(array $fields, ?ClientContact $contact = null): array
    {
        $rules = [];

        foreach ($fields as $field) {
            if (array_key_exists('filled', $field)) {
                continue;
            }

            $raw = $field['validation'] ?? $field['validation_rules'] ?? 'required';

            $rules[$field['name']] = is_array($raw)
                ? $raw
                : preg_split('/[|,]/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

            if (in_array($field['name'], self::COUNTRY_FIELDS, true)) {
                $rules[$field['name']][] = Rule::in(app('countries')->pluck('id'));
            }

            if ($field['name'] === 'contact_email') {
                $rules['contact_email'][] = 'not_regex:/@example\.com$/i';
                $contact ??= auth()->guard('contact')->user();

                if ($contact) {
                    if (!in_array('email:rfc', $rules['contact_email'], true)) {
                        $rules['contact_email'][] = 'email:rfc';
                    }
                    $rules['contact_email'][] = $contact->uniqueEmailRule();
                }
            }
        }

        return $rules;
    }

    /**
     * True when existing contact/client data already satisfies the gateway field rules.
     *
     * @param  array<int, array{name: string, validation?: string|array, validation_rules?: string|array}>  $fields
     */
    public static function passesExistingValues(ClientContact $contact, array $fields): bool
    {
        if ($fields === []) {
            return true;
        }

        return Validator::make(
            self::valuesFor($contact, $fields),
            self::rulesForFields($fields, $contact)
        )->passes();
    }

    public function handleSubmit(array $data, ClientContact $contact, callable $callback, bool $return_errors = false): bool|array
    {
        MultiDB::setDb($this->database);

        $validator = Validator::make($data, self::rulesForFields($this->fields, $contact));

        if ($validator->fails()) {
            if ($return_errors) {
                return $validator->getMessageBag()->getMessages();
            }
            session()->flash('validation_errors', $validator->getMessageBag()->getMessages());

            return false;
        }

        $this->update($validator->validated(), $contact);
        $callback();

        return true;
    }

    private function update(array $data, ClientContact $contact): void
    {
        $client_data = [];
        $contact_data = [];

        foreach ($data as $field => $value) {
            if (Str::startsWith($field, 'client_')) {
                $client_data[self::MAPPINGS[$field]] = $value;
            } elseif (Str::startsWith($field, 'contact_')) {
                $contact_data[self::MAPPINGS[$field]] = $value;
            }
        }

        $contact->fill($contact_data)->push();
        $contact->client->fill($client_data)->push();

        /** @var \App\Models\CompanyGateway $cg */
        $cg = CompanyGateway::find(
            $this->company_gateway_id,
        );

        //@phpstan-ignore-next-line
        if ($cg && $cg->update_details) {
            $payment_gateway = $cg->driver($contact->client)->init();

            if (method_exists($payment_gateway, "updateCustomer")) {
                $payment_gateway->updateCustomer();
            }
        }
    }

    /** Let the buyer confirm country defaults before they count as saved details. */
    public static function formValuesFor(ClientContact $contact, array $fields): array
    {
        $data = self::valuesFor($contact, $fields);

        foreach (self::COUNTRY_FIELDS as $name) {
            if (array_key_exists($name, $data) && !app('countries')->contains('id', $data[$name])) {
                $data[$name] = $name === 'client_shipping_country_id' && app('countries')->contains('id', $contact->client->country_id)
                    ? $contact->client->country_id
                    : $contact->company->country()?->id;
            }
        }

        return $data;
    }

    /**
     * Hydrate current contact/client attributes into gateway field-name keys.
     *
     * @return array<string, mixed>
     */
    public static function valuesFor(ClientContact $contact, array $fields): array
    {
        $data = [];

        foreach ($fields as $field) {
            $name = $field['name'];
            $column = self::MAPPINGS[$name] ?? null;

            if ($column === null) {
                continue;
            }

            if (Str::startsWith($name, 'client_')) {
                $data[$name] = $contact->client->{$column};
            } elseif (Str::startsWith($name, 'contact_')) {
                $data[$name] = $contact->{$column}; // @phpstan-ignore-line
            }
        }

        return $data;
    }
}
