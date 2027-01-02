<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Libraries\MultiDB;
use App\Models\Account;
use App\Models\CompanyUser;
use App\Utils\Ninja;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Once;

/**
 * Who may use the assistant, and the switches that turn it off without a
 * deploy.
 */
class AssistantGate
{
    private const SWITCHES_KEY = 'assistant:switches';

    /**
     * The `assistant` field of a login / refresh response, for one company
     * user: whether the assistant is available and, if not, the first reason.
     *
     * The global `off` switch is deliberately not a reason: an assistant
     * switched off for a while stays in the app, which says so when asked,
     * rather than vanishing and coming back.
     *
     * @param  CompanyUser $company_user
     * @return array<string, mixed>
     */
    public static function availability(CompanyUser $company_user): array
    {
        try {
            return self::currentAvailability($company_user);
        } catch (\Throwable $e) {
            // Every login and refresh asks: switches that can not be read
            // (a deploy ahead of its migration) must not fail them.
            Log::warning('assistant availability unknown: ' . get_class($e));

            return self::hidden('error', $company_user);
        }
    }

    /**
     * The `assistant` field with nothing of what it can do.
     *
     * @return array<string, mixed>
     */
    private static function hidden(string $reason, CompanyUser $company_user): array
    {
        return [
            'available' => false,
            'reason' => $reason,
            'consent_version' => (int) config('assistant.consent_version'),
            'consented_version' => self::consentedVersion($company_user),
            'tools_hash' => '',
            'tools_hash_read' => '',
            'tools' => [],
        ];
    }

