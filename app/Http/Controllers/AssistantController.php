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
use App\Models\AssistantWrite;
use App\Models\CompanyUser;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantConversation;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantPrompt;
use App\Services\Assistant\AssistantRelay;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTurnLog;
use App\Utils\Traits\MakesHash;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The in-app AI assistant.
 *
 * `messages` relays one model turn to Anthropic as a stream; the client runs
 * the tool calls itself, through the MCP endpoint with the user's own token,
 * and asks the user before every change. `consent` records the user's
 * agreement, and `writes` logs each change the user approved.
 */
class AssistantController extends BaseController
{
    use MakesHash;

    /**
     * Seconds a stream lock's heartbeat lasts without a refresh; a lock whose
     * heartbeat lapsed is taken back. A stream beats every 5 s, but a write
     * to a slow client can block for as long as nginx's send_timeout (60 s
     * by default) before nginx gives up on the client, and a stream blocked
     * that long is alive: 5 + 60 = 65 s between two beats at worst, so the
     * heartbeat outlasts it by 25 s and its lock is never taken from under
     * it. The turn's reservation lives longer still, as it is refreshed less
     * often (AssistantMeter::RESERVATION_SECONDS). Raise both with a longer
     * send_timeout.
     */
    private const BEAT_SECONDS = 90;

    /** Seconds between two heartbeats of a running stream's locks. */
    private const BEAT_EVERY_SECONDS = 5;

    /** The longest client header stored (the string columns' length). */
    private const HEADER_LENGTH = 191;

    /** Consent changes per user per minute. */
    private const CONSENT_PER_MINUTE = 10;

