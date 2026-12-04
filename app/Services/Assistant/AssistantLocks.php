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
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The locks a running turn holds: one turn per user and company (a newer
 * turn from the same install replaces an older one), a few per account, and
 * a share of the assistant's queue workers.
 *
 * The request that admits a turn takes them; the queued job that runs it
 * takes them over by their owner tokens (restore()), beats them, and
 * releases them when the turn ends.
 *
 * Each lock carries a heartbeat its turn refreshes every few seconds
 * (beat()). A lock whose heartbeat stopped belongs to a worker that died
 * mid-turn (a deploy, an OOM kill) or a job that never ran, and never ran
 * its `finally`: it is taken back instead of holding the slot for the
 * lock's whole life.
 */
class AssistantLocks
{
    /**
     * Seconds a lock's heartbeat lasts without a refresh; a lock whose
     * heartbeat lapsed is taken back. The first one, from the admission,
     * lasts the wait for a queue worker too (admittedBeatSeconds(): the job
     * beats as it starts). A running turn beats every BEAT_EVERY_SECONDS, but a beat
     * can be held up by one slow broadcast or cache call (a stalled socket
     * server, up to 60 s): 5 + 60 = 65 s between two beats at worst, so the
     * heartbeat outlasts it by 25 s and its lock is never taken from under
     * it. The turn's reservation lives longer still, as it is refreshed less
     * often (AssistantMeter::RESERVATION_SECONDS).
     */
    public const BEAT_SECONDS = 90;

    /** Seconds between two heartbeats of a running turn's locks. */
    public const BEAT_EVERY_SECONDS = 5;

    /**
     * Takes the locks for a turn of [$company_user]. When the user's own is
     * held by a turn of the same install ([$session]), that turn is asked to
     * stop (it ends `replaced`) and its lock is waited for.
     *
     * @return array<string, Lock>|string The locks, keyed by name; or which was held (user, account, server).
     */
    public static function acquire(CompanyUser $company_user, string $session): array|string
    {
        $seconds = self::seconds();
        $user_key = self::userKey($company_user);
        $user_lock = self::take($user_key, $seconds);

        if (! $user_lock) {
            // The same install asking again: the app restarted, or the user
            // sent a new message. Ask the old turn to stop and take over.
            if ($session === '' || Cache::get("{$user_key}:session") !== $session) {
                return 'user';
            }

            // The request stands even when the takeover fails below: the
            // install has moved on from the old turn, so a job that has not
            // started yet ends it `replaced` when it does, never sent and
            // never billed, and frees the slot for the install's retry.
            $running = Cache::get("{$user_key}:turn");

            if (is_string($running)) {
                AssistantTurn::cancel($running, 'replaced');
            }

            $user_lock = Cache::lock($user_key, $seconds);

            try {
                $user_lock->block(8);
            } catch (LockTimeoutException $e) {
                return 'user';
            }

            Cache::put("{$user_key}:beat", time(), self::admittedBeatSeconds());
        }

        Cache::put("{$user_key}:session", $session, $seconds);

        $account_lock = self::firstFree("assistant:account:{$company_user->account->key}", (int) config('assistant.max_streams_per_account'), $seconds);

        if (! $account_lock) {
            self::release([$user_key => $user_lock]);

            return 'account';
        }

        // Across every server: max_streams is the number of turns the
        // assistant's queue workers run at once.
        $server_lock = self::firstFree('assistant:streams', (int) config('assistant.max_streams'), $seconds);

        if (! $server_lock) {
            self::release([$user_key => $user_lock] + $account_lock);

            return 'server';
        }

        return [$user_key => $user_lock] + $account_lock + $server_lock;
    }

    /**
     * The owner token of each lock, keyed by name, to hand to restore().
     *
     * @param  array<string, Lock> $locks
     * @return array<string, string>
     */
    public static function owners(array $locks): array
    {
        return array_map(fn (Lock $lock) => (string) $lock->owner(), $locks);
    }

    /**
     * The locks another process took, by their owner tokens (owners()).
     *
     * @param  array<string, string> $owners
     * @return array<string, Lock>
     */
    public static function restore(array $owners): array
    {
        $locks = [];

        foreach ($owners as $name => $owner) {
            $locks[$name] = Cache::restoreLock($name, $owner);
        }

        return $locks;
    }

