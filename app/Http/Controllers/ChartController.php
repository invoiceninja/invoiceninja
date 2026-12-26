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

use App\Services\Chart\ChartService;
use App\Http\Requests\Chart\ShowChartRequest;
use App\Http\Requests\Chart\ShowEntityTotalsRequest;
use App\Http\Requests\Chart\ShowForecastRequest;
use App\Http\Requests\Chart\ShowProjectAnalyticsRequest;
use App\Http\Requests\Chart\ShowProjectBurnUpRequest;
use App\Http\Requests\Chart\ShowCalculatedFieldRequest;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ChartController extends BaseController
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @param ShowChartRequest $request
     */
    public function totals(ShowChartRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);

        return response()->json($cs->totals(
            $request->input('start_date'),
            $request->input('end_date'),
            $request->input('date_range') === 'all_time',
        ), 200);
    }

    public function chart_summary(ShowChartRequest $request)
    {

        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);

        return response()->json($cs->chart_summary_batched(
            $request->input('start_date'),
            $request->input('end_date'),
            $request->input('date_range') === 'all_time',
        ), 200);
    }

    /**
     * @param ShowChartRequest $request
     */
    public function totalsV2(ShowChartRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions, $request->input('include_drafts', false));

        return response()->json($cs->totals(
            $request->input('start_date'),
            $request->input('end_date'),
            $request->input('date_range') === 'all_time',
        ), 200);
    }

    public function chart_summaryV2(ShowChartRequest $request)
    {

        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions, $request->input('include_drafts', false));

        return response()->json($cs->chart_summary_batched(
            $request->input('start_date'),
            $request->input('end_date'),
            $request->input('date_range') === 'all_time',
        ), 200);
    }

    /**
     * Per currency totals for the records of an entity list.
     *
     * Scoped like the list itself (BaseController::listResponse) rather than
     * the dashboard, so the totals agree with the records the user can list.
     *
     * @param ShowEntityTotalsRequest $request
     */
    public function entity_totals(ShowEntityTotalsRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $entity = $request->input('entity');

        if ($entity == 'clients' && $user->hasExcludedPermissions($this->client_excludable_permissions, $this->client_excludable_overrides)) {
            return response()->json(['message' => ctrans('texts.access_denied')], 403);
        }

        // Users without view_{entity} see only the records they created or are assigned to
        $view_all = $user->hasPermission('view_' . Str::singular($entity));

        $cs = new ChartService($user->company(), $user, $view_all);

        return response()->json(['data' => (object) $cs->entity_totals($entity)], 200);
    }

    public function analytics_summary(ShowChartRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $start = $request->input('start_date');
        $end = $request->input('end_date');
        $all_time = $request->input('date_range') === 'all_time';
        $cacheKey = "analytics_summary:{$user->company()->id}:{$user->id}:{$start}:{$end}:" . (int) $all_time;

        $data = Cache::remember($cacheKey, (int) 0, function () use ($user, $admin_equivalent_permissions, $start, $end, $all_time) {
            $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);
            return $cs->analytics_summary($start, $end, $all_time);
        });

        return response()->json($data, 200);
    }

    public function analytics_totals(ShowChartRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $start = $request->input('start_date');
        $end = $request->input('end_date');
        $all_time = $request->input('date_range') === 'all_time';
        $cacheKey = "analytics_totals:{$user->company()->id}:{$user->id}:{$start}:{$end}:" . (int) $all_time;

        $data = Cache::remember($cacheKey, (int) 0, function () use ($user, $admin_equivalent_permissions, $start, $end, $all_time) {
            $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);
            return $cs->analytics_totals($start, $end, $all_time);
        });

        return response()->json($data, 200);
    }

    public function cashflow_forecast(ShowForecastRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $start = $request->input('start_date');
        $end = $request->input('end_date');
        $bucket = $request->input('bucket_type', 'monthly');
        $all_time = $request->input('date_range') === 'all_time';
        $cacheKey = "cashflow_forecast:{$user->company()->id}:{$user->id}:{$start}:{$end}:{$bucket}:" . (int) $all_time;

        $data = Cache::remember($cacheKey, (int) 0, function () use ($user, $admin_equivalent_permissions, $start, $end, $bucket, $all_time) {
            $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);
            return $cs->cashflow_forecast($start, $end, $bucket, $all_time);
        });

        return response()->json($data, 200);
    }

    public function client_payment_analytics(ShowChartRequest $request)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $cacheKey = "client_payment_analytics:{$user->company()->id}:{$user->id}";

        $data = Cache::remember($cacheKey, (int) 0, function () use ($user, $admin_equivalent_permissions) {
            $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);
            return $cs->client_payment_analytics();
        });

        return response()->json($data, 200);
    }

    public function project_analytics(ShowProjectAnalyticsRequest $request, Project $project)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');
        $includeDrafts = $request->input('include_drafts', false);

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions, $includeDrafts);

        return response()->json($cs->project_analytics($project), 200);
    }

    public function projectBurnup(ShowProjectBurnUpRequest $request, Project $project)
    {
        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');
        $start = $request->input('start_date');
        $end = $request->input('end_date');
        $bucket = $request->input('bucket_type', 'daily');
        $include_drafts = $request->input('include_drafts', false);

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions, $include_drafts);

        return response()->json($cs->projectBurnup($project, $start, $end, $bucket), 200);
    }

    public function calculatedFields(ShowCalculatedFieldRequest $request)
    {

        /** @var \App\Models\User auth()->user() */
        $user = auth()->user();
        $admin_equivalent_permissions = $user->isAdmin() || $user->hasExactPermissionAndAll('view_all') || $user->hasExactPermissionAndAll('edit_all');

        $cs = new ChartService($user->company(), $user, $admin_equivalent_permissions);
        $result = $cs->getCalculatedField($request->all());

        return response()->json($result, 200);

    }
}
