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
use App\Utils\Ninja;
use App\Utils\Traits\MakesHash;
use App\Services\Pdf\PdfMock;
use App\Services\Template\TemplateService;
use App\Utils\TemplateEngine;
use Illuminate\Http\JsonResponse;
use InvoiceNinja\GalleryRules\ContentHash;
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
            // Only admins see what a group or client uses; everyone else gets the company's.
            $level = GallerySettings::forLevel($company, $user->isAdmin() ? $request->input('level') : 'company');
            $ids = array_values(array_unique(array_filter(array_map(fn ($id) => strtolower(trim($id)), explode(',', (string) $request->input('ids'))))));

            if ($ids === []) {
                throw GalleryException::invalid('invalid_request', 'Ask for at least one item ID.');
            }

            if (count($ids) > 50) {
                throw GalleryException::invalid('too_many_ids', 'Ask for at most 50 items at a time.');
            }

            $valid = array_values(array_filter($ids, fn ($id) => preg_match(GalleryClient::ITEM_ID, $id) === 1));
            $found = $valid === [] ? ['items' => [], 'missing' => [], 'withdrawn' => []] : $this->gallery->items($valid);
            $blocked = GalleryImporter::blockedReason($company, $user);
            $data = [];
            $missing = array_values(array_diff($ids, $valid));

            foreach ($found['items'] as $item) {
                try {
                    $item = GalleryImporter::checkItem(is_array($item) ? $item : []);
                } catch (GalleryException) {
                    $missing[] = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : '';

                    continue;
                }

                unset($item['content']);
                $data[] = $this->describe($item, $level, $blocked);
            }

            return response()->json(['data' => $data, 'missing' => array_values(array_filter([...$missing, ...$found['missing']])), 'withdrawn' => $found['withdrawn']]);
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

            if ($request->has('ids') && $request->has('data')) {
                throw GalleryException::invalid('invalid_request', 'Send either ids or data, not both.');
            }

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
        // Content isn't fetched here: a template's entities are its runs_on.
        $targets = GalleryImporter::targets($item, GalleryImport::SOURCE_GALLERY, ['entities' => implode(',', array_filter((array) ($item['runs_on'] ?? []), 'is_string'))]);
        $main = $targets[0] ?? null;
        $self_hosted_only = ($item['kind'] ?? null) === 'portal_style' && Ninja::isHosted();
        $reason = $blocked ?? ($self_hosted_only ? 'self_hosted_only' : ($compatible ? null : 'requires_newer_version'));

        $use_for = array_map(function ($target) use ($level, $main) {
            // What decides an email's look is email_style; its HTML only counts when it's custom.
            $setting = GallerySettings::DECIDING_SETTING[$target] ?? GallerySettings::TARGETS[$target];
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
            'allowed' => ['ok' => $reason === null, 'reason' => $reason],
            'acknowledgement_required' => ($item['kind'] ?? null) === 'portal_style' && GalleryImporter::acknowledgementRequired($level),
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
        $active = $import->status === GalleryImport::STATUS_ACTIVE;
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $admin = $user->isAdmin();

        // Changed since adding: a design copy edited in the designer, or (email and portal
        // styles, which are settings) a value replaced at its level.
        $changed = match (true) {
            ! $active => false,
            $design !== null => ! $design->trashed() && ContentHash::of(GalleryImporter::storedContent($design)) !== $import->content_hash,
            default => (new GalleryUndo())->changedSince($import) !== [],
        };

        return [
            'import_id' => $import->hashed_id,
            'id' => $import->item_id,
            'name' => $import->name,
            'kind' => $import->kind,
            'version' => $import->version,
            'source' => $import->source,
            // "state" is this import (active, undone, restored); PR B's update check adds the
            // gallery's own status (published, withdrawn).
            'state' => $import->status,
            'level' => $import->settings_level,
            'group_settings_id' => $admin && $import->group_settings_id ? $this->encodePrimaryKey($import->group_settings_id) : null,
            'client_id' => $admin && $import->client_id ? $this->encodePrimaryKey($import->client_id) : null,
            'design_id' => $design ? $design->hashed_id : null,
            'design_name' => $design?->name,
            'design_archived' => $design ? $design->trashed() : null,
            'applied' => GallerySettings::targetsFor(array_keys($import->applied_settings ?? [])),
            // What Restore previous would bring back, in words ("light", a design's name, custom CSS).
            'previous' => $admin && $active ? $this->previous($import) : null,
            'content_changed' => $changed,
            'can_undo' => GalleryUndo::canUndo($import),
            'created_at' => $import->created_at->timestamp,
        ];
    }

    /**
     * @return array<string, array{type: string, id: ?string, name: ?string}|null>
     */
    private function previous(GalleryImport $import): array
    {
        try {
            $level = GallerySettings::forImport($import);
        } catch (GalleryException) {
            return [];
        }

        $previous = [];

        foreach ($import->previous_values ?? [] as $setting => $value) {
            if ($setting === 'email_style_custom') {
                continue; // described by email_style
            }

            // null: the level inherited it.
            $previous[$setting] = $value === null ? null : $level->describe($setting, $value);
        }

        return $previous;
    }

    private function findImport(string $hashed_id): GalleryImport
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $id = $this->decodePrimaryKey($hashed_id, true);
        $import = is_int($id) ? GalleryImport::query()->where('company_id', $user->company()->id)->find($id) : null;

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
