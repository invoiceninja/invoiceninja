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

namespace App\Filters;

use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Builder;

/**
 * TaskFilters.
 */
class TaskFilters extends QueryFilters
{
    use MakesHash;

    /**
     * Filter based on search text.
     *
     * @param string $filter
     * @return Builder
     */
    public function filter(string $filter = ''): Builder
    {
        if (strlen($filter) == 0) {
            return $this->builder;
        }

        return  $this->builder->where(function ($query) use ($filter) {
            $query->where('description', 'like', '%' . $filter . '%')
                          ->orWhere("number", 'like', '%' . $filter . '%')
                          ->orWhere('time_log', 'like', '%' . $filter . '%')
                          ->orWhere('custom_value1', 'like', '%' . $filter . '%')
                          ->orWhere('custom_value2', 'like', '%' . $filter . '%')
                          ->orWhere('custom_value3', 'like', '%' . $filter . '%')
                          ->orWhere('custom_value4', 'like', '%' . $filter . '%')
                          ->orWhereHas('project', function ($q) use ($filter) {
                              $q->where('name', 'like', '%' . $filter . '%');
                          })
                          ->orWhereHas('client', function ($q) use ($filter) {
                              $q->where('name', 'like', '%' . $filter . '%');
                          })
                            ->orWhereHas('client.contacts', function ($q) use ($filter) {
                                $q->where('first_name', 'like', '%' . $filter . '%')
                                  ->orWhere('last_name', 'like', '%' . $filter . '%')
                                  ->orWhere('email', 'like', '%' . $filter . '%');
                            });
        });
    }

    /**
     * Filter based on client status.
     *
     * Statuses we need to handle
     * - all
     * - invoiced
     * - uninvoiced
     *
     * @param string $value The invoice status as seen by the client
     * @return Builder
     */
    public function client_status(string $value = ''): Builder
    {
        if (strlen($value) == 0) {
            return $this->builder;
        }

        $status_parameters = explode(',', $value);

        if (in_array('all', $status_parameters)) {
            return $this->builder;
        }

        if (in_array('invoiced', $status_parameters)) {
            $this->builder->whereNotNull('invoice_id');
        }

        if (in_array('uninvoiced', $status_parameters)) {
            $this->builder->whereNull('invoice_id');
        }

        if (in_array('is_running', $status_parameters)) {
            $this->builder->where('is_running', true);
        }

        if (in_array('overdue', $status_parameters)) {
            $this->builder->where('due_date', '<', now()->setTimezone(auth()->user()->company()->timezone()->name ?? 'UTC')->toDateString());
        }

        return $this->builder;
    }

    public function project_tasks(string $project = ''): Builder
    {
        if (strlen($project) == 0) {
            return $this->builder;
        }

        return $this->builder->where('project_id', $this->decodePrimaryKey($project));
    }

    public function hash(string $hash = ''): Builder
    {
        if (strlen($hash) == 0) {
            return $this->builder;
        }

        return $this->builder->where('hash', $hash);

    }

    public function project_ids(string $project_ids = ''): Builder
    {
        if (strlen($project_ids) == 0) {
            return $this->builder;
        }

        return $this->builder->whereIn('project_id', $this->transformKeys(explode(',', $project_ids)));
    }

    public function overdue(?string $overdue = ''): Builder
    {
        if($overdue !== 'true') {
            return $this->builder;
        }

        return $this->builder->where('due_date', '<', now()->setTimezone(auth()->user()->company()->timezone()->name ?? 'UTC')->toDateString());
    }

    public function number(string $number = ''): Builder
    {
        if (strlen($number) == 0) {
            return $this->builder;
        }

        return $this->builder->where('number', $number);
    }

