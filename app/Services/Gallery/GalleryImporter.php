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
use Illuminate\Support\Facades\Validator;

/**
 * Adds gallery items to a company by ID, as ordinary designs. The gallery is the one trusted
 * source (every third-party template is reviewed by hand before it's published there), the
 * server keeps no gallery data, and the designs render like any other custom design (Purify).
 */
class GalleryImporter
{
    use MakesHash;

    /** A design's HTML. */
    private const SECTIONS = ['includes', 'header', 'body', 'footer'];

    public function __construct(private GalleryClient $gallery)
    {
    }

    /**
     * Imports an item or a set. Designs and templates become designs; email and client portal
     * styles aren't designs, so they're skipped with a pointer to copying their code.
     *
     * @return list<array<string, mixed>> one result per item: the skipped ones, then the added ones
     * @throws GalleryException
     */
    public function import(Company $company, User $user, string $id): array
    {
        $found = $this->gallery->resolve($id);
        $results = [];
        $designs = [];
        $counted = [];

        foreach ($found['withdrawn'] as $item) {
            $results[] = $this->skipped($item['id'], 'withdrawn', $item['withdrawn_reason'] ?? 'This template was withdrawn from the gallery.');
        }

        foreach ($found['missing'] as $missing) {
            $results[] = $this->skipped($missing, 'not_found', 'No template in the gallery has that ID.');
        }

        foreach ($found['items'] as $item) {
            $kind = $item['kind'];

            if (! in_array($kind, ['design', 'template'], true)) {
                $results[] = $this->skipped($item['id'], 'not_a_design', "{$item['name']} is an email or client portal style: copy its code from its page in the gallery.");

                continue;
            }

            $min = $item['min_version'] ?? null;

            if ($min !== null && version_compare((string) config('ninja.app_version'), $min, '<')) {
                $results[] = $this->skipped($item['id'], 'requires_newer_version', 'Requires Invoice Ninja ' . implode('.', array_slice(explode('.', $min), 0, 2)) . ' or newer.');

                continue;
            }

            // Checked for every item before any is saved, so a set with a broken design adds nothing.
            if (! $this->isDesign($item['content'])) {
                throw GalleryException::unreachable();
            }

            $designs[] = $item;
        }

        foreach ($designs as $item) {
            $design = $this->createDesign($company, $user, $item, $item['kind']);
            $results[] = ['id' => $item['id'], 'status' => 'added', 'kind' => $item['kind'], 'design_id' => $this->encodePrimaryKey($design->id), 'name' => $design->name];
            $counted[] = ['id' => $item['id'], 'version' => $item['version']];
        }

        $this->gallery->countImports($counted);

        return $results;
    }

    /**
     * A design or template's content: its four sections, with something in them or a visual
     * design's blocks. Anything else would be saved as a blank or broken design.
     *
     * @param  array<string, mixed>  $content
     */
    private function isDesign(array $content): bool
    {
        $validator = Validator::make($content, [
            'design' => 'required|array',
            'design.includes' => 'present|string',
            'design.header' => 'present|string',
            'design.body' => 'present|string',
            'design.footer' => 'present|string',
            'blocks' => 'sometimes|array|list',
            'customCss' => 'sometimes|nullable|string',
            'entities' => 'sometimes|nullable|string',
        ]);

        if ($validator->fails()) {
            return false;
        }

        return trim(implode('', array_intersect_key($content['design'], array_flip(self::SECTIONS)))) !== '' || ! empty($content['blocks']);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function createDesign(Company $company, User $user, array $item, string $kind): Design
    {
        $content = $item['content'];
        $body = array_intersect_key($content['design'], array_flip(self::SECTIONS));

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
