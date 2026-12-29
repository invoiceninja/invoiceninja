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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A user's conversation with the AI assistant in one company, deleted within
 * a day of its last message.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property string $tools_hash The tools it started with.
 * @property-read string $hashed_id
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at When it last had a message.
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\AssistantMessage> $messages
 */
class AssistantConversation extends Model
{
    use MakesHash;

    protected $guarded = ['id'];

    public function getHashedIdAttribute(): string
    {
        return $this->encodePrimaryKey($this->id);
    }

    public function messages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AssistantMessage::class)->orderBy('id');
    }

    public function scopeOwnedBy(Builder $query, CompanyUser $company_user): Builder
    {
        return $query->where('company_id', $company_user->company_id)
                     ->where('user_id', $company_user->user_id);
    }

    /**
     * Conversations with no message since this are over, and deleted hourly
     * (PruneAssistantConversations).
     */
    public static function cutoff(): Carbon
    {
        return now()->subHours((int) config('assistant.conversation_hours'));
    }
}
