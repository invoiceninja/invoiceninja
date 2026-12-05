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
 * Reads an upstream event stream, hands each whole event on unchanged, and
 * reads a copy of it for metering.
 *
 * Each event goes to the caller as its name and its data text, byte for
 * byte as the upstream sent them (thinking signatures and tool input must
 * reach the client exactly); the upstream's `ping` events are not handed
 * on. The relay stops at the end of the upstream, when [$stopped] names a
 * reason (a newer turn of the same session replaced this one, the client
 * asked to stop, the turn's store is full), or at the deadline.
 *
 * `ended_by` is one of: upstream (finished), upstream_error (the upstream's
 * own `error` event), upstream_cut (its connection ended mid-reply),
 * deadline, or the reason [$stopped] gave (replaced, client, too_long).
 */
class AssistantRelay
{
    /** Seconds one wait for the upstream may take. */
    private const WAIT_SECONDS = 0.25;

    private array $usage = [];

    private ?string $model = null;

    private ?string $stop_reason = null;

    private int $writes_proposed = 0;

    private int $reads_proposed = 0;

    /** When the first upstream event was handed on (microtime). */
    private ?float $first_byte_at = null;

    private bool $completed = false;

    private bool $upstream_error = false;

    private int $relayed_chars = 0;

    /** Upstream bytes held back until their event is whole. */
    private string $pending = '';

    /**
     * The attempts relayed, one per model: the first from `message_start`,
     * one more at each mid-reply server-side fallback (its `fallback`
     * block). When each started (microtime), the content blocks it began
     * and the characters it relayed: a cut turn is billed by them
     * (AssistantMeter::cutOffMicros()).
     *
     * @var array<int, array{model: ?string, started_at: float, blocks: int, chars: int}>
     */
    private array $segments = [];

    /**
     * @param  UpstreamResponse $upstream
     * @param  float $deadline A microtime(true) after which the relay stops.
     * @param  \Closure(): ?string $stopped Why the relay must stop now (replaced, client, too_long), or null.
     * @param  \Closure(): void|null $tick Called on every turn of the loop (the locks' heartbeat, the batch flush).
     */
    public function __construct(
        private UpstreamResponse $upstream,
        private float $deadline,
        private \Closure $stopped,
        private ?\Closure $tick = null,
    ) {
    }

    /**
     * @param  \Closure(string, string): void $emit Takes each event's name and data text.
     * `model` is the latest attempt's (a server-side fallback's, after one).
     *
     * @return array{usage: array<string, mixed>, model: ?string, stop_reason: ?string, writes_proposed: int, reads_proposed: int, completed: bool, ended_by: string, relayed_chars: int, first_byte_at: ?float, segments: array<int, array{model: ?string, started_at: float, chars: int}>, ended_at: float}
     */
    public function run(\Closure $emit): array
    {
        $ended_by = 'upstream';

        try {
            while (true) {
                if ($this->tick !== null) {
                    ($this->tick)();
                }

                if (microtime(true) >= $this->deadline) {
                    $ended_by = 'deadline';
                    break;
                }

                if (($reason = ($this->stopped)()) !== null) {
                    $ended_by = $reason;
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
                        $ended_by = 'upstream_cut';
                    }
                    break;
                }

                if ($chunk === '') {
                    continue;
                }

                // Only whole events go on, and they are read as they go: a
                // `message_stop` the client was never handed doesn't count.
                $this->pending .= $chunk;
                $whole = self::wholeEvents($this->pending);

                if ($whole === '') {
                    continue;
                }

                $this->pending = substr($this->pending, strlen($whole));

                foreach (self::events($whole) as [$event, $data]) {
                    $decoded = json_decode($data, true);
                    $type = is_array($decoded) ? ($decoded['type'] ?? null) : null;

                    // The socket keeps itself alive: no upstream keepalive
                    // is worth a message.
                    if ($event === 'ping' || $type === 'ping') {
                        continue;
                    }

                    $emit($event, $data);
                    $this->first_byte_at ??= microtime(true);

                    if (is_array($decoded)) {
                        $this->read($decoded);
                    }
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
            'segments' => array_map(fn (array $segment) => [
                'model' => $segment['model'],
                'started_at' => $segment['started_at'],
                'chars' => $segment['chars'],
            ], $this->segments),
            'ended_at' => microtime(true),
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
     * The events in [$whole] (whole SSE events), as [name, data] pairs. The
     * data is the text after `data:` with the one leading space SSE drops,
     * lines of a multi-line one joined by a newline, never decoded; an event
     * with no data, and a comment, is skipped; an event with no name is a
     * `message`, as SSE names it.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function events(string $whole): array
    {
        $events = [];

        foreach (preg_split('/\r?\n\r?\n/', $whole) ?: [] as $block) {
            $name = 'message';
            $data = null;

            foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
                if ($line === '' || str_starts_with($line, ':')) {
                    continue;
                }

                [$field, $value] = str_contains($line, ':') ? explode(':', $line, 2) : [$line, ''];

                if (str_starts_with($value, ' ')) {
                    $value = substr($value, 1);
                }

                if ($field === 'event') {
                    $name = $value;
                } elseif ($field === 'data') {
                    $data = $data === null ? $value : $data."\n".$value;
                }
            }

            if ($data !== null) {
                $events[] = [$name, $data];
            }
        }

        return $events;
    }

    /**
     * A server-side fallback's `fallback` block: the model in `to` runs from
     * here. Before any content (the first attempt declined before output,
     * and `message_start` already named the fallback model) it is the same
     * attempt; after some, a new attempt starts, billed at its own model.
     *
     * @param  array<string, mixed> $block
     */
    private function fallback(array $block): void
    {
        $to = is_string($block['to']['model'] ?? null) ? $block['to']['model'] : null;
        $current = $this->segments === [] ? null : array_key_last($this->segments);

        if ($current !== null && $this->segments[$current]['blocks'] === 0) {
            $this->segments[$current]['model'] = $to ?? $this->segments[$current]['model'];
        } else {
            $this->segments[] = ['model' => $to, 'started_at' => microtime(true), 'blocks' => 0, 'chars' => 0];
        }

        $this->model = $to ?? $this->model;
    }

    private function read(array $event): void
    {
        switch ($event['type'] ?? null) {
            case 'message_start':
                $this->model = is_string($event['message']['model'] ?? null) ? $event['message']['model'] : null;
                $this->usage = is_array($event['message']['usage'] ?? null) ? $event['message']['usage'] : [];

                if ($this->segments === []) {
                    $this->segments[] = ['model' => $this->model, 'started_at' => microtime(true), 'blocks' => 0, 'chars' => 0];
                } else {
                    $this->segments[array_key_last($this->segments)]['model'] = $this->model;
                }
                break;

            case 'content_block_start':
                $block = is_array($event['content_block'] ?? null) ? $event['content_block'] : [];

                if (($block['type'] ?? null) === 'fallback') {
                    $this->fallback($block);
                    break;
                }

                if ($this->segments !== []) {
                    $this->segments[array_key_last($this->segments)]['blocks']++;
                }

                if (($block['type'] ?? null) === 'tool_use' && is_string($block['name'] ?? null)) {
                    if (in_array($block['name'], AssistantTools::WRITE_TOOLS, true)) {
                        $this->writes_proposed++;
                    } elseif (AssistantTools::isReadTool($block['name'])) {
                        $this->reads_proposed++;
                    }
                }
                break;

            case 'content_block_delta':
                $delta = is_array($event['delta'] ?? null) ? $event['delta'] : [];
                $chars = strlen((string) ($delta['text'] ?? $delta['thinking'] ?? $delta['partial_json'] ?? ''));
                $this->relayed_chars += $chars;

                if ($this->segments !== []) {
                    $this->segments[array_key_last($this->segments)]['chars'] += $chars;
                }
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
