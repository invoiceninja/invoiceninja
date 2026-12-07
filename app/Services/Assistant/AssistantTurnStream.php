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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Writes a turn's upstream events as numbered messages: each is stored in
 * the turn's cache entry (AssistantTurn), then broadcast on the user's
 * private channel.
 *
 * Events are batched: a batch goes out every `flush_ms` (the caller's
 * tick()), or sooner when one more event would take its JSON past
 * `message_max_bytes` — socket servers cap a message at 10 KB. An event too
 * big for any message is not split: its message is stored whole and
 * broadcast as an `overflow` marker with no events, which the client
 * fetches. Past `turn_cache_max_bytes` stored, nothing more is stored (the
 * caller ends the turn, full()). A turn that is sent upstream starts with
 * an empty message (start()); the last message is `done`, with the turn's
 * outcome.
 *
 * A broadcast that fails is dropped (the cache is the source of truth) and
 * logged once per turn, with no content. After one that takes
 * `broadcast_slow_ms` nothing is broadcast for SLOW_SECONDS, by any turn:
 * each message would wait for a socket server that hangs, and the client
 * polls what it does not hear. With no socket server configured (the `log`
 * or `null` broadcaster, the self-hosted default) nothing is broadcast at
 * all — the `log` one would write the conversation to the log — and the
 * client polls the turn.
 */
class AssistantTurnStream
{
    /** Seconds a slow socket server is left alone. */
    private const SLOW_SECONDS = 60;

    private const SLOW_KEY = 'assistant:socket_slow';

    /** @var array<int, array{event: string, data: string}> */
    private array $buffer = [];

    private float $flushed_at = 0.0;

    private int $stored_bytes = 0;

    private bool $full = false;

    private bool $done = false;

    private bool $broadcast_failed = false;

    /** Whether this turn broadcasts nothing (more); null until it is asked. */
    private ?bool $broadcast_slow = null;

    /**
     * @param  string $turn_id
     * @param  array{account_key: string, user_id: int, company_id: int} $owner The turn's owner (AssistantTurn::owner()).
     * @param  string|null $channel The user's own channel (AssistantTurn::channel()); null broadcasts nothing.
     * @param  int $seq The last message's seq (0 for a new turn).
     */
    public function __construct(
        private string $turn_id,
        private array $owner,
        private ?string $channel,
        private int $seq = 0,
    ) {
    }

    /**
     * Sends the turn's first message, with no events: its job picked it up.
     * A client that heard it waits on the socket for the reply rather than
     * polling for it. Only before anything else was sent.
     */
    public function start(): void
    {
        if ($this->seq === 0 && ! $this->done) {
            $this->send([]);
        }
    }

    /**
     * Adds one upstream event to the batch.
     *
     * @param  string $event Its name.
     * @param  string $data Its data text, as the upstream sent it.
     */
    public function push(string $event, string $data): void
    {
        if ($this->full || $this->done) {
            return;
        }

        $item = ['event' => $event, 'data' => $data];

        if ($this->buffer !== [] && self::bytes($this->message([...$this->buffer, $item])) > self::maxBytes()) {
            $this->flush();
        }

        if ($this->buffer === [] && self::bytes($this->message([$item])) > self::maxBytes()) {
            $this->send([$item], overflow: true);

            return;
        }

        $this->buffer[] = $item;
    }

    /**
     * Sends the batch once `flush_ms` have passed since the last message.
     */
    public function tick(): void
    {
        if ($this->buffer !== [] && (microtime(true) - $this->flushed_at) * 1000 >= (int) config('assistant.flush_ms')) {
            $this->flush();
        }
    }

