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

class ClientProductTransformer extends EntityTransformer
{
    public function transform(array $line)
    {
        $data = [
            'invoice_id' => $line['invoice_id'],
            'number' => $line['number'],
            'date' => $line['date'],
            'line_hash' => $line['line_hash'],
            'line' => $line['line'],
        ];

        if ($this->serializer === self::API_SERIALIZER_JSON) {
            $data['id'] = $line['invoice_id'] . '-' . $line['line_hash'];
        }

        return $data;
    }
}
