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

namespace App\Repositories;

use App\DataMapper\TaskMeta;
use App\Factory\TaskFactory;
use App\Jobs\Task\TaskAssigned;
use App\Models\Client;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Utils\Traits\GeneratesCounter;
use App\Utils\Traits\MakesHash;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * App\Repositories\TaskRepository.
 */
class TaskRepository extends BaseRepository
{
    use GeneratesCounter;
    use MakesHash;

    public $new_task = true;

    private $completed = true;

    private bool $task_round_up = true;

    private int $task_round_to_nearest = 1;

    private const CALENDAR_EVENT_LOCK_SECONDS = 10;

    private const CALENDAR_EVENT_LOCK_WAIT_SECONDS = 1;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function prepareCalendarEventMeta(array $data, Task $task): array
    {
        $meta = $this->calendarEventMeta($data, $task);

        if (! $meta) {
            if (array_key_exists('meta', $data)) {
                $data['meta'] = null;
            }

            return $data;
        }

        $userId = (int) $task->user_id;

        $originalCalendarEventId = $meta->calendar_event_id;
        $meta->calendar_event_id = $this->userScopedCalendarEventId($userId, $meta->calendar_event_id);

        $this->guardDuplicateCalendarEventTask($userId, $meta->calendar_event_id, $originalCalendarEventId, $task);

        $data['meta'] = $meta;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function calendarEventMeta(array $data, Task $task): ?TaskMeta
    {
        if (! array_key_exists('meta', $data) || is_null($data['meta']) || $data['meta'] === '') {
            return null;
        }

        $task->meta = $data['meta'];

        return $task->meta;
    }

    private function userScopedCalendarEventId(int $userId, string $calendarEventId): string
    {
        $calendarEventId = trim($calendarEventId);

        if ($calendarEventId === '' || str_starts_with($calendarEventId, $userId . ':')) {
            return $calendarEventId;
        }

        return $userId . ':' . $calendarEventId;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws ValidationException
     */
    private function calendarEventLockKey(array $data, Task $task): ?string
    {
        $meta = $this->calendarEventMeta($data, $task);

        if (! $meta) {
            return null;
        }

        $calendarEventId = $this->userScopedCalendarEventId($task->user_id, $meta->calendar_event_id);

        if ($calendarEventId === '') {
            return null;
        }

        return 'task-calendar-event:' . $task->user_id . ':' . sha1($calendarEventId);
    }

    /**
     * @throws ValidationException
     */
    private function guardDuplicateCalendarEventTask(int $userId, string $calendarEventId, string $originalCalendarEventId, Task $task): void
    {
        $query = Task::query()
            ->where('company_id', $task->company_id)
            ->where('user_id', $userId)
            ->where('is_deleted', false)
            ->whereNull('deleted_at')
            ->when($task->id, function (Builder $query) use ($task): void {
                $query->where('id', '!=', $task->id);
            })
            ->where(function (Builder $query) use ($calendarEventId, $originalCalendarEventId): void {
                $query->where('meta->calendar_event_id', $calendarEventId);

                if ($originalCalendarEventId !== $calendarEventId) {
                    $query->orWhere('meta->calendar_event_id', $originalCalendarEventId);
                }
            });

        if (! $query->exists()) {
            return;
        }

        throw ValidationException::withMessages([
            'meta.calendar_event_id' => 'A task already exists for this calendar event.',
        ]);
    }

    /**
     * Saves the task and its contacts.
     *
     * @param      array                         $data    The data
     * @param      \App\Models\Task              $task  The task
     *
     * @return     task|null  task Object
     */
    public function save(array $data, Task $task): ?Task
    {
        if ($task->id) {
            $this->new_task = false;
        }

        $rate_provided = isset($data['rate']) && is_numeric($data['rate']);

        if (!is_numeric($task->rate) && !$rate_provided) {
            $data['rate'] = 0;
        }

        $tag_ids = $this->resolveTagIdsForSync($data, $task);

        $lockKey = $this->new_task ? $this->calendarEventLockKey($data, $task) : null;

        $original_assigned_user_id = $task->assigned_user_id;

        if ($lockKey) {
            try {
                $data = Cache::lock($lockKey, self::CALENDAR_EVENT_LOCK_SECONDS)
                    ->block(self::CALENDAR_EVENT_LOCK_WAIT_SECONDS, function () use ($data, $task): array {
                        $data = $this->prepareCalendarEventMeta($data, $task);

                        $task->fill($data);
                        $task->saveQuietly();

                        return $data;
                    });
            } catch (LockTimeoutException) {
                throw ValidationException::withMessages([
                    'meta.calendar_event_id' => 'A task is already being created for this calendar event.',
                ]);
            }
        } else {
            $data = $this->prepareCalendarEventMeta($data, $task);

            $task->fill($data);
            $task->saveQuietly();
        }

        $this->init($task);

        if ($this->new_task && ! $task->status_id) {
            $task->status_id = $this->setDefaultStatus($task);
        }

        if ($this->new_task && !$rate_provided && (!$task->rate || $task->rate <= 0)) {
            $task->rate = $task->getRate();
        }

        $task->number = empty($task->number) || ! array_key_exists('number', $data) ? $this->trySaving($task) : $data['number'];

        if (isset($data['description'])) {
            $task->description = trim($data['description']);
        }

        //todo i can't set it - i need to calculate it.
        if (isset($data['status_order'])) {
            $task->status_order = $data['status_order'];
        }

        /*V4 override*/
        if (! empty($data['time_details'])) {
            $timeLog = [];
            foreach ($data['time_details'] as $detail) {
                $startTime = strtotime($detail['start_datetime'] ?? now()->format('Y-m-d'));
                $endTime = false;
                if (! empty($detail['end_datetime'])) {
                    $endTime = strtotime($detail['end_datetime']);
                } else {
                    $duration = 0;
                    if (! empty($detail['duration_seconds'])) {
                        $duration += $detail['duration_seconds'];
                    }
                    if (! empty($detail['duration_minutes'])) {
                        $duration += $detail['duration_minutes'] * 60;
                    }
                    if (! empty($detail['duration_hours'])) {
                        $duration += $detail['duration_hours'] * 60 * 60;
                    }
                    if ($duration) {
                        $endTime = $startTime + $duration;
                    }
                }
                $timeLog[] = [$startTime, $endTime];
                if (! $endTime) {
                    $data['is_running'] = true;
                }
            }
            $data['time_log'] = json_encode($timeLog);
        }

        if (isset($data['time_log']) && is_array($data['time_log'])) {
            $time_log = $data['time_log'];
        } elseif (isset($data['time_log'])) {
            $time_log = json_decode($data['time_log']);
        } elseif ($task->time_log) {
            $time_log = json_decode($task->time_log);
        } else {
            $time_log = [];
        }

        $key_values = array_column($time_log, 0);

        if (count($key_values) > 0) {
            array_multisort($key_values, SORT_ASC, $time_log);
        }

        foreach ($time_log as $key => $value) {

            if (! $this->import_mode && is_array($time_log[$key]) && count($time_log[$key]) >= 2) {
                $time_log[$key][1] = $this->roundTimeLog($time_log[$key][0], $time_log[$key][1]);
            }

        }

        if (isset($data['action'])) {
            if ($data['action'] == 'start') {
                $task->is_running = true;
                $time_log[] = [strtotime('now'), false];
            } elseif ($data['action'] == 'resume') {
                $task->is_running = true;
                $time_log[] = [strtotime('now'), false];
            } elseif ($data['action'] == 'stop' && $task->is_running) {
                $time_log[count($time_log) - 1][1] = time();
                $task->is_running = false;
            } elseif ($data['action'] == 'offline') {
                $task->is_running = $data['is_running'] ? true : false;
            }
        } elseif (isset($data['is_running'])) {
            $task->is_running = $data['is_running'] ? true : false;
        }

        $task->calculated_start_date = $this->harvestStartDate($time_log, $task);

        if (isset(end($time_log)[1])) {
            $task->is_running = end($time_log)[1] == 0;
        }

        $task->time_log = json_encode($time_log);

        $task->saveQuietly();

        // Compare with the assignee from before fill(), and dispatch after the final save so a new task has its number.
        if (! $this->import_mode && isset($data['assigned_user_id']) && $data['assigned_user_id'] != $original_assigned_user_id) {
            TaskAssigned::dispatch($task, $task->company->db)->delay(2);
        }

        if (array_key_exists('documents', $data)) {
            $this->saveDocuments($data['documents'], $task);
        }

        $this->syncResolvedTags($task, $tag_ids);

        /** An import does this once per project */
        if (! $this->import_mode) {
            $this->calculateProjectDuration($task);
        }

        return $task;
    }


    private function harvestStartDate($time_log, $task)
    {

        if (isset($time_log[0][0])) {
            return \Carbon\Carbon::createFromTimestamp((int) $time_log[0][0], $task->company->timezone()->name);
        }

        return null;

    }

    /**
     * Store tasks in bulk.
     *
     * @param array $task
     * @return Task|null
     */
    public function create($task): ?Task
    {
        /** @var \App\Models\User $user **/
        $user = auth()->user();

        return $this->save(
            $task,
            TaskFactory::create($user->company()->id, $user->id)
        );
    }

    private function setDefaultStatus(Task $task)
    {
        $first_status = $task->company->task_statuses()
                              ->whereNull('deleted_at')
                              ->orderBy('id', 'asc')
                              ->first();

        if ($first_status) {
            return $first_status->id;
        }

        return null;
    }

    /**
     * Sorts the task status order IF the old status has changed between requests
     *
     * @param  Task     $new_task The new Task model
     * @return void
     */
    public function sortStatuses($new_task)
    {
        if (! $new_task->project()->exists()) {
            return;
        }

        $index = $new_task->status_order;

        $tasks = $new_task->project->tasks->reject(function ($task) use ($new_task) {
            return $task->id == $new_task->id;
        });

        $sorted_tasks = $tasks->filter(function ($task, $key) use ($index) {
            return $key < $index;
        })->push($new_task)->merge($tasks->filter(function ($task, $key) use ($index) {
            return $key >= $index;
        }))->each(function ($item, $key) {
            $item->status_order = $key;
            $item->saveQuietly();
        });
    }

    public function start(Task $task)
    {
        //do no allow an task to be restarted if it has been invoiced
        if ($task->invoice_id) {
            return $task;
        }

        if (strlen($task->time_log) < 5) {
            $log = [];

            $start_time = time();

            $log = array_merge($log, [[$start_time, 0, "", true]]);
            $task->time_log = json_encode($log);
            $task->calculated_start_date = \Carbon\Carbon::createFromTimestamp($start_time)->addSeconds($task->company->utc_offset());

            $task->saveQuietly();
        }

        $log = json_decode($task->time_log, true);

        $last = end($log);

        if (is_array($last) && $last[1] !== 0) { // this line is a disaster
            $new = [time(), 0, "", true];

            $log = array_merge($log, [$new]);
            $task->time_log = json_encode($log);
            $task->is_running = true;
            $task->saveQuietly();
        }

        $this->calculateProjectDuration($task);

        return $task;
    }

    public function roundTimeLog(int $start_time, int $end_time): int
    {
        if (in_array($this->task_round_to_nearest, [0,1]) || $end_time == 0) {
            return $end_time;
        }

        $interval = $end_time - $start_time;

        if ($this->task_round_up) {
            return $start_time + (int) ceil($interval / $this->task_round_to_nearest) * $this->task_round_to_nearest;
        }

        if ($interval <= $this->task_round_to_nearest) {
            return $start_time;
        }

        return $start_time + (int) floor($interval / $this->task_round_to_nearest) * $this->task_round_to_nearest;

    }

    public function stop(Task $task)
    {
        $this->init($task);

        $log = json_decode($task->time_log, true);

        $last = end($log);

        if (is_array($last) && $last[1] === 0) {
            $last[1] = $this->roundTimeLog($last[0], time());

            array_pop($log);
            $log = array_merge($log, [$last]);//check at this point, it may be prepending here.

            $task->time_log = json_encode($log);
            $task->is_running = false;
            $task->saveQuietly();
        }

        $this->calculateProjectDuration($task);

        return $task;

    }

    public function triggeredActions($request, $task)
    {
        if ($request->has('start') && $request->input('start') == 'true') {
            $task = $this->start($task);
        }

        if ($request->has('stop') && $request->input('stop') == 'true') {
            $task = $this->stop($task);
        }

        return $task->fresh();
    }

    private function init(Task $task): self
    {

        $this->task_round_up = $task->client ? $task->client->getSetting('task_round_up') : $task->company->getSetting('task_round_up');
        $this->task_round_to_nearest = $task->client ? $task->client->getSetting('task_round_to_nearest') : $task->company->getSetting('task_round_to_nearest');

        return $this;

    }

    private function trySaving(Task $task)
    {
        $x = 1;

        do {
            try {
                $task->number = $this->getNextTaskNumber($task);
                $task->saveQuietly();
                $this->completed = false;
            } catch (QueryException $e) {
                $x++;

                if ($x > 50) {
                    $this->completed = false;
                }
            }
        } while ($this->completed);

        return $task->number;
    }

    public function calculateProjectDuration(Task $task)
    {

        if ($task->project) {

            $duration = 0;

            $task->project->tasks()->withTrashed()->where('is_deleted', 0)->each(function ($task) use (&$duration) {

                if (is_iterable(json_decode($task->time_log))) {

                    foreach (json_decode($task->time_log) as $log) {

                        if (!is_array($log)) {
                            continue;
                        }

                        $start_time = $log[0];
                        $end_time = $log[1] == 0 ? time() : $log[1];

                        $duration += $end_time - $start_time;

                    }
                }

            });

            $task->project->current_hours = (int) round(($duration / 60 / 60), 0);
            $task->push();
        }
    }

    /**
     * @param $task
     */
    public function restore($task)
    {
        if (!$task->trashed()) {
            return;
        }

        parent::restore($task);

        $this->calculateProjectDuration($task);

    }

    /**
     * @param $task
     */
    public function delete($task)
    {
        if ($task->is_deleted) {
            return;
        }

        parent::delete($task);

        $this->calculateProjectDuration($task);

    }


    public function bulkUpdate(\Illuminate\Database\Eloquent\Builder $models, string $column, mixed $new_value): void
    {

        // First, filter out tasks that have been invoiced
        $models->whereNull('invoice_id');

        if (stripos($column, '_id') !== false) {
            $new_value = $this->decodePrimaryKey($new_value);
        }

        if ($column === 'project_id') {
            // Handle project_id updates with client_id synchronization
            $project = Project::withTrashed()
                            ->where('id', $new_value)
                            ->company()
                            ->first();

            if ($project) {
                /** @var \App\Models\Project $project */
                $models->update([
                    'project_id' => $project->id,
                    'client_id' => $project->client_id,
                ]);
            }
        } elseif ($column === 'client_id') {

            $client = Client::withTrashed()
                    ->where('id', $new_value)
                    ->company()
                    ->first();

            if ($client) {
                // If you are updating the client - we will unset the project id!
                $models->update(['client_id' => $client->id, 'project_id' => null]);
            }

        } elseif ($column === 'assigned_user_id') {

            $user = User::withTrashed()
                    ->where('id', $new_value)
                    ->where('account_id', auth()->user()->account_id)
                    ->first();

            if ($user) {
                $models->update(['assigned_user_id' => $user->id]);
            }

        } else {
            // Assigned User
            $models->update([$column => $new_value]);
        }
    }

}