    /**
     * Refreshes the locks' heartbeats.
     *
     * @param  array<string, Lock> $locks
     */
    public static function beat(array $locks): void
    {
        foreach ($locks as $name => $lock) {
            // A lock taken back from this turn (it stalled past the
            // heartbeat) is another's now: never beat for it.
            if (self::owns($lock)) {
                Cache::put("{$name}:beat", time(), self::BEAT_SECONDS);
            }
        }
    }

    /**
     * Releases the locks in the reverse of the order they were taken
     * (server, account, user): a same-session takeover waits only on the
     * user lock, so by the time it has that the old turn's account and
     * server slots are free too, and it is not refused for them.
     *
     * @param  array<string, Lock> $locks
     */
    public static function release(array $locks): void
    {
        foreach (array_reverse($locks, true) as $name => $lock) {
            try {
                // Only an owner clears the heartbeat, and before letting go:
                // a waiting request can take the lock the moment it is free
                // and write its own beat, which a later forget would erase.
                // A lock taken over (or emptied by a cache:clear) may beat
                // for another turn now, so it is left alone.
                if (self::owns($lock)) {
                    Cache::forget("{$name}:beat");
                }
                $lock->release();
            } catch (\Throwable $e) {
                // It expires on its own.
            }
        }
    }

    /**
     * Keyed by the company key: numeric ids repeat across hosted databases,
     * and a user id is unique within a company.
     */
    public static function userKey(CompanyUser $company_user): string
    {
        return "assistant:user:{$company_user->company->company_key}:{$company_user->user_id}";
    }

    /**
     * A lock's whole life: the turn's deadline counts from its admission
     * (StreamAssistantTurn), and its job ends within it.
     */
    public static function seconds(): int
    {
        return (int) config('assistant.stream_seconds') + 30;
    }

    /**
     * The first heartbeat's life, from the admission until the job's first
     * beat: BEAT_SECONDS, or the wait for a worker and half a minute if that
     * is longer (a self-hosted cron worker), so a turn still in the queue is
     * never taken for one whose worker died.
     */
    public static function admittedBeatSeconds(): int
    {
        return max(self::BEAT_SECONDS, StreamAssistantTurn::queueWaitSeconds() + 30);
    }

    /**
     * Takes [$name], or a lock on it whose heartbeat stopped.
     */
    private static function take(string $name, int $seconds): ?Lock
    {
        $lock = Cache::lock($name, $seconds);

        if (! $lock->get()) {
            if (Cache::has("{$name}:beat")) {
                return null;
            }

            // Its holder died without releasing it. One request takes it
            // back at a time, and checks again once it may: two that both
            // saw no heartbeat must not each release the other's fresh lock.
            if (! Cache::add("{$name}:steal", 1, 5)) {
                return null;
            }

            try {
                // Another request may have taken it and beaten since.
                // @phpstan-ignore if.alwaysFalse (the cache changes between the two reads)
                if (Cache::has("{$name}:beat")) {
                    return null;
                }

                Cache::lock($name)->forceRelease();
                $lock = Cache::lock($name, $seconds);

                if (! $lock->get()) {
                    return null;
                }
            } finally {
                Cache::forget("{$name}:steal");
            }
        }

        Cache::put("{$name}:beat", time(), self::admittedBeatSeconds());

        return $lock;
    }

    /**
     * @return array<string, Lock>|null
     */
    private static function firstFree(string $prefix, int $slots, int $seconds): ?array
    {
        for ($slot = 0; $slot < $slots; $slot++) {
            $name = "{$prefix}:{$slot}";

            if ($lock = self::take($name, $seconds)) {
                return [$name => $lock];
            }
        }

        return null;
    }

    /**
     * Whether this process holds [$lock] (a restored lock carries its
     * owner's token, so the job that took it over does). Every lock the
     * framework's cache stores hand out can tell; one that can not is taken
     * for held.
     */
    private static function owns(Lock $lock): bool
    {
        return ! $lock instanceof \Illuminate\Cache\Lock || $lock->isOwnedByCurrentProcess();
    }
}
