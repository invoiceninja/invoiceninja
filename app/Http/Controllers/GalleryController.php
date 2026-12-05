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

use App\Http\Requests\Gallery\ImportGalleryRequest;
use App\Services\Gallery\GalleryException;
use App\Services\Gallery\GalleryImporter;
use Illuminate\Http\JsonResponse;

/**
 * Adding templates from the gallery at invoiceninja.org (docs/server-gallery-api.md in
 * invoiceninja/user-portal): one endpoint, by ID, into ordinary designs.
 */
class GalleryController extends BaseController
{
    /**
     * POST /api/v1/gallery/import { "id": "ts2" } or { "id": "s-nordic" }: adds the item, or a
     * set's designs and templates, as designs. 200 when at least one was added; otherwise the
     * first item's reason (404 not_found, 410 withdrawn, 422 for the rest).
     */
    public function import(ImportGalleryRequest $request, GalleryImporter $importer): JsonResponse
    {
        if (! config('ninja.gallery.enabled')) {
            return GalleryException::disabled()->response();
        }

        /** @var \App\Models\User $user */
        $user = auth()->user();

        try {
            $results = $importer->import($user->company(), $user, (string) $request->input('id'));
        } catch (GalleryException $e) {
            return $e->response();
        }

        $added = array_filter($results, fn (array $result) => $result['status'] === 'added');
        $first = $results[0] ?? ['code' => 'not_found', 'message' => 'No template in the gallery has that ID.'];

        if ($added === []) {
            $status = match ($first['code']) {
                'not_found' => 404,
                'withdrawn' => 410,
                default => 422,
            };

            return response()->json(['message' => $first['message'], 'code' => $first['code'], 'data' => $results], $status);
        }

        return response()->json(['data' => $results]);
    }
}
