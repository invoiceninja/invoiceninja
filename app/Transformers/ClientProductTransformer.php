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

use App\Models\ClientProduct;
use App\Utils\Traits\MakesHash;

class ClientProductTransformer extends EntityTransformer
{
    use MakesHash;

    protected $serializer;

    protected array $defaultIncludes = [];

    protected array $availableIncludes = [];

    public function __construct($serializer = null)
    {
        $this->serializer = $serializer;
    }

    public function transform(ClientProduct $line)
    {
        return [
            'id' => $this->encodePrimaryKey($line->invoice_id) . '-' . $line->line_number,
            'invoice_id' => $this->encodePrimaryKey($line->invoice_id),
            'client_id' => $this->encodePrimaryKey($line->client_id),
            'user_id' => $this->encodePrimaryKey($line->user_id),
            'assigned_user_id' => $this->encodePrimaryKey($line->assigned_user_id),
            'line_number' => (int) $line->line_number,
            'invoice_number' => (string) $line->invoice_number,
            'invoice_date' => (string) $line->invoice_date,
            'invoice_status_id' => (string) $line->status_id,
            'product_key' => (string) $line->product_key,
            'notes' => (string) $line->notes,
            'cost' => (float) $line->cost,
            'quantity' => (float) $line->quantity,
            'discount' => (float) $line->discount,
            'is_amount_discount' => (bool) $line->is_amount_discount,
            'line_total' => (float) $line->line_total,
            'tax_name1' => (string) $line->tax_name1,
            'tax_rate1' => (float) $line->tax_rate1,
            'tax_name2' => (string) $line->tax_name2,
            'tax_rate2' => (float) $line->tax_rate2,
            'tax_name3' => (string) $line->tax_name3,
            'tax_rate3' => (float) $line->tax_rate3,
            'type_id' => (string) $line->type_id,
            'custom_value1' => (string) $line->custom_value1,
            'custom_value2' => (string) $line->custom_value2,
            'custom_value3' => (string) $line->custom_value3,
            'custom_value4' => (string) $line->custom_value4,
            'updated_at' => (int) $line->updated_at,
            'archived_at' => (int) $line->deleted_at,
            'created_at' => (int) $line->created_at,
            'is_deleted' => (bool) $line->is_deleted,
        ];
    }
}