    /**
     * Relays one model turn.
     *
     * The body is `{messages, tools_hash}`: the conversation so far, replayed
     * exactly as the model produced it, and the tool set it started with. The
     * server adds the model, system prompt and tools, so a client can not
     * change them.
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
        $reserve = AssistantMeter::estimateMicros($input_tokens);

        $locks = $this->acquireStreamLocks($company_user, (string) $request->header('X-Assistant-Session', ''));

        if ($locks instanceof JsonResponse) {
            return $refused($locks);
        }

        try {
            // Admitted, the turn is billed its input at once: a worker killed
            // mid-stream never runs the `finally` that settles it.
            [$reason, $reservation] = $meter->admit($reserve, AssistantMeter::provisionalMicros($input_tokens, $model));
        } catch (\Throwable $e) {
            // Never sent: admit() took back any charge it made.
            $meter->refund();
            $this->releaseLocks($locks);

            return $refused($this->refuse(503, 'upstream_busy', 'The assistant is busy.', 10));
        }

        if ($reason !== null) {
            $this->releaseLocks($locks);

            return $refused(match ($reason) {
                'budget_exhausted' => $this->refuse(429, 'budget_exhausted', 'Today\'s assistant allowance is used up.', (int) now()->diffInSeconds(now()->addDay()->startOfDay())),
                'busy' => $this->refuse(409, 'stream_in_progress', 'Another reply on this account is still running.', 10),
                default => $this->refuse(503, 'upstream_busy', 'The assistant is busy.', 60),
            });
        }

        // Counted only now: a turn refused for a held lock or allowance (409,
        // 503) must not spend the minute's budget it was never served.
        RateLimiter::hit($rate_key, 60);

        if ($token_limit > 0) {
            RateLimiter::increment($token_key, 60, $input_tokens);
        }

        $started = microtime(true);

        try {
            $upstream = app(AnthropicClient::class)->send($this->upstreamBody($messages, $tools));
        } catch (\Throwable $e) {
            // Never served: not billed.
            $meter->refund();
            $this->releaseStream($meter, $reservation, $locks);

            // The transport's own reason (a curl error), never a body.
            return $refused(
                $this->refuse(503, 'upstream_unavailable', 'The assistant could not be reached.', 30),
                ['upstream_error' => $e->getMessage(), 'seconds' => microtime(true) - $started],
            );
        }

        if ($upstream->status() !== 200) {
            $error = json_decode($upstream->body(), true)['error'] ?? [];
            $upstream->close();
            $meter->refund();
            $this->releaseStream($meter, $reservation, $locks);
            [$status, $error_type, $retry_after] = $this->upstreamRefusal($upstream->status(), is_array($error) ? $error : []);

            return $refused($this->refuse($status, $error_type, 'The assistant could not answer.', $retry_after), [
                'upstream_status' => $upstream->status(),
                'upstream_error' => $error['type'] ?? null,
                'request_id' => $upstream->header('request-id'),
                'seconds' => microtime(true) - $started,
            ]);
        }

        $user_key = $this->userStreamKey($company_user);
        $deadline = $started + (int) config('assistant.stream_seconds');
        $request_id = $upstream->header('request-id');

        return response()->stream(function () use ($upstream, $meter, $input_tokens, $reservation, $locks, $user_key, $company_user, $request, $model, $started, $request_started, $deadline, $request_id) {
            ignore_user_abort(true);

            $summary = null;
            $checked_at = 0.0;
            $beat_at = 0.0;
            $extended_at = microtime(true);
            $cancelled = false;
            $write = function (string $bytes) {
                echo $bytes;

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();
            };

            try {
                // The upstream's answer may have taken a while: the
                // reservation starts its life again with the stream.
                $meter->extend($reservation);
                $extended_at = microtime(true);

                $relay = new AssistantRelay(
                    $upstream,
                    $deadline,
                    function () use ($user_key, &$checked_at, &$cancelled) {
                        if (! $cancelled && microtime(true) - $checked_at >= 1) {
                            $checked_at = microtime(true);
                            $cancelled = Cache::get("{$user_key}:cancel") === true;
                        }

                        return $cancelled;
                    },
                    fn () => connection_aborted() === 1,
                    function () use ($locks, $meter, $reservation, &$beat_at, &$extended_at) {
                        if (microtime(true) - $beat_at >= self::BEAT_EVERY_SECONDS) {
                            $beat_at = microtime(true);
                            $this->beat($locks);
                        }

                        // The reservation lives as long as the stream beats.
                        if (microtime(true) - $extended_at >= AssistantMeter::EXTEND_SECONDS) {
                            $extended_at = microtime(true);
                            $meter->extend($reservation);
                        }
                    },
                );

                $summary = $relay->run($write);
            } catch (\Throwable $e) {
                // The reason only, never content.
                Log::warning('assistant relay failed: '.$e->getMessage());
                $write(AssistantRelay::errorEvent('api_error', 'The reply was cut off.'));
            } finally {
                // The cost is recorded and the reservation dropped before the
                // locks go, so a turn that takes the freed lock never sees
                // this one's reservation; each step swallows its own failure,
                // so the locks are always released.
                $cost = 0;

                try {
                    $cost = $meter->record(
                        $summary['usage'] ?? [],
                        $summary['model'] ?? $model,
                        $summary['writes_proposed'] ?? 0,
                        $meter->cutOff($summary, $model, $input_tokens),
                        $summary['reads_proposed'] ?? 0,
                    );
                } catch (\Throwable $e) {
                    nlog('assistant usage not recorded: '.$e->getMessage());
                }

                $this->releaseStream($meter, $reservation, $locks);

                $this->logTurn($company_user, $request, [
                    'status' => 200,
                    'error_type' => null,
                    'stop_reason' => $summary['stop_reason'] ?? null,
                    'ended_by' => $summary['ended_by'] ?? 'error',
                    'model' => $summary['model'] ?? null,
                    'cost_micros' => $cost,
                    'input_tokens' => $summary['usage']['input_tokens'] ?? null,
                    'cache_read_tokens' => $summary['usage']['cache_read_input_tokens'] ?? null,
                    'output_tokens' => $summary['usage']['output_tokens'] ?? null,
                    'cache_read_percent' => AssistantMeter::cacheReadPercent($summary['usage'] ?? []),
                    'writes_proposed' => $summary['writes_proposed'] ?? 0,
                    'reads_proposed' => $summary['reads_proposed'] ?? 0,
                    // From the request's start to the first upstream bytes
                    // relayed; null when nothing was.
                    'ttfb_ms' => isset($summary['first_byte_at']) ? (int) round(($summary['first_byte_at'] - $request_started) * 1000) : null,
                    'request_id' => $request_id,
                    'seconds' => microtime(true) - $started,
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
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
        if ($write->tool !== 'create_invoice' && array_diff($executed, (array) $write->ids) !== []) {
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
            'fallbacks' => 'default',
            'messages' => $messages,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Takes the stream locks: one stream per user and company (a newer
     * stream from the same install replaces an older one), a few per
     * account, and a share of this server.
     *
     * Each lock carries a heartbeat its stream refreshes every few seconds
     * (beat()). A lock whose heartbeat stopped belongs to a worker that died
     * mid-stream (a reload, an OOM kill) and never ran its `finally`: it is
     * taken back instead of holding the slot for the lock's whole life.
     *
     * @return array<string, Lock>|JsonResponse Keyed by lock name.
     */
    private function acquireStreamLocks(CompanyUser $company_user, string $session): array|JsonResponse
    {
        $seconds = (int) config('assistant.stream_seconds') + 10;
        $user_key = $this->userStreamKey($company_user);
        $user_lock = $this->takeLock($user_key, $seconds);

        if (! $user_lock) {
            // The same install asking again: the app restarted, or the user
            // sent a new message. Ask the old stream to stop and take over.
            if ($session === '' || Cache::get("{$user_key}:session") !== $session) {
                return $this->refuse(409, 'stream_in_progress', 'Another reply is in progress.', 10);
            }

            Cache::put("{$user_key}:cancel", true, 30);
            $user_lock = Cache::lock($user_key, $seconds);

            try {
                $user_lock->block(8);
            } catch (LockTimeoutException $e) {
                // Not taken over: the old stream must not stop for a
                // replacement that never came.
                Cache::forget("{$user_key}:cancel");

                return $this->refuse(409, 'stream_in_progress', 'Another reply is in progress.', 10);
            }

            Cache::put("{$user_key}:beat", time(), self::BEAT_SECONDS);
        }

        Cache::put("{$user_key}:session", $session, $seconds);
        Cache::forget("{$user_key}:cancel");

        $account_lock = $this->firstFreeLock("assistant:account:{$company_user->account->key}", (int) config('assistant.max_streams_per_account'), $seconds);

        if (! $account_lock) {
            $this->releaseLocks([$user_key => $user_lock]);

            return $this->refuse(409, 'stream_in_progress', 'Other replies are in progress on this account.', 10);
        }

        // Per server: max_streams is a share of this server's workers.
        $server_lock = $this->firstFreeLock('assistant:server:'.gethostname(), (int) config('assistant.max_streams'), $seconds);

        if (! $server_lock) {
            $this->releaseLocks([$user_key => $user_lock] + $account_lock);

            return $this->refuse(503, 'upstream_busy', 'The assistant is busy.', 10);
        }

        return [$user_key => $user_lock] + $account_lock + $server_lock;
    }

