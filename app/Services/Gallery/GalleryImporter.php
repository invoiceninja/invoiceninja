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
use App\Models\Account;
use App\Models\Company;
use App\Models\Design;
use App\Models\GalleryImport;
use App\Models\User;
use App\Utils\Ninja;
use App\Utils\Traits\MakesHash;
use Illuminate\Support\Facades\DB;
use InvoiceNinja\GalleryRules\ContentHash;
use InvoiceNinja\GalleryRules\Finding;
use InvoiceNinja\GalleryRules\Validator;

/**
 * Adds gallery items to a company (docs/server-gallery-api.md, "POST /import"): fetch or verify,
 * check again here, create the design copy, apply "Use it for" at the chosen level keeping
 * what it replaced, record a gallery_imports row and count the import on the gallery.
 */
class GalleryImporter
{
    use MakesHash;

    /** Targets a pasted (unlisted) item may be used for, by kind. Gallery items use their own works_for. */
    private const PASTED_TARGETS = [
        'design' => ['invoice', 'quote', 'credit', 'purchase_order'],
        'email_style' => ['email'],
        'portal_style' => ['portal'],
    ];

    public function __construct(private GalleryClient $gallery)
    {
    }

    /**
     * Imports by ID. Each item is its own transaction, so a set can partly succeed.
     *
     * @param  list<string>  $ids
     * @param  array<string, list<string>>  $use_for  item ID => targets
     * @return list<array<string, mixed>>
     */
    public function importIds(Company $company, User $user, array $ids, array $use_for, GallerySettings $level, ?string $set_id, array $acknowledged = []): array
    {
        $results = [];
        $counted = [];
        $use_for = array_change_key_case($use_for, CASE_LOWER);
        $wanted = [];

        foreach ($ids as $raw) {
            $id = strtolower(trim((string) $raw));

            if (isset($wanted[$id])) {
                continue; // the same item twice ("ts2", "TS2") is added once
            }

            $wanted[$id] = preg_match(GalleryClient::ITEM_ID, $id) === 1;
        }

        // One request for the whole set: a slow or unreachable gallery fails it once, not per item.
        $valid = array_keys(array_filter($wanted));
        $found = $valid === [] ? ['items' => [], 'missing' => [], 'withdrawn' => []] : $this->gallery->items($valid);
        $items = [];

        foreach ($found['items'] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $items[strtolower($item['id'])] = $item;
            }
        }

        $withdrawn = [];

