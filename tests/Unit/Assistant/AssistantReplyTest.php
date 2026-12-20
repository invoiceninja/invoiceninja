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

use App\Services\Assistant\AssistantReply;
use PHPUnit\Framework\TestCase;

/**
 * App\Services\Assistant\AssistantReply
 */
class AssistantReplyTest extends TestCase
{
    /**
     * A reply of [$blocks]: each as it starts, then its deltas.
     *
     * @param  array<int, array{0: array<string, mixed>, 1?: array<int, array<string, mixed>>}> $blocks
     */
    private function reply(array $blocks, ?string $stop_reason = 'end_turn'): AssistantReply
    {
        $reply = new AssistantReply();
        $add = fn (array $event) => $reply->add(json_encode($event));
        $add(['type' => 'message_start', 'message' => ['model' => 'claude-opus-5-5']]);

        foreach ($blocks as $i => $block) {
            $add(['type' => 'content_block_start', 'index' => $i, 'content_block' => $block[0]]);

            foreach ($block[1] ?? [] as $delta) {
                $add(['type' => 'content_block_delta', 'index' => $i, 'delta' => $delta]);
            }

            $add(['type' => 'content_block_stop', 'index' => $i]);
        }

        if ($stop_reason !== null) {
            $add(['type' => 'message_delta', 'delta' => ['stop_reason' => $stop_reason]]);
            $add(['type' => 'message_stop']);
        }

        return $reply;
    }

    private function text(string ...$deltas): array
    {
        return [['type' => 'text', 'text' => ''], array_map(fn (string $text) => ['type' => 'text_delta', 'text' => $text], $deltas)];
    }

    private function thinking(string $signature): array
    {
        return [['type' => 'thinking', 'thinking' => '', 'signature' => ''], [['type' => 'thinking_delta', 'thinking' => 'a'], ['type' => 'thinking_delta', 'thinking' => 'b'], ['type' => 'signature_delta', 'signature' => $signature]]];
    }

    private function call(string $id): array
    {
        return [['type' => 'tool_use', 'id' => $id, 'name' => 'find_invoices', 'input' => new \stdClass()]];
    }

    public function testJoinsTheDeltasOfEachBlock()
    {
        $reply = $this->reply([$this->thinking('sig'), $this->text('Hel', 'lo'), $this->call('tu_1')], 'tool_use');

        $this->assertSame(
            '[{"type":"thinking","thinking":"ab","signature":"sig"},{"type":"text","text":"Hello"},{"type":"tool_use","id":"tu_1","name":"find_invoices","input":{}}]',
            $reply->output(),
        );
        $this->assertSame('Hello', $reply->text());
        $this->assertSame('tool_use', $reply->stopReason());
        $this->assertFalse($reply->isRefusal());
    }

    public function testBeforeAFallbackOnlyTheWordsAreKept()
    {
        $reply = $this->reply([
            $this->thinking('old'),
            $this->text('Let me look.'),
            $this->call('tu_old'),
            [['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']]],
            $this->thinking('new'),
            $this->call('tu_new'),
        ], 'tool_use');

        $blocks = json_decode($reply->output(), true);
        $this->assertSame(['text', 'fallback', 'thinking', 'tool_use'], array_column($blocks, 'type'));
        $this->assertSame('new', $blocks[2]['signature']);
        $this->assertSame('tu_new', $blocks[3]['id']);
    }

    public function testABlankTextBlockIsNeitherKeptNorShown()
    {
        $reply = $this->reply([$this->thinking('a'), $this->text("\n", ' '), $this->thinking('b'), $this->text(' ', "\u{a0}", 'Hi ', 'there')]);

        $this->assertSame(['thinking', 'thinking', 'text'], array_column(json_decode($reply->output(), true), 'type'));
        // What was shown is what is kept.
        $this->assertSame(" \u{a0}Hi there", $reply->text());
        $this->assertSame($reply->text(), json_decode($reply->output())[2]->text);
    }

    public function testOnlyAWholeReplyIsKept()
    {
        $this->assertNull($this->reply([$this->text('Hi')], null)->output());
        $this->assertNull($this->reply([$this->text('Hi')], 'max_tokens')->output());
        $this->assertNull($this->reply([$this->text('Hi')], 'refusal')->output());
        $this->assertTrue($this->reply([$this->text('Hi')], 'refusal')->isRefusal());
        $this->assertNull($this->reply([])->output());
        $this->assertNull($this->reply([$this->thinking('a'), $this->text(' ')])->output());

        // An event that can not be read.
        $reply = $this->reply([$this->text('Hi')], null);
        $reply->add('{"type":"content_bl');
        $reply->add('{"type":"message_delta","delta":{"stop_reason":"end_turn"}}');
        $reply->add('{"type":"message_stop"}');
        $this->assertNull($reply->output());
        $this->assertSame('Hi', $reply->text());
    }

    public function testATextsOwnBlocks()
    {
        $this->assertSame('[{"type":"text","text":"é </p> \"q\""}]', AssistantReply::textOutput('é </p> "q"'));
    }
}
