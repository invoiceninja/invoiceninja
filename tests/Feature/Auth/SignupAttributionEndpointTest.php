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

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Http\Middleware\ThrottleRequestsWithPredis;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Propaganistas\LaravelDisposableEmail\Facades\DisposableDomains;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SignupAttributionEndpointTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['db-ninja-01'];

    protected function setUp(): void
    {

        \Mockery::mock('overload:' . \Modules\Admin\Jobs\Account\NinjaUser::class)
            ->shouldReceive('handle')
            ->once()
            ->andReturnNull();

        parent::setUp();

        config(['database.default' => 'db-ninja-01']);

        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithPredis::class]);

        DisposableDomains::setMxResolver(fn () => []);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
            '*' => Http::response(),
        ]);
        Bus::fake();

        config(['ninja.environment' => 'hosted', 'ninja.cloudflare.turnstile.secret' => 'test-secret']);
    }

    #[DataProvider('referralCodeProvider')]
public function testEmailSignupPreservesReferralCode(array $overrides, ?string $expected_rc): void
{
    $email = $this->email();

    $this->postJson($this->signupUrl(), $this->payload($email, $overrides))
        ->assertSuccessful();

    $account = User::query()->where('email', $email)->firstOrFail()->account;

    $this->assertSame($expected_rc, $account->referral_code);
    $this->assertArrayNotHasKey('rc', $account->attribution);
}

