<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Libraries\MultiDB;
use App\Models\Account;
use App\Models\CompanyUser;
use App\Utils\Ninja;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Meters the assistant's spend, in micro dollars (a token count times a rate
 * in dollars per million tokens).
 *
 * A reply is counted once it was returned to the user (record()); a message
 * may be sent while any of the day's and the month's allowance is left
 * (refusal()).
 *
 * One that gave them nothing (stopped before any of it was shown, declined,
 * out of time) costs them nothing, but is paid for all the same: it is kept
 * apart (`unanswered_micros`), and a user or an account that runs up the
 * whole allowance that way waits for tomorrow. The month's, a limit on what
 * an account costs us, counts both.
 */
class AssistantMeter
{
    public function __construct(private CompanyUser $company_user)
    {
    }

    /**
     * Why this user may not send a message now, or null.
     *
     * @return string|null paused, month_exhausted, budget_exhausted
     */
    public function refusal(): ?string
    {
        if (self::pausedUntil() !== null) {
            return 'paused';
        }

        $monthly = $this->monthlyBudgetMicros();

        if ($monthly > 0 && $this->spentMicros() >= $monthly) {
            return 'month_exhausted';
        }

        $budget = $this->dailyBudgetMicros();

        if ($budget <= 0) {
            return null;
        }

        $today = DB::table('assistant_usages')
            ->where('account_id', $this->company_user->account_id)
            ->where('date', now()->toDateString());

        $spent = (int) $today->sum('cost_micros');
        $unanswered = (int) $today->sum('unanswered_micros');
        $by_user = $today->where('user_id', $this->company_user->user_id);
        $user_budget = (int) ($budget * (float) config('assistant.user_share'));

        return $spent >= $budget
            || $unanswered >= $budget
            || (int) $by_user->sum('cost_micros') >= $user_budget
            || (int) $by_user->sum('unanswered_micros') >= $user_budget
                ? 'budget_exhausted'
                : null;
    }

    /**
     * When the month's allowance starts again: next month, or for a trial
     * once it is over (Account::isTrial(), 12 hours past its 14 days).
     */
    public function monthlyReset(): Carbon
    {
        return $this->onTrial()
            ? $this->trialStarted()->addDays(14)->addHours(12)
            : now()->addMonthNoOverflow()->startOfMonth();
    }

