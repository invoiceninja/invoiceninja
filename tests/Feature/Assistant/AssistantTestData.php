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

namespace Tests\Feature\Assistant;

use App\Models\CompanyUser;
use App\Services\Assistant\AssistantGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\MockAccountData;

/**
 * An account that may use the assistant, for its feature tests.
 */
trait AssistantTestData
{
    use MockAccountData;

    private function setUpAssistant(): void
    {
        $this->makeTestData();

        DB::table('assistant_settings')->delete();
        Cache::forget('assistant:switches');

        // Hosted, past the beta, on a verified Pro account. Sync so
        // StreamAssistantTurn runs after the 202 (cached config may still say redis).
        config([
            'queue.default' => 'sync',
            'ninja.environment' => 'hosted',
            'mcp.enabled' => true,
            'assistant.api_key' => 'test-key',
            'assistant.account_keys' => [],
            'assistant.offer_writes' => true,
            // Use the hosted or self-hosted defaults unless a test sets its own limits.
            'assistant.global_hourly_cents' => null,
            'assistant.global_daily_cents' => null,
        ]);
        AssistantGate::saveSwitches(['beta' => false]);

        $this->account->account_sms_verified = true;
        $this->account->is_flagged = false;
        $this->account->save();

        $settings = $this->company->settings;
        $settings->enable_ai_assistant = true;
        $this->company->settings = $settings;
        $this->company->save();
    }

    private function tearDownAssistant(): void
    {
        DB::table('assistant_settings')->delete();
        Cache::forget('assistant:switches');
        RateLimiter::clear('assistant:'.$this->account->key);
        RateLimiter::clear('assistant:tokens:'.$this->account->key);
        RateLimiter::clear("assistant:consent:{$this->account->key}:{$this->user->id}");
        RateLimiter::clear("assistant:reads:{$this->account->key}:{$this->user->id}");
        Cache::forget('assistant:socket_slow');
    }

    private function companyUser(): CompanyUser
    {
        return CompanyUser::query()
            ->where('user_id', $this->user->id)
            ->where('company_id', $this->company->id)
            ->first();
    }

    private function consent(): void
    {
        $company_user = $this->companyUser();
        $company_user->assistant_consent = (object) ['version' => config('assistant.consent_version')];
        $company_user->save();
    }

    private function headers(array $extra = []): array
    {
        return array_merge([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ], $extra);
    }
}
