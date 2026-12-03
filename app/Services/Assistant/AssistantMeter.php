<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Models\CompanyUser;
use App\Utils\Ninja;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meters the assistant's spend.
 *
 * Costs are kept in micro dollars (a token count times a rate in dollars per
 * million tokens). A turn starts while any of the day's allowance is left;
 * each turn in flight holds a reservation of its estimate, so parallel turns
 * can not all start on the same remainder. After the turn the meter records
 * what the upstream reported and drops the reservation. Each reservation
 * expires on its own, so one a killed worker never dropped frees itself.
 */
class AssistantMeter
{

    public function __construct(private CompanyUser $company_user)
    {
    }

    /**
     * Why a new turn can not start now, or null.
     *
     * @param  int $reserve_micros
     * @return string|null budget_exhausted, upstream_busy
     */
    public function refusal(int $reserve_micros): ?string
    {
        if ($this->globalSpendExceeded()) {
            return 'upstream_busy';
        }

        $budget = $this->dailyBudgetMicros();

        if ($budget === 0) {
            return null;
        }

        $account_id = $this->company_user->account_id;

        if ($this->spentToday(['account_id' => $account_id]) + $this->reserved() >= $budget) {
            return 'budget_exhausted';
        }

        $user_budget = (int) ($budget * (float) config('assistant.user_share'));

        if ($this->spentToday(['account_id' => $account_id, 'user_id' => $this->company_user->user_id]) >= $user_budget) {
            return 'budget_exhausted';
        }

        return null;
    }

    /**
     * An estimate of a turn's cost: the input as uncached tokens, and a
     * typical reply. A turn may cost more; it is still recorded in full.
     *
     * @param  int $input_tokens
     * @return int
     */
    public static function estimateMicros(int $input_tokens): int
    {
        $rate = self::rate((string) config('assistant.model'));

        return (int) ceil($input_tokens * $rate['input'] + 8000 * $rate['output']);
    }

    /**
     * Holds $micros of the allowance for a turn in flight.
     *
     * @return string The reservation, for release().
     *
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException
     */
    /**
     * The least a turn that ended early costs: its input as reported by
     * `message_start` (cache figures included), and the output the client
     * was sent; without a `message_start`, the input estimate alone. A turn
     * the upstream itself failed costs only what it reported.
     *
     * @param  array<string, mixed>|null $summary AssistantRelay::run()'s summary, or null if it never ran.
     * @param  string $model
     * @param  int $input_tokens The estimate the turn was admitted on.
     * @return int
     */
    public static function cutOffMicros(?array $summary, string $model, int $input_tokens): int
    {
        if (($summary['completed'] ?? false) || ($summary['ended_by'] ?? null) === 'upstream_error') {
            return 0;
        }

        $usage = $summary['usage'] ?? [];

        if (! isset($usage['input_tokens'])) {
            return (int) ceil($input_tokens * self::rate($model)['input']);
        }

        // About three characters a token for what was relayed.
        $usage['output_tokens'] = max((int) ($usage['output_tokens'] ?? 0), (int) ceil(($summary['relayed_chars'] ?? 0) / 3));

        return self::costMicros($usage, $summary['model'] ?? $model);
    }

    public function reserve(int $micros): string
    {
        $id = Str::random(16);

        $this->changeReservations(function (array $reservations) use ($id, $micros) {
            $reservations[$id] = [$micros, time() + $this->reservationSeconds()];

            return $reservations;
        });

        return $id;
    }

    public function release(string $id): void
    {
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
     * Records a finished turn.
     *
     * @param  array<string, mixed> $usage The final `usage` of the turn.
     * @param  string $model The model the turn was sent to.
     * @param  int $writes_proposed Write tool calls the model made.
     * @return int The turn's cost in micro dollars.
     */
    public function record(array $usage, string $model, int $writes_proposed, int $minimum_micros = 0): int
    {
        // A turn cut short reports little of its output; it costs at least
        // its estimate, so stopping a turn early is never a way around the
        // allowance.
        $cost = max(self::costMicros($usage, $model), $minimum_micros);
        $tokens = self::tokens($usage);
        $now = now();

        DB::table('assistant_usages')->upsert([[
            'account_id' => $this->company_user->account_id,
            'company_id' => $this->company_user->company_id,
            'user_id' => $this->company_user->user_id,
            'date' => $now->toDateString(),
            'requests' => 1,
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cache_read_tokens' => $tokens['cache_read'],
            'cache_write_tokens' => $tokens['cache_write'],
            'cost_micros' => $cost,
            'writes_proposed' => $writes_proposed,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['account_id', 'company_id', 'user_id', 'date'], [
            'requests' => DB::raw('requests + 1'),
            'input_tokens' => DB::raw('input_tokens + '.$tokens['input']),
            'output_tokens' => DB::raw('output_tokens + '.$tokens['output']),
            'cache_read_tokens' => DB::raw('cache_read_tokens + '.$tokens['cache_read']),
            'cache_write_tokens' => DB::raw('cache_write_tokens + '.$tokens['cache_write']),
            'cost_micros' => DB::raw('cost_micros + '.$cost),
            'writes_proposed' => DB::raw('writes_proposed + '.$writes_proposed),
            'updated_at' => $now,
        ]);

        foreach (['h' => $now->format('YmdH'), 'd' => $now->format('Ymd')] as $period => $stamp) {
            $key = "assistant:spend:{$period}:{$stamp}";
            Cache::add($key, 0, $period === 'h' ? 3700 : 90000);
            Cache::increment($key, $cost);
        }

        return $cost;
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

    private function spentToday(array $where): int
    {
        return (int) DB::table('assistant_usages')
            ->where($where)
            ->where('date', now()->toDateString())
            ->sum('cost_micros');
    }

    private function globalSpendExceeded(): bool
    {
        $hourly = (int) config('assistant.global_hourly_cents') * 10000;
        $daily = (int) config('assistant.global_daily_cents') * 10000;
        $now = now();

        return ($hourly > 0 && (int) Cache::get('assistant:spend:h:'.$now->format('YmdH'), 0) >= $hourly)
            || ($daily > 0 && (int) Cache::get('assistant:spend:d:'.$now->format('Ymd'), 0) >= $daily);
    }

    /**
     * The micro dollars held by turns in flight.
     */
    private function reserved(): int
    {
        $now = time();

        return (int) array_sum(array_map(
            fn (array $reservation) => $reservation[1] > $now ? $reservation[0] : 0,
            Cache::get($this->reservationKey(), []),
        ));
    }

    /**
     * @param  \Closure(array<string, array{0: int, 1: int}>): array<string, array{0: int, 1: int}> $change
     */
    private function changeReservations(\Closure $change): void
    {
        $key = $this->reservationKey();

        Cache::lock("{$key}:lock", 5)->block(3, function () use ($key, $change) {
            $now = time();
            $live = array_filter(Cache::get($key, []), fn (array $reservation) => $reservation[1] > $now);

            Cache::put($key, $change($live), $this->reservationSeconds());
        });
    }

    private function reservationSeconds(): int
    {
        return (int) config('assistant.stream_seconds') + 60;
    }

    /**
     * Keyed by the account key: numeric ids repeat across hosted databases.
     */
    private function reservationKey(): string
    {
        return 'assistant:reserved:'.$this->company_user->account->key;
    }
}
