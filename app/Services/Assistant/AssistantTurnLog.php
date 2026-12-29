<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use App\Models\CompanyUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The `assistant turn` log line: one per turn, served or refused, with no
 * content — who (hashed), how it ended, what it cost and how long it took.
 */
class AssistantTurnLog
{
    /**
     * @param  CompanyUser $company_user
     * @param  Request|array{client_version: string, client_platform: string} $client The request, or its client() figures (a queued job has no request).
     * @param  array<string, mixed> $fields
     */
    public static function write(CompanyUser $company_user, Request|array $client, array $fields): void
    {
        Log::info('assistant turn', array_merge([
            'account_id' => $company_user->account_id,
            'user' => substr(hash_hmac('sha256', (string) $company_user->user_id, (string) config('app.key')), 0, 12),
        ], $client instanceof Request ? self::client($client) : $client, $fields));
    }

    /**
     * The client figures the line carries, read from [$request].
     *
     * @return array{client_version: string, client_platform: string}
     */
    public static function client(Request $request): array
    {
        return [
            'client_version' => (string) $request->header('X-CLIENT-VERSION', ''),
            'client_platform' => (string) $request->header('X-CLIENT-PLATFORM', ''),
        ];
    }
}
