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

namespace App\Http\Controllers;

use App\Http\Requests\Assistant\SendAssistantMessageRequest;
use App\Http\Requests\Assistant\StoreAssistantConsentRequest;
use App\Http\Requests\Assistant\StoreAssistantWriteRequest;
use App\Http\Requests\Assistant\UpdateAssistantWriteRequest;
use App\Jobs\Assistant\StreamAssistantTurn;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantWrite;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Assistant\AssistantBroadcaster;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTranscript;
use App\Services\Assistant\AssistantTurnLog;
use App\Utils\Traits\MakesHash;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The in-app AI assistant.
 *
 * `messages` adds a message to the user's conversation and queues its reply
 * (StreamAssistantTurn), which is delivered on the user's private socket
 * channel as it is written and read back here by id. A user has one message
 * in progress at a time. The client runs the tool calls itself, through the
 * MCP endpoint with the user's own token, and asks the user before every
 * change. `consent` records the user's agreement, and `writes` logs each
 * change the user approved.
 */
class AssistantController extends BaseController
{
    use MakesHash;

    /** The longest client header stored (the string columns' length). */
    private const HEADER_LENGTH = 191;

    /** Consent changes per user per minute. */
    private const CONSENT_PER_MINUTE = 10;

    /**
     * Message reads per user per minute: generous, as a client with no
     * socket polls once a second.
     */
    private const READS_PER_MINUTE = 120;

    /**
     * Adds a message to a conversation (a new one without a
     * `conversation_id`) and queues its reply.
     *
     * The message is the user's words, the results of the lookups the last
     * reply asked for, or both.
     */
    public function messages(SendAssistantMessageRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();
        $requested_at = microtime(true);
        $idempotency_key = strtolower($request->input('idempotency_key'));

        // Every refusal writes the turn's log line too, so a refused message
        // is counted like a served one.
        $refused = fn(JsonResponse $response) => $this->refuseTurn($company_user, $request, $response);

        // Sent again (its answer was lost): the same answer, whatever the
        // limits say now.
        $message = AssistantMessage::query()->ownedBy($company_user)->where('idempotency_key', $idempotency_key)->first();

        if ($message instanceof AssistantMessage) {
            return $this->accepted($message, $user);
        }

        if ($refusal = $this->gate($company_user)) {
            return $refused($refusal);
        }

        $conversation = null;

        if ($request->filled('conversation_id')) {
            $conversation = $this->findConversation($request->input('conversation_id'), $company_user);

            if ($conversation === null) {
                return $refused($this->conversationNotFound());
            }
        }

        // The tools a conversation started with are never swapped for the
        // current ones: the app starts a new conversation on the hashes it
        // is sent.
        $tools_hash = $request->input('tools_hash');

        if (AssistantTools::forHash($tools_hash, AssistantTools::clientVersion()) === null
            || ($conversation !== null && $conversation->tools_hash !== $tools_hash)) {
            return $refused($this->toolsChanged(AssistantTools::clientVersion()));
        }

        // As it was sent: the request's own input is trimmed.
        $body = json_decode($request->getContent());

        try {
            $message = DB::transaction(function () use ($company_user, $conversation, $idempotency_key, $tools_hash, $body) {
                $this->lock($company_user);

                // The same request, twice at once.
                $message = AssistantMessage::query()->ownedBy($company_user)->where('idempotency_key', $idempotency_key)->first();

                if ($message instanceof AssistantMessage) {
                    return $message;
                }

                // Deleted since it was found.
                if ($conversation !== null && ! AssistantConversation::query()->whereKey($conversation->id)->lockForUpdate()->exists()) {
                    return $this->conversationNotFound();
                }

                if ($refusal = $this->notReady($company_user) ?? $this->limited($company_user)) {
                    return $refusal;
                }

                $rows = $conversation === null ? collect() : $conversation->messages()->get();
                $results = array_values((array) ($body->results ?? []));

                $input = AssistantTranscript::input(
                    $rows,
                    $company_user,
                    $results,
                    Str::trim((string) ($body->context ?? '')),
                    Str::trim((string) ($body->text ?? '')),
                );

                if ($input === null) {
                    // Only results it already has: answered as it was then.
                    return $results !== [] ? $rows->last() : $this->invalid('text', 'There is nothing to send.');
                }

                $tokens = AssistantTranscript::estimateTokens($input);

                if ($refusal = $this->tooMuch($company_user, (int) $rows->sum('tokens') + $tokens)) {
                    return $refusal;
                }

                $conversation ??= AssistantConversation::query()->create([
                    'company_id' => $company_user->company_id,
                    'user_id' => $company_user->user_id,
                    'tools_hash' => $tools_hash,
                ]);
                $conversation->touch();

                return $conversation->messages()->create([
                    'company_id' => $company_user->company_id,
                    'user_id' => $company_user->user_id,
                    'idempotency_key' => $idempotency_key,
                    'status' => AssistantMessage::QUEUED,
                    'in_progress' => 1,
                    'attempt' => 1,
                    'input' => $input,
                    'tokens' => $tokens,
                    'queued_at' => now(),
                ]);
            }, 3);
        } catch (\DomainException $e) {
            return $refused($this->invalid('results', $e->getMessage()));
        } catch (DecryptException $e) {
            return $refused($this->conversationNotFound());
        }

        if ($message instanceof JsonResponse) {
            return $refused($message);
        }

        if ($message->wasRecentlyCreated) {
            $this->queue($message, $company_user, $request, $requested_at);
        }

        return $this->accepted($message, $user);
    }

