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

namespace Tests\Unit\Assistant;

use App\Services\Assistant\AssistantRelay;
use App\Services\Assistant\UpstreamResponse;
use Tests\TestCase;

/**
 * App\Services\Assistant\AssistantRelay
 */
class AssistantRelayTest extends TestCase
{
    /**
     * An upstream that says nothing until $quiet_for seconds have passed,
     * then sends $data and ends.
     */
    private function upstream(float $quiet_for, string $data): UpstreamResponse
    {
        $start = microtime(true);
        $sent = false;

        return $this->scripted(function () use ($start, $quiet_for, $data, &$sent) {
            if ($sent) {
                return null;
            }

            if (microtime(true) - $start < $quiet_for) {
                return '';
            }

            $sent = true;

            return $data;
        });
    }

    /**
     * A body read the way AnthropicResponse::pump() reads one: a chunk, ''
     * after a wait with nothing, null at the end.
     */
    private function scripted(\Closure $script): UpstreamResponse
    {
        return new class ($script) implements UpstreamResponse {
            public bool $closed = false;

            public function __construct(private \Closure $script)
            {
            }

            public function status(): int
            {
                return 200;
            }

            public function header(string $name): string
            {
                return '';
            }

            public function body(): string
            {
                return '';
            }

            public function pump(float $wait): ?string
            {
                $chunk = ($this->script)();

                if ($chunk === '') {
                    usleep(20000);
                }

                return $chunk;
            }

            public function error(): ?string
            {
                return null;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };
    }

    private function relay(UpstreamResponse $upstream, float $seconds, ?\Closure $cancelled = null): array
    {
        $written = '';
        $summary = (new AssistantRelay(
            $upstream,
            microtime(true) + $seconds,
            $cancelled ?? fn () => false,
            fn () => false,
        ))->run(function (string $bytes) use (&$written) {
            $written .= $bytes;
        });

        return [$written, $summary];
    }

    public function testWritesKeepalivesWhileTheUpstreamIsQuiet()
    {
        config(['assistant.keepalive_seconds' => 1]);
        $data = "event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

        [$written, $summary] = $this->relay($this->upstream(2.3, $data), 10);

        $this->assertSame(2, substr_count($written, ": ping\n\n"));
        $this->assertStringEndsWith($data, $written);
        $this->assertTrue($summary['completed']);
        $this->assertSame('upstream', $summary['ended_by']);
    }

    public function testStopsAtTheDeadlineWithAnErrorEvent()
    {
        config(['assistant.keepalive_seconds' => 15]);
        $upstream = $this->upstream(60, 'never');

        [$written, $summary] = $this->relay($upstream, 0.3);

        $this->assertStringContainsString('"type":"stream_timeout"', $written);
        $this->assertFalse($summary['completed']);
        $this->assertSame('deadline', $summary['ended_by']);
        $this->assertTrue($upstream->closed);
    }

    public function testStopsWhenANewerStreamReplacesIt()
    {
        [$written, $summary] = $this->relay($this->upstream(60, 'never'), 10, fn () => true);

        $this->assertSame('', $written);
        $this->assertSame('replaced', $summary['ended_by']);
    }

    public function testACutOffStreamEndsWithAnErrorEvent()
    {
        $partial = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":3}}}\n\n";

        [$written, $summary] = $this->relay($this->upstream(0, $partial), 10);

        $this->assertStringStartsWith($partial, $written);
        $this->assertStringContainsString("event: error\n", $written);
        // The connection ended mid-reply: a cut, not the upstream's error.
        $this->assertSame('upstream_cut', $summary['ended_by']);
        $this->assertSame(['input_tokens' => 3], $summary['usage']);
    }

    public function testAStreamCutMidEventNeverLeaksHalfAnEvent()
    {
        $whole = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":3}}}\n\n";
        $half = "event: content_block_delta\ndata: {\"type\":\"content_bl";
        $chunks = [$whole.$half];
        $upstream = $this->scripted(function () use (&$chunks) {
            return array_shift($chunks);
        });

        [$written, $summary] = $this->relay($upstream, 10);

        $this->assertSame($whole.AssistantRelay::errorEvent('api_error', 'The reply was cut off.'), $written);
        $this->assertSame('upstream_cut', $summary['ended_by']);
    }

    public function testTheUpstreamsOwnErrorIsNotACut()
    {
        $failed = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":3}}}\n\n"
            ."event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\n\n";

        [$written, $summary] = $this->relay($this->upstream(0, $failed), 10);

        // Relayed as it came, with no second error event of the relay's own.
        $this->assertSame($failed, $written);
        $this->assertSame('upstream_error', $summary['ended_by']);
    }

    public function testWholeEventsEndAtABlankLine()
    {
        $this->assertSame('', AssistantRelay::wholeEvents("data: {\"a\""));
        $this->assertSame("data: 1\n\n", AssistantRelay::wholeEvents("data: 1\n\ndata: 2"));
        $this->assertSame("data: 1\r\n\r\n", AssistantRelay::wholeEvents("data: 1\r\n\r\nda"));
    }

    public function testReadsUsageAcrossChunksAndCountsProposedWrites()
    {
        $stream = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":7,\"output_tokens\":1}}}\n\n"
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"content_block\":{\"type\":\"tool_use\",\"name\":\"create_invoice\"}}\n\n"
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"content_block\":{\"type\":\"tool_use\",\"name\":\"find_invoices\"}}\n\n"
            ."event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"tool_use\"},\"usage\":{\"output_tokens\":42}}\n\n"
            ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

        // Split mid-line, so the parser has to join chunks.
        $chunks = str_split($stream, 17);
        $upstream = $this->scripted(function () use (&$chunks) {
            return array_shift($chunks);
        });

        [$written, $summary] = $this->relay($upstream, 10);

        $this->assertSame($stream, $written);
        $this->assertSame('claude-opus-5-5', $summary['model']);
        $this->assertSame(['input_tokens' => 7, 'output_tokens' => 42], $summary['usage']);
        $this->assertSame('tool_use', $summary['stop_reason']);
        $this->assertSame(1, $summary['writes_proposed']);
        $this->assertSame(1, $summary['reads_proposed']);
        $this->assertIsFloat($summary['first_byte_at']);
    }

    public function testTimesEachAttemptForACutTurnsBill()
    {
        $delta = fn (string $type, string $key, int $chars) => "event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"delta\":{\"type\":\"{$type}\",\"{$key}\":\"".str_repeat('a', $chars)."\"}}\n\n";
        $block = fn (string $json) => "event: content_block_start\ndata: {\"type\":\"content_block_start\",\"content_block\":{$json}}\n\n";

        // Hidden thinking (empty deltas), some text, then a mid-reply
        // fallback to another model, which writes more.
        $stream = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":7}}}\n\n"
            .$block('{"type":"thinking","thinking":""}')
            .$delta('thinking_delta', 'thinking', 0)
            .$block('{"type":"text","text":""}')
            .$delta('text_delta', 'text', 30)
            .$block('{"type":"fallback","from":{"model":"claude-opus-5-5"},"to":{"model":"claude-opus-5"}}')
            .$block('{"type":"text","text":""}')
            .$delta('text_delta', 'text', 60);

        $before = microtime(true);
        [, $summary] = $this->relay($this->upstream(0, $stream), 10);

        $this->assertSame('upstream_cut', $summary['ended_by']);
        // The latest attempt's model.
        $this->assertSame('claude-opus-5', $summary['model']);
        $this->assertSame(90, $summary['relayed_chars']);
        $this->assertCount(2, $summary['segments']);
        $this->assertSame(['claude-opus-5-5', 30], [$summary['segments'][0]['model'], $summary['segments'][0]['chars']]);
        $this->assertSame(['claude-opus-5', 60], [$summary['segments'][1]['model'], $summary['segments'][1]['chars']]);
        $this->assertGreaterThanOrEqual($before, $summary['segments'][0]['started_at']);
        $this->assertGreaterThanOrEqual($summary['segments'][0]['started_at'], $summary['segments'][1]['started_at']);
        $this->assertGreaterThanOrEqual($summary['segments'][1]['started_at'], $summary['ended_at']);

        // A fallback before any content is the same attempt: message_start
        // already named the model that runs it.
        $stream = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5\",\"usage\":{\"input_tokens\":7}}}\n\n"
            .$block('{"type":"fallback","from":{"model":"claude-opus-5-5"},"to":{"model":"claude-opus-5"}}')
            .$block('{"type":"text","text":""}')
            .$delta('text_delta', 'text', 30);

        [, $summary] = $this->relay($this->upstream(0, $stream), 10);

        $this->assertCount(1, $summary['segments']);
        $this->assertSame(['claude-opus-5', 30], [$summary['segments'][0]['model'], $summary['segments'][0]['chars']]);

        // Nothing started, no attempts.
        [, $summary] = $this->relay($this->upstream(60, 'never'), 0.1);
        $this->assertSame([], $summary['segments']);
    }

    public function testCountsReadCallsAndNotesWhenTheFirstBytesWentOut()
    {
        $stream = "event: content_block_start\ndata: {\"type\":\"content_block_start\",\"content_block\":{\"type\":\"tool_use\",\"name\":\"find_clients\"}}\n\n"
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"content_block\":{\"type\":\"tool_use\",\"name\":\"get_aging_totals\"}}\n\n"
            // Not a curated tool: neither a read nor a write.
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"content_block\":{\"type\":\"tool_use\",\"name\":\"delete_everything\"}}\n\n"
            ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

        $before = microtime(true);
        [, $summary] = $this->relay($this->upstream(0.2, $stream), 10);

        $this->assertSame(2, $summary['reads_proposed']);
        $this->assertSame(0, $summary['writes_proposed']);
        // The quiet start is part of the time to the first byte.
        $this->assertGreaterThanOrEqual($before + 0.2, $summary['first_byte_at']);

        // Nothing relayed, no first byte.
        [, $summary] = $this->relay($this->upstream(60, 'never'), 0.1);
        $this->assertNull($summary['first_byte_at']);
    }
}
