<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use App\Models\AssistantWrite;
use App\Models\CompanyUser;

/**
 * A stored conversation as the model reads it. The rules Anthropic enforces
 * are kept here:
 *
 * - The user and the model take turns: a message with no reply to keep (it
 *   failed, or was stopped before any text) is joined to the next one.
 * - Every tool call has one result, ahead of any text.
 * - What was sent once is sent the same again: each block's JSON text is
 *   stored once, and only ever joined, never encoded again.
 */
class AssistantTranscript
{
    private const NOT_RUN = 'Not run: the user moved on.';

    private const UNKNOWN = 'The user approved this change, and its outcome is not known. Check whether it was made before anything else.';

    private const NOTHING = '(Nothing was returned.)';

    private const WITHHELD = 'Result withheld: the reply that followed it was refused.';

    private const CUT_SHORT = '(Your last reply was stopped before it finished.)';

    /**
     * The `messages` Anthropic is sent, as JSON text.
     *
     * @param  iterable<AssistantMessage> $rows The conversation's, in order.
     */
    public static function messages(iterable $rows): string
    {
        $messages = [];
        $input = [];

        foreach ($rows as $row) {
            $input[] = substr($row->input, 1, -1);
            $output = self::kept($row);

            if ($output !== null) {
                $messages[] = self::message('user', $input);
                $messages[] = self::message('assistant', [substr($output, 1, -1)]);
                $input = [];
            }
        }

        if (array_filter($input) !== []) {
            $messages[] = self::message('user', $input);
        }

        return '[' . implode(',', $messages) . ']';
    }

    /**
     * The content blocks of the user's next message, as JSON text: a result
     * for each call the last reply made, then their own words.
     *
     * @param  iterable<AssistantMessage> $rows The conversation's, in order.
     * @param  array<int, mixed> $results The app's: tool_use_id, content, is_error.
     * @return string|null Null when there is nothing to send.
     *
     * @throws \DomainException naming what is wrong.
     */
    public static function input(iterable $rows, CompanyUser $company_user, array $results, string $context, string $text): ?string
    {
        [$pending, $known] = self::calls($rows);
        $given = [];

        foreach ($results as $i => $result) {
            $id = $result instanceof \stdClass ? ($result->tool_use_id ?? null) : null;

            if (! is_string($id) || ! is_string($result->content ?? null) || ! is_bool($result->is_error ?? false)) {
                throw new \DomainException("results.{$i} must hold a tool_use_id and its content.");
            }

            if (! isset($known[$id])) {
                throw new \DomainException("results.{$i} is not for a call of this conversation.");
            }

            // One already answered is ignored.
            $given[$id] = $result;
        }

        if ($text === '' && array_intersect_key($given, $pending) === []) {
            return null;
        }

        $approved = AssistantWrite::query()
            ->where('company_id', $company_user->company_id)
            ->where('user_id', $company_user->user_id)
            ->whereIn('tool_use_id', array_keys(array_diff_key($pending, $given)))
            ->pluck('tool_use_id')
            ->all();

        $blocks = [];

        foreach (array_keys($pending) as $id) {
            $result = $given[$id] ?? (object) [
                'content' => in_array($id, $approved, true) ? self::UNKNOWN : self::NOT_RUN,
                'is_error' => true,
            ];

            // Anthropic refuses an error that says nothing.
            $content = $result->content === '' ? self::NOTHING : $result->content;

            $blocks[] = ['type' => 'tool_result', 'tool_use_id' => (string) $id, 'content' => $content]
                + (($result->is_error ?? false) ? ['is_error' => true] : []);
        }

        $last = null;

        foreach ($rows as $row) {
            $last = $row;
        }

        if ($last?->status === AssistantMessage::STOPPED && self::kept($last) !== null) {
            $blocks[] = ['type' => 'text', 'text' => self::CUT_SHORT];
        }

        foreach ([$context, $text] as $words) {
            if ($words !== '') {
                $blocks[] = ['type' => 'text', 'text' => $words];
            }
        }

        return json_encode($blocks, AssistantReply::FLAGS);
    }

