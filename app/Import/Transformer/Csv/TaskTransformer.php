<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Import\Transformer\Csv;

use App\Import\ImportException;
use App\Import\Transformer\BaseTransformer;
use App\Models\TaskStatus;
use Carbon\Carbon;
use Carbon\CarbonInterval;
use Carbon\Exceptions\InvalidIntervalException;

/**
 * Class TaskTransformer.
 */
class TaskTransformer extends BaseTransformer
{
    private int $stubbed_timestamp = 0;

    /** @var array<int, int> */
    private array $end_dates = [];
    /**
     * @param $task_items_data
     *
     * @return bool|array
     */
    public function transform($task_items_data)
    {
        $this->stubbed_timestamp = time();
        $this->end_dates = [];

        if (count($task_items_data) == count($task_items_data, COUNT_RECURSIVE)) {
            $task_data = $task_items_data;
        } else {
            $task_data = reset($task_items_data);
        }

        $client_name = $this->getString($task_data, 'client.name');
        $client_email = $this->getString($task_data, 'client.email');

        $clientId = (empty($client_name) && empty($client_email)) ? null : $this->getClient(
            $client_name,
            $client_email
        );

        // $clientId = $this->getClient(
        //     $client_name,
        //     $client_email
        // );

        $projectId = $task_data['project.name'] ?? '';

        $transformed = [
            'company_id' => $this->company->id,
            'number' => $this->getString($task_data, 'task.number', null),
            'user_id' => $this->getString($task_data, 'task.user_id'),
            'rate' => $this->getFloat($task_data, 'task.rate'),
            'client_id' => $clientId,
            'project_id' => $this->getProjectId($projectId, $clientId),
            'description' => $this->getString($task_data, 'task.description'),
            'due_date' => $this->getImportDate($task_data, 'task.due_date'),
            'estimated_duration' => isset($task_data['task.estimated_duration']) && $task_data['task.estimated_duration'] !== ''
                ? $this->getNumber($task_data, 'task.estimated_duration')
                : null,
            'status_id' => $this->getTaskStatusId($task_data),
            'custom_value1' => $this->getCustomFieldValue('task1', $this->getString($task_data, 'task.custom_value1')),
            'custom_value2' => $this->getCustomFieldValue('task2', $this->getString($task_data, 'task.custom_value2')),
            'custom_value3' => $this->getCustomFieldValue('task3', $this->getString($task_data, 'task.custom_value3')),
            'custom_value4' => $this->getCustomFieldValue('task4', $this->getString($task_data, 'task.custom_value4')),
        ];

        if (count($task_items_data) == count($task_items_data, COUNT_RECURSIVE)) {
            $transformed['time_log'] = json_encode(array_filter([$this->parseLog($task_items_data)]));
            return $transformed;
        }

        $time_log = collect($task_items_data)
                            ->map(function ($item) {
                                return $this->parseLog($item);

                            })->filter()->toJson();

        $transformed['time_log'] = $time_log;

        return $transformed;
    }

