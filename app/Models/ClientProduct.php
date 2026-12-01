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

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Read only model representing a single product line on an invoice.
 *
 * Rows are not stored, they are projected from invoices.line_items with JSON_TABLE
 * so the regular Filters / listResponse() pagination can be reused unchanged.
 *
 * @property string $id
 * @property int $invoice_id
 * @property int $line_number
 * @property int $company_id
 * @property int $client_id
 * @property int $user_id
 * @property int|null $assigned_user_id
 * @property string|null $invoice_number
 * @property string|null $invoice_date
 * @property int $status_id
 * @property bool $is_deleted
 * @property string $product_key
 * @property string|null $notes
 * @property float|null $cost
 * @property float|null $quantity
 * @property float|null $discount
 * @property bool|null $is_amount_discount
 * @property float|null $line_total
 * @property string|null $tax_name1
 * @property float|null $tax_rate1
 * @property string|null $tax_name2
 * @property float|null $tax_rate2
 * @property string|null $tax_name3
 * @property float|null $tax_rate3
 * @property string|null $type_id
 * @property int|null $deleted_at
 * @property int|null $created_at
 * @property int|null $updated_at
 */
class ClientProduct extends BaseModel
{
    use Filterable;
    use SoftDeletes;

    public const TABLE = 'client_products';

    protected $table = self::TABLE;

    protected $primaryKey = 'id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $appends = [];

    protected $guarded = ['*'];

    /**
     * Builds the query of product lines for a client.
     *
     * @param Client $client
     * @return Builder<ClientProduct>
     */
    public static function forClient(Client $client): Builder
    {
        $lines = DB::table('invoices')
            ->crossJoin(DB::raw("JSON_TABLE(invoices.line_items, '$[*]' COLUMNS (
                line_number FOR ORDINALITY,
                product_key VARCHAR(255) PATH '$.product_key',
                notes TEXT PATH '$.notes',
                cost DECIMAL(20,6) PATH '$.cost',
                quantity DECIMAL(20,6) PATH '$.quantity',
                discount DECIMAL(20,6) PATH '$.discount',
                is_amount_discount TINYINT(1) PATH '$.is_amount_discount',
                line_total DECIMAL(20,6) PATH '$.line_total',
                tax_name1 VARCHAR(255) PATH '$.tax_name1',
                tax_rate1 DECIMAL(20,6) PATH '$.tax_rate1',
                tax_name2 VARCHAR(255) PATH '$.tax_name2',
                tax_rate2 DECIMAL(20,6) PATH '$.tax_rate2',
                tax_name3 VARCHAR(255) PATH '$.tax_name3',
                tax_rate3 DECIMAL(20,6) PATH '$.tax_rate3',
                type_id VARCHAR(20) PATH '$.type_id',
                custom_value1 TEXT PATH '$.custom_value1',
                custom_value2 TEXT PATH '$.custom_value2',
                custom_value3 TEXT PATH '$.custom_value3',
                custom_value4 TEXT PATH '$.custom_value4'
            )) AS jt"))
            ->where('invoices.company_id', $client->company_id)
            ->where('invoices.client_id', $client->id)
            ->whereNotNull('jt.product_key')
            ->where('jt.product_key', '!=', '')
            ->selectRaw("CONCAT(invoices.id, '-', jt.line_number) AS id")
            ->addSelect([
                'invoices.id as invoice_id',
                'jt.line_number',
                'invoices.company_id',
                'invoices.client_id',
                'invoices.user_id',
                'invoices.assigned_user_id',
                'invoices.number as invoice_number',
                'invoices.date as invoice_date',
                'invoices.status_id',
                'invoices.due_date',
                'invoices.partial_due_date',
                'invoices.is_deleted',
                'invoices.deleted_at',
                'invoices.created_at',
                'invoices.updated_at',
                'jt.product_key',
                'jt.notes',
                'jt.cost',
                'jt.quantity',
                'jt.discount',
                'jt.is_amount_discount',
                'jt.line_total',
                'jt.tax_name1',
                'jt.tax_rate1',
                'jt.tax_name2',
                'jt.tax_rate2',
                'jt.tax_name3',
                'jt.tax_rate3',
                'jt.type_id',
                'jt.custom_value1',
                'jt.custom_value2',
                'jt.custom_value3',
                'jt.custom_value4',
            ]);

        return (new static())->newQuery()->fromSub($lines, self::TABLE);
    }
}
