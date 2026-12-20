<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Models;

use App\Jobs\Assistant\StreamAssistantTurn;
use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * One exchange with the AI assistant: what the user (or the app, answering
 * the model's lookups) sent, and the model's reply.
 *
 * `in_progress` is 1 from when it is queued until it ends, and unique with
 * the company and the user, so a user has one at a time. Whatever ends it
 * (its job, the user's stop, running overdue) does so in one update that
 * only applies while it is in progress, and to the attempt it knows of.
 *
 * @property int $id
 * @property int $assistant_conversation_id
 * @property int $company_id
 * @property int $user_id
 * @property string $idempotency_key
 * @property string $status
 * @property int|null $in_progress
 * @property int $attempt
 * @property string $input The user's content blocks, as JSON text.
 * @property string|null $output The model's content blocks, as JSON text; the text so far while it runs.
 * @property string|null $stop_reason
 * @property string|null $error_type
 * @property int|null $retry_after
 * @property int $tokens The estimate of its input and output.
 * @property-read string $hashed_id
 * @property \Carbon\Carbon|null $queued_at
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read \App\Models\AssistantConversation|null $conversation
 */
class AssistantMessage extends Model
{
    use MakesHash;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    /** By the user, or at the time limit: the text shown so far is kept. */
    public const STOPPED = 'stopped';

    public const FAILED = 'failed';

    /** The model declined it. */
    public const REFUSED = 'refused';

    protected $guarded = ['id'];

    protected $casts = [
        'input' => 'encrypted',
        'output' => 'encrypted',
        'queued_at' => 'datetime',
    ];

    public function getHashedIdAttribute(): string
    {
        return $this->encodePrimaryKey($this->id);
    }

    public function conversation(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }

    public function scopeOwnedBy(Builder $query, CompanyUser $company_user): Builder
    {
        return $query->where('company_id', $company_user->company_id)
                     ->where('user_id', $company_user->user_id);
    }

    /**
     * Whether it waited for a worker, or ran, longer than it may: its job
     * was lost or killed.
     */
    public function isOverdue(): bool
    {
        if ($this->in_progress === null) {
            return false;
        }

        $seconds = $this->status === self::QUEUED
            ? StreamAssistantTurn::queueWaitSeconds()
            : (int) config('assistant.stream_seconds') + 30;

        return $this->queued_at->lt(now()->subSeconds($seconds));
    }

    /**
     * Takes attempt [$attempt] of message [$id] for the job that runs it.
     *
     * @return bool Whether this call took it: a job delivered twice runs once.
     */
    public static function claim(int $id, int $attempt): bool
    {
        return self::query()
            ->where('id', $id)
            ->where('attempt', $attempt)
            ->where('status', self::QUEUED)
            ->update(['status' => self::RUNNING]) === 1;
    }

    /**
     * Saves the reply's text so far.
     *
     * @return bool False once it no longer runs. (Encrypted anew each time, so an update always changes the row.)
     */
    public static function saveText(int $id, int $attempt, string $output): bool
    {
        return self::running($id, $attempt)->update(['output' => Crypt::encryptString($output)]) === 1;
    }

    public static function isRunning(int $id, int $attempt): bool
    {
        return self::running($id, $attempt)->exists();
    }

    /**
     * Ends attempt [$attempt] of message [$id], if it is in progress.
     *
     * @param  array<string, mixed> $values Columns to set with it.
     * @return bool Whether this call ended it.
     */
    public static function end(int $id, int $attempt, string $status, array $values = []): bool
    {
        if (isset($values['output'])) {
            $values['output'] = Crypt::encryptString($values['output']);
        }

        return self::query()
            ->where('id', $id)
            ->where('attempt', $attempt)
            ->where('in_progress', 1)
            ->update(['status' => $status, 'in_progress' => null] + $values) === 1;
    }

    private static function running(int $id, int $attempt): Builder
    {
        return self::query()->where('id', $id)->where('attempt', $attempt)->where('status', self::RUNNING);
    }
}
