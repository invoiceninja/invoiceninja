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

namespace App\Services\Timesheet;

use App\Factory\TaskFactory;
use App\Models\Client;
use App\Models\Company;
use App\Models\Task;
use App\Models\User;
use App\Repositories\TaskRepository;
use App\Services\Clockify\QuarterRounding;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Turns a condensed timesheet (JSON, one entry per day) into tasks for one
 * client at one hourly rate.
 *
 * Expected JSON: {"version": 1, "entries": [{"date": "2026-12-14",
 * "raw_hours": 2.1, "description": "..."}]}. `raw_hours` is rounded to quarter
 * hours with the same largest-remainder method as the Clockify import, spread
 * over each ISO week so the week's total is exact; `hours` is used when
 * `raw_hours` is missing.
 *
 * Never creates a duplicate: the same client, date and description is skipped
 * even if the hours differ.
 */
class TimesheetImporter
{
    public const SKIP_INVALID = 'invalid';

    public const SKIP_ROUNDS_TO_ZERO = 'rounds_to_zero';

    public const SKIP_DUPLICATE = 'duplicate';

    public const SKIP_FAILED = 'failed';

    public const MAX_ENTRIES = 400;

    public const DAY_START = '09:00:00';

    private DateTimeZone $timezone;

    public function __construct(
        private Company $company,
        private User $user,
    ) {
        $this->timezone = new DateTimeZone($company->timezone()->name ?? 'UTC');
    }

    /**
     * @param  array<string, mixed> $document decoded JSON
     * @return array{created: array<int, array<string, mixed>>, skipped: array<int, array<string, mixed>>, totals: array<string, mixed>}
     */
    public function run(array $document, Client $client, float $rate, bool $dryRun = true): array
    {
        $entries = $document['entries'] ?? null;

        if (($document['version'] ?? null) !== 1 || ! is_array($entries) || $entries === []) {
            throw new RuntimeException('This is not a timesheet file (expected version 1 with a list of entries).');
        }

        if (count($entries) > self::MAX_ENTRIES) {
            throw new RuntimeException('Too many entries in one file (maximum ' . self::MAX_ENTRIES . ').');
        }

        [$jobs, $skipped] = $this->prepare($entries);

        $created = [];

        $work = function () use ($jobs, $client, $rate, $dryRun, &$created, &$skipped): void {
            $existing = $this->existingTasks($client->id);

            foreach ($jobs as $job) {
                $row = $this->describe($job, $rate);

                if ($job['quarters'] === 0) {
                    $skipped[] = $row + ['reason' => self::SKIP_ROUNDS_TO_ZERO, 'detail' => 'Rounds to 0 hours.'];

                    continue;
                }

                $key = self::dedupeKey($client->id, $job['date'], $job['description']);

                if (isset($existing[$key])) {
                    $skipped[] = $row + [
                        'reason' => self::SKIP_DUPLICATE,
                        'detail' => 'A task already exists for this client, date and description.',
                        'existing_task' => $existing[$key],
                    ];

                    continue;
                }

                if ($dryRun) {
                    $created[] = $row + ['task_number' => null];
                    $existing[$key] = '(pending)';

                    continue;
                }

                try {
                    $task = $this->createTask($job, $client->id, $rate, $key);
                } catch (\Throwable $e) {
                    $skipped[] = $row + ['reason' => self::SKIP_FAILED, 'detail' => $e->getMessage()];

                    continue;
                }

                $created[] = $row + ['task_number' => $task->number];
                $existing[$key] = (string) $task->number;
            }
        };

        if ($dryRun) {
            $work();
        } else {
            // One import per company at a time, so two runs cannot both pass the duplicate check.
            Cache::lock('timesheet-import:' . $this->company->id, 300)->block(10, $work);
        }

        $hours = array_sum(array_column($created, 'rounded_hours'));

        return [
            'created' => $created,
            'skipped' => $skipped,
            'totals' => [
                'created' => count($created),
                'skipped' => count($skipped),
                'hours' => $hours,
                'amount' => round($hours * $rate, 2),
                'rate' => $rate,
            ],
        ];
    }

