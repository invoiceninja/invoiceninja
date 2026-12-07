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
use App\Models\AssistantWrite;
use App\Models\CompanyUser;
use App\Services\Assistant\AssistantConversation;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantLocks;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantPrompt;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTurn;
use App\Services\Assistant\AssistantTurnLog;
use App\Utils\Traits\MakesHash;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The in-app AI assistant.
 *
 * `messages` admits one model turn and queues it (StreamAssistantTurn): the
 * job makes the streaming call to Anthropic and delivers the reply on the
 * user's private socket channel, and `turns/{turn_id}` serves the same
 * messages from the cache to a client that missed some or has no socket.
 * The client runs the tool calls itself, through the MCP endpoint with the
 * user's own token, and asks the user before every change. `consent`
 * records the user's agreement, and `writes` logs each change the user
 * approved.
 */
class AssistantController extends BaseController
{
    use MakesHash;

    /** The longest client header stored (the string columns' length). */
    private const HEADER_LENGTH = 191;

    /** Consent changes per user per minute. */
    private const CONSENT_PER_MINUTE = 10;

    /**
     * Turn reads per user per minute: generous, as a client with no socket
     * polls once a second.
     */
    private const TURN_READS_PER_MINUTE = 120;

    /**
     * Admits one model turn and queues it.
     *
     * The body is `{messages, tools_hash}`: the conversation so far, replayed
     * exactly as the model produced it, and the tool set it started with. The
     * server adds the model, system prompt and tools, so a client can not
     * change them. Every refusal that can be decided here is answered here;
     * an admitted turn is answered 202 with where its messages go.
     */
    public function messages(SendAssistantMessageRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();
        // Time to first byte is measured from here.
        $request_started = microtime(true);

        // Every refusal writes the turn's log line too, so a refused turn is
        // counted like a served one.
        $refused = fn (JsonResponse $response, array $fields = []) => $this->refuseTurn($company_user, $request, $response, $fields);

        if ($refusal = $this->gate($company_user)) {
            return $refused($refusal);
        }

        // Objects, never arrays: `{}` must replay as `{}`.
        $body = json_decode($request->getContent());

        if (! $body instanceof \stdClass) {
            return $refused($this->refuse(422, 'invalid_request', 'The body must be a JSON object.'));
        }

        // The tool sets this app version is offered: a tool newer than the
        // app is left out, its hash is of the rest, and a call to it is
        // refused like a call to an unknown tool.
        $client_version = AssistantTools::clientVersion();
        $names = AssistantTools::namesFor(is_string($body->tools_hash ?? null) ? $body->tools_hash : '', $client_version);

        // A hash of no set this app is offered (the tools changed since the
        // conversation began) is never served the current set in its place:
        // the app starts a new conversation on the hashes it is sent.
        if ($names === null) {
            return $refused($this->toolsChanged($client_version));
        }

        $pinned_writes = array_intersect($names, AssistantTools::WRITE_TOOLS) !== [];

        // Writes switched off: a conversation pinned to the write set is not
        // served it (its hash is public), nor quietly switched to the read
        // set its history may not fit. The app starts a new conversation.
        if ($pinned_writes && ! AssistantGate::offersWrites()) {
            return $refused($this->toolsChanged($client_version));
        }

        $tools = AssistantTools::definitions($pinned_writes, $client_version);

        try {
            $messages = AssistantConversation::validate($body->messages ?? null, array_column($tools, 'name'));
        } catch (\InvalidArgumentException $e) {
            return $refused($this->invalid('messages', $e->getMessage()));
        }

        $input_tokens = AssistantConversation::estimateTokens($request->getContent());

        if ($input_tokens > (int) config('assistant.max_input_tokens')) {
            return $refused($this->refuse(413, 'too_long', 'This conversation is too long. Start a new one.'), ['input_tokens_estimate' => $input_tokens]);
        }

        try {
            $upstream_body = $this->upstreamBody($messages, $tools);
        } catch (\JsonException $e) {
            // A number PHP reads as infinity.
            return $refused($this->invalid('messages', 'The messages can not be sent.'));
        }

        $rate_key = 'assistant:'.$company_user->account->key;

        if (RateLimiter::tooManyAttempts($rate_key, (int) config('assistant.requests_per_minute'))) {
            return $refused($this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($rate_key)));
        }

        // Estimated input tokens per minute, counted once the turn is
        // admitted (below). The first turn of a minute always passes
        // (max_input_tokens bounds it), so a limit below one turn can not
        // lock an account out.
        $token_key = 'assistant:tokens:'.$company_user->account->key;
        $token_limit = (int) config('assistant.input_tokens_per_minute');
        $tokens_this_minute = $token_limit > 0 ? (int) RateLimiter::attempts($token_key) : 0;