    /**
     * Takes [$name], or a lock on it whose heartbeat stopped.
     */
    private function takeLock(string $name, int $seconds): ?Lock
    {
        $lock = Cache::lock($name, $seconds);

        if (! $lock->get()) {
            if (Cache::has("{$name}:beat")) {
                return null;
            }

            // Its holder died without releasing it. One request takes it
            // back at a time, and checks again once it may: two that both
            // saw no heartbeat must not each release the other's fresh lock.
            if (! Cache::add("{$name}:steal", 1, 5)) {
                return null;
            }

            try {
                // Another request may have taken it and beaten since.
                // @phpstan-ignore if.alwaysFalse (the cache changes between the two reads)
                if (Cache::has("{$name}:beat")) {
                    return null;
                }

                Cache::lock($name)->forceRelease();
                $lock = Cache::lock($name, $seconds);

                if (! $lock->get()) {
                    return null;
                }
            } finally {
                Cache::forget("{$name}:steal");
            }
        }

        Cache::put("{$name}:beat", time(), self::BEAT_SECONDS);

        return $lock;
    }

    /**
     * @return array<string, Lock>|null
     */
    private function firstFreeLock(string $prefix, int $slots, int $seconds): ?array
    {
        for ($slot = 0; $slot < $slots; $slot++) {
            $name = "{$prefix}:{$slot}";

            if ($lock = $this->takeLock($name, $seconds)) {
                return [$name => $lock];
            }
        }

        return null;
    }

