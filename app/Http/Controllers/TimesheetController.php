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

use App\Http\Requests\Timesheet\ImportTimesheetRequest;
use App\Models\Client;
use App\Services\Timesheet\TimesheetImporter;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class TimesheetController extends BaseController
{
    use MakesHash;

    /**
     * Create one task per day from an uploaded timesheet JSON, for one client
     * at one rate. With dry_run (the default) nothing is created.
     */
    public function import(ImportTimesheetRequest $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $company = $user->company();

        $client = Client::query()
            ->where('company_id', $company->id)
            ->where('id', $this->decodePrimaryKey($request->input('client_id')))
            ->first();

        if (! $client || ! $user->can('view', $client)) {
            return response()->json(['message' => 'Client not found.'], 422);
        }

        $document = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);

        if (! is_array($document)) {
            return response()->json(['message' => 'The file is not valid JSON.'], 422);
        }

        $dryRun = $request->boolean('dry_run', true);

        try {
            $result = (new TimesheetImporter($company, $user))->run($document, $client, (float) $request->input('rate'), $dryRun);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $result + ['dry_run' => $dryRun, 'client' => $client->present()->name()]]);
    }
}
