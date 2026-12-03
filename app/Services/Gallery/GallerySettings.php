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
use App\Models\Company;
use App\Models\Design;
use App\Models\GroupSetting;
use App\Utils\Traits\MakesHash;

/**
 * The settings a gallery item can be used for, at the company, a client group or one client
 * (the "Use it for" rows of the add dialog).
 */
class GallerySettings
{
    use MakesHash;

    /** "Use it for" targets that map to a setting. report and run_template don't: they're found in Reports and Run template. */
    public const TARGETS = [
        'invoice' => 'invoice_design_id',
        'quote' => 'quote_design_id',
        'credit' => 'credit_design_id',
        'purchase_order' => 'purchase_order_design_id',
        'statement' => 'statement_design_id',
        'delivery_note' => 'delivery_note_design_id',
        'payment_receipt' => 'payment_receipt_design_id',
        'refund_receipt' => 'payment_refund_design_id',
        'email' => 'email_style_custom',
        'portal' => 'portal_custom_css',
    ];

    /** The setting that decides what a target uses (for email, the style; its HTML follows). */
    public const DECIDING_SETTING = ['email' => 'email_style'];

    public string $level = 'company';

    public ?GroupSetting $group = null;

    public ?Client $client = null;

    public function __construct(public Company $company)
    {
    }

    /**
     * "company", "group:<hashed id>" or "client:<hashed id>", for this company only.
     *
     * @throws GalleryException invalid_level
     */
    public static function forLevel(Company $company, ?string $level): self
    {
        $settings = new self($company);
        $level = $level ?: 'company';

        if ($level === 'company') {
            return $settings;
        }

        [$type, $hashed] = array_pad(explode(':', $level, 2), 2, '');
        $id = $hashed === '' ? null : $settings->decodePrimaryKey($hashed, true);
        $id = is_int($id) ? $id : null;

        if ($type === 'group' && $id) {
            $settings->group = GroupSetting::query()->where('company_id', $company->id)->find($id);
            $settings->level = 'group';
        } elseif ($type === 'client' && $id) {
            $settings->client = Client::query()->where('company_id', $company->id)->where('is_deleted', false)->find($id);
            $settings->level = 'client';
        }

        if ($settings->level === 'company' || (! $settings->group && ! $settings->client)) {
            throw GalleryException::invalid('invalid_level', 'Choose the company, one of its client groups or one of its clients.');
        }

        return $settings;
    }

    /**
     * The "Use it for" targets a list of settings belongs to.
     *
     * @param  list<string>  $settings
     * @return list<string>
     */
    public static function targetsFor(array $settings): array
    {
        $targets = array_flip(self::TARGETS) + ['email_style' => 'email'];

        return array_values(array_unique(array_filter(array_map(fn ($setting) => $targets[$setting] ?? null, $settings))));
    }

    /**
     * The level an import was applied to.
     */
    public static function forImport(\App\Models\GalleryImport $import): self
    {
        $settings = new self($import->company);
        $settings->level = $import->settings_level;
        $settings->group = $import->group_settings_id ? GroupSetting::withTrashed()->where('company_id', $import->company_id)->find($import->group_settings_id) : null;
        $settings->client = $import->client_id ? Client::withTrashed()->where('company_id', $import->company_id)->find($import->client_id) : null;

        if (($settings->level === 'group' && ! $settings->group) || ($settings->level === 'client' && ! $settings->client)) {
            throw GalleryException::invalid('invalid_level', 'The group or client this was added to no longer exists.');
        }

        return $settings;
    }

