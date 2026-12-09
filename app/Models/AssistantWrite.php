<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Models;

use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Model;

/**
 * A change a user approved in the AI assistant: which tool, on which
 * records, and how it ended. Logged when the user taps, before the change
 * runs, so support can trace it; no record contents are kept.
 *
 * @property int $id
 * @property int $account_id
 * @property int $company_id
 * @property int $user_id
 * @property int|null $token_id
 * @property string $tool
 * @property array $ids
 * @property string $tool_use_id
 * @property string $args_hash
 * @property string|null $client_version
 * @property string|null $client_platform
 * @property string $status pending, done, partial, failed or unknown
 * @property array|null $executed_ids
 * @property array|null $skipped_ids
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 */
class AssistantWrite extends Model
{
    use MakesHash;

    public const STATUSES = ['done', 'partial', 'failed', 'unknown'];

    protected $guarded = ['id'];

    protected $casts = [
        'ids' => 'array',
        'executed_ids' => 'array',
        'skipped_ids' => 'array',
    ];

    public function getHashedIdAttribute(): string
    {
        return $this->encodePrimaryKey($this->id);
    }
}
