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

use App\Http\Middleware\ThrottleRequestsWithPredis;
use App\Http\ValidationRules\Turnstile\Turnstile;
use App\Jobs\Account\CreateAccount;
use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Propaganistas\LaravelDisposableEmail\Facades\DisposableDomains;
use Tests\TestCase;
use Twilio\Http\Client;
use Twilio\Http\CurlClient;
use Twilio\Http\Response;

class TurnstileTest extends TestCase
{
    use DatabaseTransactions;

    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithPredis::class]);
        config([
            'ninja.environment' => 'hosted',
            'ninja.db.multi_db_enabled' => false,
            'ninja.api_secret' => null,
            'ninja.cloudflare.turnstile.secret' => 'test-secret',
        ]);

        DisposableDomains::setMxResolver(fn () => []);
    }

    public static function endpoints(): array
    {
        return [
            'signup' => ['/api/v1/signup'],
            'login' => ['/api/v1/login'],
            'sms reset' => ['/api/v1/sms_reset'],
            'password reset' => ['/api/v1/reset_password'],
        ];
    }

    private function payload(string $endpoint): array
    {
        $email = Str::random(16).'@gmail.com';

        if ($endpoint === '/api/v1/sms_reset') {
            User::factory()->create([
                'account_id' => Account::factory()->create()->id,
                'email' => $email,
                'phone' => null,
            ]);
        }

        return match ($endpoint) {
            '/api/v1/signup' => [
                'email' => $email,
                'password' => 'password123',
                'privacy_policy' => true,
                'terms_of_service' => true,
            ],
            '/api/v1/login' => ['email' => $email, 'password' => 'password123'],
            default => ['email' => $email],
        };
    }

    #[DataProvider('endpoints')]
    public function test_local_errors_do_not_consume_a_token(string $endpoint): void
    {
        $payload = $this->payload($endpoint);

        foreach ([[], ['cf-turnstile' => ''], ['cf-turnstile' => ['invalid']]] as $input) {
            $this->postJson($endpoint, $payload + $input)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('cf-turnstile');
        }

        unset($payload['email']);
        $this->postJson($endpoint, $payload + ['cf-turnstile' => 'valid-token'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        Http::assertNothingSent();
    }

    #[DataProvider('endpoints')]
    public function test_rejected_tokens_preserve_the_signup_error(string $endpoint): void
    {
        Http::fake([self::VERIFY_URL => Http::response([
            'success' => false,
            'error-codes' => ['timeout-or-duplicate'],
        ])]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson($endpoint, $this->payload($endpoint) + ['cf-turnstile' => 'expired-token'])
            ->assertStatus(400)
            ->assertExactJson(['message' => 'Captcha Failed']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::VERIFY_URL
            && $request->method() === 'POST'
            && $request->data() === [
                'secret' => 'test-secret',
                'response' => 'expired-token',
                'remoteip' => '192.0.2.10',
            ]);
    }

    public static function unavailableResponses(): array
    {
        return [
            'gateway error' => [['success' => true], 502],
            'invalid JSON' => ['invalid JSON', 200],
            'non-boolean verdict' => [['success' => 'true'], 200],
            'connection error' => [null, null],
        ];
    }

    #[DataProvider('unavailableResponses')]
    public function test_siteverify_must_return_a_valid_verdict(array|string|null $body, ?int $status): void
    {
        Http::fake([self::VERIFY_URL => $status === null ? Http::failedConnection() : Http::response($body, $status)]);

        $this->postJson('/api/v1/login', $this->payload('/api/v1/login') + ['cf-turnstile' => 'token'])
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Captcha verification unavailable']);
    }

    public static function signupConfigurations(): array
    {
        return [
            'configured' => ['test-secret', 1],
            'no secret' => [null, 0],
        ];
    }

    #[DataProvider('signupConfigurations')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_signup_only_verifies_when_configured_and_does_not_store_the_token(?string $secret, int $calls): void
    {
        config(['ninja.cloudflare.turnstile.secret' => $secret]);
        Http::fake([self::VERIFY_URL => Http::response(['success' => true])]);
        $job = Mockery::mock('overload:'.CreateAccount::class);
        $job->shouldReceive('__construct')->once()->with(
            Mockery::on(fn (array $data) => ! array_key_exists('cf-turnstile', $data)),
            Mockery::any()
        );
        $job->shouldReceive('handle')->once()->andReturn(response()->noContent());

        $this->postJson('/api/v1/signup', $this->payload('/api/v1/signup') + ['cf-turnstile' => 'valid-token'])
            ->assertNoContent();

        Http::assertSentCount($calls);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_sms_reset_only_sends_after_successful_verification(): void
    {
        config([
            'ninja.twilio_account_sid' => 'AC123',
            'ninja.twilio_auth_token' => 'test-only',
            'ninja.twilio_verify_sid' => 'VA123',
        ]);
        $user = User::factory()->createQuietly([
            'account_id' => Account::factory()->create()->id,
            'email' => Str::random(16).'@gmail.com',
            'phone' => '+15555550123',
        ]);
        Mockery::mock('overload:'.CurlClient::class, Client::class)
            ->shouldReceive('request')->once()->andReturn(new Response(201, '{"sid":"VE123"}'));
        Http::fake([self::VERIFY_URL => Http::sequence()->push(['success' => false])->push(['success' => true])]);

        $this->postJson('/api/v1/sms_reset', ['email' => $user->email, 'cf-turnstile' => 'invalid'])
            ->assertStatus(400)->assertExactJson(['message' => 'Captcha Failed']);
        $this->assertEmpty($user->refresh()->sms_verification_code);

        $this->postJson('/api/v1/sms_reset', ['email' => $user->email, 'cf-turnstile' => 'valid'])
            ->assertOk()->assertJsonPath('message', 'Code sent.');
        $this->assertSame('VE123', $user->refresh()->sms_verification_code);
        Http::assertSentCount(2);
    }

    public function test_only_api_password_reset_verifies_a_token(): void
    {
        Http::fake([self::VERIFY_URL => Http::response(['success' => true])]);
        $payload = $this->payload('/api/v1/reset_password');
        Password::shouldReceive('broker->sendResetLink')->twice()->with($payload)->andReturn(Password::RESET_LINK_SENT);

        $this->post('/password/email', $payload)->assertRedirect()->assertSessionHasNoErrors();
        Http::assertNothingSent();

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson('/api/v1/reset_password', $payload + ['cf-turnstile' => 'valid-token'])
            ->assertCreated()->assertJsonPath('status', true);

        Http::assertSentCount(1);
    }

    public function test_signup_still_requires_the_field_without_a_secret(): void
    {
        config(['ninja.cloudflare.turnstile.secret' => null]);

        $this->postJson('/api/v1/signup', $this->payload('/api/v1/signup'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cf-turnstile');

        Http::assertNothingSent();
    }

    public static function disabledConfigurations(): array
    {
        return [
            'hosted without a secret' => ['hosted', null],
            'self-hosted with a portal secret' => ['selfhost', 'portal-secret'],
        ];
    }

    #[DataProvider('disabledConfigurations')]
    public function test_login_and_resets_do_not_require_a_token_when_disabled(string $environment, ?string $secret): void
    {
        config([
            'ninja.environment' => $environment,
            'ninja.cloudflare.turnstile.secret' => $secret,
        ]);

        $this->postJson('/api/v1/login', $this->payload('/api/v1/login'))
            ->assertStatus(400)->assertJsonPath('message', ctrans('texts.invalid_credentials'));

        $this->postJson('/api/v1/sms_reset', $this->payload('/api/v1/sms_reset'))
            ->assertStatus(400)->assertJsonPath('message', 'User found, but no valid phone number on file, please contact support.');

        Password::shouldReceive('broker->sendResetLink')->once()->andReturn(Password::INVALID_USER);
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson('/api/v1/reset_password', $this->payload('/api/v1/reset_password'))
            ->assertCreated()->assertJsonPath('status', true);

        Http::assertNothingSent();
    }

    public function test_client_portal_rule_keeps_its_own_field_and_error(): void
    {
        Http::fake([self::VERIFY_URL => Http::sequence()->push(['success' => false])->push(['success' => true])]);
        $rules = ['cf-turnstile-response' => ['sometimes', new Turnstile()]];

        $this->assertTrue(Validator::make([], $rules)->passes());
        $this->assertSame('Captcha failed', Validator::make(['cf-turnstile-response' => 'invalid'], $rules)
            ->errors()->first('cf-turnstile-response'));
        $this->assertTrue(Validator::make(['cf-turnstile-response' => 'valid'], $rules)->passes());
        Http::assertSentCount(2);
    }
}
