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

namespace App\Services\Gallery;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The template gallery at invoiceninja.org, the one trusted source. The only code that talks to
 * it, and only to config('ninja.gallery.url'). Requests carry item IDs and nothing about the
 * company, user or server.
 */
class GalleryClient
{
    /** IDs as the gallery defines them, checked before they go into a URL. */
    public const ITEM_ID = '/^[a-z0-9]{2,12}$/';

    public const SET_ID = '/^s-[a-z0-9-]{2,40}$/';

    /**
     * The most IDs the gallery's GET items takes at once (more is a 422 too_many_ids). Sets are a
     * handful of templates, well under it.
     */
    public const MAX_IDS = 50;

    /**
     * The items behind an item or set ID: latest published versions, with content.
     *
     * @return array{items: list<mixed>, missing: list<mixed>, withdrawn: list<mixed>} as the gallery sent them: check before use
     * @throws GalleryException not_found or gallery_unreachable
     */
    public function resolve(string $id): array
    {
        $id = strtolower(trim($id));

        if (preg_match(self::SET_ID, $id) === 1) {
            $set = $this->get('sets/' . $id);
            $ids = array_values(array_filter(array_map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : null, (array) $set->json('items', [])), fn ($item_id) => is_string($item_id) && preg_match(self::ITEM_ID, $item_id) === 1));

            if ($ids === []) {
                throw GalleryException::notFound();
            }
        } elseif (preg_match(self::ITEM_ID, $id) === 1) {
            $ids = [$id];
        } else {
            throw GalleryException::notFound();
        }

        $response = $this->get('items', ['ids' => implode(',', array_slice($ids, 0, self::MAX_IDS))]);

        return [
            'items' => array_values((array) $response->json('items', [])),
            'missing' => array_values((array) $response->json('missing', [])),
            'withdrawn' => array_values((array) $response->json('withdrawn', [])),
        ];
    }

    /**
     * The gallery's "added N times" counter. Best effort: a failure is ignored.
     *
     * @param  list<array{id: string, version: int}>  $items
     */
    public function countImports(array $items): void
    {
        if ($items === []) {
            return;
        }

        try {
            $this->http()->post('imports', ['items' => $items]);
        } catch (\Throwable) {
            // The counter is best effort.
        }
    }

    /**
     * @param  array<string, string>  $query
     */
    private function get(string $path, array $query = []): Response
    {
        try {
            $response = $this->http()->get($path, $query);
        } catch (ConnectionException) {
            throw GalleryException::unreachable();
        }

        if ($response->status() === 404) {
            throw GalleryException::notFound();
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw GalleryException::unreachable();
        }

        return $response;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config('ninja.gallery.url') . '/api/v1/')
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            ->withoutRedirecting()
            ->withUserAgent('InvoiceNinja/' . config('ninja.app_version'));
    }
}