        if ($tokens_this_minute > 0 && $tokens_this_minute + $input_tokens > $token_limit) {
            return $refused($this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($token_key)), ['input_tokens_estimate' => $input_tokens]);
        }

        $model = (string) config('assistant.model');
        $meter = new AssistantMeter($company_user);
        // The server's own part of the input (upstreamBody()) is billed too.
        // Only the meter counts it: the limits above are on what is the
        // client's to shorten.
        $prefix_tokens = AssistantConversation::estimateTokens(json_encode($tools).AssistantPrompt::text());
        $reserve = AssistantMeter::estimateMicros($input_tokens + $prefix_tokens);

        $locks = AssistantLocks::acquire($company_user, (string) $request->header('X-Assistant-Session', ''));

        if (is_string($locks)) {
            return $refused(match ($locks) {
                'server' => $this->refuse(503, 'upstream_busy', 'The assistant is busy.', 10),
                'account' => $this->refuse(409, 'stream_in_progress', 'Other replies are in progress on this account.', 10),
                default => $this->refuse(409, 'stream_in_progress', 'Another reply is in progress.', 10),
            });
        }

        try {
            // Admitted, the turn is billed its input at once: a worker killed
            // mid-stream never runs the `finally` that settles it.
            [$reason, $reservation] = $meter->admit($reserve, AssistantMeter::provisionalMicros($input_tokens, $model, $prefix_tokens));
        } catch (\Throwable $e) {
            // Never sent: admit() took back any charge it made.
            AssistantLocks::release($locks);

            return $refused($this->refuse(503, 'upstream_busy', 'The assistant is busy.', 10));
        }

        if ($reason !== null) {
            AssistantLocks::release($locks);

            return $refused(match ($reason) {
                'budget_exhausted' => $this->refuse(429, 'budget_exhausted', 'Today\'s assistant allowance is used up.', (int) now()->diffInSeconds(now()->addDay()->startOfDay())),
                'busy' => $this->refuse(409, 'stream_in_progress', 'Another reply on this account is still running.', 10),
                default => $this->refuse(503, 'upstream_busy', 'The assistant is busy.', 60),
            });
        }

        $turn_id = null;

        try {
            // Counted only now: a turn refused for a held lock or allowance
            // (409, 503) must not spend the minute's budget it was never
            // served.
            RateLimiter::hit($rate_key, 60);

            if ($token_limit > 0) {
                RateLimiter::increment($token_key, 60, $input_tokens);
            }

            // The conversation waits in the cache for the job, never in its
            // payload.
            $turn_id = AssistantTurn::create($company_user, $upstream_body);
            Cache::put(AssistantLocks::userKey($company_user).':turn', $turn_id, AssistantLocks::seconds());

            $job = new StreamAssistantTurn(
                $turn_id,
                (string) $company_user->company->db,
                (int) $company_user->id,
                [
                    'account_id' => (int) $company_user->account_id,
                    'company_id' => (int) $company_user->company_id,
                    'user_id' => (int) $company_user->user_id,
                ],
                AssistantLocks::owners($locks),
                $meter->state(),
                $input_tokens,
                $prefix_tokens,
                $model,
                $request_started,
                AssistantTurnLog::client($request),
            );

            // Listed until its job picks it up, for the sweep to end it if it
            // never does.
            AssistantTurn::queued($job);

            // From here the job owns the locks and the reservation.
            if ($job->runsInline()) {
                // The sync connection (no worker) would run the whole turn
                // inside this request: it runs once the 202 is sent instead
                // (the client polls it), and on past a client that hangs up.
                $limit = (int) ini_get('max_execution_time');

                app()->terminating(function () use ($limit) {
                    ignore_user_abort(true);

                    if ($limit > 0) {
                        set_time_limit(AssistantLocks::seconds() + 30);
                    }
                });

                dispatch($job)->afterResponse();
            } else {
                app(Dispatcher::class)->dispatch($job);
            }
        } catch (\Throwable $e) {
            // Never queued, never sent: not billed.
            $meter->refund();
            $meter->release((string) $reservation);
            AssistantLocks::release($locks);

            if ($turn_id !== null) {
                try {
                    Cache::forget(AssistantLocks::userKey($company_user).':turn');
                    AssistantTurn::pickedUp($turn_id);
                    AssistantTurn::forget($turn_id);
                } catch (\Throwable) {
                    // They expire on their own.
                }
            }

            // The class only: a cache's or a queue's error may carry the
            // conversation.
            return $refused($this->refuse(503, 'upstream_unavailable', 'The assistant could not be reached.', 30), ['queue_error' => get_class($e)]);
        }

        return response()->json([
            'turn_id' => $turn_id,
            // The user's own channel, named for their own account.
            'channel' => 'private-'.AssistantTurn::channel($user),
            'event' => 'assistant.turn',
        ], 202);
    }

    /**
     * The messages of a turn after `after` (a seq; 0 for all), for a client
     * that missed some on the socket or has none. A cheap cache read: not
     * metered, not counted against the assistant's limits, only throttled.
     */
    public function turn(Request $request, string $turn_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();
        $key = "assistant:turns:{$company_user->account->key}:{$company_user->user_id}";

        if (RateLimiter::tooManyAttempts($key, self::TURN_READS_PER_MINUTE)) {
            return $this->refuse(429, 'rate_limited', 'Too many requests.', RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);

        $turn = AssistantTurn::find($turn_id, $company_user);

        if ($turn === null) {
            return $this->turnNotFound();
        }

        return response()->json([
            'turn_id' => $turn_id,
            'messages' => AssistantTurn::messages($turn_id, $turn, (int) $request->query('after', '0')),
            'done' => (bool) $turn['done'],
        ]);
    }

    /**
     * Stops a turn: its job ends it `cancelled` at its next look, billed what
     * it ran. Idempotent.
     */
    public function cancelTurn(string $turn_id)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        if (AssistantTurn::find($turn_id, $user->co_user()) === null) {
            return $this->turnNotFound();
        }

        AssistantTurn::cancel($turn_id, 'cancelled');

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
     * Withdraws the user's consent ("Turn off for me").
     */
    public function withdrawConsent(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company_user = $user->co_user();

        if ($throttled = $this->throttleConsent($company_user)) {
            return $throttled;
        }

        $company_user->assistant_consent = null;
        $company_user->save();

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
        if (AssistantGate::switches()['off']) {
            return $this->refuse(403, 'assistant_disabled', 'The assistant is turned off.');
        }

        $reason = AssistantGate::unavailableReason($company_user);

        if ($reason === 'plan') {
            return $this->refuse(403, 'plan_required', 'The assistant needs a Pro or Enterprise plan.');
        }

        if ($reason !== null) {
            return $this->refuse(403, 'assistant_disabled', 'The assistant is not available.');
        }

        if (! AssistantGate::hasConsent($company_user)) {
            return $this->refuse(403, 'consent_required', 'Agree to the assistant\'s terms first.');
        }

        return null;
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
     * The JSON body for Anthropic. The conversation's blocks are the client's
     * own objects, encoded back unchanged.
     *
     * @param  array<int, \stdClass> $messages
     * @param  array<int, array<string, mixed>> $tools
     */
    private function upstreamBody(array $messages, array $tools): string
    {
        $fallback = (string) config('assistant.fallback_model');

        return json_encode([
            'model' => config('assistant.model'),
            'max_tokens' => (int) config('assistant.max_tokens'),
            'stream' => true,
            // Tools, then the system prompt: both fixed, so one cached prefix
            // serves every account. The top-level marker caches the history.
            'tools' => $tools,
            'tool_choice' => ['type' => 'auto'],
            'system' => [[
                'type' => 'text',
                'text' => AssistantPrompt::text(),
                'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h'],
            ]],
            'cache_control' => ['type' => 'ephemeral'],
            'thinking' => [
                'type' => 'adaptive',
                'block_binding' => ['prefix_mismatch_behavior' => config('assistant.prefix_mismatch_behavior')],
            ],
            'output_config' => ['effort' => config('assistant.effort')],
        ] + ($fallback === '' ? [] : ['fallbacks' => [['model' => $fallback]]]) + [
            'messages' => $messages,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * A turn that is not there for this user: another user's or company's,
     * expired, or none — never told apart.
     */
    private function turnNotFound(): JsonResponse
    {
        return $this->refuse(404, 'turn_not_found', 'This reply is no longer available.');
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
     *
     * @param  array<string, mixed> $fields More figures for the line.
     */
    private function refuseTurn(CompanyUser $company_user, Request $request, JsonResponse $response, array $fields = []): JsonResponse
    {
        $this->logTurn($company_user, $request, array_merge([
            'status' => $response->getStatusCode(),
            'error_type' => $response->getData(true)['error_type'] ?? null,
        ], $fields));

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
