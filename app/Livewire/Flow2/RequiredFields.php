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

namespace App\Livewire\Flow2;

use Livewire\Component;
use Livewire\Attributes\Locked;
use App\Libraries\MultiDB;
use App\Models\CompanyGateway;
use App\Services\Client\RFFService;
use App\Utils\Traits\WithSecureContext;

class RequiredFields extends Component
{
    use WithSecureContext;

    public ?CompanyGateway $company_gateway;

    public ?string $client_name;
    public ?string $contact_first_name;
    public ?string $contact_last_name;
    public ?string $contact_email;
    public ?string $client_phone;
    public ?string $client_address_line_1;
    public ?string $client_city;
    public ?string $client_state;
    public ?int $client_country_id;
    public ?string $client_postal_code;
    public ?string $client_shipping_address_line_1;
    public ?string $client_shipping_city;
    public ?string $client_shipping_state;
    public ?string $client_shipping_postal_code;
    public ?int $client_shipping_country_id;
    public ?string $client_custom_value1;
    public ?string $client_custom_value2;
    public ?string $client_custom_value3;
    public ?string $client_custom_value4;

    /** @var array<int, string> */
    #[Locked]
    public array $fields = [];

    public bool $is_loading = true;

    public array $errors = [];

    public $_key;

    public function mount(): void
    {
        $_context = $this->getContext($this->_key);

        MultiDB::setDB(
            $_context['db'],
        );

        $this->fields = $_context['fields'];

        $contact = auth()->guard('contact')->user();

        $this->company_gateway = CompanyGateway::withTrashed()
            ->find($_context['company_gateway_id']);

        $this->fill(RFFService::formValuesFor($contact, $this->fields));

        if (empty($_context['review_shipping']) && !$this->company_gateway->always_show_required_fields && RFFService::passesExistingValues($contact, $this->fields)) {
            $this->dispatch('required-fields');
        } else {
            $this->is_loading = false;
        }

    }

    public function handleSubmit(array $data)
    {
        $this->errors = [];
        $this->is_loading = true;

        $rff = new RFFService(
            fields: $this->fields,
            database: $this->getContext($this->_key)['db'],
            company_gateway_id: (string) $this->company_gateway->id,
        );

        $contact = auth()->guard('contact')->user();

        /** @var \App\Models\ClientContact $contact */
        $errors = $rff->handleSubmit($data, $contact, return_errors: true, callback: function () use ($contact) {
            $fresh_contact = $contact->fresh(['client.country']);

            $this->bulkSetContext($this->_key, [
                'contact' => $fresh_contact,
                'review_shipping' => false,
            ]);

            $this->dispatch('required-fields');
        });

        if (is_array($errors) && count($errors)) {
            $this->errors = $errors;
            $this->is_loading = false;
        }
    }

    public function render(): \Illuminate\Contracts\View\Factory|\Illuminate\View\View
    {
        return render('flow2.required-fields', [
            'contact' => $this->getContext($this->_key)['contact'],
        ]);
    }

    public function exception($e, $stopPropagation)
    {
        app('sentry')->captureException($e);
        nlog($e->getMessage());
        $stopPropagation();

    }
}