    /**
     * Sends the batch now.
     */
    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $events = $this->buffer;
        $this->buffer = [];
        $this->send($events);
    }

    /**
     * Sends the last message: what is left of the batch, `done`, and the
     * turn's outcome. Never throws; a second call does nothing.
     *
     * @param  string $status completed, refused, failed, cancelled or replaced.
     * @param  string|null $error_type
     * @param  int|null $retry_after Seconds.
     * @return array{0: string, 1: string|null, 2: int|null} The outcome sent: `too_long` for a reply whose end did not fit the store.
     */
    public function finish(string $status, ?string $error_type = null, ?int $retry_after = null): array
    {
        if ($this->done) {
            return [$status, $error_type, $retry_after];
        }

        $outcome = ['status' => $status, 'error_type' => $error_type, 'retry_after' => $retry_after];

        try {
            if ($this->buffer !== [] && self::bytes($this->message($this->buffer, true, $outcome)) > self::maxBytes()) {
                $this->flush();

                // That filled the store: the end of the reply is lost.
                if ($this->full && $status === 'completed') {
                    $outcome = ['status' => 'failed', 'error_type' => 'too_long', 'retry_after' => null];
                }
            }

            $events = $this->full ? [] : $this->buffer;
            $this->buffer = [];
            $this->send($events, done: true, outcome: $outcome);
        } catch (\Throwable $e) {
            // The cache failed: the client's own deadline ends the turn.
            Log::warning('assistant turn not finished: '.get_class($e));
        }

        $this->done = true;

        return array_values($outcome);
    }

    /**
     * Whether the turn's store is full: nothing more is stored but the last
     * message.
     */
    public function full(): bool
    {
        return $this->full;
    }

    /**
     * The message the next seq carries.
     *
     * @param  array<int, array{event: string, data: string}> $events
     * @param  array<string, mixed> $outcome
     * @return array<string, mixed>
     */
    private function message(array $events, bool $done = false, array $outcome = []): array
    {
        return ['turn_id' => $this->turn_id, 'seq' => $this->seq + 1, 'events' => $events, 'done' => $done] + $outcome;
    }

    /**
     * Stores one message, then broadcasts it (an overflow one as its marker).
     *
     * @param  array<int, array{event: string, data: string}> $events
     * @param  array<string, mixed> $outcome
     */
    private function send(array $events, bool $overflow = false, bool $done = false, array $outcome = []): void
    {
        $message = $this->message($events, $done, $outcome);
        $bytes = self::bytes($message);

        // The last message always fits: it is small, and the client must
        // learn how the turn ended.
        if (! $done && $this->stored_bytes + $bytes > (int) config('assistant.turn_cache_max_bytes')) {
            $this->full = true;

            return;
        }

        $this->seq = $message['seq'];
        $this->stored_bytes += $bytes;
        $seconds = AssistantTurn::seconds();

        // Stored before it is broadcast: a client that hears of a message
        // can always fetch it.
        Cache::put(AssistantTurn::messageKey($this->turn_id, $this->seq), $message, $seconds);
        Cache::put(AssistantTurn::key($this->turn_id), $this->owner + ['seq' => $this->seq, 'done' => $done], $seconds);

        $this->broadcast($overflow
            ? ['turn_id' => $this->turn_id, 'seq' => $this->seq, 'events' => [], 'overflow' => true, 'done' => false]
            : $message);
        $this->flushed_at = microtime(true);
    }

    /**
     * @param  array<string, mixed> $message
     */
    private function broadcast(array $message): void
    {
        if ($this->channel === null || ! self::broadcasting() || ($this->broadcast_slow ??= Cache::has(self::SLOW_KEY))) {
            return;
        }

        $started = microtime(true);

        try {
            event(new AssistantTurnUpdated($this->channel, $message));
        } catch (\Throwable $e) {
            // The class only: a socket server's answer may echo the payload.
            if (! $this->broadcast_failed) {
                $this->broadcast_failed = true;
                Log::warning('assistant broadcast failed: '.get_class($e));
            }
        }

        if ((microtime(true) - $started) * 1000 >= (int) config('assistant.broadcast_slow_ms', 2000)) {
            $this->broadcast_slow = true;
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

    /**
     * A message's size as the socket server counts it: JSON with PHP's
     * default escaping (the Pusher client's own), which is the longest.
     *
     * @param  array<string, mixed> $message
     */
    private static function bytes(array $message): int
    {
        return strlen((string) json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function maxBytes(): int
    {
        return (int) config('assistant.message_max_bytes');
    }
}
