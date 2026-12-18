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

namespace App\Livewire;

use App\Models\Invoice;
use Livewire\Component;
use App\Libraries\MultiDB;
use App\Models\ClientContact;
use App\Models\CompanyGateway;
use App\Services\Client\RFFService;
use App\Utils\Traits\MakesHash;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;

class RequiredClientInfo extends Component
{
    use MakesHash;

    /**
     * @var bool
     */
    public $show_terms = false;

    public $invoice_terms;

    /**
     * @var bool
     */
    public $terms_accepted = true;

    /**
     * @var array
     */
    #[Locked]
    public $fields = [];

    #[Locked]
    public $contact_id;

    /**
     * @var array
     */
    public $countries;

    public $client_name;
    public $contact_first_name;
    public $contact_last_name;
    public $contact_email;
    public $client_phone;
    public $client_address_line_1;
    public $client_city;
    public $client_state;
    public $client_country_id;
    public $client_postal_code;
    public $client_shipping_address_line_1;
    public $client_shipping_city;
    public $client_shipping_state;
    public $client_shipping_postal_code;
    public $client_shipping_country_id;
    public $client_custom_value1;
    public $client_custom_value2;
    public $client_custom_value3;
    public $client_custom_value4;

    public $show_form = false;

    public $company_id;

    #[Locked]
    public $company_gateway_id;

    public bool $form_only = false;

    #[Locked]
    public $db;

    public bool $is_subscription = false;

    public bool $use_shipping_defaults = false;

    public function mount()
    {
        MultiDB::setDb($this->db);

        $contact = $this->loadContact();
        $company_gateway = CompanyGateway::withTrashed()->with('company')->find($this->company_gateway_id);
        $company = $company_gateway->company;

        $this->use_shipping_defaults = !$this->is_subscription && $company_gateway->isPayPal();
        $this->fill(RFFService::formValuesFor($contact, $this->fields));

        if ($company->settings->show_accept_invoice_terms && request()->query('hash')) {
            $this->show_terms = true;
            $this->terms_accepted = false;
            $this->show_form = true;

            $hash = Cache::get(request()->input('hash'));

            /** @var \App\Models\Invoice $invoice */
            $invoice = Invoice::withTrashed()->find($this->decodePrimaryKey($hash['invoice_id']));

            $this->invoice_terms = $invoice->terms;
        }

        $check_existing = !$company_gateway->always_show_required_fields || $this->is_subscription;
        $fields_pass = $this->fields === [] || ($check_existing && RFFService::passesExistingValues($contact, $this->fields));

        if ($fields_pass) {
            $this->dispatchPassedRequiredFieldsCheck($contact);
        }

        if (!$fields_pass || $company_gateway->always_show_required_fields || $this->is_subscription) {
            $this->show_form = true;
        }
    }

    private function loadContact(): ClientContact
    {
        return ClientContact::withTrashed()->with(['client' => function ($query) {
            $query->without('gateway_tokens', 'documents', 'contacts.company', 'contacts');
        }])->findOrFail($this->contact_id);
    }

    public function toggleTermsAccepted()
    {
        $this->terms_accepted = !$this->terms_accepted;
    }

    public function handleSubmit(array $data): bool
    {
        MultiDB::setDb($this->db);

        $contact = $this->loadContact();
        $rff = new RFFService($this->fields, $this->db, (string) $this->company_gateway_id);

        return $rff->handleSubmit($data, $contact, function () use ($contact) {
            $this->dispatchPassedRequiredFieldsCheck($contact);
        });
    }

    private function dispatchPassedRequiredFieldsCheck(ClientContact $contact): void
    {
        $contact->load('client.country');

        $this->dispatch(
            'passed-required-fields-check',
            client_postal_code: (string) $contact->client->postal_code,
            billingAddress: [
                'line1' => (string) $contact->client->address1,
                'line2' => (string) $contact->client->address2,
                'city' => (string) $contact->client->city,
                'state' => (string) $contact->client->state,
                'postal_code' => (string) $contact->client->postal_code,
                'country' => (string) ($contact->client->country->iso_3166_2 ?? $contact->company->country()?->iso_3166_2),
            ],
        );
    }

    public function render()
    {
        return render('components.livewire.required-client-info');
    }
}