    /**
     * Where a message's reply has got to: its text so far, and the calls it
     * asks the client to run once it is done.
     */
    public function message(string $message_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();
        $key = "assistant:reads:{$company_user->account->key}:{$company_user->user_id}";

        if (RateLimiter::tooManyAttempts($key, self::READS_PER_MINUTE)) {
            return $this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);

        $message = $this->findMessage($message_id, $company_user);

        if ($message === null) {
            return $this->conversationNotFound();
        }

        if ($message->isOverdue()) {
            $this->failOverdue($message);
            $message = $this->findMessage($message_id, $company_user);
        }

        return $message === null ? $this->conversationNotFound() : $this->messageResponse($message);
    }

    /**
     * Writes the reply to the conversation's last message again, when it
     * stopped or failed; any other is answered as it is.
     */
    public function retry(Request $request, string $message_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();
        $requested_at = microtime(true);
        $refused = fn(JsonResponse $response) => $this->refuseTurn($company_user, $request, $response);

        if ($refusal = $this->gate($company_user)) {
            return $refused($refusal);
        }

        $message = $this->findMessage($message_id, $company_user);

        if ($message === null) {
            return $refused($this->conversationNotFound());
        }

        $refusal = DB::transaction(function () use ($company_user, $message) {
            $this->lock($company_user);
            $this->failOverdue($message);

            // Deleted since it was found.
            if (! AssistantConversation::query()->whereKey($message->assistant_conversation_id)->lockForUpdate()->exists()) {
                return $this->conversationNotFound();
            }

            $message->refresh();

            if (! in_array($message->status, [AssistantMessage::STOPPED, AssistantMessage::FAILED], true)
                || $message->conversation->messages()->where('id', '>', $message->id)->exists()) {
                return null;
            }

            if ($refusal = $this->notReady($company_user) ?? $this->limited($company_user)) {
                return $refusal;
            }

            $tokens = AssistantTranscript::estimateTokens($message->input);

            if ($refusal = $this->tooMuch($company_user, (int) $message->conversation->messages()->where('id', '<', $message->id)->sum('tokens') + $tokens)) {
                return $refusal;
            }

            $message->conversation->touch();
            $message->update([
                'status' => AssistantMessage::QUEUED,
                'in_progress' => 1,
                'attempt' => $message->attempt + 1,
                'output' => null,
                'stop_reason' => null,
                'error_type' => null,
                'retry_after' => null,
                'tokens' => $tokens,
                'queued_at' => now(),
            ]);

            return null;
        }, 3);

        if ($refusal instanceof JsonResponse) {
            return $refused($refusal);
        }

        if ($message->wasChanged('attempt')) {
            $this->queue($message, $company_user, $request, $requested_at);
        }

        return $this->accepted($message, $user);
    }

