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
 * can contain are accepted: no system prompt, cache markers or images from
 * the client, and every tool call names a tool of the conversation's set.
 */
class AssistantConversation
{
    private const MAX_MESSAGES = 400;

    private const USER_BLOCKS = ['text', 'tool_result'];

    private const ASSISTANT_BLOCKS = ['text', 'thinking', 'redacted_thinking', 'tool_use', 'fallback'];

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

    private static function checkBlock(mixed $block, array $allowed, array $tool_names, string $path): void
    {
        $type = $block instanceof \stdClass ? ($block->type ?? null) : null;

        if (! in_array($type, $allowed, true)) {
            throw new \InvalidArgumentException("{$path} has a block type that is not allowed.");
        }

        if (property_exists($block, 'cache_control')) {
            throw new \InvalidArgumentException("{$path} must not carry cache_control.");
        }

        switch ($type) {
            case 'text':
                if (! is_string($block->text ?? null)) {
                    throw new \InvalidArgumentException("{$path}.text must be a string.");
                }
                break;

            case 'tool_use':
                if (! in_array($block->name ?? null, $tool_names, true)) {
                    throw new \InvalidArgumentException("{$path} calls a tool this conversation does not offer.");
                }
                break;

            case 'tool_result':
                // A projected result is a string; a list may hold text only.
                $content = $block->content ?? '';

                if (is_array($content)) {
                    foreach ($content as $part) {
                        if (! $part instanceof \stdClass || ($part->type ?? null) !== 'text' || property_exists($part, 'cache_control')) {
                            throw new \InvalidArgumentException("{$path}.content may hold text only.");
                        }
                    }
                } elseif (! is_string($content)) {
                    throw new \InvalidArgumentException("{$path}.content must be text.");
                }
                break;
        }
    }
}
