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

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item added from the template gallery (invoiceninja.org).
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $user_id
 * @property string $item_id
 * @property int|null $version
 * @property string|null $set_id
 * @property string $kind design | template | email_style | portal_style
 * @property string $source gallery | pasted (unmoderated: never updated or counted)
 * @property string $name
 * @property int|null $design_id
 * @property string $settings_level company | group | client
 * @property int|null $group_settings_id
 * @property int|null $client_id
 * @property array|null $applied_settings setting => the value the import set
 * @property array|null $previous_values setting => the level's own value before (null: inherited)
 * @property string $content_hash
 * @property int|null $latest_version
 * @property string $status active | undone | restored
 * @property string|null $withdrawn_reason
 * @property \Carbon\Carbon|null $checked_at
 * @property \Carbon\Carbon|null $url_rule_removed_at
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read Design|null $design
 */
class GalleryImport extends BaseModel
{
    public const SOURCE_GALLERY = 'gallery';

    public const SOURCE_PASTED = 'pasted';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_UNDONE = 'undone';

    public const STATUS_RESTORED = 'restored';

    protected $guarded = ['id'];

    protected $casts = [
        'applied_settings' => 'array',
        'previous_values' => 'array',
        'checked_at' => 'datetime',
        'url_rule_removed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Design, $this>
     */
    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