    /**
     * Validate each entry, merge repeats of the same day and description, and
     * round per ISO week.
     *
     * @param  array<int, mixed> $entries
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function prepare(array $entries): array
    {
        $days = [];
        $skipped = [];

        foreach ($entries as $entry) {
            $date = is_array($entry) ? (string) ($entry['date'] ?? '') : '';
            $description = is_array($entry) ? trim(preg_replace('/\s+/', ' ', (string) ($entry['description'] ?? ''))) : '';
            $hours = is_array($entry) ? ($entry['raw_hours'] ?? $entry['hours'] ?? null) : null;

            $problem = null;

            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                $problem = 'The date must be YYYY-MM-DD.';
            } elseif ($description === '' || mb_strlen($description) > 500) {
                $problem = 'A description of 1 to 500 characters is required.';
            } elseif (! is_numeric($hours) || $hours < 0 || $hours > 24) {
                $problem = 'The hours must be a number from 0 to 24.';
            }

            if ($problem) {
                $skipped[] = ['date' => $date, 'description' => $description, 'raw_hours' => is_numeric($hours) ? (float) $hours : null, 'rounded_hours' => 0, 'reason' => self::SKIP_INVALID, 'detail' => $problem];

                continue;
            }

            $key = $date . "\x1f" . mb_strtolower($description);

            if (isset($days[$key])) {
                $days[$key]['seconds'] += (int) round($hours * 3600);
            } else {
                $days[$key] = ['date' => $date, 'description' => $description, 'seconds' => (int) round($hours * 3600)];
            }
        }

        $weeks = [];

        foreach ($days as $key => $job) {
            $weeks[(new DateTimeImmutable($job['date']))->format('o-W')][] = $key;
        }

        foreach ($weeks as $keys) {
            usort($keys, fn ($a, $b) => [$days[$a]['date'], $a] <=> [$days[$b]['date'], $b]);
            $quarters = QuarterRounding::weekToDays(array_map(fn ($k) => $days[$k]['seconds'], $keys));

            foreach ($keys as $i => $k) {
                $days[$k]['quarters'] = $quarters[$i];
            }
        }

        $jobs = array_values($days);
        usort($jobs, fn ($a, $b) => $a['date'] <=> $b['date']);

        return [$jobs, $skipped];
    }

    /**
     * @param  array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function describe(array $job, float $rate): array
    {
        $hours = $job['quarters'] / 4;

        return [
            'date' => $job['date'],
            'description' => $job['description'],
            'raw_hours' => round($job['seconds'] / 3600, 2),
            'rounded_hours' => $hours,
            'amount' => round($hours * $rate, 2),
        ];
    }

    /**
     * Existing tasks for the client (archived ones count, deleted ones do not),
     * keyed like dedupeKey.
     *
     * @return array<string, string> dedupe key => task number
     */
    private function existingTasks(int $clientId): array
    {
        $existing = [];

        Task::withTrashed()
            ->where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->where('client_id', $clientId)
            ->get(['id', 'number', 'client_id', 'description', 'time_log', 'meta'])
            ->each(function (Task $task) use (&$existing): void {
                if ($task->meta?->timesheet_key) {
                    $existing[$task->meta->timesheet_key] = (string) $task->number;
                }

                $log = json_decode($task->time_log ?: '[]', true);

                if (empty($log[0][0])) {
                    return;
                }

                $date = (new DateTimeImmutable('@' . (int) $log[0][0]))->setTimezone($this->timezone)->format('Y-m-d');
                $description = preg_replace('/^\w{3} \d{1,2}\/\d{1,2} - /', '', (string) $task->description);

                $existing[self::dedupeKey($task->client_id, $date, $description)] = (string) $task->number;
            });

        return $existing;
    }

    private static function dedupeKey(int $clientId, string $date, string $description): string
    {
        return sha1(implode('|', [$clientId, $date, mb_strtolower(trim($description))]));
    }

    /**
     * @param array<string, mixed> $job
     */
    private function createTask(array $job, int $clientId, float $rate, string $key): Task
    {
        $start = new DateTimeImmutable($job['date'] . ' ' . self::DAY_START, $this->timezone);
        $end = $start->modify('+' . ($job['quarters'] * 900) . ' seconds');

        return (new TaskRepository())->save([
            'client_id' => $clientId,
            'rate' => $rate,
            'description' => $start->format('D n/j') . ' - ' . $job['description'],
            'time_log' => json_encode([[$start->getTimestamp(), $end->getTimestamp(), $job['description'], true]]),
            'meta' => ['timesheet_key' => $key],
        ], TaskFactory::create($this->company->id, $this->user->id));
    }
}
