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

namespace App\Jobs\Assistant;

use App\Libraries\MultiDB;
use App\Models\Account;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantLocks;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantRelay;
use App\Services\Assistant\AssistantSentryScrubber;
use App\Services\Assistant\AssistantTurn;
use App\Services\Assistant\AssistantTurnLog;
use App\Services\Assistant\AssistantTurnStream;
use App\Services\Assistant\UpstreamResponse;
use App\Utils\Ninja;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Runs one admitted assistant turn: the one streaming call to Anthropic,
 * relayed as numbered messages to the turn's cache entry and the user's
 * private channel (AssistantTurnStream), then metered.
 *
 * The request that admitted the turn hands over its locks (by their owner
 * tokens) and its reservation and provisional charge (AssistantMeter's
 * state); this job beats them while the turn runs and releases them when it
 * ends: the reservation first, then the locks in reverse, then the last
 * message — so a client that hears `done` finds them free. The conversation
 * is not in the payload: it waits in the cache (AssistantTurn::takeBody()),
 * so neither the queue nor a failed job's row carries it.
 *
 * Never retried (`tries` 1): a second attempt would bill and deliver the
 * turn twice, and a job delivered twice runs once (AssistantTurn::claim()).
 * A worker killed mid-turn never runs the `finally`: the turn keeps its
 * provisional charge, its locks and reservation free themselves on their
 * heartbeat, and the client ends it on its own deadline; a timeout runs
 * failed(), which frees them at once. A job that never runs at all (lost by
 * its queue, or its process killed before it started) is ended unbilled by
 * the sweep (SweepAssistantTurns, abandon()).
 *
 * On the `sync` connection (upstream's default: a server with no worker)
 * the controller runs the job after the response is sent, so the 202 goes
 * first and the client polls the turn.
 */
class StreamAssistantTurn implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Seconds past a turn's wait for a worker (queueWaitSeconds()) after
     * which the sweep ends it as never run.
     */
    public const SWEEP_MARGIN_SECONDS = 60;

    /** Seconds of `stream_seconds` a wait for a worker must leave: a turn sent with fewer would be cut off, and billed. */
    private const LEAST_SECONDS = 45;

    /** Seconds between two checks of the turn's cancel flag. */
    private const CANCEL_CHECK_SECONDS = 0.25;

    public $tries = 1;

    public $maxExceptions = 1;

    public $failOnTimeout = true;

    public $timeout;

    /**
     * @param  string $turn_id
     * @param  string $db The company's database.
     * @param  int $company_user_id
     * @param  array{account_id: int, company_id: int, user_id: int} $ids The company user's: to refund and end the turn of a user who left the company meanwhile.
     * @param  array<string, string> $lock_owners The turn's locks: name => owner token (AssistantLocks::owners()).
     * @param  array{reservation_id: ?string, reserve_micros: int, charged_at: ?string} $meter_state AssistantMeter::state().
     * @param  int $input_tokens The estimate the turn was admitted on.
     * @param  int $prefix_tokens The estimate of the tools and the prompt sent with it.
     * @param  string $model The model the turn is sent to.
     * @param  float $requested_at When the request arrived (microtime): the turn's deadline and time to first byte count from it.
     * @param  array{client_version: string, client_platform: string} $client For the turn log (AssistantTurnLog::client()).
     */
    public function __construct(
        public string $turn_id,
        public string $db,
        public int $company_user_id,
        public array $ids,
        public array $lock_owners,
        public array $meter_state,
        public int $input_tokens,
        public int $prefix_tokens,
        public string $model,
        public float $requested_at,
        public array $client,
    ) {
        $this->timeout = (int) config('assistant.stream_seconds') + 30;
        $this->onQueue(config('assistant.queue'));
    }

    /**
     * Seconds a turn may wait for a worker (`assistant.queue_wait_seconds`;
     * unset, 60 on hosted and 120 on a self-hosted server, whose worker may
     * be a cron job that starts once a minute), LEAST_SECONDS short of the
     * turn's own deadline at most. One that waited longer is not sent (busy,
     * try again): its client has waited long enough. The locks' first
     * heartbeat and the reservation outlast it
     * (AssistantLocks::admittedBeatSeconds(), AssistantMeter::admittedSeconds()).
     */
    public static function queueWaitSeconds(): int
    {
        $seconds = config('assistant.queue_wait_seconds');

        if ($seconds === null || $seconds === '') {
            $seconds = Ninja::isHosted() ? 60 : 120;
        }

        return max(1, min((int) $seconds, (int) config('assistant.stream_seconds') - self::LEAST_SECONDS));
    }

    /**
     * Whether this job's connection runs it inline (`sync`): dispatched
     * there, the whole turn would run inside the request that admitted it.
     */
    public function runsInline(): bool
    {
        $connection = $this->connection ?? config('queue.default');

        return config("queue.connections.{$connection}.driver") === 'sync';
    }

    /**
     * The job's arguments, by name: what the sweep needs to end this turn
     * if the job never runs (AssistantTurn::queued()).
     *
     * @return array<string, mixed>
     */
    public function arguments(): array
    {
        return [
            'turn_id' => $this->turn_id,
            'db' => $this->db,
            'company_user_id' => $this->company_user_id,
            'ids' => $this->ids,
            'lock_owners' => $this->lock_owners,
            'meter_state' => $this->meter_state,
            'input_tokens' => $this->input_tokens,
            'prefix_tokens' => $this->prefix_tokens,
            'model' => $this->model,
            'requested_at' => $this->requested_at,
            'client' => $this->client,
        ];
    }

    public function handle(): void
    {
        // Once: a job delivered twice, or a turn the sweep already ended,
        // does nothing.
        if (! AssistantTurn::claim($this->turn_id)) {
            return;
        }

        AssistantTurn::pickedUp($this->turn_id);
        MultiDB::setDb($this->db);
        AssistantSentryScrubber::markJob();

        $locks = AssistantLocks::restore($this->lock_owners);
        $company_user = CompanyUser::query()->find($this->company_user_id);

        if (! $company_user instanceof CompanyUser) {
            // The user left the company while the turn waited: never sent,
            // never billed, and told so.
            $this->endUnsent($this->departed(), $locks, ['refused', 'assistant_disabled', null], 'user_left');

            return;
        }

        $started = microtime(true);
        $meter = AssistantMeter::restore($company_user, $this->meter_state);
        $reservation = (string) ($this->meter_state['reservation_id'] ?? '');
        $stream = new AssistantTurnStream($this->turn_id, AssistantTurn::owner($company_user), AssistantTurn::channel($company_user->user));
        $user_key = AssistantLocks::userKey($company_user);

        // Billed once the upstream answered 200; refunded otherwise.
        $sent = false;
        $summary = null;
        $request_id = null;
        $outcome = ['failed', 'upstream_unavailable', null];
        $fields = [];

        try {
            // The wait for a worker may have taken a while: the reservation
            // and the locks start their lives again with the turn.
            $meter->extend($reservation);
            AssistantLocks::beat($locks);

            $body = AssistantTurn::takeBody($this->turn_id);
            $cancelled = AssistantTurn::cancelReason($this->turn_id);

            if ($cancelled !== null) {
                // Stopped (or replaced) before it was sent: never billed.
                $outcome = [$cancelled === 'replaced' ? 'replaced' : 'cancelled', null, null];
                $fields['ended_by'] = $cancelled === 'replaced' ? 'replaced' : 'client';
            } elseif ($started - $this->requested_at > self::queueWaitSeconds()) {
                $outcome = ['refused', 'upstream_busy', 10];
                $fields['ended_by'] = 'queue_wait';
            } elseif ($body === null) {
                // The cache lost it.
                $outcome = ['failed', 'upstream_unavailable', 30];
                $fields['ended_by'] = 'body_lost';
            } else {
                $upstream = null;

                // Picked up: an empty first message says so before the
                // upstream is asked (its first byte can take seconds), so a
                // client on the socket keeps waiting for it there.
                $stream->start();

                try {
                    $upstream = app(AnthropicClient::class)->send($body);
                } catch (\Throwable $e) {
                    // The transport's own reason (a curl error), never a body.
                    $outcome = ['failed', 'upstream_unavailable', 30];
                    $fields += ['ended_by' => 'unreachable', 'upstream_error' => $e->getMessage()];
                }

                unset($body);

                if ($upstream instanceof UpstreamResponse && $upstream->status() !== 200) {
                    $error = json_decode($upstream->body(), true)['error'] ?? [];
                    $error = is_array($error) ? $error : [];
                    $upstream->close();
                    [$error_type, $retry_after] = self::upstreamRefusal($upstream->status(), $error);
                    $outcome = ['refused', $error_type, $retry_after];
                    $fields += [
                        'ended_by' => 'refused',
                        'upstream_status' => $upstream->status(),
                        'upstream_error' => $error['type'] ?? null,
                        'request_id' => $upstream->header('request-id'),
                    ];
                } elseif ($upstream instanceof UpstreamResponse) {
                    $sent = true;
                    $request_id = $upstream->header('request-id');
                    $summary = $this->relay($upstream, $stream, $locks, $meter, $reservation);
                    $outcome = self::outcome($summary['ended_by']);

                    // The store filled inside a chunk that also ended the
                    // reply: the client did not get all of it.
                    if ($stream->full()) {
                        $outcome = self::outcome('too_long');
                        $fields['ended_by'] = 'too_long';
                    }
                }
            }
        } catch (\Throwable $e) {
            // The class only: nothing of the turn.
            Log::warning('assistant relay failed: '.get_class($e));
            $outcome = ['failed', 'upstream_unavailable', null];
        } finally {
            // The cost is recorded and the reservation dropped before the
            // locks go, so a turn that takes the freed lock never sees this
            // one's reservation; each step swallows its own failure, so the
            // locks are always released and the last message always sent.
            $cost = 0;

            if ($sent) {
                try {
                    $cost = $meter->record(
                        $summary['usage'] ?? [],
                        $summary['model'] ?? $this->model,
                        $summary['writes_proposed'] ?? 0,
                        $meter->cutOff($summary, $this->model, $this->input_tokens, $this->prefix_tokens),
                        $summary['reads_proposed'] ?? 0,
                    );
                } catch (\Throwable $e) {
                    nlog('assistant usage not recorded: '.get_class($e));
                }
            } else {
                // Never served: not billed.
                $meter->refund();
            }

            try {
                if (Cache::get("{$user_key}:turn") === $this->turn_id) {
                    Cache::forget("{$user_key}:turn");
                }
            } catch (\Throwable $e) {
                // It expires with the locks.
            }

            $meter->release($reservation);
            AssistantLocks::release($locks);
            $outcome = $stream->finish(...$outcome);

            AssistantTurnLog::write($company_user, $this->client, array_merge([
                'status' => 202,
                'outcome' => $outcome[0],
                'error_type' => $outcome[1],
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
                // From the request's start to the first upstream event
                // handed on; null when none was.
                'ttfb_ms' => isset($summary['first_byte_at']) ? (int) round(($summary['first_byte_at'] - $this->requested_at) * 1000) : null,
                'queue_ms' => (int) round(($started - $this->requested_at) * 1000),
                'request_id' => $request_id,
                'seconds' => microtime(true) - $started,
            ], $fields));
        }
    }

    /**
     * The job failed outside handle(): it timed out (its worker is about to
     * be killed) or threw past it. Frees the turn's reservation and locks
     * and ends it `failed`; its provisional charge stays, as a killed
     * worker's does. Logs the exception's class only.
     */
    public function failed(?\Throwable $exception = null): void
    {
        Log::warning('assistant turn job failed: '.($exception === null ? 'unknown' : get_class($exception)));

        try {
            // It ran (or is about to be killed running): never swept as
            // never run, and it keeps its charge.
            AssistantTurn::claim($this->turn_id);
            AssistantTurn::pickedUp($this->turn_id);
            MultiDB::setDb($this->db);
            $locks = AssistantLocks::restore($this->lock_owners);
            $company_user = CompanyUser::query()->find($this->company_user_id);

            if ($company_user instanceof CompanyUser) {
                AssistantMeter::restore($company_user, $this->meter_state)->release((string) ($this->meter_state['reservation_id'] ?? ''));
            }

            AssistantLocks::release($locks);

            $turn = Cache::get(AssistantTurn::key($this->turn_id));

            if ($company_user instanceof CompanyUser && is_array($turn) && ! ($turn['done'] ?? false)) {
                (new AssistantTurnStream($this->turn_id, AssistantTurn::owner($company_user), AssistantTurn::channel($company_user->user), (int) ($turn['seq'] ?? 0)))
                    ->finish('failed', 'upstream_unavailable');
            }

            if ($company_user instanceof CompanyUser) {
                AssistantTurnLog::write($company_user, $this->client, ['status' => 202, 'outcome' => 'failed', 'error_type' => 'upstream_unavailable', 'ended_by' => 'job_failed']);
            }
        } catch (\Throwable $e) {
            // They expire on their own.
        }
    }

    /**
     * Ends the turn of a job that never ran, as the sweep found it
     * (SweepAssistantTurns): refused busy, its provisional charge refunded,
     * its reservation and locks released. Does nothing to a turn whose job
     * did start, or that was already ended.
     *
     * @return bool Whether this call ended it.
     */
    public function abandon(): bool
    {
        if (! AssistantTurn::claim($this->turn_id)) {
            return false;
        }

        try {
            MultiDB::setDb($this->db);
            $company_user = CompanyUser::query()->find($this->company_user_id) ?? $this->departed();
            $this->endUnsent($company_user, AssistantLocks::restore($this->lock_owners), ['refused', 'upstream_busy', 10], 'never_run');
        } catch (\Throwable $e) {
            // The class only: nothing of the turn.
            Log::warning('assistant turn not swept: '.get_class($e));
        }

        return true;
    }

    /**
     * Ends a turn that was never sent: refunds its provisional charge and
     * releases its reservation, then its locks; drops its conversation;
     * sends its last message with [$outcome]; and logs it. Each step
     * swallows its own failure.
     *
     * @param  CompanyUser|null $company_user The turn's (departed()'s for a user who left the company); null when not even its account is left.
     * @param  array<string, \Illuminate\Contracts\Cache\Lock> $locks
     * @param  array{0: string, 1: ?string, 2: ?int} $outcome
     */
    private function endUnsent(?CompanyUser $company_user, array $locks, array $outcome, string $ended_by): void
    {
        try {
            AssistantTurn::takeBody($this->turn_id);
        } catch (\Throwable $e) {
            // It expires on its own.
        }

        if ($company_user instanceof CompanyUser) {
            // refund() and release() swallow their own failures.
            $meter = AssistantMeter::restore($company_user, $this->meter_state);
            $meter->refund();
            $meter->release((string) ($this->meter_state['reservation_id'] ?? ''));

            try {
                $user_key = AssistantLocks::userKey($company_user);

                if (Cache::get("{$user_key}:turn") === $this->turn_id) {
                    Cache::forget("{$user_key}:turn");
                }
            } catch (\Throwable $e) {
                // It expires with the locks.
            }
        }

        AssistantLocks::release($locks);

        try {
            $turn = Cache::get(AssistantTurn::key($this->turn_id));

            if (is_array($turn) && ! ($turn['done'] ?? false)) {
                // The owner as stored, so the turn stays its owner's to read.
                $owner = [
                    'account_key' => (string) ($turn['account_key'] ?? ''),
                    'user_id' => (int) ($turn['user_id'] ?? 0),
                    'company_id' => (int) ($turn['company_id'] ?? 0),
                ];
                $user = User::query()->find($this->ids['user_id']);

                (new AssistantTurnStream($this->turn_id, $owner, $user instanceof User ? AssistantTurn::channel($user) : null, (int) ($turn['seq'] ?? 0)))
                    ->finish(...$outcome);
            }
        } catch (\Throwable $e) {
            // The client's own deadline ends it.
        }

        if ($company_user instanceof CompanyUser) {
            AssistantTurnLog::write($company_user, $this->client, [
                'status' => 202,
                'outcome' => $outcome[0],
                'error_type' => $outcome[1],
                'ended_by' => $ended_by,
                'cost_micros' => 0,
                'queue_ms' => (int) round((microtime(true) - $this->requested_at) * 1000),
            ]);
        }
    }

    /**
     * The company user of a user who left the company after the turn was
     * admitted (their company user row is deleted), rebuilt from the ids it
     * was admitted with: enough to refund and release the turn. Null when
     * the account is gone too.
     */
    private function departed(): ?CompanyUser
    {
        $account = Account::query()->find($this->ids['account_id']);

        if (! $account instanceof Account) {
            return null;
        }

        $company_user = new CompanyUser();
        $company_user->forceFill([
            'account_id' => $account->id,
            'company_id' => $this->ids['company_id'],
            'user_id' => $this->ids['user_id'],
        ]);
        $company_user->setRelation('account', $account);

        return $company_user;
    }

    /**
     * Relays the upstream's stream into [$stream], beating the locks and
     * extending the reservation as it goes.
     *
     * @param  array<string, \Illuminate\Contracts\Cache\Lock> $locks
     * @return array<string, mixed> AssistantRelay::run()'s summary.
     */
    private function relay(UpstreamResponse $upstream, AssistantTurnStream $stream, array $locks, AssistantMeter $meter, string $reservation): array
    {
        $checked_at = 0.0;
        $cancelled = null;
        $beat_at = microtime(true);
        $extended_at = microtime(true);

        $relay = new AssistantRelay(
            $upstream,
            $this->requested_at + (int) config('assistant.stream_seconds'),
            function () use ($stream, &$checked_at, &$cancelled) {
                if ($stream->full()) {
                    return 'too_long';
                }

                if ($cancelled === null && microtime(true) - $checked_at >= self::CANCEL_CHECK_SECONDS) {
                    $checked_at = microtime(true);
                    $cancelled = AssistantTurn::cancelReason($this->turn_id);
                }

                return $cancelled === null ? null : ($cancelled === 'replaced' ? 'replaced' : 'client');
            },
            function () use ($stream, $locks, $meter, $reservation, &$beat_at, &$extended_at) {
                $stream->tick();

                if (microtime(true) - $beat_at >= AssistantLocks::BEAT_EVERY_SECONDS) {
                    $beat_at = microtime(true);
                    AssistantLocks::beat($locks);
                }

                // The reservation lives as long as the turn beats.
                if (microtime(true) - $extended_at >= AssistantMeter::EXTEND_SECONDS) {
                    $extended_at = microtime(true);
                    $meter->extend($reservation);
                }
            },
        );

        return $relay->run(fn (string $event, string $data) => $stream->push($event, $data));
    }

    /**
     * The last message's status, `error_type` and `retry_after` for how the
     * relay ended.
     *
     * @return array{0: string, 1: ?string, 2: ?int}
     */
    public static function outcome(string $ended_by): array
    {
        return match ($ended_by) {
            // The upstream's own error event is in the events: the client
            // reads it as it always has.
            'upstream', 'upstream_error' => ['completed', null, null],
            'replaced' => ['replaced', null, null],
            'client' => ['cancelled', null, null],
            'too_long' => ['failed', 'too_long', null],
            // deadline, upstream_cut
            default => ['failed', 'upstream_unavailable', null],
        };
    }

    /**
     * Maps an upstream refusal to the `error_type` and `retry_after` the
     * client reads (as the HTTP refusals did: 503 upstream_busy, 413
     * too_long, 502 upstream_unavailable).
     *
     * @param  array<string, mixed> $error
     * @return array{0: string, 1: int|null}
     */
    public static function upstreamRefusal(int $status, array $error): array
    {
        $type = $error['type'] ?? '';

        if (in_array($status, [429, 529], true) || in_array($type, ['rate_limit_error', 'overloaded_error'], true)) {
            return ['upstream_busy', 30];
        }

        if ($status === 400 && str_contains(strtolower((string) ($error['message'] ?? '')), 'too long')) {
            return ['too_long', null];
        }

        return ['upstream_unavailable', 30];
    }
}
