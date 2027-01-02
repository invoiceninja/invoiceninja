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

namespace App\Http\Middleware;

use App\Utils\Ninja;
use Closure;
use Illuminate\Support\Facades\Response;

class Cors
{
    /**
     * Hosted web apps that send the Turnstile pre-clearance cookie on login.
     * Credentialed CORS cannot use *, so these origins are echoed explicitly.
     *
     * @var list<string>
     */
    private const CREDENTIALED_LOGIN_ORIGINS = [
        'https://app.invoicing.co',
        'https://admin.invoicing.co',
    ];

    public function handle($request, Closure $next)
    {
        $isHostedLogin = Ninja::isHosted() && $request->is('api/v1/login');
        $credentialedOrigin = $this->credentialedLoginOrigin($request, $isHostedLogin);
        $allowOrigin = $credentialedOrigin ?? '*';

        if ($request->getMethod() == 'OPTIONS') {
            // ALLOW OPTIONS METHOD
            $headers = [
                'Access-Control-Allow-Origin' => $allowOrigin,
                'Access-Control-Allow-Methods' => 'POST, GET, OPTIONS, PUT, DELETE',
                'Access-Control-Allow-Headers' => 'X-CLIENT-PLATFORM,X-React,X-API-PASSWORD-BASE64,X-API-OAUTH-PASSWORD,X-API-COMPANY-KEY,X-CLIENT-VERSION,X-API-SECRET,X-API-TOKEN,X-API-PASSWORD,DNT,User-Agent,X-Requested-With,If-Modified-Since,Cache-Control,Content-Type,Content-Disposition,Range,X-CSRF-TOKEN,X-XSRF-TOKEN,X-LIVEWIRE,X-Socket-ID,sentry-trace,baggage',
            ];

            if ($isHostedLogin) {
                $headers['Vary'] = 'Origin';
            }

            if ($credentialedOrigin) {
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }

            return Response::make('OK', 200, $headers);
        }

        $response = $next($request);

        $response->headers->set('Access-Control-Allow-Origin', $allowOrigin);
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'X-React,X-API-PASSWORD-BASE64,X-API-OAUTH-PASSWORD,X-API-COMPANY-KEY,X-API-SECRET,X-API-TOKEN,X-API-PASSWORD,DNT,User-Agent,X-Requested-With,If-Modified-Since,Cache-Control,Content-Type,Content-Disposition,Range,X-CSRF-TOKEN,X-XSRF-TOKEN,X-LIVEWIRE,X-Socket-Id,sentry-trace,baggage');
        $response->headers->set('Access-Control-Expose-Headers', 'X-APP-VERSION,X-MINIMUM-CLIENT-VERSION,Content-Disposition,Retry-After');
        $response->headers->set('X-APP-VERSION', config('ninja.app_version'));
        $response->headers->set('X-MINIMUM-CLIENT-VERSION', config('ninja.minimum_client_version'));

        if ($isHostedLogin) {
            $response->setVary('Origin', false);
        }

        if ($credentialedOrigin) {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

    return $response;
    }

    private function credentialedLoginOrigin($request, bool $isHostedLogin): ?string
    {
        if (! $isHostedLogin) {
            return null;
        }

        $origin = $request->header('Origin');

        return in_array($origin, self::CREDENTIALED_LOGIN_ORIGINS, true) ? $origin : null;
    }
}