    /**
     * @param  CompanyUser $company_user
     * @return array<string, mixed>
     */
    private static function currentAvailability(CompanyUser $company_user): array
    {
        $reason = self::unavailableReason($company_user);

        // Not told about what they were not let in to.
        if ($reason === 'not_in_beta') {
            return self::hidden($reason, $company_user);
        }

        // The hashes are of the set this app version is offered (tools with
        // a newer min_client_version left out), the same set
        // /assistant/messages resolves them against for the same version.
        $client_version = AssistantTools::clientVersion();
        $tools = array_column(AssistantTools::definitions(self::offersWrites(), $client_version), 'name');

        if ($reason === null) {
            // A change that is switched off would be refused (storeWrite()).
            // Only its name goes: the model keeps the set the hashes are of.
            $tools = array_values(array_diff($tools, self::requestSwitches()['tools_off']));
        }

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'consent_version' => (int) config('assistant.consent_version'),
            'consented_version' => self::consentedVersion($company_user),
            'tools_hash' => AssistantTools::hash(self::offersWrites(), $client_version),
            // The reads-only set, for an app that makes no changes: it pins
            // this one instead, so the model is never offered a change the
            // app would refuse.
            'tools_hash_read' => AssistantTools::hash(false, $client_version),
            // Their names: the app only suggests what one of them can answer.
            'tools' => $tools,
        ];
    }

    /**
     * Why the assistant is unavailable to this company user, or null. When
     * several apply, the first in this order wins, so a free account during
     * the beta is told `not_in_beta` and never offered an upgrade for
     * something it could not get yet.
     *
     * @param  CompanyUser $company_user
     * @param  array<string, mixed>|null $switches The switches to read, or null for the request's.
     * @return string|null mcp_off, web_origin, no_key, flagged, unverified, not_in_beta, plan, company_off
     */
    public static function unavailableReason(CompanyUser $company_user, ?array $switches = null): ?string
    {
        $company = $company_user->company;
        $account = $company->account;

        $only = config('assistant.account_keys');
        $listed = in_array($account->key, $only, true);

        // Before every other reason, some of which an app shows.
        if ($only !== [] && ! $listed) {
            return 'not_in_beta';
        }

        if (! config('mcp.enabled')) {
            return 'mcp_off';
        }

        // A browser sends an Origin, and the MCP endpoint refuses one not in
        // MCP_ALLOWED_ORIGINS: an assistant there could look nothing up.
        $origin = request()->headers->get('Origin');

        if (is_string($origin) && $origin !== '' && ! in_array($origin, config('mcp.allowed_origins', []), true)) {
            return 'web_origin';
        }

        if (! config('assistant.api_key')) {
            return 'no_key';
        }

        if (Ninja::isHosted()) {
            if ($account->is_flagged) {
                return 'flagged';
            }

            if (! $account->account_sms_verified) {
                return 'unverified';
            }

            $switches ??= self::requestSwitches();
            $override = $switches['accounts'][$account->key] ?? null;

            if ($override === 'block' || ($switches['beta'] && ! $listed && $override !== 'allow')) {
                return 'not_in_beta';
            }
        }

        if (! $account->hasFeature(Account::FEATURE_AI_ASSISTANT)) {
            return 'plan';
        }

        if (! ($company->settings->enable_ai_assistant ?? false)) {
            return 'company_off';
        }

        return null;
    }

    /**
     * The `error_type` that refuses this user's turn or change right now, or
     * null. The switches are read afresh: a queue worker lives long past one
     * request.
     *
     * @param  CompanyUser $company_user
     * @return string|null assistant_disabled, plan_required, consent_required
     */
    public static function refusal(CompanyUser $company_user): ?string
    {
        $switches = self::switches();

        if ($switches['off']) {
            return 'assistant_disabled';
        }

        $reason = self::unavailableReason($company_user, $switches);

        if ($reason !== null) {
            return $reason === 'plan' ? 'plan_required' : 'assistant_disabled';
        }

        return self::hasConsent($company_user) ? null : 'consent_required';
    }

    /**
     * The consent version this user agreed to in this company, or null.
     *
     * @param  CompanyUser $company_user
     * @return int|null
     */
    public static function consentedVersion(CompanyUser $company_user): ?int
    {
        $version = $company_user->assistant_consent->version ?? null;

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * Whether this user has agreed to the current consent text.
     *
     * @param  CompanyUser $company_user
     * @return bool
     */
    public static function hasConsent(CompanyUser $company_user): bool
    {
        return self::consentedVersion($company_user) >= (int) config('assistant.consent_version');
    }

    /**
     * Whether the model is offered the write tools. Off, the assistant only
     * reads, whatever the client can do.
     */
    public static function offersWrites(): bool
    {
        return (bool) config('assistant.offer_writes');
    }

    /**
     * The runtime switches: `off` (everything), `tools_off` (tool names),
     * `accounts` (account key => allow|block), `beta` (allowlist only) and
     * `blocked_versions` (tool name => client versions refused at write time).
     *
     * @return array{off: bool, tools_off: array<int, string>, accounts: array<string, string>, beta: bool, blocked_versions: array<string, array<int, string>>}
     */
    public static function switches(): array
    {
        // Stored in the database: a deploy's cache:clear (PostUpdate,
        // self-update) must never turn a kill switch back on or empty the
        // beta. The cache only spares each request the query.
        $stored = Cache::remember(self::SWITCHES_KEY, 60, function () {
            $value = DB::connection(self::settingsConnection())->table('assistant_settings')->where('name', 'switches')->value('value');
            $decoded = is_string($value) ? json_decode($value, true) : null;

            return is_array($decoded) ? $decoded : [];
        });

        return array_merge([
            'off' => false,
            'tools_off' => [],
            'accounts' => [],
            'beta' => Ninja::isHosted(),
            'blocked_versions' => [],
        ], $stored);
    }

    /**
     * The switches, read once per request: a login lists every company.
     *
     * @return array{off: bool, tools_off: array<int, string>, accounts: array<string, string>, beta: bool, blocked_versions: array<string, array<int, string>>}
     */
    private static function requestSwitches(): array
    {
        return once(fn() => self::switches());
    }

    /**
     * Where the switches live: one database for every shard. A request runs
     * on its company's shard, and the switches must read the same from all
     * of them.
     */
    public static function settingsConnection(): string
    {
        return config('ninja.db.multi_db_enabled') ? MultiDB::$dbs[0] : (string) config('database.default');
    }

    /**
     * @param  array<string, mixed> $switches
     * @return void
     */
    public static function saveSwitches(array $switches): void
    {
        $now = now();

        DB::connection(self::settingsConnection())->table('assistant_settings')->upsert([[
            'name' => 'switches',
            'value' => json_encode(array_merge(self::switches(), $switches)),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['name'], ['value', 'updated_at']);

        Cache::forget(self::SWITCHES_KEY);

        // availability() reads them once per request.
        Once::flush();
    }
}