    /**
     * What is left of the messages the model declined to answer, so that the
     * next is not declined for them too: no words, and no results but a
     * change's (the app wrote those, and the model must know it was made).
     *
     * @param  iterable<AssistantMessage> $rows The conversation's, in order, the declined one last.
     * @return array<int, string> Message id => its new input.
     */
    public static function afterRefusal(iterable $rows): array
    {
        $trailing = [];
        $names = [];

        foreach ($rows as $row) {
            $output = self::kept($row);

            if ($output === null) {
                $trailing[] = $row;
            } else {
                $trailing = [];
                $names = self::callsIn($output);
            }
        }

        $inputs = [];

        foreach ($trailing as $row) {
            $blocks = [];

            foreach (json_decode($row->input) as $block) {
                if ($block->type !== 'tool_result') {
                    continue;
                }

                if (! in_array($names[$block->tool_use_id] ?? null, AssistantTools::WRITE_TOOLS, true)) {
                    $block->content = self::WITHHELD;
                    $block->is_error = true;
                }

                $blocks[] = $block;
            }

            $inputs[$row->id] = json_encode($blocks, AssistantReply::FLAGS);
        }

        return $inputs;
    }

    /**
     * The text of [$row]'s reply.
     */
    public static function text(AssistantMessage $row): string
    {
        return $row->output === null ? '' : implode('', array_map(
            fn(\stdClass $block) => $block->type === 'text' ? $block->text : '',
            json_decode($row->output),
        ));
    }

    /**
     * The calls [$row]'s reply asks the app to run. Objects, so an empty
     * input stays `{}`.
     *
     * @return array<int, array{id: string, name: string, input: \stdClass}>
     */
    public static function toolCalls(AssistantMessage $row): array
    {
        if ($row->status !== AssistantMessage::DONE || $row->output === null) {
            return [];
        }

        return array_values(array_map(
            fn(\stdClass $block) => ['id' => $block->id, 'name' => $block->name, 'input' => $block->input],
            array_filter(json_decode($row->output), fn(\stdClass $block) => $block->type === 'tool_use'),
        ));
    }

    /**
     * The estimated tokens of [$json]: a token per 4 bytes of ASCII, and one
     * per other character, so a dense script (CJK, about a token a character)
     * is not undercounted. Never below a token per 4 bytes, so maxBodyBytes()
     * refuses nothing this would admit. Text that is not UTF-8 counts a token
     * a byte.
     */
    public static function estimateTokens(string $json): int
    {
        $wide = preg_match_all('/[^\x00-\x7F]/u', $json);

        if ($wide === false) {
            return strlen($json);
        }

        $wide_bytes = strlen($json) - strlen((string) preg_replace('/[^\x00-\x7F]/u', '', $json));

        return (int) ceil((strlen($json) - $wide_bytes) / 4) + $wide;
    }

    /**
     * The largest request worth decoding: past 4 bytes a token of
     * `max_input_tokens`, estimateTokens() is over the limit whatever the
     * script.
     */
    public static function maxBodyBytes(): int
    {
        return 4 * (int) config('assistant.max_input_tokens');
    }

    /**
     * The reply of [$row] the model is shown again, or null.
     */
    private static function kept(AssistantMessage $row): ?string
    {
        return in_array($row->status, [AssistantMessage::DONE, AssistantMessage::STOPPED], true) ? $row->output : null;
    }

    /**
     * @param  array<int, string> $blocks JSON texts of content blocks, to join.
     */
    private static function message(string $role, array $blocks): string
    {
        return '{"role":"' . $role . '","content":[' . implode(',', array_filter($blocks)) . ']}';
    }

    /**
     * The calls waiting for a result, and every call made: id => tool name.
     *
     * @param  iterable<AssistantMessage> $rows
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function calls(iterable $rows): array
    {
        $pending = [];
        $known = [];

        foreach ($rows as $row) {
            foreach (json_decode($row->input) as $block) {
                if ($block->type === 'tool_result') {
                    unset($pending[$block->tool_use_id]);
                }
            }

            $output = self::kept($row);

            if ($output !== null) {
                $pending = self::callsIn($output);
                $known += $pending;
            }
        }

        return [$pending, $known];
    }

    /**
     * @return array<string, string> The tool calls in [$output]: id => tool name.
     */
    private static function callsIn(string $output): array
    {
        $calls = [];

        foreach (json_decode($output) as $block) {
            if ($block->type === 'tool_use') {
                $calls[$block->id] = $block->name;
            }
        }

        return $calls;
    }
}