        foreach ($found['withdrawn'] as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $withdrawn[strtolower($row['id'])] = $row;
            }
        }

        foreach (array_keys($wanted) as $id) {
            try {
                if (isset($withdrawn[$id])) {
                    throw GalleryException::withdrawn($withdrawn[$id]);
                }

                if (! isset($items[$id])) {
                    throw GalleryException::notFound();
                }

                $item = self::checkItem($items[$id]);
                $import = $this->add($company, $user, $item, $item['content'], GalleryImport::SOURCE_GALLERY, $use_for[$id] ?? [], $level, $set_id, $acknowledged);
                $results[] = $this->added($import);

                if ($this->firstToday($import)) {
                    $counted[] = ['id' => $import->item_id, 'version' => (int) $import->version];
                }
            } catch (GalleryException $e) {
                $results[] = ['id' => $id, 'status' => 'failed', 'code' => $e->error_code, 'message' => $e->getMessage(), ...$e->extra];
            }
        }

        $this->gallery->countImports($counted);

        return $results;
    }

    /**
     * The gallery's item as this server needs it, or an error: never trust its shape.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function checkItem(array $item): array
    {
        $valid = is_string($item['id'] ?? null) && preg_match(GalleryClient::ITEM_ID, strtolower($item['id'])) === 1
            && is_int($item['version'] ?? null) && $item['version'] >= 1
            && in_array($item['kind'] ?? null, Validator::KINDS, true)
            && is_string($item['name'] ?? null) && trim($item['name']) !== ''
            && is_array($item['works_for'] ?? []) && is_array($item['content'] ?? null)
            && (! isset($item['min_version']) || is_string($item['min_version']))
            && (! isset($item['creator']['name']) || is_string($item['creator']['name']));

        if (! $valid) {
            throw new GalleryException('invalid_item', 'The gallery sent something this server doesn\'t understand. You can still add it by hand with Copy design code.', 502);
        }

        $item['id'] = strtolower($item['id']);
        $item['works_for'] = array_values(array_filter($item['works_for'] ?? [], 'is_string'));

        return $item;
    }

    /**
     * Imports pasted data: a gallery envelope (verified against the gallery when it can be
     * reached, then tracked like an ID import) or a design, email style or portal CSS from
     * anywhere, which is unmoderated: the same rules, no updates, never counted.
     *
     * @param  list<string>  $use_for
     * @return array<string, mixed>
     */
    public function importData(Company $company, User $user, mixed $data, ?string $kind, array $use_for, GallerySettings $level, array $acknowledged = []): array
    {
        try {
            [$item, $content, $source] = $this->parse($data, $kind);
            $import = $this->add($company, $user, $item, $content, $source, $use_for, $level, null, $acknowledged);
        } catch (GalleryException $e) {
            return ['id' => isset($item) ? $item['id'] : 'pasted', 'status' => 'failed', 'code' => $e->error_code, 'message' => $e->getMessage(), ...$e->extra];
        }

        if ($source === GalleryImport::SOURCE_GALLERY && $this->firstToday($import)) {
            $this->gallery->countImports([['id' => $import->item_id, 'version' => (int) $import->version]]);
        }

        return $this->added($import);
    }

    /**
     * Whether this user may add items here, and if not, why (shown instead of the Add button).
     */
    public static function blockedReason(Company $company, User $user): ?string
    {
        if (! config('ninja.gallery.enabled')) {
            return 'disabled';
        }

        if (! $user->isAdmin()) {
            return 'not_admin';
        }

        if (! $company->account->hasFeature(Account::FEATURE_API)) {
            return 'pro_required';
        }

        return null;
    }

    /**
     * The targets an item may be used for: its verified works_for, or by kind for pasted items.
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    public static function targets(array $item, string $source, array $content = []): array
    {
        $kind = (string) ($item['kind'] ?? '');

        if ($kind === 'template') {
            // A template can only be used for what its entities give it data for.
            $entities = array_map('trim', explode(',', (string) ($content['entities'] ?? '')));
            $possible = array_values(array_filter([
                in_array('client', $entities, true) ? 'statement' : null,
                in_array('invoice', $entities, true) ? 'delivery_note' : null,
                in_array('payment', $entities, true) ? 'payment_receipt' : null,
                in_array('payment', $entities, true) ? 'refund_receipt' : null,
            ]));
        } else {
            $possible = self::PASTED_TARGETS[$kind] ?? [];
        }

        // A gallery item offers what moderation verified, within what its kind can do.
        return $source === GalleryImport::SOURCE_GALLERY
            ? array_values(array_intersect((array) ($item['works_for'] ?? []), $possible))
            : $possible;
    }

    /**
     * The first time a portal style is used for a group or a client, the admin confirms that
     * the sign-in page keeps the company look (PLAN.md 3h); after that it's a normal line.
     */
    public static function acknowledgementRequired(GallerySettings $level): bool
    {
        return $level->level !== 'company' && ! GalleryImport::query()
            ->where('company_id', $level->company->id)
            ->where('kind', 'portal_style')
            ->where('settings_level', '<>', 'company')
            ->exists();
    }

    /**
     * Whether a version of Invoice Ninja is at least an item's min_version.
     */
    public static function compatible(?string $min_version): bool
    {
        return ! $min_version || version_compare((string) config('ninja.app_version'), $min_version, '>=');
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $content
     * @param  list<string>  $use_for
     */
    private function add(Company $company, User $user, array $item, array $content, string $source, array $use_for, GallerySettings $level, ?string $set_id, array $acknowledged): GalleryImport
    {
        $kind = (string) ($item['kind'] ?? '');

        if (($item['status'] ?? 'published') === 'withdrawn') {
            throw GalleryException::withdrawn($item);
        }

        if (! self::compatible($item['min_version'] ?? null)) {
            throw GalleryException::requiresNewerVersion((string) $item['min_version']);
        }

        if ($kind === 'portal_style' && Ninja::isHosted()) {
            throw GalleryException::selfHostedOnly();
        }

        self::checkRules($kind, $content);

        if (in_array($kind, ['email_style', 'portal_style'], true) && $use_for === []) {
            // An email or portal style is a setting, not a record: adding it means using it.
            $use_for = $kind === 'email_style' ? ['email'] : ['portal'];
        }

        $targets = self::targets($item, $source, $content);
        $unknown = array_diff($use_for, $targets);

        if ($unknown !== []) {
            throw GalleryException::invalid('invalid_use_for', "This template can't be used for " . implode(', ', $unknown) . '.');
        }

        if ($kind === 'portal_style' && in_array('portal', $use_for, true) && self::acknowledgementRequired($level) && ! in_array('portal_signin_keeps_company_look', $acknowledged, true)) {
            throw GalleryException::invalid('acknowledgement_required', "Your clients' sign-in page keeps the company look.");
        }

        return DB::transaction(function () use ($company, $user, $item, $content, $source, $use_for, $level, $set_id, $kind) {
            $design = in_array($kind, ['design', 'template'], true) ? $this->createDesign($company, $user, $item, $content, $kind) : null;

            [$applied, $previous] = $this->apply($level, $kind, $content, $use_for, $design);

            return GalleryImport::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'item_id' => (string) $item['id'],
                'version' => $item['version'] ?? null,
                'set_id' => $set_id && preg_match(GalleryClient::SET_ID, $set_id) === 1 ? $set_id : null,
                'kind' => $kind,
                'source' => $source,
                'name' => mb_substr((string) $item['name'], 0, 191),
                'design_id' => $design?->id,
                'settings_level' => $level->level,
                'group_settings_id' => $level->group?->id,
                'client_id' => $level->client?->id,
                'applied_settings' => $applied,
                'previous_values' => $previous,
                'content_hash' => ContentHash::of($design ? self::storedContent($design) : $content),
                'status' => GalleryImport::STATUS_ACTIVE,
            ]);
        });
    }

    /**
     * A design copy's content in the gallery's shape, as it is stored: its hash at import is
     * compared later to spot the user's own edits.
     *
     * @return array<string, mixed>
     */
    public static function storedContent(Design $design): array
    {
        $body = (array) json_decode((string) json_encode($design->design), true);
        $content = ['design' => array_intersect_key($body, array_flip(['includes', 'header', 'body', 'footer']))];

        if (array_key_exists('blocks', $body)) {
            $content['blocks'] = $body['blocks'];
        }

        if ($design->is_template) {
            $content['entities'] = (string) $design->entities;
        }

        return $content;
    }

    /**
     * The gallery rules again, here: a pasted item hasn't been through them, and a gallery item
     * must not depend on the gallery having run them.
     *
     * @param  array<string, mixed>  $content
     */
    public static function checkRules(string $kind, array $content): void
    {
        if (! in_array($kind, Validator::KINDS, true)) {
            throw GalleryException::invalid('invalid_content', "That isn't a design, template, email style or portal style.");
        }

        $errors = Validator::validate($kind, $content)->errors();

        if ($errors !== []) {
            throw GalleryException::invalidContent(array_map(fn (Finding $finding) => [
                'code' => $finding->code,
                'field' => $finding->field,
                'message' => $finding->message,
            ], $errors));
        }
    }

    /**
     * The design copy, named after the item and its creator ("Color statement (Invoice Ninja)"),
     * with a number when the company already has that name.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $content
     */
    private function createDesign(Company $company, User $user, array $item, array $content, string $kind): Design
    {
        $creator = $item['creator']['name'] ?? null;
        $base = mb_substr(trim((string) $item['name']) . ($creator ? " ({$creator})" : ''), 0, 180);
        $name = $base;

        for ($n = 2; Design::withTrashed()->where('company_id', $company->id)->where('name', $name)->exists(); $n++) {
            $name = "{$base} {$n}";
        }

        $body = array_intersect_key((array) $content['design'], array_flip(['includes', 'header', 'body', 'footer']));

        if (array_key_exists('blocks', $content)) {
            $body['blocks'] = $content['blocks'];
        }

        $design = DesignFactory::create($company->id, $user->id);
        $design->name = $name;
        $design->design = (object) $body;
        $design->is_template = $kind === 'template';
        $design->entities = $kind === 'template' ? implode(',', array_filter(array_map('trim', explode(',', (string) ($content['entities'] ?? ''))))) : '';
        $design->save();

        return $design;
    }

    /**
     * Applies "Use it for" at the level. Returns the values set and what the level had before
     * (its own value, or null when it inherited), for Undo and Restore previous.
     *
     * @param  array<string, mixed>  $content
     * @param  list<string>  $use_for
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function apply(GallerySettings $level, string $kind, array $content, array $use_for, ?Design $design): array
    {
        $values = [];

        foreach ($use_for as $target) {
            if ($target === 'email') {
                $values['email_style'] = 'custom';
                $values['email_style_custom'] = (string) $content['email_style_custom'];
            } elseif ($target === 'portal') {
                $values['portal_custom_css'] = (string) $content['portal_custom_css'];
            } elseif ($design) {
                $values[GallerySettings::TARGETS[$target]] = $design->hashed_id;
            }
        }

        $previous = [];

        foreach ($values as $setting => $value) {
            $previous[$setting] = $level->own($setting);
            $level->set($setting, $value);
        }

        return [$values, $previous];
    }

    /**
     * Pasted data as [item, content, source]: a verified gallery envelope (source gallery) or
     * anything else (source pasted).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}
     */
    public function parse(mixed $data, ?string $kind): array
    {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : $data;
        }

        // A gallery envelope ("Copy design code" on invoiceninja.org).
        if (is_array($data) && isset($data['gallery'], $data['kind'], $data['content']) && is_array($data['content'])) {
            return $this->fromEnvelope($data);
        }

        // An exported design: the admin portal's full design, or the inner design object.
        if (is_array($data)) {
            $inner = isset($data['design']) && is_array($data['design']) ? $data['design'] : $data;

            if (! isset($inner['body']) && ! isset($inner['header'])) {
                throw GalleryException::invalid('invalid_content', "That isn't a design, template, email style or portal style.");
            }

            $is_template = (bool) ($data['is_template'] ?? false) || $kind === 'template';
            $content = ['design' => array_intersect_key($inner, array_flip(['includes', 'header', 'body', 'footer']))];

            if (isset($inner['blocks'])) {
                $content['blocks'] = $inner['blocks'];
            }

            if ($is_template) {
                $content['entities'] = (string) ($data['entities'] ?? '');
            }

            $name = is_string($data['name'] ?? null) && trim($data['name']) !== '' ? trim($data['name']) : 'Pasted design';

            return [['id' => 'pasted', 'kind' => $is_template ? 'template' : 'design', 'name' => $name, 'version' => null], $content, GalleryImport::SOURCE_PASTED];
        }

        // Raw email HTML or portal CSS: the app says which, from the screen it's on.
        if (is_string($data) && in_array($kind, ['email_style', 'portal_style'], true)) {
            $content = $kind === 'email_style' ? ['email_style_custom' => $data] : ['portal_custom_css' => $data];
            $name = $kind === 'email_style' ? 'Pasted email style' : 'Pasted portal style';

            return [['id' => 'pasted', 'kind' => $kind, 'name' => $name, 'version' => null], $content, GalleryImport::SOURCE_PASTED];
        }

        throw GalleryException::invalid('invalid_content', "That isn't a design, template, email style or portal style.");
    }

    /**
     * A gallery envelope is tracked like an ID import only when the gallery has that exact
     * version with the same content; anything else is treated as pasted.
     *
     * @param  array<string, mixed>  $envelope
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}
     */
    private function fromEnvelope(array $envelope): array
    {
        $content = $envelope['content'];
        $id = (string) ($envelope['gallery']['id'] ?? '');
        $version = (int) ($envelope['gallery']['version'] ?? 0);
        $kind = (string) $envelope['kind'];

        try {
            $item = self::checkItem($this->gallery->version($id, $version));

            if (($item['kind'] ?? null) === $kind && ($item['content_hash'] ?? null) === ContentHash::of($content)) {
                return [$item, $content, GalleryImport::SOURCE_GALLERY];
            }
        } catch (GalleryException $e) {
            if ($e->error_code === 'withdrawn') {
                throw $e;
            }
        }

        $name = 'Pasted ' . str_replace('_', ' ', $kind);

        // Not the gallery's: don't let it look like the gallery item it claims to be.
        return [['id' => 'pasted', 'kind' => $kind, 'name' => $name, 'version' => null], $content, GalleryImport::SOURCE_PASTED];
    }

    /**
     * @return array<string, mixed>
     */
    private function added(GalleryImport $import): array
    {
        return [
            'id' => $import->item_id,
            'status' => 'added',
            'import_id' => $import->hashed_id,
            'design_id' => $import->design_id ? $this->encodePrimaryKey($import->design_id) : null,
            'applied' => GallerySettings::targetsFor(array_keys($import->applied_settings ?? [])),
            'source' => $import->source,
            'can_undo' => true,
        ];
    }

    /**
     * The gallery counts an item at most once per company per day.
     */
    private function firstToday(GalleryImport $import): bool
    {
        return ! GalleryImport::query()
            ->where('company_id', $import->company_id)
            ->where('item_id', $import->item_id)
            ->where('source', GalleryImport::SOURCE_GALLERY)
            ->where('id', '<>', $import->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();
    }
}
