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

use App\DataMapper\CompanySettings;
use App\Http\Controllers\MailerController;
use App\Http\Requests\Mailer\CheckMailerRequest;
use App\Mail\TestMailServer;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

class MailerCheckTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ninja.auth.google.client_id' => 'google-client-id',
            'ninja.auth.google.client_secret' => 'google-client-secret',
            'ninja.o365.client_id' => 'microsoft-client-id',
            'ninja.o365.client_secret' => 'microsoft-client-secret',
        ]);
    }

    public function testMicrosoftMailerCanSendTestEmail(): void
    {
        [$user] = $this->microsoftUserAndCompany();

        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'access_token' => 'access-token',
                'refresh_token' => 'new-refresh-token',
                'expires_in' => 3600,
            ]),
            'graph.microsoft.com/*' => Http::response([], 202),
        ]);

        $response = (new MailerController())->check(new CheckMailerRequest([
            'mailer' => 'microsoft',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('new-refresh-token', $user->oauth_user_refresh_token);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://graph.microsoft.com/v1.0/me/sendMail'
            && $request['message']['toRecipients'][0]['emailAddress']['address'] === $user->email);
    }

    public function testGmailMailerCanSendTestEmail(): void
    {
        [$user] = $this->oauthUserAndCompany('google');

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response([
                'access_token' => 'access-token',
                'expires_in' => 3600,
            ]),
            'gmail.googleapis.com/*' => Http::response(['id' => 'message-id']),
        ]);

        $response = (new MailerController())->check(new CheckMailerRequest([
            'mailer' => 'gmail',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send'
            && is_string($request['raw'])
            && $request['raw'] !== '');
    }

    #[DataProvider('hostedMailerProvider')]
    public function testMailerCheckRejectsHostedMailer(string $mailer): void
    {
        $request = new CheckMailerRequest([
            'mailer' => $mailer,
            'from_address' => 'sender@example.com',
        ]);

        $validator = Validator::make($request->all(), $request->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('mailer', $validator->errors()->toArray());
    }

    #[DataProvider('requiredMailerPropertyProvider')]
    public function testMailerCheckRequiresProviderProperty(string $mailer, string $property): void
    {
        $request = new CheckMailerRequest([
            'mailer' => $mailer,
            'from_address' => 'sender@example.com',
        ]);

        $validator = Validator::make($request->all(), $request->rules());

        $this->assertArrayHasKey($property, $validator->errors()->toArray());
    }

    public function testNonOauthMailerRequiresFromAddress(): void
    {
        $request = new CheckMailerRequest([
            'mailer' => 'client_brevo',
            'brevo_secret' => 'brevo-secret',
        ]);

        $validator = Validator::make($request->all(), $request->rules());

        $this->assertArrayHasKey('from_address', $validator->errors()->toArray());
    }

    public function testMissingMailerFieldsAreFilledFromCompanySettings(): void
    {
        [, $company] = $this->oauthUserAndCompany('microsoft');
        $settings = CompanySettings::defaults();
        $settings->custom_sending_email = 'saved@example.com';
        $settings->email_from_name = 'Saved Sender';
        $settings->brevo_secret = 'saved-brevo-secret';
        $company->settings = $settings;

        $request = new CheckMailerRequest([
            'mailer' => 'client_brevo',
        ]);
        $request->prepareForValidation();

        $this->assertSame('saved@example.com', $request->input('from_address'));
        $this->assertSame('Saved Sender', $request->input('from_name'));
        $this->assertSame('saved-brevo-secret', $request->input('brevo_secret'));
    }

    public function testMaskedMailerSecretsAreRestoredFromCompanySettings(): void
    {
        [, $company] = $this->oauthUserAndCompany('microsoft');
        $settings = CompanySettings::defaults();
        $settings->email_from_name = 'Saved Sender';
        $settings->mailgun_secret = 'saved-mailgun-secret';
        $settings->mailgun_domain = 'mg.example.com';
        $company->settings = $settings;

        $request = new CheckMailerRequest([
            'mailer' => 'client_mailgun',
            'from_address' => 'sender@example.com',
            'from_name' => Company::SETTINGS_MASK,
            'mailgun_secret' => Company::SETTINGS_MASK,
            'mailgun_domain' => 'mg.example.com',
        ]);
        $request->prepareForValidation();

        $this->assertSame('saved-mailgun-secret', $request->input('mailgun_secret'));
        $this->assertSame('sender@example.com', $request->input('from_address'));
        $this->assertSame(Company::SETTINGS_MASK, $request->input('from_name'));
    }

    public function testMaskedMailerSecretRequiresAStoredValue(): void
    {
        $this->setUpMailerCompany();
        Mail::shouldReceive('mailer')->never();

        $this->postJson('/api/v1/mailer/check', [
            'mailer' => 'client_postmark',
            'from_address' => 'sender@example.com',
            'postmark_secret' => Company::SETTINGS_MASK,
        ])->assertUnprocessable()->assertJsonValidationErrors('postmark_secret');
    }

    public function testMaskedSesKeyCanBeUsedWithANewSecret(): void
    {
        $this->setUpMailerCompany();
        $settings = $this->company->settings;
        $settings->ses_access_key = 'saved-access-key';
        $settings->ses_secret_key = 'saved-secret-key';
        $this->company->settings = $settings;
        $this->company->save();

        $this->expectTestMail('ses', $this->user->email)
            ->shouldReceive('ses_config')->once()->with('saved-access-key', 'new-secret', 'us-east-1', null);
        $this->postJson('/api/v1/mailer/check', [
            'mailer' => 'client_ses',
            'from_address' => 'sender@example.com',
            'ses_region' => 'us-east-1',
            'ses_access_key' => Company::SETTINGS_MASK,
            'ses_secret_key' => 'new-secret',
        ])->assertOk();

        $this->assertSame('saved-secret-key', $this->company->fresh()->settings->ses_secret_key);
    }

    public function testSmtpCredentialsUseTheEightCharacterMask(): void
    {
        [, $company] = $this->oauthUserAndCompany('microsoft');
        $company->smtp_username = 'saved-username';
        $company->smtp_password = 'saved-password';

        $request = new CheckMailerRequest([
            'mailer' => 'smtp',
            'smtp_username' => '********',
            'smtp_password' => '********',
        ]);
        $request->prepareForValidation();

        $this->assertSame('saved-username', $request->input('smtp_username'));
        $this->assertSame('saved-password', $request->input('smtp_password'));
    }

    public function testProvidedMailerFieldsAreNotOverwritten(): void
    {
        [, $company] = $this->oauthUserAndCompany('microsoft');
        $settings = CompanySettings::defaults();
        $settings->postmark_secret = 'saved-postmark-secret';
        $company->settings = $settings;

        $request = new CheckMailerRequest([
            'mailer' => 'client_postmark',
            'from_address' => 'sender@example.com',
            'postmark_secret' => 'request-postmark-secret',
        ]);
        $request->prepareForValidation();

        $this->assertSame('request-postmark-secret', $request->input('postmark_secret'));
    }

    public function testSmtpMailerRejectsMetadataAddress(): void
    {
        $request = new CheckMailerRequest([
            'mailer' => 'smtp',
            'from_address' => 'sender@example.com',
            'smtp_host' => '169.254.169.254',
            'smtp_port' => 587,
            'smtp_username' => 'username',
            'smtp_password' => 'password',
        ]);
        $validator = Validator::make($request->all(), $request->rules());
        $request->withValidator($validator);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('smtp_host', $validator->errors()->toArray());
    }

    #[DataProvider('apiMailerProvider')]
    public function testApiMailerIsConfiguredAndSends(array $payload, string $driver, string $configurationMethod, array $arguments): void
    {
        [$user] = $this->oauthUserAndCompany('microsoft');
        $this->expectTestMail($driver, $user->email)
            ->shouldReceive($configurationMethod)
            ->once()
            ->withArgs($arguments)
            ->andReturnSelf();

        $response = (new MailerController())->check(new CheckMailerRequest($payload));

        $this->assertSame(200, $response->getStatusCode());
    }

    #[DataProvider('apiMailerProvider')]
    public function testMailerCheckUsesStoredCredentialsForMaskedCompanySettings(array $payload, string $driver, string $configurationMethod, array $arguments): void
    {
        $this->setUpMailerCompany();
        $credentials = array_intersect_key($payload, array_flip(Company::SENSITIVE_SETTINGS));
        $this->assertNotEmpty($credentials);
        $settings = $this->company->settings;
        foreach ($credentials as $field => $value) {
            $settings->{$field} = $value;
        }
        $this->company->settings = $settings;
        $this->company->save();

        $masked = $this->getJson('/api/v1/companies/'.$this->company->hashed_id)->assertOk()->json('data.settings');
        foreach (array_keys($credentials) as $field) {
            $this->assertSame(Company::SETTINGS_MASK, $masked[$field]);
            $payload[$field] = $masked[$field];
        }

        $this->expectTestMail($driver, $this->user->email)
            ->shouldReceive($configurationMethod)->once()->withArgs($arguments)->andReturnSelf();

        $response = $this->postJson('/api/v1/mailer/check', $payload)->assertOk()
            ->assertJsonPath('mailer', $payload['mailer']);
        foreach ($credentials as $value) {
            $this->assertStringNotContainsString($value, $response->getContent());
        }
    }

    public function testSmtpMailerCheckUsesStoredCredentialsForEightAsterisks(): void
    {
        $this->setUpMailerCompany();
        $this->company->smtp_username = 'saved-smtp-username';
        $this->company->smtp_password = 'saved-smtp-password';
        $this->company->save();
        $this->expectTestMail('smtp', $this->user->email);

        $this->postJson('/api/v1/mailer/check', [
            'mailer' => 'smtp',
            'from_address' => 'sender@example.com',
            'smtp_host' => '192.0.2.1',
            'smtp_port' => 587,
            'smtp_username' => '********',
            'smtp_password' => '********',
        ])->assertOk()->assertJsonPath('mailer', 'smtp');

        $this->assertSame('saved-smtp-username', config('mail.mailers.smtp.username'));
        $this->assertSame('saved-smtp-password', config('mail.mailers.smtp.password'));
    }

    private function setUpMailerCompany(): void
    {
        $this->makeTestData();
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
    }

    private function expectTestMail(string $driver, string $recipient): Mockery\MockInterface
    {
        $pendingMail = Mockery::mock();
        $configuredMailer = Mockery::mock();
        Mail::shouldReceive('mailer')->once()->with($driver)->andReturn($configuredMailer);
        Mail::shouldReceive('forgetMailers')->times($driver === 'smtp' ? 2 : 1);
        $configuredMailer->shouldReceive('to')->once()->with($recipient)->andReturn($pendingMail);
        $pendingMail->shouldReceive('send')->once()->with(Mockery::type(TestMailServer::class));

        return $configuredMailer;
    }

    public function testMailerCheckReportsTokenRefreshFailure(): void
    {
        $this->microsoftUserAndCompany('invalid-refresh-token');

        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'error' => 'invalid_grant',
            ], 400),
        ]);

        $response = (new MailerController())->check(new CheckMailerRequest([
            'mailer' => 'office365',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            'Could not send a test email using the selected mailer.',
            json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['message']
        );
    }

    /**
     * @return array{User, Company}
     */
    private function microsoftUserAndCompany(string $refreshToken = 'old-refresh-token'): array
    {
        return $this->oauthUserAndCompany('microsoft', $refreshToken);
    }

    /**
     * @return array{User, Company}
     */
    private function oauthUserAndCompany(string $provider, string $refreshToken = 'old-refresh-token'): array
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill([
            'id' => 1,
            'account_id' => 1,
            'email' => 'admin@example.com',
            'first_name' => 'Admin',
            'last_name' => 'User',
            'oauth_provider_id' => $provider,
            'oauth_user_refresh_token' => $refreshToken,
        ]);
        $user->shouldReceive('save')->andReturnTrue();

        $company = Mockery::mock(Company::class)->makePartial();
        $company->forceFill([
            'id' => 1,
            'account_id' => 1,
            'settings' => CompanySettings::defaults(),
        ]);
        $company->shouldReceive('owner')->andReturn($user);

        $user->shouldReceive('company')->andReturn($company);
        app('auth')->setUser($user);

        return [$user, $company];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function requiredMailerPropertyProvider(): array
    {
        return [
            'client brevo secret' => ['client_brevo', 'brevo_secret'],
            'mailgun secret' => ['client_mailgun', 'mailgun_secret'],
            'mailgun domain' => ['client_mailgun', 'mailgun_domain'],
            'client postmark secret' => ['client_postmark', 'postmark_secret'],
            'ses access key' => ['client_ses', 'ses_access_key'],
            'ses secret key' => ['client_ses', 'ses_secret_key'],
            'ses region' => ['client_ses', 'ses_region'],
            'smtp host' => ['smtp', 'smtp_host'],
            'smtp port' => ['smtp', 'smtp_port'],
            'smtp username' => ['smtp', 'smtp_username'],
            'smtp password' => ['smtp', 'smtp_password'],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string, array<int, mixed>}>
     */
    public static function apiMailerProvider(): array
    {
        return [
            'client brevo' => [[
                'mailer' => 'client_brevo',
                'from_address' => 'sender@example.com',
                'brevo_secret' => 'brevo-secret',
            ], 'brevo', 'brevo_config', ['brevo-secret']],
            'client mailgun' => [[
                'mailer' => 'client_mailgun',
                'from_address' => 'sender@example.com',
                'mailgun_secret' => 'mailgun-secret',
                'mailgun_domain' => 'mg.example.com',
                'mailgun_endpoint' => 'api.eu.mailgun.net',
            ], 'mailgun', 'mailgun_config', ['mailgun-secret', 'mg.example.com', 'api.eu.mailgun.net']],
            'client postmark' => [[
                'mailer' => 'client_postmark',
                'from_address' => 'sender@example.com',
                'postmark_secret' => 'postmark-secret',
            ], 'postmark', 'postmark_config', ['postmark-secret']],
            'client ses' => [[
                'mailer' => 'client_ses',
                'from_address' => 'sender@example.com',
                'ses_access_key' => 'ses-access-key',
                'ses_secret_key' => 'ses-secret-key',
                'ses_region' => 'us-east-1',
                'ses_topic_arn' => 'topic-arn',
            ], 'ses', 'ses_config', ['ses-access-key', 'ses-secret-key', 'us-east-1', 'topic-arn']],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostedMailerProvider(): array
    {
        return [
            'default' => ['default'],
            'hosted mailgun' => ['mailgun'],
            'hosted ses' => ['ses'],
            'hosted brevo' => ['brevo'],
            'hosted postmark' => ['postmark'],
            'sendmail' => ['sendmail'],
        ];
    }
}