    /**
     * Refreshes the stream locks' heartbeats.
     *
     * @param  array<string, Lock> $locks
     */
    private function beat(array $locks): void
    {
        foreach ($locks as $name => $lock) {
            // A lock taken back from this stream (it stalled past the
            // heartbeat) is another's now: never beat for it.
            if ($this->owns($lock)) {
                Cache::put("{$name}:beat", time(), self::BEAT_SECONDS);
            }
        }
    }

    /**
     * Whether this process still holds [$lock]. Every lock the framework's
     * cache stores hand out can tell; one that can not is taken for held.
     */
    private function owns(Lock $lock): bool
    {
        return ! $lock instanceof \Illuminate\Cache\Lock || $lock->isOwnedByCurrentProcess();
    }

    /**
     * Drops the turn's reservation, then its locks (the order of the
     * stream's `finally`): a turn that takes a freed lock never sees this
     * one's reservation.
     *
     * @param  array<string, Lock> $locks
     */
    private function releaseStream(AssistantMeter $meter, string $reservation, array $locks): void
    {
        $meter->release($reservation);
        $this->releaseLocks($locks);
    }

    /**
     * Releases the locks in the reverse of the order they were taken
     * (server, account, user): a same-session takeover waits only on the
     * user lock, so by the time it has that the old stream's account and
     * server slots are free too, and it is not refused for them.
     *
     * @param  array<string, Lock> $locks
     */
    private function releaseLocks(array $locks): void
    {
        foreach (array_reverse($locks, true) as $name => $lock) {
            try {
                // Only an owner clears the heartbeat, and before letting go:
                // a waiting request can take the lock the moment it is free
                // and write its own beat, which a later forget would erase.
                // A lock taken over (or emptied by a cache:clear) may beat
                // for another stream now, so it is left alone.
                if ($this->owns($lock)) {
                    Cache::forget("{$name}:beat");
                }
                $lock->release();
            } catch (\Throwable $e) {
                // It expires on its own.
            }
        }
    }

    /**
     * Keyed by the company key: numeric ids repeat across hosted databases,
     * and a user id is unique within a company.
     */
    private function userStreamKey(CompanyUser $company_user): string
    {
        return "assistant:user:{$company_user->company->company_key}:{$company_user->user_id}";
    }

    /**
     * Maps an upstream refusal to the status and `error_type` the client
     * reads.
     *
     * @return array{0: int, 1: string, 2: int|null}
     */
    private function upstreamRefusal(int $status, array $error): array
    {
        $type = $error['type'] ?? '';

        if (in_array($status, [429, 529], true) || in_array($type, ['rate_limit_error', 'overloaded_error'], true)) {
            return [503, 'upstream_busy', 30];
        }

        if ($status === 400 && str_contains(strtolower((string) ($error['message'] ?? '')), 'too long')) {
            return [413, 'too_long', null];
        }

        return [502, 'upstream_unavailable', 30];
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
