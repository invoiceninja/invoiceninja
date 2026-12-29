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
 * Rebuilds one model reply from its stream's events, as the content blocks
 * the conversation stores and replays.
 *
 * A block is encoded once, and a tool call's input kept as the JSON text it
 * arrived as: the model's signed thinking is bound to everything before it,
 * so what is replayed must not change.
 */
class AssistantReply
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** The stop reasons of a whole reply. */
    private const WHOLE = ['end_turn', 'tool_use', 'stop_sequence'];

    /** @var array<int, \stdClass> Blocks still arriving, by index. */
    private array $open = [];

    /** @var array<int, string> Their tool input so far. */
    private array $inputs = [];

    /** @var array<int, array{type: string, json: string, blank: bool}> */
    private array $blocks = [];

    /** @var array<int, true> The text blocks with something to show. */
    private array $shown = [];

    private string $text = '';

    private ?string $stop_reason = null;

    private bool $complete = false;

    /** Something in it could not be read: stored, it would fail every later message. */
    private bool $broken = false;

    /**
     * Reads one event's data text.
     */
    public function add(string $data): void
    {
        $event = json_decode($data);

        if (! $event instanceof \stdClass) {
            $this->broken = true;

            return;
        }

        $index = (int) ($event->index ?? 0);

        switch ($event->type ?? null) {
            case 'content_block_start':
                if (! ($event->content_block ?? null) instanceof \stdClass) {
                    $this->broken = true;
                    break;
                }

                $this->open[$index] = $event->content_block;
                $this->inputs[$index] = '';
                $this->show($index, '');
                break;

            case 'content_block_delta':
                $this->grow($index, $event->delta ?? null);
                break;

            case 'content_block_stop':
                $this->close($index);
                break;

            case 'message_delta':
                $this->stop_reason = $event->delta->stop_reason ?? $this->stop_reason;
                break;

            case 'message_stop':
                foreach (array_keys($this->open) as $open) {
                    $this->close($open);
                }

                $this->complete = true;
                break;
        }
    }

    /**
     * The text to show so far. It only ever grows, and the finished reply's
     * text is the same.
     */
    public function text(): string
    {
        return $this->text;
    }

    public function stopReason(): ?string
    {
        return $this->stop_reason;
    }

    public function isRefusal(): bool
    {
        return $this->stop_reason === 'refusal';
    }

    /**
     * The reply's content blocks as JSON text, or null when it can not be
     * replayed: cut off, empty, or unreadable.
     */
    public function output(): ?string
    {
        if (! $this->complete || $this->broken || ! in_array($this->stop_reason, self::WHOLE, true)) {
            return null;
        }

        ksort($this->blocks);
        $blocks = array_values($this->blocks);
        $fallback = array_search('fallback', array_reverse(array_column($blocks, 'type'), true), true);
        $kept = [];
        $answers = false;

        foreach ($blocks as $i => $block) {
            // Before the last server-side fallback is the model that
            // declined: its words stay, its thinking and calls do not.
            $declined = $fallback !== false && $i < $fallback && in_array($block['type'], ['thinking', 'redacted_thinking', 'tool_use'], true);

            // Anthropic refuses a blank text block when it is replayed.
            if (! $declined && ! $block['blank']) {
                $kept[] = $block['json'];
                $answers = $answers || in_array($block['type'], ['text', 'tool_use'], true);
            }
        }

        // Thinking alone, which a reply can end with, is no answer.
        return $answers ? '[' . implode(',', $kept) . ']' : null;
    }

    /**
     * [$text] as content blocks: a reply's text so far.
     */
    public static function textOutput(string $text): string
    {
        return json_encode([['type' => 'text', 'text' => $text]], self::FLAGS);
    }

    private function grow(int $index, mixed $delta): void
    {
        $block = $this->open[$index] ?? null;

        if ($block === null || ! $delta instanceof \stdClass) {
            return;
        }

        switch ($delta->type ?? null) {
            case 'text_delta':
                $block->text = ($block->text ?? '') . ($delta->text ?? '');
                $this->show($index, (string) ($delta->text ?? ''));
                break;

            case 'thinking_delta':
                $block->thinking = ($block->thinking ?? '') . ($delta->thinking ?? '');
                break;

            case 'signature_delta':
                $block->signature = ($block->signature ?? '') . ($delta->signature ?? '');
                break;

            case 'input_json_delta':
                $this->inputs[$index] .= $delta->partial_json ?? '';
                break;
        }
    }

    /**
     * Adds what a text block just gained to the text shown: nothing until it
     * has more than blanks, as a blank block is not kept.
     */
    private function show(int $index, string $gained): void
    {
        $block = $this->open[$index];

        if (($block->type ?? null) !== 'text') {
            return;
        }

        if (isset($this->shown[$index])) {
            $this->text .= $gained;
        } elseif (! self::isBlank((string) ($block->text ?? ''))) {
            $this->shown[$index] = true;
            $this->text .= $block->text;
        }
    }

    private function close(int $index): void
    {
        $block = $this->open[$index] ?? null;

        if ($block === null) {
            return;
        }

        unset($this->open[$index]);
        $type = (string) ($block->type ?? '');

        try {
            if ($type === 'tool_use') {
                $input = trim($this->inputs[$index]) === '' ? '{}' : $this->inputs[$index];

                if (! json_decode($input) instanceof \stdClass || ! is_string($block->id ?? null) || ! is_string($block->name ?? null)) {
                    $this->broken = true;

                    return;
                }

                unset($block->input);
                $json = substr(json_encode($block, self::FLAGS), 0, -1) . ',"input":' . $input . '}';
            } else {
                $json = json_encode($block, self::FLAGS);
            }
        } catch (\JsonException $e) {
            $this->broken = true;

            return;
        }

        $this->blocks[$index] = [
            'type' => $type,
            'json' => $json,
            'blank' => $type === 'text' && self::isBlank((string) ($block->text ?? '')),
        ];
    }

    private static function isBlank(string $text): bool
    {
        return preg_match('/\S/u', $text) !== 1;
    }
}
