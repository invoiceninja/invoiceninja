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

use App\Models\Client;
use App\Models\Design;
use App\Models\GalleryImport;
use App\Models\GroupSetting;
use App\Utils\Traits\MakesHash;
use Illuminate\Support\Facades\DB;

/**
 * Undo an import, or restore the email or portal style it replaced
 * (docs/server-gallery-api.md, "POST /imports/{id}/undo" and "/restore").
 */
class GalleryUndo
{
    use MakesHash;

    /**
     * Until the design copy is in use, an import can be undone: not on a document, not used for
     * purchase orders made since (they render from the setting), and not picked anywhere else.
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

        $applied = $import->applied_settings ?? [];

        if (array_key_exists('purchase_order_design_id', $applied) && $company->purchase_orders()->withTrashed()->where('created_at', '>=', $import->created_at)->exists()) {
            return false;
        }

        return ! self::usedElsewhere($import);
    }

    /**
     * Archives the copy (never deletes it) and puts back what the import replaced, at the level
     * it was applied to. A target changed since the import is left alone and listed.
     *
     * @return array{undone: true, kept: list<string>}
     */
    public function undo(GalleryImport $import): array
    {
        if (! self::canUndo($import)) {
            throw new GalleryException('cannot_undo', 'This can no longer be undone: the design is already in use.', 409);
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
     * Email and portal styles: go back one step to what the level had before this import, as
     * long as nothing has changed it since (a newer import, or the user).
     *
     * @return array{restored: array<string, mixed>}
     */
    public function restore(GalleryImport $import): array
    {
        if (! in_array($import->kind, ['email_style', 'portal_style'], true) || $import->status !== GalleryImport::STATUS_ACTIVE) {
            throw new GalleryException('cannot_restore', 'Only an email or portal style that is still in use can be restored.', 409);
        }

        if ($this->changedSince($import) !== []) {
            throw new GalleryException('changed_since', 'This style has been changed since it was added, so there is nothing to restore.', 409);
        }

        return DB::transaction(function () use ($import) {
            $this->putBack($import, only_if_unchanged: false);

            $import->status = GalleryImport::STATUS_RESTORED;
            $import->save();

            return ['restored' => $import->previous_values ?? []];
        });
    }

    /**
     * The targets ("email", "statement"…) whose settings no longer hold what the import set.
     * A target's settings go together: an email style is email_style and email_style_custom.
     *
     * @return list<string>
     */
    public function changedSince(GalleryImport $import): array
    {
        $level = GallerySettings::forImport($import);
        $changed = [];

        foreach ($import->applied_settings ?? [] as $setting => $value) {
            if ($level->own($setting) !== $value) {
                $changed = [...$changed, ...GallerySettings::targetsFor([$setting])];
            }
        }

        return array_values(array_unique($changed));
    }

    /**
     * @return list<string> targets left alone because they changed since the import
     */
    private function putBack(GalleryImport $import, bool $only_if_unchanged): array
    {
        $level = GallerySettings::forImport($import);
        $kept = $only_if_unchanged ? $this->changedSince($import) : [];

        foreach ($import->previous_values ?? [] as $setting => $previous) {
            if (array_intersect(GallerySettings::targetsFor([$setting]), $kept) !== []) {
                continue;
            }

            $this->restoreDesign($import, $setting, $previous);
            $level->set($setting, $previous);
        }

        return $kept;
    }

    /**
     * Putting back a design that an earlier Undo archived brings it back from the archive, so
     * statements and receipts (which skip archived designs) keep using it.
     */
    private function restoreDesign(GalleryImport $import, string $setting, mixed $value): void
    {
        $design_settings = array_diff(GallerySettings::TARGETS, ['email_style_custom', 'portal_custom_css']);

        if (! is_string($value) || $value === '' || ! in_array($setting, $design_settings, true)) {
            return;
        }

        $id = $this->decodePrimaryKey($value, true);

        if (! is_int($id)) {
            return;
        }

        $design = Design::onlyTrashed()->where('company_id', $import->company_id)->find($id);
        $design?->restore();
    }

    /**
     * Whether the copy is picked for something the import didn't set (another setting, group or
     * client), so archiving it would leave that pointing at an archived design.
     */
    private static function usedElsewhere(GalleryImport $import): bool
    {
        $hashed = $import->design?->hashed_id;

        if (! $hashed) {
            return false;
        }

        $applied = $import->applied_settings ?? [];
        $own = fn (string $level, ?int $id) => $import->settings_level === $level && ($level === 'company' || $id === ($level === 'group' ? $import->group_settings_id : $import->client_id));

        foreach ((array) $import->company->settings as $setting => $value) {
            if ($value === $hashed && ! ($own('company', null) && array_key_exists($setting, $applied))) {
                return true;
            }
        }

        foreach ([GroupSetting::class => 'group', Client::class => 'client'] as $model => $level) {
            $rows = $model::query()->where('company_id', $import->company_id)->where('settings', 'like', '%"' . $hashed . '"%')->get(['id', 'settings']);

            foreach ($rows as $row) {
                foreach ((array) $row->settings as $setting => $value) {
                    if ($value === $hashed && ! ($own($level, $row->id) && array_key_exists($setting, $applied))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
