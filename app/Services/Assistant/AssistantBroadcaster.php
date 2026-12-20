<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Events\Assistant\AssistantTurnUpdated;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tells the user's apps about a reply as it is written, on the user's
 * private channel: that it started, each part of its text, and that it
 * ended. The message's row is what counts; an app that missed a part, or has
 * no socket, fetches it.
 *
 * Each part says how many characters came before it, so an app knows when it
 * missed one, and is small enough for a socket server (they cap a message at
 * 10 KB).
 *
 * A broadcast that fails is dropped, and logged once with no content. After
 * one that takes `broadcast_slow_ms` nothing is broadcast for SLOW_SECONDS,
 * by any reply: each part would wait for a socket server that hangs. With no
 * socket server configured (the `log` or `null` broadcaster, the self-hosted
 * default) nothing is broadcast at all: the `log` one would write the
 * conversation to the log.
 */
class AssistantBroadcaster
{
    /** Characters in one part: 12 bytes each at most, as JSON. */
    private const PART = 600;

    /** Seconds a slow socket server is left alone. */
    private const SLOW_SECONDS = 60;

    private const SLOW_KEY = 'assistant:socket_slow';

    /** The characters already sent. */
    private int $offset = 0;

    private bool $failed = false;

    /** Whether to broadcast nothing (more); null until it is asked. */
    private ?bool $slow = null;

    /**
     * @param  string $message_id Hashed.
     * @param  int $attempt Which try at it: an app drops one of an earlier try.
     * @param  string|null $channel The user's own (channel()); null broadcasts nothing.
     */
    public function __construct(private string $message_id, private int $attempt, private ?string $channel)
    {
    }

    /**
     * The user's private channel, without its `private-` prefix, named for
     * the user's own account (`routes/channels.php` authorizes it against
     * `$user->account->key`), which is not the company's for a user invited
     * from another account.
     */
    public static function channel(User $user): string
    {
        return "user-{$user->account->key}-{$user->hashed_id}";
    }

    /**
     * Its job picked it up.
     */
    public function started(): void
    {
        $this->broadcast(['offset' => 0, 'text' => '', 'done' => false]);
    }

    /**
     * [$text] is the reply's so far: sends what is new of it.
     */
    public function text(string $text): void
    {
        foreach (mb_str_split(mb_substr($text, $this->offset), self::PART) as $part) {
            $this->broadcast(['offset' => $this->offset, 'text' => $part, 'done' => false]);
            $this->offset += mb_strlen($part);
        }
    }

    /**
     * It ended: the app fetches it.
     */
    public function done(string $status): void
    {
        $this->broadcast(['offset' => $this->offset, 'text' => '', 'done' => true, 'status' => $status]);
    }

    /**
     * @param  array<string, mixed> $message
     */
    private function broadcast(array $message): void
    {
        if ($this->channel === null || ! self::broadcasting() || ($this->slow ??= Cache::has(self::SLOW_KEY))) {
            return;
        }

        $started = microtime(true);

        try {
            event(new AssistantTurnUpdated($this->channel, ['message_id' => $this->message_id, 'attempt' => $this->attempt] + $message));
        } catch (\Throwable $e) {
            // The class only: a socket server's answer may echo the payload.
            if (! $this->failed) {
                $this->failed = true;
                Log::warning('assistant broadcast failed: '.get_class($e));
            }
        }

        if ((microtime(true) - $started) * 1000 >= (int) config('assistant.broadcast_slow_ms', 2000)) {
            $this->slow = true;
            Cache::put(self::SLOW_KEY, true, self::SLOW_SECONDS);
        }
    }

    /**
     * Whether a socket server is configured: not the `log` broadcaster (it
     * would write the conversation to the log) nor the `null` one.
     */
    public static function broadcasting(): bool
    {
        $driver = config('broadcasting.connections.'.config('broadcasting.default').'.driver');

        return is_string($driver) && ! in_array($driver, ['log', 'null'], true);
    }
}
