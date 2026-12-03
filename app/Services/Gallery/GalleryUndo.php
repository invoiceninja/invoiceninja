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

use App\Models\GalleryImport;
use Illuminate\Support\Facades\DB;

/**
 * Undo an import, or restore the email or portal style it replaced
 * (docs/server-gallery-api.md, "POST /imports/{id}/undo" and "/restore").
 */
class GalleryUndo
{
    /**
     * Until the design copy is on a document, an import can be undone.
     */
    public static function canUndo(GalleryImport $import): bool
    {
        if ($import->status !== GalleryImport::STATUS_ACTIVE) {
            return false;
        }

        if (! $import->design_id) {
            return true;
        }

        $company = $import->company;

        foreach ([$company->invoices(), $company->quotes(), $company->credits(), $company->purchase_orders(), $company->recurring_invoices()] as $documents) {
            if ($documents->withTrashed()->where('design_id', $import->design_id)->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Archives the copy (never deletes it) and puts back what the import replaced, at the level
     * it was applied to. A setting changed since the import is left alone and listed.
     *
     * @return array{undone: true, kept: list<string>}
     */
    public function undo(GalleryImport $import): array
    {
        if (! self::canUndo($import)) {
            throw new GalleryException('cannot_undo', 'This can no longer be undone: the design is already used on a document.', 409);
        }

        return DB::transaction(function () use ($import) {
            $kept = $this->putBack($import, only_if_unchanged: true);

            $import->design?->delete();
            $import->status = GalleryImport::STATUS_UNDONE;
            $import->save();

            return ['undone' => true, 'kept' => $kept];
        });
    }

    /**
     * Email and portal styles: go back one step to what the level had before this import.
     *
     * @return array{restored: array<string, mixed>}
     */
    public function restore(GalleryImport $import): array
    {
        if (! in_array($import->kind, ['email_style', 'portal_style'], true) || $import->status !== GalleryImport::STATUS_ACTIVE) {
            throw new GalleryException('cannot_restore', 'Only an email or portal style that is still in use can be restored.', 409);
        }

        return DB::transaction(function () use ($import) {
            $this->putBack($import, only_if_unchanged: false);

            $import->status = GalleryImport::STATUS_RESTORED;
            $import->save();

            return ['restored' => $import->previous_values ?? []];
        });
    }

    /**
     * @return list<string> settings left alone because they changed since the import
     */
    private function putBack(GalleryImport $import, bool $only_if_unchanged): array
    {
        $level = GallerySettings::forImport($import);
        $kept = [];

        foreach ($import->previous_values ?? [] as $setting => $previous) {
            if ($only_if_unchanged && $level->own($setting) !== ($import->applied_settings[$setting] ?? null)) {
                $kept[] = $setting;

                continue;
            }

            $level->set($setting, $previous);
        }

        return $kept;
    }
}
