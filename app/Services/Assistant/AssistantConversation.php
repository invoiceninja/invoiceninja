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
 * Checks the conversation a client sends before it is relayed.
 *
 * The client owns the transcript and replays the model's blocks exactly as
 * they arrived; thinking blocks are signed against the conversation, so the
 * body is decoded to objects (never arrays, which turn `{}` into `[]`) and
 * passed on untouched. Only the shapes a conversation with the curated tools
 * can contain are accepted: no system prompt, cache markers, citations,
 * images or documents from the client, at any depth, and every tool call
 * names a tool of the conversation's set.
 *
 * Each block type may carry only its own keys, and a tool result's content
 * parts only `type` and `text`. A `fallback` block is the upstream's own
 * marker, replayed as it came, so its keys are not listed: it is walked
 * instead, and refused if anything in it could change the request.
 */
class AssistantConversation
{
    private const MAX_MESSAGES = 400;

    /** The keys each block type of a user message may carry. */
    private const USER_BLOCKS = [
        'text' => ['type', 'text'],
        'tool_result' => ['type', 'tool_use_id', 'content', 'is_error'],
    ];

    /**
     * The keys each block type of an assistant message may carry; null for a
     * block walked instead (FORBIDDEN_KEYS, FORBIDDEN_TYPES).
     */
    private const ASSISTANT_BLOCKS = [
        // The upstream may echo `citations: null`; anything else is refused.
        'text' => ['type', 'text', 'citations'],
        'thinking' => ['type', 'thinking', 'signature'],
        'redacted_thinking' => ['type', 'data'],
        // The upstream says who made the call: `{type: direct}`, the model.
        'tool_use' => ['type', 'id', 'name', 'input', 'caller'],
        'fallback' => null,
    ];

    /** Keys refused anywhere inside a walked block. */
    private const FORBIDDEN_KEYS = ['cache_control', 'citations', 'source'];

    /** Block types refused anywhere inside a walked block. */
    private const FORBIDDEN_TYPES = ['image', 'document', 'search_result', 'container_upload'];

    /**
     * The estimated input tokens of a request body: a token per 4 bytes of
     * ASCII, and one per other character, so a dense script (CJK, about a
     * token a character) is not undercounted. Never below a token per 4
     * bytes, so maxBodyBytes() refuses nothing this would admit. A body that
     * is not UTF-8 counts a token a byte.
     */
    public static function estimateTokens(string $body): int
    {
        $wide = preg_match_all('/[^\x00-\x7F]/u', $body);

        if ($wide === false) {
            return strlen($body);
        }

        $wide_bytes = strlen($body) - strlen((string) preg_replace('/[^\x00-\x7F]/u', '', $body));

        return (int) ceil((strlen($body) - $wide_bytes) / 4) + $wide;
    }

    /**
     * The largest body worth decoding: past 4 bytes a token of
     * `max_input_tokens`, estimateTokens() is over the limit whatever the
     * script.
     */
    public static function maxBodyBytes(): int
    {
        return 4 * (int) config('assistant.max_input_tokens');
    }

    /**
     * @param  mixed $messages The decoded `messages` of the request body.
     * @param  array<int, string> $tool_names
     * @return array<int, \stdClass>
     *
     * @throws \InvalidArgumentException naming what is wrong.
     */
    public static function validate(mixed $messages, array $tool_names): array
    {
        if (! is_array($messages) || $messages === [] || count($messages) > self::MAX_MESSAGES) {
            throw new \InvalidArgumentException('messages must list 1 to '.self::MAX_MESSAGES.' messages.');
        }

        $expected = 'user';

        foreach ($messages as $i => $message) {
            if (! $message instanceof \stdClass || array_diff(array_keys(get_object_vars($message)), ['role', 'content'])) {
                throw new \InvalidArgumentException("messages.{$i} must hold only role and content.");
            }

            if (($message->role ?? null) !== $expected) {
                throw new \InvalidArgumentException("messages.{$i}.role must be {$expected}.");
            }

            if (! is_array($message->content ?? null) || $message->content === []) {
                throw new \InvalidArgumentException("messages.{$i}.content must be a non-empty list of blocks.");
            }

            $allowed = $expected === 'user' ? self::USER_BLOCKS : self::ASSISTANT_BLOCKS;

            foreach ($message->content as $j => $block) {
                self::checkBlock($block, $allowed, $tool_names, "messages.{$i}.content.{$j}");
            }

            $expected = $expected === 'user' ? 'assistant' : 'user';
        }

        if ($expected !== 'assistant') {
            throw new \InvalidArgumentException('The last message must be the user\'s.');
        }

        return $messages;
    }

