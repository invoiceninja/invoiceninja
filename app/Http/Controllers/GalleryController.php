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
use App\Http\Requests\Gallery\PreviewGalleryRequest;
use App\Http\Requests\Gallery\ShowGalleryRequest;
use App\Http\Requests\Gallery\UpdateGalleryImportRequest;
use App\Models\GalleryImport;
use App\Services\Gallery\GalleryClient;
use App\Services\Gallery\GalleryException;
use App\Services\Gallery\GalleryImporter;
use App\Services\Gallery\GallerySettings;
use App\Services\Gallery\GalleryUndo;
use App\Utils\Traits\MakesHash;
use App\Services\Pdf\PdfMock;
use App\Services\Template\TemplateService;
use App\Utils\TemplateEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Adding templates from the gallery at invoiceninja.org (docs/server-gallery-api.md in the
 * user-portal repo). The apps call these endpoints; they never import by themselves.
 */
class GalleryController extends Controller
{
    use MakesHash;

    public function __construct(private GalleryClient $gallery)
    {
    }

    /**
     * GET /api/v1/gallery/status: an older server answers 404, so the apps know to show the
     * by-hand steps instead.
     */
    public function status(ShowGalleryRequest $request): JsonResponse
    {
        $enabled = (bool) config('ninja.gallery.enabled');

        return response()->json([
            'enabled' => $enabled,
            'gallery_url' => config('ninja.gallery.url'),
            'server_version' => config('ninja.app_version'),
            'reachable' => $enabled && $this->gallery->reachable(),
        ]);
    }

    /**
     * GET /api/v1/gallery/items?ids=ts2,em4&level=company: the gallery's items with what this
     * server knows about them, for the add dialog.
     */
    public function items(ShowGalleryRequest $request): JsonResponse|Response
    {
        return $this->guard(function () use ($request) {
            $this->ensureEnabled();

            /** @var \App\Models\User $user */
            $user = auth()->user();
            $company = $user->company();
            $level = GallerySettings::forLevel($company, $request->input('level'));
            $ids = array_slice(array_filter(explode(',', (string) $request->input('ids'))), 0, 50);

            if ($ids === []) {
                throw GalleryException::invalid('invalid_request', 'Ask for at least one item ID.');
            }

            $found = $this->gallery->items(array_map(fn ($id) => GalleryClient::itemId($id), $ids));
            $blocked = GalleryImporter::blockedReason($company, $user);
            $data = [];

            foreach ($found['items'] as $item) {
                unset($item['content']);
                $data[] = $this->describe($item, $level, $blocked);
            }

            return response()->json(['data' => $data, 'missing' => $found['missing'], 'withdrawn' => $found['withdrawn']]);
        });
    }

    /**
     * POST /api/v1/gallery/import: by ID (several, e.g. a set) or one pasted item.
     */
    public function import(ImportGalleryRequest $request, GalleryImporter $importer): JsonResponse|Response
    {
        return $this->guard(function () use ($request, $importer) {
            $this->ensureEnabled();

            /** @var \App\Models\User $user */
            $user = auth()->user();
            $company = $user->company();

            if ($blocked = GalleryImporter::blockedReason($company, $user)) {
                throw match ($blocked) {
                    'pro_required' => GalleryException::proRequired(),
                    default => GalleryException::disabled(),
                };
            }

            $level = GallerySettings::forLevel($company, $request->input('level'));
            $use_for = array_map(fn ($targets) => array_values(array_filter((array) $targets, 'is_string')), (array) $request->input('use_for', []));
            $acknowledged = (array) $request->input('acknowledged', []);

            if ($request->has('ids')) {
                $results = $importer->importIds($company, $user, (array) $request->input('ids'), $use_for, $level, $request->input('set_id'), $acknowledged);
            } else {
                // The raw body: Laravel turns "" into null in request input, which would change a
                // pasted design (and its hash) before the rules see it.
                $raw = json_decode($request->getContent(), true);
                $data = is_array($raw) && array_key_exists('data', $raw) ? $raw['data'] : $request->input('data');
                $results = [$importer->importData($company, $user, $data, $request->input('kind'), array_values(array_filter((array) $request->input('use_for', []), 'is_string')), $level, $acknowledged)];
            }

            return response()->json(['data' => $results]);
        });
    }