    /**
     * Records a reply.
     *
     * @param  array{account_id: int, company_id: int, user_id: int} $ids Whose.
     * @param  int $cost
     * @param  bool $answered Whether any of it was returned to the user.
     * @param  array<string, mixed> $summary AssistantRelay::run()'s.
     */
    public static function record(array $ids, int $cost, bool $answered, array $summary): void
    {
        $now = now();
        $tokens = self::tokens($summary['usage']);
        $figures = [
            'requests' => 1,
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cache_read_tokens' => $tokens['cache_read'],
            'cache_write_tokens' => $tokens['cache_write'],
            $answered ? 'cost_micros' : 'unanswered_micros' => $cost,
            'writes_proposed' => $summary['writes_proposed'],
            'reads_proposed' => $summary['reads_proposed'],
        ];

        DB::table('assistant_usages')->upsert(
            [$ids + $figures + ['date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]],
            ['account_id', 'date', 'user_id', 'company_id'],
            collect($figures)->map(fn (int $figure, string $column) => DB::raw("{$column} + {$figure}"))->all() + ['updated_at' => $now],
        );
    }

    /**
     * Counts a reply in the hourly limit, which the usage table (a row a day)
     * can't tell.
     */
    public static function countHourly(int $cost): void
    {
        try {
            Cache::add(self::hourKey(), 0, 3700);
            Cache::increment(self::hourKey(), $cost);
        } catch (\Throwable $e) {
            nlog('assistant spend not counted: '.get_class($e));
        }
    }

    /**
     * What a reply that was cut short costs: the input `message_start`
     * reported (cache figures included), and at least the output it ran.
     * Hidden thinking streams empty deltas, so what was relayed (about three
     * characters a token) says nothing of a long think: each attempt's output
     * is also at least the seconds it ran times
     * `cut_output_tokens_per_second`, capped at `max_tokens`. After a
     * server-side fallback each attempt is priced at its own model:
     * `usage.iterations` when the stream reported them, else the first at
     * `message_start`'s figures and each fallback at the input estimate, the
     * prefix too (uncached: it runs on a model whose cache it does not
     * share). One cut short before its `message_start` costs its input
     * estimate (unstartedMicros()).
     *
     * @param  array<string, mixed> $summary AssistantRelay::run()'s.
     * @param  string $model The model it was sent to.
     * @param  int $input_tokens The conversation's estimate.
     * @param  int $prefix_tokens The estimate of the tools and the prompt sent with it.
     * @return int
     */
    public static function cutOffMicros(array $summary, string $model, int $input_tokens, int $prefix_tokens = 0): int
    {
        $usage = is_array($summary['usage'] ?? null) ? $summary['usage'] : [];
        $latest_model = is_string($summary['model'] ?? null) ? $summary['model'] : $model;

        if (! isset($usage['input_tokens'])) {
            return self::unstartedMicros($input_tokens, $latest_model, $prefix_tokens);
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
     * What a reply costs that was stopped before its `message_start`: its
     * estimated input, `assumed_cache_read_share` of it read from the cache
     * (a conversation is replayed whole every time, so most of it is), and
     * the prefix read from the cache.
     */
    public static function unstartedMicros(int $input_tokens, string $model, int $prefix_tokens = 0): int
    {
        $share = min(1.0, max(0.0, (float) config('assistant.assumed_cache_read_share')));
        $rate = self::rate($model);

        return (int) ceil($input_tokens * ($share * $rate['cache_read'] + (1 - $share) * $rate['input']) + $prefix_tokens * $rate['cache_read']);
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

        $tier = $this->onTrial() ? 'trial' : (string) ($this->company_user->account->getPlanDetails()['plan'] ?? 'trial');

        return (int) (config("assistant.daily_budget_cents.{$tier}") ?? config('assistant.daily_budget_cents.trial')) * 10000;
    }

    /**
     * What a hosted account may cost us in a month, in micro dollars: a share
     * of what its plan sells for, or for a trial an amount in all. 0 is
     * unlimited.
     */
    private function monthlyBudgetMicros(): int
    {
        if (! Ninja::isHosted()) {
            return 0;
        }

        if ($this->onTrial()) {
            return (int) config('assistant.trial_cents') * 10000;
        }

        $account = $this->company_user->account;
        // Any other plan is capped as the cheapest.
        $prices = config("assistant.plan_prices.{$account->plan}") ?? config('assistant.plan_prices.pro');
        $price = collect($prices)->first(fn ($price, $users) => $users >= $account->num_users) ?? end($prices);
        $months = $account->plan_term === Account::PLAN_TERM_YEARLY ? 10 / 12 : 1;

        return (int) round($price * $months * (float) config('assistant.monthly_share') * 1000000);
    }

    /**
     * What the account cost us this month, or on trial since it began.
     */
    private function spentMicros(): int
    {
        $since = $this->onTrial() ? $this->trialStarted() : now()->startOfMonth();

        $usage = DB::table('assistant_usages')
            ->where('account_id', $this->company_user->account_id)
            ->where('date', '>=', $since->toDateString());

        return (int) $usage->sum('cost_micros') + (int) $usage->sum('unanswered_micros');
    }

    /**
     * A hosted trial holds a plan as well as a trial plan, so
     * getPlanDetails() reports it as the plan. Not `is_trial`, which stays
     * set once the account pays.
     */
    private function onTrial(): bool
    {
        $account = $this->company_user->account;

        return $account->isTrial() || ($account->getPlanDetails()['trial'] ?? false);
    }

    private function trialStarted(): Carbon
    {
        return Carbon::parse($this->company_user->account->trial_started);
    }

    /**
     * When the assistant is back, where every account's spend together is past
     * the daily limit (tomorrow) or the hourly one (the next hour); null where
     * it is not paused. Said once a period in the log, with no content: it is
     * either heavy use or something spending what it should not.
     */
    public static function pausedUntil(): ?Carbon
    {
        $daily = self::breakerMicros('daily');
        $hourly = self::breakerMicros('hourly');
        [$period, $until] = match (true) {
            $daily > 0 && self::dailySpend() >= $daily => ['daily', now()->addDay()->startOfDay()],
            $hourly > 0 && (int) Cache::get(self::hourKey(), 0) >= $hourly => ['hourly', now()->addHour()->startOfHour()],
            default => [null, null],
        };

        if ($period !== null && Cache::add("assistant:paused:{$period}:".$until->format('YmdH'), true, $until)) {
            Log::warning("Assistant paused: the global {$period} spend limit is reached", ['until' => $until->toIso8601String()]);
        }

        return $until;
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
     * Today's spend across every account, summed at most once a minute.
     */
    private static function dailySpend(): int
    {
        return (int) Cache::remember('assistant:spend:d:'.now()->format('Ymd'), 60, function () {
            $sum = 0;

            // Every shard's: the limit is for all of hosted.
            foreach (config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [(string) config('database.default')] as $connection) {
                $today = DB::connection($connection)->table('assistant_usages')->where('date', now()->toDateString());
                $sum += (int) $today->sum('cost_micros') + (int) $today->sum('unanswered_micros');
            }

            return $sum;
        });
    }

    private static function hourKey(): string
    {
        return 'assistant:spend:h:'.now()->format('YmdH');
    }
}
