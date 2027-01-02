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

namespace App\Import\Transformer\Xero;

use App\DataMapper\ClientSettings;
use App\Import\ImportException;
use App\Import\Transformer\BaseTransformer;
use Illuminate\Support\Str;

/**
 * Class ClientTransformer.
 */
class ClientTransformer extends BaseTransformer
{
    /**
     * @param $client_data
     *
     * @return array|bool
     */
    public function transform($client_data)
    {
        $data = reset($client_data);

        if (empty($data['ContactName'])) {
            throw new ImportException('No ContactName');
        }

        if ($this->hasClient($data['ContactName'])) {
            throw new ImportException('Client already exists');
        }

        $settings = ClientSettings::defaults();
        $settings->currency_id = (string) $this->getCurrencyByCode($data, 'Currency');

        $client = [
            'company_id' => $this->company->id,
            'name' => $this->getString($data, 'ContactName'),
            'id_number' => $this->getString($data, 'AccountNumber'),
            'vat_number' => $this->getString($data, 'TaxNumber'),
            'phone' => $this->getString($data, 'PhoneNumber'),
            'website' => $this->getString($data, 'Website'),
            'address1' => $this->getString($data, 'POAddressLine1'),
            'address2' => $this->getAddress2($data, 'PO'),
            'city' => $this->getString($data, 'POCity'),
            'state' => $this->getString($data, 'PORegion'),
            'postal_code' => $this->getString($data, 'POPostalCode') ?: $this->getString($data, 'POZipCode'),
            'country_id' => $this->getCountryId($data['POCountry'] ?? '') ?? $this->company->settings->country_id,
            'shipping_address1' => $this->getString($data, 'SAAddressLine1'),
            'shipping_address2' => $this->getAddress2($data, 'SA'),
            'shipping_city' => $this->getString($data, 'SACity'),
            'shipping_state' => $this->getString($data, 'SARegion'),
            'shipping_postal_code' => $this->getString($data, 'SAPostalCode') ?: $this->getString($data, 'SAZipCode'),
            'shipping_country_id' => $this->getCountryId($data['SACountry'] ?? ''),
            'credit_balance' => 0,
            'settings' => $settings,
            'client_hash' => Str::random(40),
        ];

        $contacts = [];

        foreach ($client_data as $row) {
            $contacts[] = [
                'first_name' => $this->getString($row, 'FirstName'),
                'last_name' => $this->getString($row, 'LastName'),
                'email' => $this->getString($row, 'EmailAddress'),
                'phone' => $this->getString($row, 'MobileNumber'),
            ];

            /** Xero holds up to five more people for a contact */
            for ($i = 1; $i <= 5; $i++) {
                $contacts[] = [
                    'first_name' => $this->getString($row, "Person{$i}FirstName"),
                    'last_name' => $this->getString($row, "Person{$i}LastName"),
                    'email' => $this->getString($row, "Person{$i}Email"),
                    'phone' => '',
                ];
            }
        }

        /** A client can not have the same email twice, keep the one with a name */
        $contacts = collect($contacts)
            ->filter(fn ($contact) => implode('', $contact) !== '')
            ->sortBy(fn ($contact) => $contact['first_name'] === '')
            ->unique(fn ($contact) => strtolower($contact['email']) ?: $contact)
            ->sortKeys()
            ->values()
            ->all();

        $client['contacts'] = $contacts ?: [['first_name' => '', 'last_name' => '', 'email' => '', 'phone' => '']];

        return $client;
    }

    /** Xero has four address lines */
    private function getAddress2(array $data, string $prefix): string
    {
        return implode(', ', array_filter([
            $this->getString($data, "{$prefix}AddressLine2"),
            $this->getString($data, "{$prefix}AddressLine3"),
            $this->getString($data, "{$prefix}AddressLine4"),
        ]));
    }
}