    /**
     * Stops a message's reply: the text shown so far is kept, and the user
     * can send another at once. Idempotent.
     */
    public function stop(string $message_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $message = $this->findMessage($message_id, $user->co_user());

        // Its job hangs up on Anthropic at its next look.
        $ended = $message !== null && AssistantMessage::end($message->id, $message->attempt, AssistantMessage::STOPPED);
        $message = $this->findMessage($message_id, $user->co_user());

        if ($message === null) {
            return $this->conversationNotFound();
        }

        if ($ended && $message->output !== null) {
            $message->update(['tokens' => $message->tokens + AssistantTranscript::estimateTokens($message->output)]);
        }

        return $this->messageResponse($message);
    }

    /**
     * Deletes a conversation. Idempotent.
     */
    public function deleteConversation(string $conversation_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        // Tried again if its job is saving a reply.
        DB::transaction(fn() => $this->findConversation($conversation_id, $user->co_user())?->delete(), 3);

        return response()->noContent();
    }

    /**
     * Records that the user agreed to the current consent text.
     */
    public function consent(StoreAssistantConsentRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();

        if ($throttled = $this->throttleConsent($company_user)) {
            return $throttled;
        }

        $current = (int) config('assistant.consent_version');

        if ($request->integer('version') < $current) {
            return $this->refuse(426, 'client_too_old', 'Update the app to see the current terms.');
        }

        if ($request->integer('version') > $current) {
            return $this->invalid('version', 'Unknown consent version.');
        }

        $reason = AssistantGate::unavailableReason($company_user);

        if ($reason !== null) {
            return $this->refuse(403, $reason === 'plan' ? 'plan_required' : 'assistant_disabled', 'The assistant is not available.');
        }

        $company_user->assistant_consent = (object) [
            'version' => $current,
            'at' => now()->toIso8601String(),
            'locale' => app()->getLocale(),
            'platform' => (string) $this->clientHeader($request, 'X-CLIENT-PLATFORM'),
            'client_version' => (string) $this->clientHeader($request, 'X-CLIENT-VERSION'),
        ];
        $company_user->save();

        return response()->json(['assistant' => AssistantGate::availability($company_user)]);
    }

    /**
     * Withdraws the user's consent ("Turn off for me") and deletes their
     * conversations.
     */
    public function withdrawConsent()
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();

        if ($throttled = $this->throttleConsent($company_user)) {
            return $throttled;
        }

        DB::transaction(function () use ($company_user) {
            $this->lock($company_user);
            // As it is now, or a second try at this would save nothing.
            $company_user->refresh();
            $company_user->assistant_consent = null;
            $company_user->save();
            AssistantConversation::query()->ownedBy($company_user)->delete();
        }, 3);