    /**
     * @param  array<string, array<int, string>|null> $allowed Block type => its keys (USER_BLOCKS, ASSISTANT_BLOCKS).
     */
    private static function checkBlock(mixed $block, array $allowed, array $tool_names, string $path): void
    {
        $type = $block instanceof \stdClass ? ($block->type ?? null) : null;

        if (! is_string($type) || ! array_key_exists($type, $allowed)) {
            throw new \InvalidArgumentException("{$path} has a block type that is not allowed.");
        }

        if (property_exists($block, 'cache_control')) {
            throw new \InvalidArgumentException("{$path} must not carry cache_control.");
        }

        $keys = $allowed[$type];

        if ($keys === null) {
            self::walk($block, $path);

            return;
        }

        if (array_diff(array_keys(get_object_vars($block)), $keys) !== []) {
            throw new \InvalidArgumentException("{$path} carries a key a {$type} block may not.");
        }

        switch ($type) {
            case 'text':
                if (! is_string($block->text ?? null)) {
                    throw new \InvalidArgumentException("{$path}.text must be a string.");
                }

                if (($block->citations ?? null) !== null) {
                    throw new \InvalidArgumentException("{$path} must not carry citations.");
                }
                break;

            case 'thinking':
                if (! is_string($block->thinking ?? null) || ! is_string($block->signature ?? null)) {
                    throw new \InvalidArgumentException("{$path} must carry its thinking and signature.");
                }
                break;

            case 'redacted_thinking':
                if (! is_string($block->data ?? null)) {
                    throw new \InvalidArgumentException("{$path}.data must be a string.");
                }
                break;

            case 'tool_use':
                if (! in_array($block->name ?? null, $tool_names, true)) {
                    throw new \InvalidArgumentException("{$path} calls a tool this conversation does not offer.");
                }

                if (! is_string($block->id ?? null) || ! ($block->input ?? null) instanceof \stdClass) {
                    throw new \InvalidArgumentException("{$path} must carry an id and an input object.");
                }

                if (property_exists($block, 'caller')
                    && (! $block->caller instanceof \stdClass || get_object_vars($block->caller) !== ['type' => 'direct'])) {
                    throw new \InvalidArgumentException("{$path} must be the model's own call.");
                }
                break;

            case 'tool_result':
                if (! is_string($block->tool_use_id ?? null)) {
                    throw new \InvalidArgumentException("{$path}.tool_use_id must be a string.");
                }

                if (property_exists($block, 'is_error') && ! is_bool($block->is_error)) {
                    throw new \InvalidArgumentException("{$path}.is_error must be true or false.");
                }

                // A projected result is a string; a list may hold text
                // parts only, each with nothing but its text.
                $content = $block->content ?? '';

                if (is_array($content)) {
                    foreach ($content as $k => $part) {
                        if (! $part instanceof \stdClass
                            || ($part->type ?? null) !== 'text'
                            || ! is_string($part->text ?? null)
                            || array_diff(array_keys(get_object_vars($part)), ['type', 'text']) !== []) {
                            throw new \InvalidArgumentException("{$path}.content.{$k} may hold text only.");
                        }
                    }
                } elseif (! is_string($content)) {
                    throw new \InvalidArgumentException("{$path}.content must be text.");
                }
                break;
        }
    }

    /**
     * Refuses anything inside an opaque block that could change the request:
     * a cache marker, citations or a source, or an image or document block.
     */
    private static function walk(mixed $value, string $path): void
    {
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $key => $child) {
                if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                    throw new \InvalidArgumentException("{$path} must not carry {$key}.");
                }

                if ($key === 'type' && in_array($child, self::FORBIDDEN_TYPES, true)) {
                    throw new \InvalidArgumentException("{$path} must not hold a {$child} block.");
                }

                self::walk($child, "{$path}.{$key}");
            }
        } elseif (is_array($value)) {
            foreach ($value as $i => $child) {
                self::walk($child, "{$path}.{$i}");
            }
        }
    }
}
