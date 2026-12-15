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

namespace App\Import\Transformer\Invoicely;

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
     * @param $data
     *
     * @return array|bool
     */
    public function transform($data)
    {
        if (isset($data['Client Name']) && $this->hasClient($data['Client Name'])) {
            throw new ImportException('Client already exists');
        }

        $settings = ClientSettings::defaults();
        $settings->currency_id = $this->company->settings->currency_id;

        $transformed = [
            'company_id'     => $this->company->id,
            'name'           => $this->getString($data, 'Client Name'),
            'phone'     => $this->getString($data, 'Phone'),
            'country_id'     => isset($data['Country']) ? $this->getCountryIdBy2($data['Country']) : null,
            'credit_balance' => 0,
            'client_hash'    => Str::random(40),
            'contacts'       => [
                [
                    'email'         => $this->getString($data, 'Email'),
                    'phone'         => $this->getString($data, 'Phone'),
                ],
            ],
            'settings' => (array) $settings,
        ];

        return $transformed;
    }
}