        return response()->json(['assistant' => AssistantGate::availability($company_user)]);
    }

    /**
     * Logs a change the user just approved, before the client runs it, and
     * checks the switches that can stop it. No `write_id`, no change.
     */
    public function storeWrite(StoreAssistantWriteRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();

        if ($refusal = $this->gate($company_user)) {
            return $refusal;
        }

        $tool = $request->input('tool');
        $switches = AssistantGate::switches();

        if (! AssistantGate::offersWrites() || in_array($tool, $switches['tools_off'], true)) {
            return $this->refuse(403, 'write_disabled', 'This action is turned off.');
        }

        $client_version = (string) $request->header('X-CLIENT-VERSION', '');

        if (in_array($client_version, $switches['blocked_versions'][$tool] ?? [], true)) {
            return $this->refuse(426, 'client_too_old', 'Update the app to do this.');
        }

        $write = AssistantWrite::query()->create([
            'account_id' => $company_user->account_id,
            'company_id' => $company_user->company_id,
            'user_id' => $company_user->user_id,
            'token_id' => $user->token()?->id,
            'tool' => $tool,
            'ids' => array_values($request->input('ids', [])),
            'tool_use_id' => $request->input('tool_use_id'),
            'args_hash' => $request->input('args_hash'),
            'client_version' => $this->clientHeader($request, 'X-CLIENT-VERSION'),
            'client_platform' => $this->clientHeader($request, 'X-CLIENT-PLATFORM'),
        ]);

        return response()->json(['write_id' => $write->hashed_id]);
    }

    /**
     * Records how a logged change ended.
     */
    public function updateWrite(UpdateAssistantWriteRequest $request, string $write_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();

        $id = $this->decodePrimaryKey($write_id);

        if (! is_numeric($id)) {
            throw new ModelNotFoundException();
        }

        $write = AssistantWrite::query()
            ->where('id', $id)
            ->where('company_id', $company_user->company_id)
            ->where('user_id', $company_user->user_id)
            ->firstOrFail();

        $executed = array_values((array) $request->input('executed_ids', []));
        $skipped = array_values((array) $request->input('skipped_ids', []));

        // A bulk change can only have changed the records it was logged for
        // (a create reports the record it made, and a bulk change also the
        // ones it skipped before it ran).
        if (! in_array($write->tool, AssistantTools::CREATE_TOOLS, true) && array_diff($executed, (array) $write->ids) !== []) {
            return $this->invalid('executed_ids', 'Those records are not part of this write.');
        }

        // One outcome per write, set in one step: the log is what support
        // reads when a change is questioned.
        $updated = AssistantWrite::query()
            ->where('id', $write->id)
            ->where('status', 'pending')
            ->update([
                'status' => $request->input('outcome'),
                'executed_ids' => json_encode($executed),
                'skipped_ids' => json_encode($skipped),
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            return $this->invalid('outcome', 'This write already has an outcome.');
        }

        $write->refresh();

        return response()->json(['write_id' => $write->hashed_id, 'status' => $write->status]);
    }

    /**
     * The refusal for a user who may not use the assistant right now, or null.
     */
    private function gate(CompanyUser $company_user): ?JsonResponse
    {
        $error_type = AssistantGate::refusal($company_user);

        return $error_type === null ? null : $this->refuse(403, $error_type, match ($error_type) {
            'plan_required' => 'The assistant needs a Pro or Enterprise plan.',
            'consent_required' => 'Agree to the assistant\'s terms first.',
            default => 'The assistant is not available.',
        });
    }

    /**
     * The refusal of a conversation pinned to a tool set it can no longer
     * have, with the hashes of the sets this app is offered now.
     */
    private function toolsChanged(?string $client_version): JsonResponse
    {
        return response()->json([
            'message' => 'The assistant changed. Start a new conversation.',
            'error_type' => 'tools_changed',
            'tools_hash' => AssistantTools::hash(AssistantGate::offersWrites(), $client_version),
            'tools_hash_read' => AssistantTools::hash(false, $client_version),
        ], 409);
    }

    /**
     * Consent changes are limited per user, on a bucket of their own (the
     * route-level `throttle` shares one across routes and keys by token).
     */
    private function throttleConsent(CompanyUser $company_user): ?JsonResponse
    {
        $key = "assistant:consent:{$company_user->account->key}:{$company_user->user_id}";

        if (RateLimiter::tooManyAttempts($key, self::CONSENT_PER_MINUTE)) {
            return $this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);

        return null;
    }

    /**
     * A client header as stored: printable ASCII only, cut to the column's
     * length, so a long or odd header can not fail the insert; null when
     * empty.
     */
    private function clientHeader(Request $request, string $name): ?string
    {
        $value = substr((string) preg_replace('/[^\x20-\x7E]/', '', (string) $request->header($name, '')), 0, self::HEADER_LENGTH);

        return $value === '' ? null : $value;
    }

    /**
     * Makes the user's requests that change a conversation take turns. First
     * in a transaction, so what it reads next is what the last one left.
     */
    private function lock(CompanyUser $company_user): void
    {
        DB::table('company_user')
            ->where('company_id', $company_user->company_id)
            ->where('user_id', $company_user->user_id)
            ->lockForUpdate()
            ->first(['id']);
    }

    /**
     * The refusal of a message while another is in progress (or the consent
     * was withdrawn since it was checked), or null.
     */
    private function notReady(CompanyUser $company_user): ?JsonResponse
    {
        $current = $company_user->fresh();

        if (! $current instanceof CompanyUser || ! AssistantGate::hasConsent($current)) {
            return $this->refuse(403, 'consent_required', 'Agree to the assistant\'s terms first.');
        }

        $running = AssistantMessage::query()->ownedBy($company_user)->where('in_progress', 1)->first();

        if ($running === null || $this->failOverdue($running)) {
            return null;
        }

        return response()->json([
            'message' => 'Another reply is in progress.',
            'error_type' => 'message_in_progress',
            'message_id' => $running->hashed_id,
        ], 409);
    }

    /**
     * Ends [$message] if its job was lost or killed.
     *
     * @return bool Whether this call ended it.
     */
    private function failOverdue(AssistantMessage $message): bool
    {
        if (! $message->isOverdue()) {
            return false;
        }

        return AssistantMessage::end($message->id, $message->attempt, AssistantMessage::FAILED, [
            'output' => null,
            'error_type' => 'upstream_unavailable',
        ]);
    }

    /**
     * The refusal of a user past a limit on how often, or how much, they may
     * send, or null.
     */
    private function limited(CompanyUser $company_user): ?JsonResponse
    {
        $key = $this->requestsKey($company_user);

        if (RateLimiter::tooManyAttempts($key, (int) config('assistant.requests_per_minute'))) {
            return $this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($key));
        }

        $meter = new AssistantMeter($company_user);

        return match ($meter->refusal()) {
            'month_exhausted' => $this->refuse(429, 'budget_exhausted', 'This month\'s assistant allowance is used up.', (int) ceil(now()->diffInSeconds($meter->monthlyReset()))),
            'budget_exhausted' => $this->refuse(429, 'budget_exhausted', 'Today\'s assistant allowance is used up.', (int) ceil(now()->diffInSeconds(now()->addDay()->startOfDay()))),
            // Never why: the user did nothing to cause it.
            'paused' => $this->refuse(503, 'paused', 'The assistant is paused for now.', (int) ceil(now()->diffInSeconds(AssistantMeter::pausedUntil() ?? now()->addMinute()))),
            default => null,
        };
    }

    /**
     * The refusal of a conversation of [$tokens] (its estimate, which is sent
     * whole every time), or null: then it is counted.
     */
    private function tooMuch(CompanyUser $company_user, int $tokens): ?JsonResponse
    {
        if ($tokens > (int) config('assistant.max_input_tokens')) {
            return $this->refuse(413, 'too_long', 'This conversation is too long. Start a new one.');
        }

        $key = $this->tokensKey($company_user);
        $limit = (int) config('assistant.input_tokens_per_minute');
        $this_minute = $limit > 0 ? (int) RateLimiter::attempts($key) : 0;

        // The first of a minute always passes (max_input_tokens bounds it),
        // so a limit below one conversation can not lock an account out.
        if ($this_minute > 0 && $this_minute + $tokens > $limit) {
            return $this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($key));
        }

        // Counted only now: a message refused for anything else must not use
        // up the minute.
        RateLimiter::hit($this->requestsKey($company_user), 60);

        if ($limit > 0) {
            RateLimiter::increment($key, 60, $tokens);
        }

        return null;
    }

    private function requestsKey(CompanyUser $company_user): string
    {
        return 'assistant:' . $company_user->account->key;
    }

    private function tokensKey(CompanyUser $company_user): string
    {
        return 'assistant:tokens:' . $company_user->account->key;
    }

    /**
     * Queues the job that writes [$message]'s reply.
     */
    private function queue(AssistantMessage $message, CompanyUser $company_user, Request $request, float $requested_at): void
    {
        $job = new StreamAssistantTurn(
            $message->id,
            $message->attempt,
            (string) $company_user->company->db,
            [
                'account_id' => (int) $company_user->account_id,
                'company_id' => (int) $company_user->company_id,
                'user_id' => (int) $company_user->user_id,
            ],
            $requested_at,
            AssistantTurnLog::client($request),
        );

        try {
            if ($job->runsInline()) {
                // The sync connection (no worker) would run the whole reply
                // inside this request: it runs once the 202 is sent instead
                // (the client polls it), and on past a client that hangs up.
                $limit = (int) ini_get('max_execution_time');
                $seconds = $job->timeout + 30;

                app()->terminating(function () use ($limit, $seconds) {
                    ignore_user_abort(true);

                    if ($limit > 0) {
                        set_time_limit($seconds);
                    }
                });

                dispatch($job)->afterResponse();
            } else {
                app(Dispatcher::class)->dispatch($job);
            }
        } catch (\Throwable $e) {
            // The app reads that it failed, and offers to try again.
            AssistantMessage::end($message->id, $message->attempt, AssistantMessage::FAILED, ['error_type' => 'upstream_unavailable', 'retry_after' => 30]);
            $this->logTurn($company_user, $request, ['status' => 202, 'outcome' => AssistantMessage::FAILED, 'error_type' => 'upstream_unavailable', 'queue_error' => get_class($e)]);
        }
    }

    private function accepted(AssistantMessage $message, User $user): JsonResponse
    {
        return response()->json([
            'conversation_id' => $this->encodePrimaryKey($message->assistant_conversation_id),
            'message_id' => $message->hashed_id,
            'attempt' => (int) $message->attempt,
            'channel' => 'private-' . AssistantBroadcaster::channel($user),
            'event' => 'assistant.turn',
        ], 202);
    }

    private function messageResponse(AssistantMessage $message): JsonResponse
    {
        return response()->json([
            'conversation_id' => $this->encodePrimaryKey($message->assistant_conversation_id),
            'message_id' => $message->hashed_id,
            'status' => $message->status,
            'stop_reason' => $message->stop_reason,
            'error_type' => $message->error_type,
            'retry_after' => $message->retry_after,
            'text' => AssistantTranscript::text($message),
            'tool_calls' => AssistantTranscript::toolCalls($message),
        ], 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The user's conversation, or null when it is over, deleted or not theirs.
     */
    private function findConversation(string $id, CompanyUser $company_user): ?AssistantConversation
    {
        return AssistantConversation::query()
            ->ownedBy($company_user)
            ->where('updated_at', '>', AssistantConversation::cutoff())
            ->find($this->decodeId($id));
    }

    /**
     * The user's message, or null when its conversation is over, deleted or
     * not theirs, or it can not be read (the server's key changed).
     */
    private function findMessage(string $id, CompanyUser $company_user): ?AssistantMessage
    {
        $message = AssistantMessage::query()
            ->ownedBy($company_user)
            ->whereHas('conversation', fn($query) => $query->where('updated_at', '>', AssistantConversation::cutoff()))
            ->find($this->decodeId($id));

        try {
            $message?->only(['input', 'output']);
        } catch (DecryptException $e) {
            return null;
        }

        return $message;
    }

    private function decodeId(string $id): int
    {
        $id = $this->decodePrimaryKey($id);

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * Another user's or company's, deleted, or none: never told apart.
     */
    private function conversationNotFound(): JsonResponse
    {
        return $this->refuse(404, 'conversation_not_found', 'This conversation is no longer available.');
    }

    private function refuse(int $status, string $error_type, string $message, ?int $retry_after = null): JsonResponse
    {
        return response()->json(
            ['message' => $message, 'error_type' => $error_type],
            $status,
            $retry_after === null ? [] : ['Retry-After' => (string) max(1, $retry_after)],
        );
    }

    /**
     * A 422 in the validator's shape, with the `error_type` every assistant
     * refusal carries.
     */
    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'error_type' => 'invalid_request',
            'errors' => [$field => [$message]],
        ], 422);
    }

    /**
     * Logs a refused turn (the same line a served one writes, with its
     * status and `error_type`) and returns the refusal.
     */
    private function refuseTurn(CompanyUser $company_user, Request $request, JsonResponse $response): JsonResponse
    {
        $this->logTurn($company_user, $request, [
            'status' => $response->getStatusCode(),
            'error_type' => $response->getData(true)['error_type'] ?? null,
        ]);

        return $response;
    }

    /**
     * One line per turn, with no content (AssistantTurnLog).
     */
    private function logTurn(CompanyUser $company_user, Request $request, array $fields): void
    {
        AssistantTurnLog::write($company_user, $request, $fields);
    }
}