    /**
     * Sorts the list based on $sort.
     *
     * @param string $sort formatted as column|asc
     * @return Builder
     */
    public function sort(string $sort = ''): Builder
    {
        $sort_col = explode('|', $sort);

        if (!is_array($sort_col) || 
        count($sort_col) != 2 || 
        (!in_array($sort_col[0], \Illuminate\Support\Facades\Schema::getColumnListing('tasks')) && 
        !str_starts_with($sort_col[0], 'client.') && 
        !str_starts_with($sort_col[0], 'contact.') &&
        !str_starts_with($sort_col[0], 'date') && 
        !str_starts_with($sort_col[0], 'task_tag_ids') && 
        !str_starts_with($sort_col[0], 'documents'))) {
            return $this->builder;
        }

        $dir = ($sort_col[1] == 'asc') ? 'asc' : 'desc';

        if ($sort_col[0] == 'documents') {
            return $this->builder->withCount('documents')->orderBy('documents_count', $dir);
        }

        if ($sort_col[0] == 'date') {
            return $this->builder->orderBy('calculated_start_date', $dir);
        }

        if (in_array($sort_col[0], ['client.name', 'client_id'])) {
            return $this->builder
                ->orderByRaw(
                    "
                    CASE
                        WHEN CHAR_LENGTH((SELECT name FROM clients WHERE clients.id = tasks.client_id LIMIT 1)) > 1
                            THEN (SELECT name FROM clients WHERE clients.id = tasks.client_id LIMIT 1)
                        WHEN CHAR_LENGTH(CONCAT(
                            COALESCE((SELECT first_name FROM client_contacts WHERE client_contacts.client_id = tasks.client_id AND client_contacts.email IS NOT NULL ORDER BY client_contacts.is_primary DESC, client_contacts.id ASC LIMIT 1), ''),
                            COALESCE((SELECT last_name FROM client_contacts WHERE client_contacts.client_id = tasks.client_id AND client_contacts.email IS NOT NULL ORDER BY client_contacts.is_primary DESC, client_contacts.id ASC LIMIT 1), '')
                        )) >= 1
                            THEN TRIM(CONCAT(
                                COALESCE((SELECT first_name FROM client_contacts WHERE client_contacts.client_id = tasks.client_id AND client_contacts.email IS NOT NULL ORDER BY client_contacts.is_primary DESC, client_contacts.id ASC LIMIT 1), ''),
                                ' ',
                                COALESCE((SELECT last_name FROM client_contacts WHERE client_contacts.client_id = tasks.client_id AND client_contacts.email IS NOT NULL ORDER BY client_contacts.is_primary DESC, client_contacts.id ASC LIMIT 1), '')
                            ))
                        WHEN CHAR_LENGTH((SELECT email FROM client_contacts WHERE client_contacts.client_id = tasks.client_id AND client_contacts.email IS NOT NULL ORDER BY client_contacts.is_primary DESC, client_contacts.id ASC LIMIT 1)) > 0
                            THEN (SELECT email FROM client_contacts WHERE client_contacts.client_id = tasks.client_id AND client_contacts.email IS NOT NULL ORDER BY client_contacts.is_primary DESC, client_contacts.id ASC LIMIT 1)
                        ELSE 'No Contact Set'
                    END " . $dir
                );
        }

        if ($sort_col[0] == 'task_tag_ids') {

            return $this->builder
            ->leftJoin('taggables', function ($j) {
                $j->on('taggables.taggable_id', '=', 'tasks.id')
                  ->where('taggables.taggable_type', '=', \App\Models\Task::class);
            })
            ->leftJoin('tags', 'tags.id', '=', 'taggables.tag_id')
            ->select('tasks.*')
            ->groupBy('tasks.id')
            ->orderByRaw('CASE WHEN GROUP_CONCAT(tags.name) IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('GROUP_CONCAT(tags.name ORDER BY tags.name SEPARATOR ",") '.$dir);
        }

        /** Relationship sorting - clients */
        if (str_starts_with($sort_col[0], 'client.')) {
            $client_parts = explode('.', $sort_col[0]);

            if (!isset($client_parts[1]) || !in_array($client_parts[1], \Illuminate\Support\Facades\Schema::getColumnListing('clients'))) {
                return $this->builder;
            }

            if ($sort_col[0] === 'client.country_id') {
                return $this->builder->orderBy(
                    \App\Models\Client::select('countries.name')
                        ->join('countries', 'countries.id', '=', 'clients.country_id')
                        ->whereColumn('clients.id', 'tasks.client_id')
                        ->limit(1),
                    $dir
                );
            }

            return $this->builder->orderBy(\App\Models\Client::select($client_parts[1])
                ->whereColumn('clients.id', 'tasks.client_id')
                ->limit(1), $dir);
        }

        /** Relationship sorting - contacts */
        if (str_starts_with($sort_col[0], 'contact.')) {
            $client_parts = explode('.', $sort_col[0]);

            if (!isset($client_parts[1]) || !in_array($client_parts[1], \Illuminate\Support\Facades\Schema::getColumnListing('client_contacts'))) {
                return $this->builder;
            }

            return $this->builder->orderBy(\App\Models\ClientContact::select($client_parts[1])
                ->whereColumn('client_contacts.client_id', 'tasks.client_id')
                ->limit(1), $dir);
        }

        if ($sort_col[0] == 'user_id') {
            return $this->builder->orderBy(\App\Models\User::select('first_name')
                    ->whereColumn('users.id', 'tasks.user_id'), $dir);
        }

        if ($sort_col[0] == 'number') {
                return $this->builder->orderByRaw("
            (CASE
                WHEN tasks.number REGEXP '^[0-9]+[[:space:]]+[(]'
                    THEN REGEXP_SUBSTR(tasks.number, '^[0-9]+')
                ELSE REGEXP_REPLACE(tasks.number, '[^0-9]+', '')
            END)+0 " . $dir);
        }

        return $this->builder->orderBy($sort_col[0], $dir);
    }

    public function user_id(string $user = ''): Builder
    {
        if (strlen($user) == 0) {
            return $this->builder;
        }

        return $this->builder->where('user_id', $this->decodePrimaryKey($user));

    }

    public function assigned_user(string $user = ''): Builder
    {
        if (strlen($user) == 0) {
            return $this->builder;
        }

        return $this->builder->where('assigned_user_id', $this->decodePrimaryKey($user));

    }

    public function task_status(string $value = ''): Builder
    {
        if (strlen($value) == 0) {
            return $this->builder;
        }

        $status_parameters = explode(',', $value);

        $this->builder->where(function ($query) use ($status_parameters) {
            $query->whereIn('status_id', $this->transformKeys($status_parameters))->whereNull('invoice_id');
        });

        return $this->builder;
    }


    /**
     * Tasks whose calculated start date falls within an inclusive calendar window.
     * Also includes running tasks that started before the window.
     *
     * Pass the window bounds as Y-m-d,Y-m-d — typically first and last day of month X.
     */
    public function activity_dates(string $activity_dates = ''): Builder
    {
        if (strlen($activity_dates) === 0) {
            return $this->builder;
        }

        $date_parts = explode(',', $activity_dates);

        if (count($date_parts) !== 2) {
            return $this->builder;
        }

        try {
            $window_start = \Illuminate\Support\Carbon::parse(trim($date_parts[0]))->toDateString();
            $window_end = \Illuminate\Support\Carbon::parse(trim($date_parts[1]))->toDateString();
        } catch (\Exception) {
            return $this->builder;
        }

        if ($window_start > $window_end) {
            return $this->builder;
        }

        return $this->builder
            ->where('calculated_start_date', '!=', '0000-00-00')
            ->where(function ($query) use ($window_start, $window_end) {
                $query->whereBetween('calculated_start_date', [$window_start, $window_end])
                    ->orWhere(function ($running_query) use ($window_start) {
                        $running_query->where('is_running', true)
                            ->where('calculated_start_date', '<', $window_start);
                    });
            });
    }

    /**
     * Filters the query by the users company ID.
     *
     * @return Builder
     */
    public function entityFilter(): Builder
    {
        return $this->builder->company();
    }
}
