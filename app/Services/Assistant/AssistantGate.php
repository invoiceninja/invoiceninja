<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Models\Account;
use App\Models\CompanyUser;
use App\Utils\Ninja;
use Illuminate\Support\Facades\Cache;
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
        $reason = self::unavailableReason($company_user);

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'consent_version' => (int) config('assistant.consent_version'),
            'consented_version' => self::consentedVersion($company_user),
            'tools_hash' => AssistantTools::hash(self::offersWrites()),
            // The reads-only set, for an app that makes no changes: it pins
            // this one instead, so the model is never offered a change the
            // app would refuse.
            'tools_hash_read' => AssistantTools::hash(false),
        ];
    }

    /**
     * Why the assistant is unavailable to this company user, or null. When
     * several apply, the first in this order wins, so a free account during
     * the beta is told `not_in_beta` and never offered an upgrade for
     * something it could not get yet.
     *
     * @param  CompanyUser $company_user
     * @return string|null mcp_off, no_key, flagged, unverified, not_in_beta, plan, company_off
     */
    public static function unavailableReason(CompanyUser $company_user): ?string
    {
        $company = $company_user->company;
        $account = $company->account;

        if (! config('mcp.enabled')) {
            return 'mcp_off';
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

            // Read once per request: a login lists every company.
            $switches = once(fn () => self::switches());
            $override = $switches['accounts'][$account->key] ?? null;

            if ($override === 'block' || ($switches['beta'] && $override !== 'allow')) {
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
        return array_merge([
            'off' => false,
            'tools_off' => [],
            'accounts' => [],
            'beta' => Ninja::isHosted(),
            'blocked_versions' => [],
        ], Cache::get(self::SWITCHES_KEY, []));
    }

    /**
     * @param  array<string, mixed> $switches
     * @return void
     */
    public static function saveSwitches(array $switches): void
    {
        Cache::forever(self::SWITCHES_KEY, array_merge(self::switches(), $switches));

        // availability() reads them once per request.
        Once::flush();
    }
}