    /**
     * POST /api/v1/gallery/preview: renders an item on this company's sample data without
     * saving anything, under the gallery's URL rule. Designs and templates give a PDF (or HTML
     * with ?html=true), an email style { html }, a portal style { url: null } for now.
     */
    public function preview(PreviewGalleryRequest $request, GalleryImporter $importer): JsonResponse|Response
    {
        return $this->guard(function () use ($request, $importer) {
            $this->ensureEnabled();

            /** @var \App\Models\User $user */
            $user = auth()->user();
            $company = $user->company();

            if ($request->has('id')) {
                $id = GalleryClient::itemId((string) $request->input('id'));
                $item = $request->has('version') ? $this->gallery->version($id, (int) $request->input('version')) : $this->gallery->item($id);
                $content = (array) ($item['content'] ?? []);
            } else {
                $raw = json_decode($request->getContent(), true);
                [$item, $content] = $importer->parse(is_array($raw) && array_key_exists('data', $raw) ? $raw['data'] : $request->input('data'), $request->input('kind'));
            }

            $kind = (string) ($item['kind'] ?? '');
            GalleryImporter::checkRules($kind, $content);

            if ($kind === 'portal_style') {
                return response()->json(['url' => null]);
            }

            if ($kind === 'email_style') {
                $email = (new TemplateEngine('', '', '', '', 'email_template_invoice'))->withCustomStyle((string) $content['email_style_custom'])->build();

                return response()->json(['html' => str_replace('$body', (string) $email['body'], (string) $email['wrapper']), 'subject' => $email['subject']]);
            }

            $entity = (string) $request->input('entity', in_array('invoice', (array) ($item['works_for'] ?? ['invoice']), true) ? 'invoice' : 'purchase_order');
            $renderer = $kind === 'template' ? $this->previewTemplate($company, $content) : $this->previewDesign($company, $content, $entity);

            if ($request->query('html') === 'true') {
                return response($renderer->getHtml(), 200, ['Content-Type' => 'text/html; charset=utf-8']);
            }

            return response($renderer->getPdf(), 200, ['Content-Type' => 'application/pdf']);
        });
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function previewDesign(\App\Models\Company $company, array $content, string $entity): PdfMock
    {
        $design = (array) $content['design'];

        if (array_key_exists('blocks', $content)) {
            $design['blocks'] = $content['blocks'];
        }

        return (new PdfMock(['entity_type' => $entity, 'design' => $design], $company))->build()->withGalleryUrlRule();
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function previewTemplate(\App\Models\Company $company, array $content): TemplateService
    {
        $service = new TemplateService();
        $service->gallery_url_rule = true;

        return $service->setCompany($company)
            ->setTemplate(['design' => array_merge(['includes' => '', 'header' => '', 'body' => '', 'footer' => ''], (array) $content['design'])])
            ->mock();
    }

    /**
     * POST /api/v1/gallery/imports/{id}/undo
     */
    public function undo(UpdateGalleryImportRequest $request, GalleryUndo $undo, string $import): JsonResponse|Response
    {
        return $this->guard(fn () => response()->json($undo->undo($this->findImport($import))));
    }

    /**
     * POST /api/v1/gallery/imports/{id}/restore
     */
    public function restore(UpdateGalleryImportRequest $request, GalleryUndo $undo, string $import): JsonResponse|Response
    {
        return $this->guard(fn () => response()->json($undo->restore($this->findImport($import))));
    }

    /**
     * POST /api/v1/gallery/imports/{id}/remove-protection: lets the copy load any URL again, like
     * a design the admin wrote. An explicit admin action, recorded on the import.
     */
    public function removeProtection(UpdateGalleryImportRequest $request, string $import): JsonResponse|Response
    {
        return $this->guard(function () use ($import) {
            $row = $this->findImport($import);
            $row->url_rule_removed_at = $row->url_rule_removed_at ?? now();
            $row->save();

            return response()->json(['url_rule_removed_at' => $row->url_rule_removed_at->timestamp]);
        });
    }

    /**
     * GET /api/v1/gallery/imports: the in-app gallery's "Added" tab.
     */
    public function imports(ShowGalleryRequest $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $imports = GalleryImport::query()
            ->where('company_id', $user->company()->id)
            ->with('design')
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (GalleryImport $import) => $this->presentImport($import));

        return response()->json(['data' => $imports]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function describe(array $item, GallerySettings $level, ?string $blocked): array
    {
        $compatible = GalleryImporter::compatible($item['min_version'] ?? null);
        $targets = GalleryImporter::targets($item, GalleryImport::SOURCE_GALLERY);
        $main = $targets[0] ?? null;

        $use_for = array_map(function ($target) use ($level, $main) {
            $setting = GallerySettings::TARGETS[$target];
            [$value, $inherited_from] = $level->effective($setting);

            return [
                'target' => $target,
                'setting' => $setting,
                'checked' => $target === $main,
                'current' => $level->describe($setting, $value),
                'inherited_from' => $inherited_from,
                'overridden_below' => $level->overriddenBelow($setting),
            ];
        }, $targets);

        $added = GalleryImport::query()
            ->where('company_id', $level->company->id)
            ->where('item_id', $item['id'])
            ->where('status', GalleryImport::STATUS_ACTIVE)
            ->with('design')
            ->orderByDesc('id')
            ->get()
            ->map(fn (GalleryImport $import) => $this->presentImport($import))
            ->values();

        return [
            'item' => $item,
            'compatible' => $compatible,
            'requires' => $compatible ? null : $item['min_version'],
            'allowed' => ['ok' => $blocked === null && $compatible, 'reason' => $blocked ?? ($compatible ? null : 'requires_newer_version')],
            'added' => $added,
            'use_for' => $use_for,
            'notes' => $this->notes($item, $level),
        ];
    }

    /**
     * Consequence lines for the dialog (PLAN.md 3h item 6).
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function notes(array $item, GallerySettings $level): array
    {
        $works_for = (array) ($item['works_for'] ?? []);
        $notes = [];

        if (array_intersect($works_for, ['payment_receipt', 'refund_receipt']) && $level->effective('pdf_email_attachment')[0] === false) {
            $notes[] = 'receipt_attach_pdf_off';
        }

        if (($item['kind'] ?? null) === 'email_style') {
            $notes[] = 'replaces_email_style';
        }

        if (($item['kind'] ?? null) === 'portal_style') {
            if (trim((string) $level->effective('portal_custom_css')[0]) !== '') {
                $notes[] = 'replaces_portal_css';
            }

            $notes[] = 'portal_on_payment_pages';

            if ($level->level !== 'company') {
                $notes[] = 'portal_signin_keeps_company_look';
            }
        }

        if (($item['kind'] ?? null) === 'template' && ($item['adapts_to']['language'] ?? true) === false) {
            $notes[] = 'english_labels';
        }

        return $notes;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentImport(GalleryImport $import): array
    {
        $design = $import->design;

        return [
            'import_id' => $import->hashed_id,
            'id' => $import->item_id,
            'name' => $import->name,
            'kind' => $import->kind,
            'version' => $import->version,
            'source' => $import->source,
            'status' => $import->status,
            'level' => $import->settings_level,
            'group_settings_id' => $import->group_settings_id ? $this->encodePrimaryKey($import->group_settings_id) : null,
            'client_id' => $import->client_id ? $this->encodePrimaryKey($import->client_id) : null,
            'design_id' => $design ? $design->hashed_id : null,
            'design_name' => $design?->name,
            'design_archived' => $design ? $design->trashed() : null,
            'applied' => array_keys($import->applied_settings ?? []),
            'content_changed' => $design && ! $design->trashed() ? $this->changed($import) : false,
            'can_undo' => GalleryUndo::canUndo($import),
            'created_at' => $import->created_at->timestamp,
        ];
    }

    /**
     * Whether the user edited their copy since adding it.
     */
    private function changed(GalleryImport $import): bool
    {
        return \InvoiceNinja\GalleryRules\ContentHash::of(GalleryImporter::storedContent($import->design)) !== $import->content_hash;
    }

    private function findImport(string $hashed_id): GalleryImport
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $import = GalleryImport::query()->where('company_id', $user->company()->id)->find($this->decodePrimaryKey($hashed_id));

        if (! $import) {
            throw new GalleryException('not_found', 'Nothing was added from the gallery with that ID.', 404);
        }

        return $import;
    }

    private function ensureEnabled(): void
    {
        if (! config('ninja.gallery.enabled')) {
            throw GalleryException::disabled();
        }
    }

    private function guard(callable $callback): JsonResponse|Response
    {
        try {
            return $callback();
        } catch (GalleryException $e) {
            return $e->response();
        }
    }
}
