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

    /**
     * Runs a relay; returns what it handed on (rebuilt as SSE text) and its
     * summary.
     */
    private function relay(UpstreamResponse $upstream, float $seconds, ?\Closure $stopped = null): array
    {
        $written = '';
        $summary = (new AssistantRelay(
            $upstream,
            microtime(true) + $seconds,
            $stopped ?? fn () => null,
        ))->run(function (string $event, string $data) use (&$written) {
            $written .= "event: {$event}\ndata: {$data}\n\n";
        });

        return [$written, $summary];
    }

    public function testDropsTheUpstreamsPingsAndComments()
    {
        $stop = "event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

        [$written, $summary] = $this->relay($this->upstream(0.3, "event: ping\ndata: {\"type\": \"ping\"}\n\n: comment\n\n".$stop), 10);

        $this->assertSame($stop, $written);
        $this->assertTrue($summary['completed']);
        $this->assertSame('upstream', $summary['ended_by']);
    }

    public function testStopsAtTheDeadline()
    {
        $upstream = $this->upstream(60, 'never');

        [$written, $summary] = $this->relay($upstream, 0.3);

        // No event of the relay's own: the turn's outcome says how it ended.
        $this->assertSame('', $written);
        $this->assertFalse($summary['completed']);
        $this->assertSame('deadline', $summary['ended_by']);
        $this->assertTrue($upstream->closed);
    }

    public function testStopsForTheReasonItIsGiven()
    {
        foreach (['replaced', 'client', 'too_long'] as $reason) {
            $upstream = $this->upstream(60, 'never');
            [$written, $summary] = $this->relay($upstream, 10, fn () => $reason);

            $this->assertSame('', $written);
            $this->assertSame($reason, $summary['ended_by']);
            $this->assertTrue($upstream->closed);
        }
    }

    public function testACutOffStreamIsACut()
    {
        $partial = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":3}}}\n\n";

        [$written, $summary] = $this->relay($this->upstream(0, $partial), 10);

        // What arrived, and nothing of the relay's own.
        $this->assertSame($partial, $written);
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

        $this->assertSame($whole, $written);
        $this->assertSame('upstream_cut', $summary['ended_by']);
    }

    public function testTheUpstreamsOwnErrorIsNotACut()
    {
        $failed = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":3}}}\n\n"
            ."event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\n\n";

        [$written, $summary] = $this->relay($this->upstream(0, $failed), 10);

        // Handed on as it came.
        $this->assertSame($failed, $written);
        $this->assertSame('upstream_error', $summary['ended_by']);
    }

    public function testEventsKeepTheirDataTextByteForByte()
    {
        $data = '{"type":"content_block_delta","delta":{"type":"signature_delta","signature":"a\/b+c=="},"t":"é 💶 \"q\""}';

        $this->assertSame([['content_block_delta', $data]], AssistantRelay::events("event: content_block_delta\ndata: {$data}\n\n"));

        // CRLF, no space after the colon, a comment, a nameless event, an
        // event with no data, a multi-line data (only one leading space is
        // dropped).
        $this->assertSame(
            [['a', '1'], ['message', '2'], ['c', "x\n y"]],
            AssistantRelay::events("event: a\r\ndata:1\r\n\r\n: keepalive\n\ndata: 2\n\nevent: b\n\nevent: c\ndata: x\ndata:  y\n\n"),
        );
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