    private function parseLog($item)
    {
        $start_date = false;
        $end_date = false;

        $notes = $item['task.notes'] ?? '';

        $is_billable = true;

        if (isset($item['task.billable']) && $item['task.billable'] !== '') {
            $billable = filter_var($item['task.billable'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if (is_bool($billable)) {
                $is_billable = $billable;
            }
        }

        foreach (['task.start_date', 'task.end_date'] as $field) {
            if (isset($item[$field])) {
                $item[$field] = $this->normalizeDate($item[$field]);
            }
        }

        if (isset($item['task.start_date'])) {
            $start_date = $this->resolveStartDate($item);

            if (empty($item['task.end_date']) && empty($item['task.end_time'])) {
                /** Durations of the same day follow each other */
                $day = $start_date;
                $start_date = $this->end_dates[$day] ?? $day;
                $this->end_dates[$day] = $end_date = $start_date + $this->getDuration($item);
            } else {
                $end_date = $this->resolveEndDate($item);
            }
        } elseif (isset($item['task.duration'])) {
            $start_date = $this->stubbed_timestamp;
            $end_date = $this->stubbed_timestamp += $this->getDuration($item);
        } else {
            return false;
        }

        return [(int) $start_date, (int) $end_date, (string) $notes, (bool) $is_billable];
    }

    /** The day or the month can come first, our own export has the format of the company */
    private function normalizeDate(string $date): string
    {
        if ($this->company->date_format() === 'm/d/Y') {
            return $date;
        }

        return preg_replace_callback('#^\d{1,2}/\d{1,2}/(\d{4}|\d{2})\b#', fn($matches) => $this->parseDate($matches[0]), $date);
    }

    /** 02:30:00, 2h 30m, 2.5 hours, or the seconds of our own export */
    private function getDuration($item): int
    {
        $duration = $this->getString($item, 'task.duration');

        if (str_contains($duration, ':')) {
            [$hours, $minutes, $seconds] = array_map('intval', array_pad(explode(':', $duration), 3, 0));

            return $hours * 3600 + $minutes * 60 + $seconds;
        }

        $duration = str_replace(',', '.', $duration);

        if ($duration !== '' && ! is_numeric($duration)) {
            try {
                $seconds = CarbonInterval::fromString(preg_replace(['/mins?\b/i', '/hrs?\b/i'], ['m', 'h'], $duration))->totalSeconds;
            } catch (InvalidIntervalException $e) {
                $seconds = null;
            }

            if ($seconds === null || ! preg_match('/\d/', $duration)) {
                throw new ImportException("Unknown duration {$duration}");
            }

            return (int) $seconds;
        }

        $duration = (float) $duration;

        return (int) round($duration > 24 ? $duration : $duration * 3600);
    }

    private function resolveStartDate($item)
    {

        $stub_start_date = $item['task.start_date'];
        $stub_start_date .= isset($item['task.start_time']) ? " " . $item['task.start_time'] : '';

        try {

            $stub_start_date = \Carbon\Carbon::parse($stub_start_date, $this->company->timezone()->name);
            $this->stubbed_timestamp = $stub_start_date->timestamp;

            return $stub_start_date->timestamp;
        } catch (\Exception $e) {

            nlog("fall back failed too" . $e->getMessage());

        }



        try {
            $stub_start_date = \Carbon\Carbon::parse(str_replace('/', '-', $stub_start_date), $this->company->timezone()->name);
            $this->stubbed_timestamp = $stub_start_date->timestamp;

            return $stub_start_date->timestamp;
        } catch (\Exception $e) {
            nlog("str replace fall back failed too" . $e->getMessage());
        }


        try {

            $stub_start_date = \Carbon\Carbon::createFromFormat($this->company->date_format(), $stub_start_date);
            $this->stubbed_timestamp = $stub_start_date->timestamp - $this->company->utc_offset();
        } catch (\Exception $e) {
            nlog($e->getMessage());
            return $this->stubbed_timestamp;
        }


    }

    private function resolveEndDate($item)
    {

        $stub_end_date = ($item['task.end_date'] ?? '') ?: $item['task.start_date'];
        $stub_end_date .= isset($item['task.end_time']) ? " " . $item['task.end_time'] : '';

        try {

            $stub_end_date = \Carbon\Carbon::parse($stub_end_date, $this->company->timezone()->name);

            if ($stub_end_date->timestamp == $this->stubbed_timestamp) {

                return $this->stubbed_timestamp;
            }

            $this->stubbed_timestamp = $stub_end_date->timestamp;
            return $stub_end_date->timestamp;
        } catch (\Exception $e) {
            nlog($e->getMessage());

            // return $this->stubbed_timestamp;
        }



        try {

            $stub_end_date = \Carbon\Carbon::parse(str_replace('/', '-', $stub_end_date), $this->company->timezone()->name);

            if ($stub_end_date->timestamp == $this->stubbed_timestamp) {
                return $this->stubbed_timestamp;
            }

            $this->stubbed_timestamp = $stub_end_date->timestamp;
            return $stub_end_date->timestamp;
        } catch (\Exception $e) {
            nlog($e->getMessage());

            // return $this->stubbed_timestamp;
        }




        try {

            $stub_end_date = \Carbon\Carbon::createFromFormat($this->company->date_format(), $stub_end_date);
            $this->stubbed_timestamp = $stub_end_date->timestamp - $this->company->utc_offset();
        } catch (\Exception $e) {
            nlog("fall back failed too" . $e->getMessage());
            return $this->stubbed_timestamp;
        }




    }

    private function getTaskStatusId($item): ?int
    {
        if (isset($item['task.status'])) {
            $name = strtolower(trim($item['task.status']));

            $ts = TaskStatus::query()->where('company_id', $this->company->id)
                ->where('is_deleted', false)
                ->whereRaw("LOWER(REPLACE(`name`, ' ' ,''))  = ?", [
                    strtolower(str_replace(' ', '', $name)),
                ])
                ->first();

            if ($ts) {
                return $ts->id;
            }
        }

        return TaskStatus::where('company_id', $this->company->id)
            ->where('is_deleted', false)
            ->orderBy('status_order', 'asc')
            ->first()->id ?? null;

    }

    private function getImportDate(array $data, string $field): ?string
    {
        if (!isset($data[$field]) || $data[$field] === '') {
            return null;
        }

        try {
            return Carbon::parse($this->normalizeDate($data[$field]))->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

}
