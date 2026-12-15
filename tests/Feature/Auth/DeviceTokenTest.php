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

use App\DataMapper\CompanySettings;
use App\Jobs\Account\CreateAccount;
use App\Jobs\Company\CompanyExport;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeviceTokenTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = '123456';

    private const WEB = ['X-React' => 'true'];

    private const DEVICE = ['X-CLIENT-PLATFORM' => 'ios'];

    private Account $account;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(
            ThrottleRequests::class
        );

        config(['ninja.environment' => 'selfhost']);

        $this->account = Account::factory()->create();
        $this->user = $this->createUser();
        $this->company = $this->createCompany($this->user);

        $this->account->default_company_id = $this->company->id;
        $this->account->save();
    }

    public static function devicePlatforms(): array
    {
        return [['ios'], ['iOS'], ['android'], ['Android'], ['macos'], ['macOS'], ['windows'], ['Windows'], ['linux'], ['Linux']];
    }

    #[DataProvider('devicePlatforms')]
    public function test_device_login_returns_a_device_token(string $platform): void
    {
        $web_token = $this->login(self::WEB);
        $device_token = $this->login(['X-CLIENT-PLATFORM' => $platform]);

        $this->assertNotSame($web_token, $device_token);
        $this->assertTrue($this->findToken($device_token)->is_device);
        $this->assertTrue($this->findToken($device_token)->is_system);
        $this->assertFalse($this->findToken($web_token)->is_device);
    }

    public static function webPlatforms(): array
    {
        return [['web'], ['Web'], ['unknown'], ['']];
    }

    #[DataProvider('webPlatforms')]
    public function test_web_login_does_not_return_a_device_token(string $platform): void
    {
        $this->login(self::DEVICE);

        $this->assertFalse($this->findToken($this->login(['X-CLIENT-PLATFORM' => $platform]))->is_device);
        $this->assertFalse($this->findToken($this->login(self::WEB))->is_device);
    }

    public function test_devices_share_one_token(): void
    {
        $this->assertSame($this->login(self::DEVICE), $this->login(['X-CLIENT-PLATFORM' => 'windows']));

        $this->assertSame(1, $this->tokens($this->user, $this->company)->count());
    }

    public function test_web_login_does_not_log_out_a_device(): void
    {
        $web_token = $this->login(self::WEB);
        $device_token = $this->login(self::DEVICE);

        $this->ageTokens();

        $this->assertNotSame($web_token, $this->login(self::WEB));

        $this->api($web_token)->getJson('/api/v1/statics')->assertStatus(403);
        $this->api($device_token)->getJson('/api/v1/statics')->assertStatus(200);
    }

    public function test_device_login_does_not_log_out_other_devices(): void
    {
        $device_token = $this->login(self::DEVICE);

        $this->ageTokens();

        $this->assertSame($device_token, $this->login(self::DEVICE));
    }

    public function test_device_login_rotates_a_stale_web_token(): void
    {
        $web_token = $this->login(self::WEB);

        $this->ageTokens();

        $this->login(self::DEVICE);

        $this->api($web_token)->getJson('/api/v1/statics')->assertStatus(403);
    }

    public function test_device_login_without_a_user_agent(): void
    {
        $this->login(self::WEB);

        $token = $this->withServerVariables(['HTTP_USER_AGENT' => null])->login(self::DEVICE);

        $this->assertTrue($this->findToken($token)->is_device);
    }

    public function test_device_refresh_returns_device_tokens_for_every_company(): void
    {
        $device_token = $this->login(self::DEVICE);
        $second_company = $this->createCompany($this->user);

        $response = $this->api($device_token)->postJson('/api/v1/refresh')->assertStatus(200);

        $tokens = collect($response->json('data'))->pluck('token.token');

        $this->assertCount(2, $tokens);
        $this->assertContains($device_token, $tokens);

        $tokens->each(fn (string $token) => $this->assertTrue($this->findToken($token)->is_device));

        $this->assertSame(1, $this->tokens($this->user, $second_company)->count());
    }

    public function test_web_token_can_not_be_swapped_for_a_device_token(): void
    {
        $device_token = $this->login(self::DEVICE);
        $web_token = $this->login(self::WEB);
        $second_company = $this->createCompany($this->user);

        $response = $this->api($web_token, self::DEVICE)->postJson('/api/v1/refresh')->assertStatus(200);

        $this->assertStringNotContainsString($device_token, $response->getContent());
        $this->assertContains($web_token, collect($response->json('data'))->pluck('token.token'));
        $this->assertFalse($this->tokens($this->user, $second_company)->where('is_device', true)->exists());
    }

    public function test_api_token_can_not_be_swapped_for_a_device_token(): void
    {
        $device_token = $this->login(self::DEVICE);

        $api_token = new CompanyToken();
        $api_token->user_id = $this->user->id;
        $api_token->company_id = $this->company->id;
        $api_token->account_id = $this->account->id;
        $api_token->name = 'api token';
        $api_token->token = Str::random(64);
        $api_token->is_system = false;
        $api_token->save();

        $response = $this->api($api_token->token, self::DEVICE)->postJson('/api/v1/refresh')->assertStatus(200);

        $this->assertStringNotContainsString($device_token, $response->getContent());
        $this->assertFalse($this->findToken($response->json('data.0.token.token'))->is_device);
    }

    public function test_company_created_on_a_device_returns_a_device_token(): void
    {
        $response = $this->api($this->login(self::DEVICE))->postJson('/api/v1/companies?include=token', ['settings' => ['name' => 'Device']])->assertStatus(200);

        $this->assertTrue($this->findToken($response->json('data.0.token.token'))->is_device);
    }

    public function test_company_created_on_the_web_returns_a_web_token(): void
    {
        $response = $this->api($this->login(self::WEB), self::DEVICE)->postJson('/api/v1/companies?include=token', ['settings' => ['name' => 'Web']])->assertStatus(200);

        $this->assertFalse($this->findToken($response->json('data.0.token.token'))->is_device);
    }

    public function test_signup_on_a_device_creates_a_device_token(): void
    {
        $this->assertTrue($this->signup(self::DEVICE)->is_device);
    }

    public function test_signup_on_the_web_creates_a_web_token(): void
    {
        $this->assertFalse($this->signup(self::WEB)->is_device);
    }

    public function test_logout_ends_every_session_in_the_account(): void
    {
        $second_company = $this->createCompany($this->user);

        $this->login(self::DEVICE);
        $web_token = $this->login(self::WEB);

        $other_user = $this->createUser();
        $this->attach($other_user, $this->company);
        $this->attach($other_user, $second_company);

        $this->login(self::DEVICE, $other_user);

        $old_tokens = CompanyToken::where('account_id', $this->account->id)->pluck('token');

        $this->assertCount(6, $old_tokens);

        $this->account = Account::factory()->create();

        $other_account_user = $this->createUser();

        $this->account->default_company_id = $this->createCompany($other_account_user)->id;
        $this->account->save();

        $other_account_token = $this->login(self::DEVICE, $other_account_user);

        $this->api($web_token)->postJson('/api/v1/logout')->assertStatus(200);

        $old_tokens->each(fn (string $token) => $this->api($token)->postJson('/api/v1/refresh')->assertStatus(403));

        $this->api($other_account_token)->getJson('/api/v1/statics')->assertStatus(200);
    }

    public function test_company_export_leaves_out_device_tokens(): void
    {
        $disk = config('filesystems.protected_download_disk');

        Storage::fake($disk);

        $this->login(self::WEB);
        $this->login(self::DEVICE);

        $this->assertCount(2, $this->tokens($this->user, $this->company)->get());

        Cache::put('device-token-export', 'https://example.test/download');

        $this->assertTrue((new CompanyExport($this->company, $this->user, 'device-token-export'))->handle());

        $zip = new \ZipArchive();

        $this->assertTrue($zip->open(Storage::disk($disk)->path(Cache::get('device-token-export')['path'])));

        $export = json_decode($zip->getFromName('backup.json'), true);
        $zip->close();

        $exported_company_tokens = $export['company_tokens'];

        $this->assertCount(1, $exported_company_tokens);
        $this->assertSame([false], array_column($exported_company_tokens, 'is_device'));
        $this->assertArrayNotHasKey('token', $exported_company_tokens[0]);
    }

    private function createUser(): User
    {
        return User::factory()->create([
            'account_id' => $this->account->id,
            'email' => 'device-token-' . Str::uuid() . '@gmail.com',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    private function createCompany(User $user): Company
    {
        $company = Company::factory()->create([
            'account_id' => $this->account->id,
        ]);

        $this->attach($user, $company);

        return $company;
    }

    private function attach(User $user, Company $company): void
    {
        $user->companies()->attach($company->id, [
            'account_id' => $this->account->id,
            'is_owner' => 1,
            'notifications' => CompanySettings::notificationDefaults(),
            'is_admin' => 1,
        ]);
    }

    private function tokens(User $user, Company $company): \Illuminate\Database\Eloquent\Builder
    {
        return CompanyToken::query()->where('user_id', $user->id)->where('company_id', $company->id);
    }

    private function findToken(string $token): CompanyToken
    {
        return CompanyToken::where('token', $token)->firstOrFail();
    }

    private function ageTokens(): void
    {
        CompanyToken::where('account_id', $this->account->id)->update(['created_at' => now()->subDays(31)]);
    }

    private function login(array $headers, ?User $user = null): string
    {
        return $this->flushHeaders()->withHeaders(array_merge([
            'X-API-SECRET' => config('ninja.api_secret'),
        ], $headers))->postJson('/api/v1/login', [
            'email' => ($user ?? $this->user)->email,
            'password' => self::PASSWORD,
        ])->assertStatus(200)->json('data.0.token.token');
    }

    private function signup(array $headers): CompanyToken
    {
        Queue::fake();

        request()->headers->add($headers + ['CF-IPCountry' => 'US']);

        $account = (new CreateAccount([
            'first_name' => 'Device',
            'last_name' => 'Token',
            'email' => 'device-token-' . Str::uuid() . '@gmail.com',
            'password' => self::PASSWORD,
        ], '127.0.0.1'))->handle();

        return CompanyToken::where('account_id', $account->id)->sole();
    }

    private function api(string $token, array $headers = []): self
    {
        return $this->flushHeaders()->withHeaders(array_merge([
            'X-API-TOKEN' => $token,
            'CF-IPCountry' => 'US',
        ], $headers));
    }
}
