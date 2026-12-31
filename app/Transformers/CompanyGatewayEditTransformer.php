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

namespace App\Transformers;

use App\Models\CompanyGateway;

class CompanyGatewayEditTransformer extends CompanyGatewayTransformer
{
    public function transform(CompanyGateway $company_gateway): array
    {
        $data = parent::transform($company_gateway);
        $data['config'] = (string) $company_gateway->getConfigTransformed();

        return $data;
    }
}
