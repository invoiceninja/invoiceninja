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

use App\Factory\DesignFactory;
use App\Models\Company;
use App\Models\Design;
use App\Models\User;
use App\Utils\Traits\MakesHash;
use Illuminate\Support\Facades\DB;

/**
 * Adds gallery items to a company by ID, as ordinary designs. The gallery is the one trusted
 * source (every third-party template is reviewed by hand before it's published there), the
 * server keeps no gallery data, and the designs render like any other custom design (Purify).
 */
class GalleryImporter
{
    use MakesHash;

    public function __construct(private GalleryClient $gallery)
    {
    }

    /**
     * Imports an item or a set. Designs and templates become designs; email and client portal
     * styles aren't designs, so they're skipped with a pointer to copying their code.
     *
     * @return list<array<string, mixed>> one result per item, in the gallery's order
     * @throws GalleryException
     */
    public function import(Company $company, User $user, string $id): array
    {
        $found = $this->gallery->resolve($id);
        $results = [];
        $counted = [];

        foreach ($found['withdrawn'] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $results[] = $this->skipped($item['id'], 'withdrawn', is_string($item['withdrawn_reason'] ?? null) ? $item['withdrawn_reason'] : 'This template was withdrawn from the gallery.');
            }
        }

        foreach ($found['missing'] as $missing) {
            if (is_string($missing)) {
                $results[] = $this->skipped($missing, 'not_found', 'No template in the gallery has that ID.');
            }
        }

        foreach ($found['items'] as $item) {
            if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_string($item['name'] ?? null) || ! is_array($item['content'] ?? null)) {
                continue;
            }

            $kind = $item['kind'] ?? null;

            if (! in_array($kind, ['design', 'template'], true)) {
                $results[] = $this->skipped($item['id'], 'not_a_design', "{$item['name']} is an email or client portal style: copy its code from its page in the gallery.");

                continue;
            }

            $min = is_string($item['min_version'] ?? null) ? $item['min_version'] : null;

            if ($min !== null && version_compare((string) config('ninja.app_version'), $min, '<')) {
                $results[] = $this->skipped($item['id'], 'requires_newer_version', 'Requires Invoice Ninja ' . implode('.', array_slice(explode('.', $min), 0, 2)) . ' or newer.');

                continue;
            }

            $design = $this->createDesign($company, $user, $item, $kind);
            $results[] = ['id' => $item['id'], 'status' => 'added', 'kind' => $kind, 'design_id' => $this->encodePrimaryKey($design->id), 'name' => $design->name];

            if (is_int($item['version'] ?? null)) {
                $counted[] = ['id' => $item['id'], 'version' => $item['version']];
            }
        }

        $this->gallery->countImports($counted);

        return $results;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function createDesign(Company $company, User $user, array $item, string $kind): Design
    {
        $content = $item['content'];
        $body = array_map('strval', array_intersect_key((array) ($content['design'] ?? []), array_flip(['includes', 'header', 'body', 'footer'])));

        // A visual design's blocks and settings live inside the design. Never an empty blocks: its
        // presence alone makes it a visual design, which renders without its HTML.
        if (! empty($content['blocks'])) {
            $body += array_intersect_key($content, array_flip(['blocks', 'documentSettings', 'pageSettings', 'customCss', 'templateId', 'builderGridVersion', 'layout']));
        }

        return DB::transaction(function () use ($company, $user, $item, $kind, $content, $body) {
            $base = mb_substr(trim($item['name']), 0, 180);
            $name = $base;

            for ($n = 2; Design::withTrashed()->where('company_id', $company->id)->where('name', $name)->exists(); $n++) {
                $name = "{$base} {$n}";
            }

            $design = DesignFactory::create($company->id, $user->id);
            $design->name = $name;
            $design->design = (object) $body;
            $design->is_template = $kind === 'template';
            $design->entities = $kind === 'template' ? implode(',', array_filter(array_map('trim', explode(',', (string) ($content['entities'] ?? ''))))) : '';
            $design->save();

            return $design;
        });
    }

    /**
     * @return array{id: string, status: string, code: string, message: string}
     */
    private function skipped(string $id, string $code, string $message): array
    {
        return ['id' => $id, 'status' => 'skipped', 'code' => $code, 'message' => $message];
    }
}
