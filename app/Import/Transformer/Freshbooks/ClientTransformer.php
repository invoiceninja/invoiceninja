<?php

/**
 * Invoice Ninja (https://clientninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Import\Transformer\Freshbooks;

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

        /** A person has no organization */
        $name = $this->getString($data, 'Organization') ?: trim($this->getString($data, 'First Name').' '.$this->getString($data, 'Last Name'));

        if ($name && $this->hasClient($name)) {
            throw new ImportException('Client already exists');
        }

        $settings = ClientSettings::defaults();
        $settings->currency_id = $this->getCurrencyByCode($data, 'Currency');
        $address1 = data_get($data, 'Street', data_get($data, 'Address Line 1', ''));
        $address2 = data_get($data, 'Address Line 2', '');

        $client = [
            'company_id'     => $this->company->id,
            'name'           => $name,
            'phone'     => $this->getString($data, 'Phone'),
            'address1'       => $address1,
            'address2'       => $address2,
            'city'           => $this->getString($data, 'City'),
            'state'          => $this->getString($data, 'Province/State'),
            'postal_code'    => $this->getString($data, 'Postal Code'),
            'country_id'     => isset($data['Country']) ? $this->getCountryId($data['Country']) : null,
            'private_notes'   => $this->getString($data, 'Notes'),
            'credit_balance' => 0,
            'settings'       => (array) $settings,
            'client_hash'    => Str::random(40),
        ];

        $contacts = [];

        foreach ($client_data as $row) {
            $email = $this->getString($row, 'Email');

            if (empty($email)) {
                continue;
            }

            $contact = [
                'first_name'    => $this->getString($row, 'First Name'),
                'last_name'     => $this->getString($row, 'Last Name'),
                'email'         => $email,
                'phone'         => $this->getString($row, 'Phone'),
            ];

            $key = strtolower($email);

            if (!isset($contacts[$key]) || empty($contacts[$key]['first_name'])) {
                $contacts[$key] = $contact;
            }
        }

        $contacts = array_values($contacts);

        if (empty($contacts)) {
            $contacts[] = [
                'first_name'    => $this->getString($data, 'First Name'),
                'last_name'     => $this->getString($data, 'Last Name'),
                'email'         => $this->getString($data, 'Email'),
                'phone'         => $this->getString($data, 'Phone'),
            ];
        }

        $client['contacts'] = $contacts;

        return $client;
    }
}
