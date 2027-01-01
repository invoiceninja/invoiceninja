<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Import\Transformer\Csv;

use App\Import\ImportException;
use App\Import\Transformer\BaseTransformer;

/**
 * Class VendorTransformer.
 */
class VendorTransformer extends BaseTransformer
{
    /**
     * @param $vendor_data
     *
     * @return array|bool
     */
    public function transform($vendor_data)
    {
        $data = reset($vendor_data);

        if (! empty($data['vendor.name']) && $this->hasVendor($data['vendor.name'])) {
            throw new ImportException('Vendor already exists');
        }

        return [
            'company_id' => $this->company->id,
            'name' => $this->getString($data, 'vendor.name'),
            'phone' => $this->getString($data, 'vendor.phone'),
            'id_number' => $this->getString($data, 'vendor.id_number'),
            'vat_number' => $this->getString($data, 'vendor.vat_number'),
            'website' => $this->getString($data, 'vendor.website'),
            'currency_id' => $this->getCurrencyByCode(
                $data,
                'vendor.currency_id'
            ),
            'public_notes' => $this->getString($data, 'vendor.public_notes'),
            'private_notes' => $this->getString($data, 'vendor.private_notes'),
            'address1' => $this->getString($data, 'vendor.address1'),
            'address2' => $this->getString($data, 'vendor.address2'),
            'city' => $this->getString($data, 'vendor.city'),
            'state' => $this->getString($data, 'vendor.state'),
            'postal_code' => $this->getString($data, 'vendor.postal_code'),
            'custom_value1' => $this->getCustomFieldValue('vendor1', $this->getString($data, 'vendor.custom_value1')),
            'custom_value2' => $this->getCustomFieldValue('vendor2', $this->getString($data, 'vendor.custom_value2')),
            'custom_value3' => $this->getCustomFieldValue('vendor3', $this->getString($data, 'vendor.custom_value3')),
            'custom_value4' => $this->getCustomFieldValue('vendor4', $this->getString($data, 'vendor.custom_value4')),
            'language_id' => $this->getString($data, 'vendor.language_id'),
            'classification' => $this->getString($data, 'vendor.classification'),
            'is_tax_exempt' => $this->toBoolean($this->getString($data, 'vendor.is_tax_exempt')),
            'contacts' => array_map(
                fn ($data) => [
                    'first_name' => $this->getString(
                        $data,
                        'contact.first_name'
                    ),
                    'last_name' => $this->getString($data, 'contact.last_name'),
                    'email' => strlen($this->getString($data, 'contact.email')) > 1 ? $this->getString($data, 'contact.email') : $this->getString($data, 'vendor.email'),
                    'phone' => $this->getString($data, 'contact.phone'),
                    'custom_value1' => $this->getCustomFieldValue('vendor_contact1', $this->getString(
                        $data,
                        'contact.custom_value1'
                    )),
                    'custom_value2' => $this->getCustomFieldValue('vendor_contact2', $this->getString(
                        $data,
                        'contact.custom_value2'
                    )),
                    'custom_value3' => $this->getCustomFieldValue('vendor_contact3', $this->getString(
                        $data,
                        'contact.custom_value3'
                    )),
                    'custom_value4' => $this->getCustomFieldValue('vendor_contact4', $this->getString(
                        $data,
                        'contact.custom_value4'
                    )),
                ],
                array_values($vendor_data)
            ),
            'country_id' => isset($data['vendor.country_id'])
                ? $this->getCountryId($data['vendor.country_id'])
                : null,
        ];
    }
}
