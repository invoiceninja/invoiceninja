<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Jobs\Assistant\StreamAssistantTurn;
use App\Libraries\MultiDB;
use App\Models\CompanyUser;
use App\Utils\Ninja;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meters the assistant's spend.
 *
 * Costs are kept in micro dollars (a token count times a rate in dollars per
 * million tokens). A turn starts while any of the day's allowance is left,
 * counting what turns in flight hold: each holds a reservation of its worst
 * case (its input and `max_tokens`, at the most expensive rate a fallback
 * can bill), taken in the same lock as the check, so parallel turns can not
 * all start on the same remainder and at most one turn overshoots. A turn
 * adds its cost to the usage table before it drops its reservation, and the
 * spend is read again once the next one's is taken, so a turn that ends
 * meanwhile is always seen: by its reservation or by its cost.
 *
 * An admitted turn is billed its input at once (a provisional charge, the
 * least it can cost) and settled with the difference when it ends, so the
 * turn of a worker killed mid-stream (a reload, a timeout, an OOM kill),
 * which never runs its `finally`, still costs its input. While the turn runs
 * its provisional charge counts both as spent and inside its reservation,
 * which errs towards refusing.
 *
 * That input is the conversation and the prefix the server sends with it
 * (the tools and the prompt, far larger than a short conversation). The
 * prefix is the same for every account, so it is charged as the cache read
 * it nearly always is; a turn that finishes is billed what it reported.
 *
 * Until it is settled or refunded the charge is listed on its usage row
 * (`pending_charges`, by the turn's reservation id), and taken off it in the
 * transaction that applies the difference: a job delivered again, with the
 * cache that would have stopped it cleared, finds no charge to settle. One
 * a killed worker left listed stays billed, and goes with its row.
 *
 * Each reservation lives RESERVATION_SECONDS unless its stream extends it as
 * it beats (extend()), so one a killed worker left behind frees itself
 * within that, not after the stream's whole life.
 */
class AssistantMeter
{
    /**
     * Seconds between two extensions of a running turn's reservation (the
     * stream's tick calls extend()).
     */
    public const EXTEND_SECONDS = 30;

    /**
     * Seconds a reservation lives without a refresh. A new one lives at least
     * the wait for a queue worker and a minute (admittedSeconds(); the job
     * extends it as it starts). A running turn refreshes it every
     * EXTEND_SECONDS, but its tick can be held up by one slow broadcast or
     * cache call (a stalled socket server, up to 60 s): 30 + 60 = 90 s
     * between two refreshes at worst, so 150 s leaves a minute to spare.
     * extend() also puts back an entry that lapsed anyway, so a turn that
     * outlived it is held again.
     */
    public const RESERVATION_SECONDS = 150;

    /**
     * Input tokens of recent turns needed before their cache-read share is
     * trusted (cacheReadShare()); below it, `assumed_cache_read_share`.
     */
    private const CACHE_SHARE_SAMPLE_TOKENS = 20000;

    /** Days of usage cacheReadShare() reads. */
    private const CACHE_SHARE_DAYS = 7;

    /** Attempts at a usage transaction the database may deadlock. */
    private const TRANSACTION_ATTEMPTS = 3;

    /**
     * The reservation this meter admitted, which its provisional charge is
     * listed under (`pending_charges`).
     */
    private ?string $reservation_id = null;

    /** Whether that reservation was released. */
    private bool $released = false;

    /** What that reservation holds, in micro dollars. */
    private int $reserve_micros = 0;

    /** When the open provisional charge was recorded, or null if none is. */
    private ?Carbon $charged_at = null;

    public function __construct(private CompanyUser $company_user)
    {
    }

    /**
     * What this meter holds for its admitted turn — its reservation and its
     * open provisional charge — for the queued job that runs the turn to
     * take over (restore()).
     *
     * @return array{reservation_id: ?string, reserve_micros: int, charged_at: ?string}
     */
    public function state(): array
    {
        return [
            'reservation_id' => $this->reservation_id,
            'reserve_micros' => $this->reserve_micros,
            'charged_at' => $this->charged_at?->toIso8601String(),
        ];
    }

    /**
     * A meter for [$company_user] holding what another one admitted
     * (state()): it extends, settles, refunds and releases that turn as the
     * meter that admitted it would.
     *
     * @param  CompanyUser $company_user
     * @param  array{reservation_id?: ?string, reserve_micros?: int, charged_at?: ?string} $state
     * @return self
     */
    public static function restore(CompanyUser $company_user, array $state): self
    {
        $meter = new self($company_user);
        $meter->reservation_id = $state['reservation_id'] ?? null;
        $meter->reserve_micros = (int) ($state['reserve_micros'] ?? 0);
        $meter->charged_at = isset($state['charged_at']) ? Carbon::parse($state['charged_at']) : null;

        return $meter;
    }

    /**
     * Admits a turn: checks the allowance and, when the turn may start,
     * reserves [$reserve_micros] for it — both in one lock, so two parallel
     * turns can not pass on the same remainder — then checks what was spent
     * meanwhile and records the provisional charge [$provisional_micros],
     * which record() settles. Throwing, it has taken back any charge it made.
     *
     * @param  int $reserve_micros The turn's worst case (estimateMicros()).
     * @param  int $provisional_micros The least it costs (provisionalMicros()).
     * @return array{0: ?string, 1: ?string} [refusal (budget_exhausted, busy, upstream_busy) or null, reservation id or null]
     *
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException
     */
    public function admit(int $reserve_micros, int $provisional_micros = 0): array
    {
        if ($this->globalSpendExceeded()) {
            return ['upstream_busy', null];
        }

        $budget = $this->dailyBudgetMicros();
        $user_id = $this->company_user->user_id;
        $id = Str::random(16);
        $held = [0, 0];
        $refusal = null;

        // Summed before the lock, which holds cache work only: a slow
        // database must not outlast the lock and lose another's update.
        $spent = $budget > 0 ? $this->spentToday() : [0, 0];

        $this->changeReservations(function (array $reservations) use ($budget, $spent, $user_id, $id, $reserve_micros, &$held, &$refusal) {
            $held = [
                array_sum(array_column($reservations, 0)),
                array_sum(array_map(fn (array $r) => ($r[2] ?? null) === $user_id ? $r[0] : 0, $reservations)),
            ];
            $refusal = self::allowanceRefusal($budget, $spent, $held);

            if ($refusal === null) {
                $reservations[$id] = [$reserve_micros, time() + self::admittedSeconds(), $user_id];
            }

            return $reservations;
        });

        if ($refusal !== null) {
            return [$refusal, null];
        }

        $this->reservation_id = $id;
        $this->reserve_micros = $reserve_micros;
        $this->released = false;

        try {
            // Again, now that the reservation is taken: a turn that settled
            // and released between the sum and the lock was in neither.
            // Before the charge, so two turns admitted together never refuse
            // each other for what both are about to be charged.
            $refusal = $budget > 0 ? self::allowanceRefusal($budget, $this->spentToday(), $held) : null;

            if ($refusal !== null) {
                $this->release($id);

                return [$refusal, null];
            }

            $this->charge($provisional_micros);
        } catch (\Throwable $e) {
            // The usage row may already hold the charge (the cache failed
            // after it): a turn that is never sent is never billed.
            $this->refund();
            $this->release($id);

            throw $e;
        }

        return [null, $id];
    }

    /**
     * Why a turn may not start on what is left of the day's allowance
     * [$budget] (0 is unlimited), or null. [$spent] and [$held] (by turns in
     * flight) are each the account's and the user's.
     *
     * @param  int $budget
     * @param  array{0: int, 1: int} $spent
     * @param  array{0: int, 1: int} $held
     * @return string|null budget_exhausted, busy
     */
    private static function allowanceRefusal(int $budget, array $spent, array $held): ?string
    {
        if ($budget <= 0) {
            return null;
        }

        $user_budget = (int) ($budget * (float) config('assistant.user_share'));

        // Spent: the day's allowance is gone.
        if ($spent[0] >= $budget || $spent[1] >= $user_budget) {
            return 'budget_exhausted';
        }

        // Held by a turn still running: wait for it, not for tomorrow — it
        // usually costs far less than it holds.
        if ($spent[0] + $held[0] >= $budget || $spent[1] + $held[1] >= $user_budget) {
            return 'busy';
        }

        return null;
    }

    /**
     * A turn's worst case: its input at the priciest input rate a fallback
     * can bill (a cache write costs more than uncached input) and a full
     * `max_tokens` reply. A turn usually costs far less; it is recorded at
     * what it cost.
     *
     * @param  int $input_tokens
     * @return int
     */
    public static function estimateMicros(int $input_tokens): int
    {
        $pricing = collect(config('assistant.pricing'));
        $input = (float) $pricing->map(fn (array $rate) => max($rate['input'], $rate['cache_write_5m'], $rate['cache_write_1h']))->max();
        $output = (float) $pricing->max('output');

        return (int) ceil($input_tokens * $input + (int) config('assistant.max_tokens') * $output);
    }

    /**
     * The least a turn costs once it is sent: its estimated input, uncached,
     * at [$model]'s rate, and the prefix read from the cache. Charged at
     * admission, and all a turn is billed whose worker was killed (it never
     * settles) or whose relay threw.
     *
     * @param  int $input_tokens
     * @param  string $model
     * @param  int $prefix_tokens
     * @return int
     */
    public static function provisionalMicros(int $input_tokens, string $model, int $prefix_tokens = 0): int
    {
        $rate = self::rate($model);

        return (int) ceil($input_tokens * $rate['input'] + $prefix_tokens * $rate['cache_read']);
    }

    /**
     * The least a turn costs that was stopped before its `message_start`
     * (the client left, a newer stream replaced it, the connection was cut):
     * its estimated input at a cache-weighted rate, and the prefix read from
     * the cache.
     *
     * The uncached rate would overbill it: a conversation is replayed whole
     * every turn, so most of its input is read from the cache at a twentieth
     * of the price, and billing a stopped turn as uncached could spend a
     * trial account's day on a few cancelled ones. [$cache_read_share] is
     * the account's recent share of cache reads (cacheReadShare()), at most
     * `assumed_cache_read_share`, which null takes. The rest is priced as uncached input
     * (a cache write costs more, so this errs a little low on the first turn
     * of a conversation, which is short). A worker killed before it settles
     * keeps the uncached provisional charge.
     *
     * @param  int $input_tokens
     * @param  string $model
     * @param  float|null $cache_read_share
     * @param  int $prefix_tokens
     * @return int
     */
    public static function unstartedMicros(int $input_tokens, string $model, ?float $cache_read_share = null, int $prefix_tokens = 0): int
    {
        $share = min(1.0, max(0.0, $cache_read_share ?? (float) config('assistant.assumed_cache_read_share')));
        $rate = self::rate($model);

        return (int) ceil($input_tokens * ($share * $rate['cache_read'] + (1 - $share) * $rate['input']) + $prefix_tokens * $rate['cache_read']);
    }

    /**
     * The least a turn that ended early costs (cutOffMicros()), reading the
     * account's recent cache-read share only when it is needed.
     *
     * @param  array<string, mixed>|null $summary
     * @param  string $model
     * @param  int $input_tokens
     * @param  int $prefix_tokens
     * @return int
     */
    public function cutOff(?array $summary, string $model, int $input_tokens, int $prefix_tokens = 0): int
    {
        $unstarted = $summary !== null
            && ! ($summary['completed'] ?? false)
            && ($summary['ended_by'] ?? null) !== 'upstream_error'
            && ! isset($summary['usage']['input_tokens']);

        // Never above the assumed share: the account's own counts the prefix
        // too, and a few short turns, nearly all prefix, would otherwise bill
        // a long conversation as read from the cache.
        $share = $unstarted ? min($this->cacheReadShare() ?? 1.0, (float) config('assistant.assumed_cache_read_share')) : null;

        return self::cutOffMicros($summary, $model, $input_tokens, $share, $prefix_tokens);
    }

    /**
     * The least a turn that ended early costs.
     *
     * - Finished, or failed in band by the upstream (its own `error` event):
     *   nothing beyond what it reported.
     * - The relay never returned (it threw): the uncached input estimate, as
     *   it was charged at admission (provisionalMicros()).
     * - Stopped before `message_start`: the input estimate at a
     *   cache-weighted rate (unstartedMicros()).
     * - Stopped after it (deadline, client, replaced, upstream_cut): the
     *   input `message_start` reported (cache figures included) and at least
     *   the output it ran. Hidden thinking streams empty deltas, so what was
     *   relayed (about three characters a token) says nothing of a long
     *   think: each attempt's output is also at least the seconds it ran
     *   times `cut_output_tokens_per_second`, capped at `max_tokens`. After a
     *   server-side fallback each attempt is billed at its own model:
     *   `usage.iterations` when the stream reported them, else the first at
     *   `message_start`'s figures and each fallback at the input estimate,
     *   the prefix too (uncached: it runs on a model whose cache it does not
     *   share).
     *
     * @param  array<string, mixed>|null $summary AssistantRelay::run()'s summary, or null if it never returned.
     * @param  string $model The model the turn was sent to.
     * @param  int $input_tokens The estimate the turn was admitted on.
     * @param  float|null $cache_read_share The account's recent cache-read share, for a turn stopped before `message_start`.
     * @param  int $prefix_tokens The estimate of the prefix sent with it.
     * @return int
     */
    public static function cutOffMicros(?array $summary, string $model, int $input_tokens, ?float $cache_read_share = null, int $prefix_tokens = 0): int
    {
        if ($summary === null) {
            return self::provisionalMicros($input_tokens, $model, $prefix_tokens);
        }

        if (($summary['completed'] ?? false) || ($summary['ended_by'] ?? null) === 'upstream_error') {
            return 0;
        }

        $usage = is_array($summary['usage'] ?? null) ? $summary['usage'] : [];
        $latest_model = is_string($summary['model'] ?? null) ? $summary['model'] : $model;

        if (! isset($usage['input_tokens'])) {
            return self::unstartedMicros($input_tokens, $latest_model, $cache_read_share, $prefix_tokens);
        }

        $segments = array_values(array_filter(is_array($summary['segments'] ?? null) ? $summary['segments'] : [], 'is_array'));
        $ended_at = is_numeric($summary['ended_at'] ?? null) ? (float) $summary['ended_at'] : null;
        $iterations = is_array($usage['iterations'] ?? null) ? array_values(array_filter($usage['iterations'], 'is_array')) : [];

        if ($iterations !== []) {
            // Reported per attempt: only the last can still have been running.
            $last = array_key_last($iterations);
            $segment = $segments === [] ? null : $segments[array_key_last($segments)];
            $iterations[$last]['output_tokens'] = max(
                (int) ($iterations[$last]['output_tokens'] ?? 0),
                $segment === null
                    ? (int) ceil((int) ($summary['relayed_chars'] ?? 0) / 3)
                    : self::ranOutputTokens((int) ($segment['chars'] ?? 0), $segment['started_at'] ?? null, $ended_at),
            );

            return self::costMicros(['iterations' => $iterations], $latest_model);
        }

        unset($usage['iterations']);
        $first_model = $segments[0]['model'] ?? $latest_model;
        $attempts = [array_merge($usage, ['model' => is_string($first_model) ? $first_model : $model])];

        foreach (array_slice($segments, 1) as $segment) {
            $attempts[] = ['model' => is_string($segment['model'] ?? null) ? $segment['model'] : $model, 'input_tokens' => $input_tokens + $prefix_tokens];
        }

        if ($segments === []) {
            // No timings: what was relayed.
            $attempts[0]['output_tokens'] = max((int) ($attempts[0]['output_tokens'] ?? 0), (int) ceil((int) ($summary['relayed_chars'] ?? 0) / 3));
        }

        foreach ($segments as $i => $segment) {
            $until = $segments[$i + 1]['started_at'] ?? $ended_at;
            $attempts[$i]['output_tokens'] = max(
                (int) ($attempts[$i]['output_tokens'] ?? 0),
                self::ranOutputTokens((int) ($segment['chars'] ?? 0), $segment['started_at'] ?? null, is_numeric($until) ? (float) $until : null),
            );
        }

        return self::costMicros(['iterations' => $attempts], $model);
    }

    /**
     * The least output an attempt ran: what it relayed (about three
     * characters a token), and at least `cut_output_tokens_per_second` for
     * each second from its start to [$until], up to `max_tokens` (hidden
     * thinking relays nothing while it is billed).
     *
     * @param  int $chars Characters relayed.
     * @param  mixed $from When the attempt started (microtime), or null.
     * @param  float|null $until When it ended (microtime), or null.
     */
    private static function ranOutputTokens(int $chars, mixed $from, ?float $until): int
    {
        $relayed = (int) ceil($chars / 3);

        if (! is_numeric($from) || $until === null) {
            return $relayed;
        }

        $by_time = (int) ceil(max(0.0, $until - (float) $from) * (float) config('assistant.cut_output_tokens_per_second'));

        return max($relayed, min($by_time, (int) config('assistant.max_tokens')));
    }

    /**
     * The account's share of input read from the cache over the last
     * CACHE_SHARE_DAYS days (cache reads over all input), or null with too
     * little usage to tell, or when it can not be read.
     */
    public function cacheReadShare(): ?float
    {
        try {
            $row = DB::table('assistant_usages')
                ->where('account_id', $this->company_user->account_id)
                ->where('date', '>=', now()->subDays(self::CACHE_SHARE_DAYS)->toDateString())
                ->selectRaw('COALESCE(SUM(input_tokens), 0) AS input, COALESCE(SUM(cache_read_tokens), 0) AS cache_read, COALESCE(SUM(cache_write_tokens), 0) AS cache_write')
                ->first();
        } catch (\Throwable $e) {
            return null;
        }

        $cache_read = (int) ($row->cache_read ?? 0);
        $total = (int) ($row->input ?? 0) + $cache_read + (int) ($row->cache_write ?? 0);

        return $total >= self::CACHE_SHARE_SAMPLE_TOKENS ? $cache_read / $total : null;
    }

    public function release(string $id): void
    {
        if ($id === $this->reservation_id) {
            // A late extend() never puts it back.
            $this->released = true;
        }

        try {
            $this->changeReservations(function (array $reservations) use ($id) {
                unset($reservations[$id]);

                return $reservations;
            });
        } catch (\Throwable $e) {
            // It expires on its own.
        }
    }

    /**
     * Keeps a reservation alive for another RESERVATION_SECONDS: called as
     * the turn's stream starts and then as it beats. One that lapsed anyway
     * (a tick held up past it, a cache that lost it) is put back while it is
     * this meter's own and not yet released: the turn is still running and
     * must be counted.
     */
    public function extend(string $id): void
    {
        $user_id = $this->company_user->user_id;
        $own = $id === $this->reservation_id && ! $this->released ? $this->reserve_micros : null;

        try {
            $this->changeReservations(function (array $reservations) use ($id, $own, $user_id) {
                if (isset($reservations[$id])) {
                    $reservations[$id][1] = time() + self::RESERVATION_SECONDS;
                } elseif ($own !== null) {
                    $reservations[$id] = [$own, time() + self::RESERVATION_SECONDS, $user_id];
                }

                return $reservations;
            });
        } catch (\Throwable $e) {
            // The next beat tries again.
        }
    }

    /**
     * Records a finished turn: settles its provisional charge (on the day it
     * was made) with the difference to what the turn cost. A turn already
     * settled or refunded is not recorded again.
     *
     * @param  array<string, mixed> $usage The final `usage` of the turn.
     * @param  string $model The model the turn was sent to.
     * @param  int $writes_proposed Write tool calls the model made.
     * @param  int $minimum_micros The least the turn costs (cutOffMicros()).
     * @param  int $reads_proposed Read tool calls the model made.
     * @return int The turn's cost in micro dollars.
     */
    public function record(array $usage, string $model, int $writes_proposed, int $minimum_micros = 0, int $reads_proposed = 0): int
    {
        // A turn cut short reports little of its output; it costs at least
        // its estimate, so stopping a turn early is never a way around the
        // allowance.
        $cost = max(self::costMicros($usage, $model), $minimum_micros);
        $tokens = self::tokens($usage);

        $this->settle($cost, 0, $tokens, $writes_proposed, $reads_proposed);

        return $cost;
    }

    /**
     * Takes back the provisional charge of a turn the upstream never served
     * (refused it, or could not be reached): it is not counted at all.
     */
    public function refund(): void
    {
        try {
            $this->settle(0, -1, ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0], 0, 0);
        } catch (\Throwable $e) {
            nlog('assistant charge not refunded: '.$e->getMessage());
        }
    }

    /**
     * A turn's cost in micro dollars. Each attempt in `usage.iterations` (a
     * refusal fallback adds one) is billed at the rate of the model that ran
     * it; without iterations the top-level usage is the whole turn.
     *
     * @param  array<string, mixed> $usage
     * @param  string $model
     * @return int
     */
    public static function costMicros(array $usage, string $model): int
    {
        $attempts = is_array($usage['iterations'] ?? null) && $usage['iterations'] !== [] ? $usage['iterations'] : [$usage];
        $cost = 0.0;

        foreach ($attempts as $attempt) {
            if (! is_array($attempt)) {
                continue;
            }

            $rate = self::rate(is_string($attempt['model'] ?? null) ? $attempt['model'] : $model);
            $cache_1h = (int) ($attempt['cache_creation']['ephemeral_1h_input_tokens'] ?? 0);
            $cache_write = (int) ($attempt['cache_creation_input_tokens'] ?? 0);

            $cost += (int) ($attempt['input_tokens'] ?? 0) * $rate['input']
                + (int) ($attempt['output_tokens'] ?? 0) * $rate['output']
                + (int) ($attempt['cache_read_input_tokens'] ?? 0) * $rate['cache_read']
                + $cache_1h * $rate['cache_write_1h']
                + max(0, $cache_write - $cache_1h) * $rate['cache_write_5m'];
        }

        return (int) ceil($cost);
    }

    /**
     * The share of a turn's input read from the cache, in percent (one
     * decimal): cache reads over all input (uncached, cache reads and cache
     * writes), across its attempts. Null when it reported no input.
     *
     * @param  array<string, mixed> $usage
     * @return float|null
     */
    public static function cacheReadPercent(array $usage): ?float
    {
        $tokens = self::tokens($usage);
        $input = $tokens['input'] + $tokens['cache_read'] + $tokens['cache_write'];

        return $input > 0 ? round($tokens['cache_read'] * 100 / $input, 1) : null;
    }

    /**
     * Records the provisional charge of a turn just admitted: one request,
     * its input cost, no tokens yet. Listed as pending in the same
     * transaction, for settle() to take off.
     */
    private function charge(int $micros): void
    {
        $now = now();
        // Set first: should the write fail, refund() looks whether it was
        // made after all.
        $this->charged_at = $now;

        DB::transaction(function () use ($micros, $now) {
            DB::table('assistant_usages')->upsert([[
                'account_id' => $this->company_user->account_id,
                'company_id' => $this->company_user->company_id,
                'user_id' => $this->company_user->user_id,
                'date' => $now->toDateString(),
                'requests' => 1,
                'cost_micros' => $micros,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['account_id', 'date', 'user_id', 'company_id'], [
                'requests' => DB::raw('requests + 1'),
                'cost_micros' => DB::raw('cost_micros + '.$micros),
                'updated_at' => $now,
            ]);

            $row = $this->lockUsage($now);
            $pending = self::pendingCharges($row);
            $pending[(string) $this->reservation_id] = $micros;

            DB::table('assistant_usages')->where('id', $row?->id)->update(['pending_charges' => json_encode($pending)]);
        }, self::TRANSACTION_ATTEMPTS);

        self::bumpSpend($micros, $now, $now);
    }

    /**
     * Settles the open provisional charge, once: adds [$cost] less that
     * charge, and the turn's figures, to the usage row of the day it was
     * made on, and takes it off the row's pending ones. A charge no longer
     * there was settled or refunded before (its job was delivered again):
     * nothing changes.
     *
     * @param  array{input: int, output: int, cache_read: int, cache_write: int} $tokens
     */
    private function settle(int $cost, int $requests, array $tokens, int $writes_proposed, int $reads_proposed): void
    {
        $charged_at = $this->charged_at;

        if ($charged_at === null) {
            return;
        }

        $delta = DB::transaction(function () use ($charged_at, $cost, $requests, $tokens, $writes_proposed, $reads_proposed): ?int {
            $row = $this->lockUsage($charged_at);
            $pending = self::pendingCharges($row);
            $id = (string) $this->reservation_id;

            if ($row === null || ! isset($pending[$id])) {
                return null;
            }

            $delta = $cost - $pending[$id];
            unset($pending[$id]);

            // A negative change (a settled or refunded charge) only takes
            // back its own charge, so the row never goes below zero.
            DB::table('assistant_usages')->where('id', $row->id)->update([
                'requests' => DB::raw('requests + '.$requests),
                'input_tokens' => DB::raw('input_tokens + '.$tokens['input']),
                'output_tokens' => DB::raw('output_tokens + '.$tokens['output']),
                'cache_read_tokens' => DB::raw('cache_read_tokens + '.$tokens['cache_read']),
                'cache_write_tokens' => DB::raw('cache_write_tokens + '.$tokens['cache_write']),
                'cost_micros' => DB::raw('cost_micros + '.$delta),
                'pending_charges' => $pending === [] ? null : json_encode($pending),
                'writes_proposed' => DB::raw('writes_proposed + '.$writes_proposed),
                'reads_proposed' => DB::raw('reads_proposed + '.$reads_proposed),
                'updated_at' => now(),
            ]);

            return $delta;
        }, self::TRANSACTION_ATTEMPTS);

        $this->charged_at = null;

        if ($delta !== null) {
            self::bumpSpend($delta, $charged_at, now());
        }
    }

    /**
     * This user's usage row for the day of [$at], locked until the
     * transaction ends; null when there is none.
     */
    private function lockUsage(Carbon $at): ?\stdClass
    {
        return DB::table('assistant_usages')
            ->where('account_id', $this->company_user->account_id)
            ->where('date', $at->toDateString())
            ->where('user_id', $this->company_user->user_id)
            ->where('company_id', $this->company_user->company_id)
            ->lockForUpdate()
            ->first(['id', 'pending_charges']);
    }

    /**
     * The provisional charges of a usage row not settled yet: reservation id
     * => micro dollars.
     *
     * @return array<array-key, int>
     */
    private static function pendingCharges(?\stdClass $row): array
    {
        $pending = json_decode((string) ($row->pending_charges ?? ''), true);

        return is_array($pending) ? array_map('intval', $pending) : [];
    }

    /**
     * Moves the global spend counters by [$delta] micro dollars: an increase
     * counts in the current hour, a decrease (a settled or refunded charge)
     * in the hour of its charge, [$charged_at], and either on that day.
     */
    private static function bumpSpend(int $delta, Carbon $charged_at, Carbon $now): void
    {
        if ($delta === 0) {
            return;
        }

        $hour = 'assistant:spend:h:'.($delta > 0 ? $now : $charged_at)->format('YmdH');

        if ($delta > 0) {
            Cache::add($hour, 0, 3700);
            Cache::increment($hour, $delta);
        } elseif (Cache::has($hour)) {
            Cache::decrement($hour, -$delta);
        }

        // The daily counter is rebuilt from the usage table when the cache
        // lost it (a deploy's cache:clear), and then already holds this.
        $day = 'assistant:spend:d:'.$charged_at->format('Ymd');

        if (Cache::has($day)) {
            $delta > 0 ? Cache::increment($day, $delta) : Cache::decrement($day, -$delta);
        } elseif ($charged_at->isSameDay($now)) {
            self::dailySpend();
        }
    }

    /**
     * @param  array<string, mixed> $usage
     * @return array{input: int, output: int, cache_read: int, cache_write: int}
     */
    private static function tokens(array $usage): array
    {
        $attempts = is_array($usage['iterations'] ?? null) && $usage['iterations'] !== [] ? $usage['iterations'] : [$usage];
        $tokens = ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];

        foreach ($attempts as $attempt) {
            $tokens['input'] += (int) ($attempt['input_tokens'] ?? 0);
            $tokens['output'] += (int) ($attempt['output_tokens'] ?? 0);
            $tokens['cache_read'] += (int) ($attempt['cache_read_input_tokens'] ?? 0);
            $tokens['cache_write'] += (int) ($attempt['cache_creation_input_tokens'] ?? 0);
        }

        return $tokens;
    }

    /**
     * @return array{input: float, output: float, cache_read: float, cache_write_5m: float, cache_write_1h: float}
     */
    private static function rate(string $model): array
    {
        $pricing = config('assistant.pricing');

        // An unknown model is priced as the most expensive known one.
        return $pricing[$model] ?? collect($pricing)->sortByDesc('output')->first();
    }

    /**
     * The account's daily allowance in micro dollars; 0 is unlimited.
     */
    private function dailyBudgetMicros(): int
    {
        if (! Ninja::isHosted()) {
            return (int) config('assistant.daily_budget_cents.self_host') * 10000;
        }

        $account = $this->company_user->account;
        $plan_details = $account->getPlanDetails();
        // A hosted trial holds a plan as well as a trial plan, so
        // getPlanDetails() reports it as the plan; is_trial says it is one.
        $tier = ($account->is_trial || ($plan_details['trial'] ?? false)) ? 'trial' : (string) ($plan_details['plan'] ?? 'trial');

        return (int) (config("assistant.daily_budget_cents.{$tier}") ?? config('assistant.daily_budget_cents.trial')) * 10000;
    }

    /**
     * Today's spend in micro dollars: the account's, and this user's of it.
     *
     * @return array{0: int, 1: int}
     */
    private function spentToday(): array
    {
        $spent = DB::table('assistant_usages')
            ->where('account_id', $this->company_user->account_id)
            ->where('date', now()->toDateString());

        return [
            (int) $spent->sum('cost_micros'),
            (int) $spent->where('user_id', $this->company_user->user_id)->sum('cost_micros'),
        ];
    }

    private function globalSpendExceeded(): bool
    {
        $hourly = self::breakerMicros('hourly');
        $daily = self::breakerMicros('daily');
        $now = now();

        // The hourly counter lives in the cache only; a cleared cache re-arms
        // it for the rest of the hour, while the daily breaker holds.
        return ($hourly > 0 && (int) Cache::get('assistant:spend:h:'.$now->format('YmdH'), 0) >= $hourly)
            || ($daily > 0 && self::dailySpend() >= $daily);
    }

    /**
     * A global spend breaker in micro dollars; 0 is no limit. Unset, hosted
     * takes its default (it fails closed on spend) and a self-hosted server,
     * spending its owner's own key, has none.
     *
     * @param  string $period hourly or daily
     */
    private static function breakerMicros(string $period): int
    {
        $cents = config("assistant.global_{$period}_cents");

        if ($cents === null || $cents === '') {
            $cents = Ninja::isHosted() ? config("assistant.hosted_global_cents.{$period}") : 0;
        }

        return (int) $cents * 10000;
    }

    /**
     * Today's spend across every account: the cached counter, or the usage
     * table's sum when the cache lost it.
     */
    private static function dailySpend(): int
    {
        $key = 'assistant:spend:d:'.now()->format('Ymd');
        $cached = Cache::get($key);

        if ($cached !== null) {
            return (int) $cached;
        }

        // Every shard's: the breaker is for all of hosted.
        $sum = 0;

        foreach (config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [(string) config('database.default')] as $connection) {
            $sum += (int) DB::connection($connection)->table('assistant_usages')->where('date', now()->toDateString())->sum('cost_micros');
        }

        Cache::add($key, $sum, 90000);

        return $sum;
    }

    /**
     * Changes the account's reservations under a short lock. [$change] must
     * do cache work only: anything slow could outlast the lock.
     *
     * @param  \Closure(array<string, array{0: int, 1: int, 2?: int}>): array<string, array{0: int, 1: int, 2?: int}> $change
     */
    private function changeReservations(\Closure $change): void
    {
        $key = $this->reservationKey();

        Cache::lock("{$key}:lock", 5)->block(3, function () use ($key, $change) {
            $now = time();
            $live = array_filter(Cache::get($key, []), fn (array $reservation) => $reservation[1] > $now);
            $changed = $change($live);
            // As long as the longest-lived entry.
            $until = max([$now + self::RESERVATION_SECONDS, ...array_column($changed, 1)]);

            Cache::put($key, $changed, $until - $now);
        });
    }

    /**
     * Seconds a reservation lives from its admission: RESERVATION_SECONDS,
     * or the wait for a queue worker and a minute if that is longer (a
     * self-hosted cron worker), so a turn still in the queue stays counted.
     */
    public static function admittedSeconds(): int
    {
        return max(self::RESERVATION_SECONDS, StreamAssistantTurn::queueWaitSeconds() + 60);
    }

    /**
     * Keyed by the account key: numeric ids repeat across hosted databases.
     */
    private function reservationKey(): string
    {
        return 'assistant:reserved:'.$this->company_user->account->key;
    }
}
