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

namespace Tests\Feature;

use Tests\TestCase;

/**
 * What a web client on another origin may send and read. The Flutter web app
 * sends X-API-OAUTH-PASSWORD when an OAuth user confirms with their provider
 * (PasswordProtection), and reads Retry-After to back off a 429.
 */
class CorsHeadersTest extends TestCase
{
    public function testThePreflightAllowsTheOAuthPasswordHeader()
    {
        $allowed = $this->call('OPTIONS', '/api/v1/ping')
            ->assertOk()
            ->headers->get('Access-Control-Allow-Headers');

        $this->assertContains('X-API-OAUTH-PASSWORD', explode(',', $allowed));
    }

    public function testAResponseAllowsItAndExposesRetryAfter()
    {
        $response = $this->get('/api/v1/ping');

        $this->assertContains('X-API-OAUTH-PASSWORD', explode(',', $response->headers->get('Access-Control-Allow-Headers')));
        $this->assertContains('Retry-After', explode(',', $response->headers->get('Access-Control-Expose-Headers')));
    }

    public function testHostedLoginEchoesTheAppOriginAndAllowsCredentials()
    {
        config(['ninja.environment' => 'hosted']);

        $this->assertCredentialedLoginCors('https://app.invoicing.co');
    }

    public function testHostedLoginEchoesTheAdminOriginAndAllowsCredentials()
    {
        config(['ninja.environment' => 'hosted']);

        $this->assertCredentialedLoginCors('https://admin.invoicing.co');
    }

    public function testHostedLoginKeepsWildcardCorsForOtherOrigins()
    {
        config(['ninja.environment' => 'hosted']);

        $preflight = $this->call('OPTIONS', '/api/v1/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
        ]);

        $preflight->assertOk();
        $this->assertSame('*', $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($preflight->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('Origin', $preflight->headers->get('Vary'));

        $response = $this->withHeaders(['Origin' => 'https://evil.example'])
            ->postJson('/api/v1/login', []);

        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($response->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('Origin', $response->headers->get('Vary'));
    }

    public function testSelfHostedLoginKeepsWildcardCorsForTheHostedAppOrigin()
    {
        config(['ninja.environment' => 'selfhost']);

        $preflight = $this->call('OPTIONS', '/api/v1/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://app.invoicing.co',
        ]);

        $preflight->assertOk();
        $this->assertSame('*', $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($preflight->headers->get('Access-Control-Allow-Credentials'));
    }

    public function testHostedNonLoginRequestsKeepWildcardCors()
    {
        config(['ninja.environment' => 'hosted']);

        $response = $this->withHeaders(['Origin' => 'https://app.invoicing.co'])
            ->get('/api/v1/ping');

        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($response->headers->get('Access-Control-Allow-Credentials'));
    }

    public function testHostedLoginPrecheckKeepsWildcardCors()
    {
        config(['ninja.environment' => 'hosted']);

        $preflight = $this->call('OPTIONS', '/api/v1/login/precheck', [], [], [], [
            'HTTP_ORIGIN' => 'https://app.invoicing.co',
        ]);

        $preflight->assertOk();
        $this->assertSame('*', $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($preflight->headers->get('Access-Control-Allow-Credentials'));
    }

    private function assertCredentialedLoginCors(string $origin): void
    {
        $preflight = $this->call('OPTIONS', '/api/v1/login', [], [], [], [
            'HTTP_ORIGIN' => $origin,
        ]);

        $preflight->assertOk();
        $this->assertSame($origin, $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $preflight->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('Origin', $preflight->headers->get('Vary'));

        $response = $this->withHeaders(['Origin' => $origin])
            ->postJson('/api/v1/login', []);

        $this->assertSame($origin, $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('Origin', $response->headers->get('Vary'));
    }
}
