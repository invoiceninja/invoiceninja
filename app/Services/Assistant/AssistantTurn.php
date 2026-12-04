<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Jobs\Assistant\StreamAssistantTurn;
use App\Models\CompanyUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One turn's store in the cache: the source of truth for its messages, which
 * the socket only carries as they are made.
 *
 * - `assistant:turn:{id}`: its owner (account key, user and company id), the
 *   last message's `seq`, and whether the turn is done;
 * - `assistant:turn:{id}:m:{seq}`: each message (AssistantTurnStream), with
 *   its real events — an overflow message's too;
 * - `assistant:turn:{id}:cancel`: why it must stop (cancelled, replaced);
 * - `assistant:turn:{id}:body`: the upstream request until the job takes
 *   it, so no conversation rides in the queue payload (nor a failed job's
 *   row).
 *
 * Every entry lives `turn_cache_seconds`, the turn's entry refreshed on each
 * message.
 */
class AssistantTurn
{
    /** A turn id: a v4 UUID. */
    private const ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /**
     * Starts a turn for [$company_user], holding [$body] for its job.
     *
     * @return string The turn id.
     */
    public static function create(CompanyUser $company_user, string $body): string
    {
        $id = (string) Str::uuid();

        Cache::put(self::key($id), self::owner($company_user) + ['seq' => 0, 'done' => false], self::seconds());
        // Long enough for the job's wait, never as long as the messages.
        Cache::put(self::key($id).':body', $body, StreamAssistantTurn::QUEUE_WAIT_SECONDS + 60);

        return $id;
    }

    /**
     * The upstream request of turn [$id], once: null when it was taken, or
     * the cache lost it.
     */
    public static function takeBody(string $id): ?string
    {
        $body = Cache::pull(self::key($id).':body');

        return is_string($body) ? $body : null;
    }

    /**
     * Drops what was stored for turn [$id] (a turn whose job was never
     * queued).
     */
    public static function forget(string $id): void
    {
        Cache::forget(self::key($id));
        Cache::forget(self::key($id).':body');
    }

    /**
     * Turn [$id]'s entry, when it belongs to [$company_user]; null when it is
     * another user's or company's, expired, or no turn at all.
     *
     * @return array{account_key: string, user_id: int, company_id: int, seq: int, done: bool}|null
     */
    public static function find(string $id, CompanyUser $company_user): ?array
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }

        $turn = Cache::get(self::key($id));

        if (! is_array($turn)) {
            return null;
        }

        $owner = self::owner($company_user);

        foreach ($owner as $field => $value) {
            if (($turn[$field] ?? null) !== $value) {
                return null;
            }
        }

        return $turn;
    }

    /**
     * Turn [$id]'s messages after [$after], in order.
     *
     * @param  array{seq: int} $turn Its entry (find()).
     * @return array<int, array<string, mixed>>
     */
    public static function messages(string $id, array $turn, int $after): array
    {
        $after = max(0, $after);
        $last = (int) $turn['seq'];

        if ($after >= $last) {
            return [];
        }

        $keys = array_map(fn (int $seq) => self::messageKey($id, $seq), range($after + 1, $last));

        return array_values(array_filter(Cache::many($keys), 'is_array'));
    }

    /**
     * Asks turn [$id] to stop, for [$reason] (cancelled, replaced). The first
     * reason stands.
     *
     * @return bool Whether this call set it.
     */
    public static function cancel(string $id, string $reason): bool
    {
        return Cache::add(self::key($id).':cancel', $reason, self::seconds());
    }

    /**
     * Takes back a request to stop (a replacement that never came).
     */
    public static function uncancel(string $id): void
    {
        Cache::forget(self::key($id).':cancel');
    }

    /**
     * Why turn [$id] must stop, or null.
     */
    public static function cancelReason(string $id): ?string
    {
        $reason = Cache::get(self::key($id).':cancel');

        return is_string($reason) ? $reason : null;
    }

    public static function key(string $id): string
    {
        return "assistant:turn:{$id}";
    }

    public static function messageKey(string $id, int $seq): string
    {
        return "assistant:turn:{$id}:m:{$seq}";
    }

    public static function seconds(): int
    {
        return (int) config('assistant.turn_cache_seconds');
    }

    /**
     * Who a turn belongs to. The account key keeps numeric ids, which repeat
     * across hosted databases, apart.
     *
     * @return array{account_key: string, user_id: int, company_id: int}
     */
    public static function owner(CompanyUser $company_user): array
    {
        return [
            'account_key' => (string) $company_user->account->key,
            'user_id' => (int) $company_user->user_id,
            'company_id' => (int) $company_user->company_id,
        ];
    }
}
