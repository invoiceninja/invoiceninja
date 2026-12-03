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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The template gallery's public API (invoiceninja.org, docs/gallery-api.md). The only code
 * that talks to it, and only to config('ninja.gallery.url'). Requests carry nothing about the
 * company, user or server.
 */
class GalleryClient
{
    /** Item IDs as the gallery defines them, checked before they go into a URL. */
    public const ITEM_ID = '/^[a-z0-9]{2,12}$/';

    public const SET_ID = '/^s-[a-z0-9-]{2,40}$/';

    /**
     * The latest published version of an item, with its content.
     *
     * @return array<string, mixed>
     * @throws GalleryException not_found, withdrawn (with the item) or gallery_unreachable
     */
    public function item(string $id): array
    {
        return $this->fetchItem('items/' . self::itemId($id));
    }

    /**
     * One exact version of an item, with its content.
     *
     * @return array<string, mixed>
     * @throws GalleryException
     */
    public function version(string $id, int $version): array
    {
        if ($version < 1) {
            throw GalleryException::notFound();
        }

        return $this->fetchItem('items/' . self::itemId($id) . '/versions/' . $version);
    }

    /**
     * Several items (latest versions, with content): the items found, the IDs it doesn't know
     * and the withdrawn ones with their reason.
     *
     * @param  list<string>  $ids
     * @return array{items: list<array<string, mixed>>, missing: list<string>, withdrawn: list<array{id: string, withdrawn_reason: ?string}>}
     * @throws GalleryException
     */
    public function items(array $ids): array
    {
        $ids = array_values(array_unique(array_map(fn ($id) => self::itemId($id), $ids)));

        $response = $this->send(fn (PendingRequest $http) => $http->get('items', ['ids' => implode(',', $ids)]));

        if (! $response->successful()) {
            throw $this->error($response);
        }

        return [
            'items' => array_values((array) $response->json('items', [])),
            'missing' => array_values((array) $response->json('missing', [])),
            'withdrawn' => array_values((array) $response->json('withdrawn', [])),
        ];
    }

    /**
     * The import counter: sent after a successful import, never with anything about the company.
     * A failure is ignored.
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
     * Whether the gallery answers, checked at most every 10 minutes.
     */
    public function reachable(): bool
    {
        return Cache::remember('gallery:reachable', 600, function () {
            try {
                return $this->http()->get('categories')->successful();
            } catch (\Throwable) {
                return false;
            }
        });
    }

    /**
     * Normalises an item ID, or throws not_found for anything that isn't one.
     */
    public static function itemId(string $id): string
    {
        $id = strtolower(trim($id));

        if (preg_match(self::ITEM_ID, $id) !== 1) {
            throw GalleryException::notFound();
        }

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchItem(string $path): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($path));

        if (! $response->successful() || ! is_array($response->json())) {
            throw $this->error($response);
        }

        return $response->json();
    }

    private function send(callable $request): Response
    {
        try {
            return $request($this->http());
        } catch (ConnectionException) {
            throw GalleryException::unreachable();
        }
    }

    private function error(Response $response): GalleryException
    {
        return match ($response->json('error.code')) {
            'not_found' => GalleryException::notFound(),
            'withdrawn' => GalleryException::withdrawn((array) $response->json('error.item', [])),
            default => $response->status() === 404 ? GalleryException::notFound() : GalleryException::unreachable(),
        };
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
