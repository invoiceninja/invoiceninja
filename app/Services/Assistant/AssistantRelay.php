<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

/**
 * Relays an upstream event stream to the client unchanged, and reads a copy
 * of it for metering.
 *
 * The relay writes an SSE comment whenever it has written nothing for
 * `keepalive_seconds`, whatever the upstream is doing, so no proxy between
 * the server and the client closes the connection. It stops at the end of
 * the upstream, when the client goes away, when the stream is cancelled (a
 * newer stream of the same session replaced it), or at the deadline. A
 * stream that ends without the model's `message_stop` gets an `error` event,
 * so the client never takes a cut-off reply for a whole one.
 *
 * `ended_by` is one of: upstream (finished), upstream_error (the upstream's
 * own `error` event), upstream_cut (its connection ended mid-reply),
 * deadline, replaced, client.
 */
class AssistantRelay
{
    /** Seconds one wait for the upstream may take. */
    private const WAIT_SECONDS = 0.5;

    private string $buffer = '';

    private array $usage = [];

    private ?string $model = null;

    private ?string $stop_reason = null;

    private int $writes_proposed = 0;

    private int $reads_proposed = 0;

    /** When the first upstream bytes went out to the client (microtime). */
    private ?float $first_byte_at = null;

    private bool $completed = false;

    private bool $upstream_error = false;

    private int $relayed_chars = 0;

    /** Upstream bytes held back until their event is whole. */
    private string $pending = '';

    /**
     * @param  UpstreamResponse $upstream
     * @param  float $deadline A microtime(true) after which the relay stops.
     * @param  \Closure(): bool $cancelled
     * @param  \Closure(): bool $client_gone
     * @param  \Closure(): void|null $tick Called on every turn of the loop (the stream locks' heartbeat).
     */
    public function __construct(
        private UpstreamResponse $upstream,
        private float $deadline,
        private \Closure $cancelled,
        private \Closure $client_gone,
        private ?\Closure $tick = null,
    ) {
    }

    /**
     * @param  \Closure(string): void $write
     * @return array{usage: array<string, mixed>, model: ?string, stop_reason: ?string, writes_proposed: int, reads_proposed: int, completed: bool, ended_by: string, relayed_chars: int, first_byte_at: ?float}
     */
    public function run(\Closure $write): array
    {
        $keepalive = (float) config('assistant.keepalive_seconds');
        $last_write = microtime(true);
        $ended_by = 'upstream';

        try {
            while (true) {
                if ($this->tick !== null) {
                    ($this->tick)();
                }

                if (microtime(true) >= $this->deadline) {
                    $write(self::errorEvent('stream_timeout', 'The reply took too long.'));
                    $ended_by = 'deadline';
                    break;
                }

                if (($this->cancelled)()) {
                    $ended_by = 'replaced';
                    break;
                }

                if (($this->client_gone)()) {
                    $ended_by = 'client';
                    break;
                }

                $chunk = $this->upstream->pump(self::WAIT_SECONDS);

                if ($chunk === null) {
                    // The body ended without the model's message_stop or
                    // its own error event: the connection was cut (a curl
                    // timeout or reset). Not `upstream_error`, which is the
                    // upstream's in-band failure and bills only what it
                    // reported: a cut turn is billed what was relayed.
                    if (! $this->completed && ! $this->upstream_error) {
                        $write(self::errorEvent('api_error', 'The reply was cut off.'));
                        $ended_by = 'upstream_cut';
                    }
                    break;
                }

                if ($chunk === '') {
                    if (microtime(true) - $last_write >= $keepalive) {
                        $write(": ping\n\n");
                        $last_write = microtime(true);
                    }

                    continue;
                }

                // Only whole events go out, so a ping or an error event the
                // relay adds always falls between two of them, never inside
                // a half-written `data:` line. They are read as they go out:
                // a `message_stop` the client never got doesn't count.
                $this->pending .= $chunk;
                $whole = self::wholeEvents($this->pending);

                if ($whole !== '') {
                    $this->pending = substr($this->pending, strlen($whole));
                    $write($whole);
                    $this->first_byte_at ??= microtime(true);
                    $last_write = microtime(true);
                    $this->parse($whole);
                }
            }
        } finally {
            $this->upstream->close();
        }

        return [
            'usage' => $this->usage,
            'model' => $this->model,
            'stop_reason' => $this->stop_reason,
            'writes_proposed' => $this->writes_proposed,
            'reads_proposed' => $this->reads_proposed,
            'completed' => $this->completed,
            'ended_by' => $this->completed ? 'upstream' : ($this->upstream_error ? 'upstream_error' : $ended_by),
            'relayed_chars' => $this->relayed_chars,
            'first_byte_at' => $this->first_byte_at,
        ];
    }

    /**
     * The leading run of [$bytes] that ends at an event boundary (a blank
     * line), or ''.
     */
    public static function wholeEvents(string $bytes): string
    {
        $end = max(
            ($lf = strrpos($bytes, "\n\n")) === false ? -1 : $lf + 2,
            ($crlf = strrpos($bytes, "\r\n\r\n")) === false ? -1 : $crlf + 4,
        );

        return $end > 0 ? substr($bytes, 0, $end) : '';
    }

    /**
     * An SSE `error` event in the shape the Messages API streams its own.
     */
    public static function errorEvent(string $type, string $message): string
    {
        return 'event: error'."\n".'data: '.json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => $message]])."\n\n";
    }

    private function parse(string $chunk): void
    {
        $this->buffer .= $chunk;

        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $end), "\r");
            $this->buffer = substr($this->buffer, $end + 1);

            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $event = json_decode(ltrim(substr($line, 5)), true);

            if (is_array($event)) {
                $this->read($event);
            }
        }
    }

    private function read(array $event): void
    {
        switch ($event['type'] ?? null) {
            case 'message_start':
                $this->model = $event['message']['model'] ?? null;
                $this->usage = is_array($event['message']['usage'] ?? null) ? $event['message']['usage'] : [];
                break;

            case 'content_block_start':
                $block = $event['content_block'] ?? [];

                if (($block['type'] ?? null) === 'tool_use' && is_string($block['name'] ?? null)) {
                    if (in_array($block['name'], AssistantTools::WRITE_TOOLS, true)) {
                        $this->writes_proposed++;
                    } elseif (AssistantTools::isReadTool($block['name'])) {
                        $this->reads_proposed++;
                    }
                }
                break;

            case 'content_block_delta':
                $delta = $event['delta'] ?? [];
                $this->relayed_chars += strlen((string) ($delta['text'] ?? $delta['thinking'] ?? $delta['partial_json'] ?? ''));
                break;

            case 'error':
                $this->upstream_error = true;
                break;

            case 'message_delta':
                $this->stop_reason = $event['delta']['stop_reason'] ?? $this->stop_reason;

                if (is_array($event['usage'] ?? null)) {
                    $this->usage = array_merge($this->usage, array_filter($event['usage'], fn ($value) => $value !== null));
                }
                break;

            case 'message_stop':
                $this->completed = true;
                break;
        }
    }
}