public static function referralCodeProvider(): array
{
    return [
        'nested referral' => [
            ['attribution' => ['rc' => 'friend']],
            'friend',
        ],
        'top-level referral' => [
            ['rc' => 'direct'],
            'direct',
        ],
        'top-level takes precedence' => [
            ['rc' => 'direct', 'attribution' => ['rc' => 'friend']],
            'direct',
        ],
        'missing referral' => [
            [],
            null,
        ],
        'malformed nested referral' => [
            ['attribution' => ['rc' => ['invalid']]],
            null,
        ],
    ];
}

    public function testAttributionPayloadIsStoredOnTheAccount(): void
    {
        $email = $this->email();

        $this->withHeaders(['CF-IPCountry' => 'US', 'CF-Connecting-IP' => '203.0.113.9', 'X-React' => 'true'])
            ->postJson($this->signupUrl(), $this->payload($email, [
                'attribution' => [
                    'utm_source'   => 'facebook',
                    'utm_medium'   => 'cpc',
                    'utm_campaign' => 'january_launch',
                ],
            ]))->assertSuccessful();

        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame([
            'utm_source'     => 'facebook',
            'utm_medium'     => 'cpc',
            'utm_campaign'   => 'january_launch',
            'country'        => 'US',
            'consent_region' => '0',
            'ip'             => '203.0.113.9',
            'signup_method'  => 'email',
        ], array_diff_key($account->attribution, array_flip(['ga_client_id', 'ga_client_id_generated'])));
        $this->assertMatchesRegularExpression('/^\d{9}\.\d{10}$/', $account->attribution['ga_client_id']);
        $this->assertSame('react', $account->platform);

        $this->assertSame('facebook', $account->utm_source);
        $this->assertSame('cpc', $account->utm_medium);
        $this->assertSame('january_launch', $account->utm_campaign);
    }

    public function testClickIdsAreStoredAndUnknownKeysAreIgnored(): void
    {
        $email = $this->email();

        $this->withHeader('CF-IPCountry', 'US')->postJson($this->signupUrl(), $this->payload($email, [
            'attribution' => [
                'utm_source' => 'facebook',
                'fbclid'     => 'abc123',
                'gclid'      => 'def456',
                'rc'         => 'friend',
                'ref'        => 'newsletter',
            ],
        ]))->assertSuccessful();

        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame('facebook', $account->attribution['utm_source']);
        $this->assertSame('abc123', $account->attribution['fbclid']);
        $this->assertSame('def456', $account->attribution['gclid']);
        $this->assertMatchesRegularExpression(
            '/^fb\.1\.\d{13}\.abc123$/',
            $account->attribution['fbc']
        );
        $this->assertArrayNotHasKey('ref', $account->attribution);
    }

    public function testClickIdsNeedConsentInTheEu(): void
    {
        $attribution = ['utm_source' => 'google', 'lp' => '/lp/ads/', 'gclid' => 'def456', 'fbclid' => 'abc123', 'obref' => 'ob-1'];

        $email = $this->email();
        $this->withHeader('CF-IPCountry', 'DE')
            ->postJson($this->signupUrl(), $this->payload($email, ['attribution' => $attribution]))
            ->assertSuccessful();
        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame('google', $account->attribution['utm_source']);
        $this->assertSame('/lp/ads/', $account->attribution['lp']);
        $this->assertSame('1', $account->attribution['consent_region']);
        $this->assertEmpty(array_intersect_key($account->attribution, array_flip(['gclid', 'fbclid', 'fbc', 'obref'])));

        $email = $this->email();
        $this->withHeader('CF-IPCountry', 'DE')
            ->postJson($this->signupUrl(), $this->payload($email, ['attribution' => $attribution + ['ad_consent' => '1']]))
            ->assertSuccessful();
        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame('def456', $account->attribution['gclid']);
        $this->assertSame('ob-1', $account->attribution['obref']);
    }

    public function testOversizedAttributionDoesNotBlockSignup(): void
    {
        $email = $this->email();

        $attribution = ['utm_source' => str_repeat('a', 501)];

        for ($i = 0; $i < 35; $i++) {
            $attribution['utm_key'.$i] = 'value';
        }

        $this->postJson($this->signupUrl(), $this->payload($email, [
            'attribution' => $attribution,
        ]))->assertSuccessful();

        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertCount(30, array_filter(array_keys($account->attribution), fn ($key) => str_starts_with($key, 'utm_key')));
        $this->assertArrayNotHasKey('utm_source', $account->attribution);
    }

    public function testAttributionValuesUpToFiveHundredCharactersAreKept(): void
    {
        $email = $this->email();

        $this->postJson($this->signupUrl(), $this->payload($email, [
            'attribution' => [
                'utm_source' => str_repeat('a', 500),
                'lp'         => '/lp/ads/inventory/',
            ],
        ]))->assertSuccessful();

        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame(str_repeat('a', 500), $account->attribution['utm_source']);
        $this->assertSame('/lp/ads/inventory/', $account->attribution['lp']);
        $this->assertSame('127.0.0.1', $account->default_company->ip);
    }

    public function testOversizedLegacyUtmFieldsDoNotBlockSignup(): void
    {
        $email = $this->email();

        $this->postJson($this->signupUrl(), $this->payload($email, [
            'utm_source' => str_repeat('a', 500),
            'utm_medium' => ['nested'],
        ]))->assertSuccessful();

        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame(str_repeat('a', 191), $account->utm_source);
        $this->assertNull($account->utm_medium);
    }

    public function testGoogleSignupStoresAttribution(): void
    {
        $email = $this->email();

        $google = \Mockery::mock('overload:App\Libraries\OAuth\Providers\Google');
        $google->shouldReceive('getTokenResponse')->andReturn(['email' => $email]);
        $google->shouldReceive('harvestEmail')->andReturn($email);
        $google->shouldReceive('harvestSubField')->andReturn(Str::random(20));
        $google->shouldReceive('harvestName')->andReturn('Attribution Test');

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0', 'CF-IPCountry' => 'US'])
            ->postJson('/api/v1/oauth_login?provider=google&id_token=token&create=true', [
                'attribution' => ['gclid' => 'def456', 'rc' => 'friend'],
            ])
            ->assertSuccessful();

        $account = User::query()->where('email', $email)->firstOrFail()->account;

        $this->assertSame('def456', $account->attribution['gclid']);
        $this->assertSame('google', $account->attribution['signup_method']);
        $this->assertArrayNotHasKey('rc', $account->attribution);
        $this->assertSame('friend', $account->referral_code);
        $this->assertSame('unknown', $account->platform);
        $this->assertSame('Mozilla/5.0', $account->user_agent);
    }

    private function signupUrl(): string
    {
        return '/api/v1/signup?include=token,user.company_user,company,account';
    }

    private function email(): string
    {
        return 'signup-'.Str::lower(Str::random(12)).'@gmail.com';
    }

    private function payload(string $email, array $overrides = []): array
    {
        return array_merge([
            'email'                 => $email,
            'password'              => 'password123',
            'password_confirmation' => 'password123',
            'cf-turnstile'          => 'valid-token',
            'terms_of_service'      => true,
            'privacy_policy'        => true,
            'name'                  => 'Attribution Test',
        ], $overrides);
    }
}