    /**
     * The value set at this level itself, or null when the level inherits it. The company
     * always has a value.
     */
    public function own(string $setting): mixed
    {
        if ($this->level === 'company') {
            return $this->company->settings->{$setting} ?? '';
        }

        // Like Client::getSetting: a client's "" means inherit, but a group's "" is a value
        // (a cleared portal CSS box), which its clients use.
        if ($this->level === 'group') {
            return property_exists($this->group->settings ?? new \stdClass(), $setting) ? ($this->group->settings->{$setting} ?? null) : null;
        }

        $value = $this->client->settings->{$setting} ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * What this level uses, and where it comes from: null (its own), "group" or "company".
     *
     * @return array{0: mixed, 1: ?string}
     */
    public function effective(string $setting): array
    {
        $own = $this->own($setting);

        if ($own !== null) {
            return [$own, null];
        }

        if ($this->level === 'client' && $this->client->group_settings_id) {
            $group = GroupSetting::query()->where('company_id', $this->company->id)->find($this->client->group_settings_id);

            if ($group && property_exists($group->settings ?? new \stdClass(), $setting) && $group->settings->{$setting} !== null) {
                return [$group->settings->{$setting}, 'group'];
            }
        }

        return [$this->company->settings->{$setting} ?? '', 'company'];
    }

    /**
     * Sets a value at this level; null removes the level's own value (back to inheriting).
     */
    public function set(string $setting, mixed $value): void
    {
        if ($this->level === 'company') {
            $settings = $this->company->settings;
            $settings->{$setting} = $value ?? '';
            $this->company->settings = $settings;
            $this->company->save();

            return;
        }

        $model = $this->level === 'group' ? $this->group : $this->client;
        $settings = $model->settings ?? new \stdClass();

        if ($value === null) {
            unset($settings->{$setting});
        } else {
            $settings->{$setting} = $value;
        }

        $model->settings = $settings;
        $model->save();
    }

    /**
     * How many groups or clients below this level have their own value, so changing this level
     * won't reach them ("3 clients in this group have their own statement design").
     */
    public function overriddenBelow(string $setting): int
    {
        if ($this->level === 'client') {
            return 0;
        }

        $path = '$.' . $setting;
        // JSON_VALID first: MySQL errors on a row that isn't JSON. A JSON null is no value.
        $has_key = fn ($query) => $query
            ->whereRaw('JSON_VALID(settings)')
            ->whereRaw('JSON_TYPE(JSON_EXTRACT(settings, ?)) IS NOT NULL', [$path])
            ->whereRaw("JSON_TYPE(JSON_EXTRACT(settings, ?)) <> 'NULL'", [$path]);
        // A client's "" means inherit; a group's "" is a value (Client::getSetting).
        $has_own = fn ($query) => $has_key($query)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(settings, ?)) <> ''", [$path]);

        $clients = Client::query()->where('company_id', $this->company->id)->where('is_deleted', false)
            ->when($this->level === 'group', fn ($query) => $query->where('group_settings_id', $this->group->id))
            ->where($has_own)
            ->count();

        if ($this->level === 'group') {
            return $clients;
        }

        return $clients + GroupSetting::query()->where('company_id', $this->company->id)->where('is_deleted', false)->where($has_key)->count();
    }

    /**
     * What a setting's value is, in words the dialog can show: a built-in or custom design and
     * its name, the email style, or whether portal CSS is set.
     *
     * @return array{type: string, id: ?string, name: ?string}
     */
    public function describe(string $setting, mixed $value): array
    {
        if ($setting === 'email_style' || $setting === 'email_style_custom') {
            $style = $setting === 'email_style' ? $value : $this->effective('email_style')[0];

            return ['type' => $style === 'custom' ? 'custom' : 'built_in', 'id' => null, 'name' => $style === 'custom' ? null : (string) $style];
        }

        if ($setting === 'portal_custom_css') {
            return ['type' => trim((string) $value) === '' ? 'none' : 'custom', 'id' => null, 'name' => null];
        }

        if (! is_string($value) || $value === '') {
            return ['type' => 'none', 'id' => null, 'name' => null];
        }

        $design = Design::withTrashed()
            ->where(fn ($query) => $query->where('company_id', $this->company->id)->orWhereNull('company_id'))
            ->find($this->decodePrimaryKey($value));

        if (! $design) {
            return ['type' => 'none', 'id' => null, 'name' => null];
        }

        return ['type' => $design->is_custom ? 'custom' : 'built_in', 'id' => $value, 'name' => $design->name];
    }
}
