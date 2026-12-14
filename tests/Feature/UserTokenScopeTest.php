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
use App\Http\Middleware\PasswordProtection;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyToken;
use App\Models\CompanyUser;
use App\Models\User;
use App\Utils\TruthSource;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Deleting a user revokes their API keys in every company. Restoring the user
 * gives that access back in the companies they still belong to. Restoring
 * an archived user or editing a user never revives a key revoked on its own.
 *
 *  App\Repositories\UserRepository
 *  App\Policies\UserPolicy::restore()
 */
class UserTokenScopeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;

    private const PASSWORD = 'ALongAndBriliantPassword';

    private const COMPANY_NAME = 'Token Scope Company';

    private const OTHER_COMPANY_NAME = 'Token Scope Other Company';

    private const PING_URL = '/api/v1/ping';

    private const INVALID_TOKEN = 'Invalid token';

    private Account $account;

    private Company $company;

    private Company $other_company;

    private CompanyToken $owner_token;

    private CompanyToken $other_owner_token;

    private User $user;

    /** The user's live key in each company. */
    private CompanyToken $key;

    private CompanyToken $other_key;

    /** Keys revoked on their own, a day before anything else happens. */
    private CompanyToken $revoked_key;

    private CompanyToken $other_revoked_key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(
            ThrottleRequests::class,
            PasswordProtection::class
        );

        Bus::fake();

        $this->account = Account::factory()->create([
            'hosted_client_count' => 1000,
            'hosted_company_count' => 1000,
        ]);
        $this->account->num_users = 10;
        $this->account->save();

        $this->company = $this->company(self::COMPANY_NAME);
        $this->other_company = $this->company(self::OTHER_COMPANY_NAME);

        $owner = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => Str::random(32).'@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make(self::PASSWORD),
        ]);

        $this->attach($owner, $this->company, true);
        $this->attach($owner, $this->other_company, true);

        $this->owner_token = $this->token($owner, $this->company);
        $this->other_owner_token = $this->token($owner, $this->other_company);

        $truth = app()->make(TruthSource::class);
        $truth->setCompanyUser($this->owner_token->cu);
        $truth->setUser($owner);
        $truth->setCompany($this->company);
        $truth->setCompanyToken($this->owner_token);

        $this->user = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => Str::random(32).'@example.com',
        ]);

        $this->attach($this->user, $this->company, false);
        $this->attach($this->user, $this->other_company, false);

        $this->key = $this->token($this->user, $this->company);
        $this->other_key = $this->token($this->user, $this->other_company);
        $this->revoked_key = $this->token($this->user, $this->company);
        $this->other_revoked_key = $this->token($this->user, $this->other_company);

        $this->travelTo(now()->subDay());
        $this->revoked_key->delete();
        $this->other_revoked_key->delete();
        $this->travelBack();

        $this->assertAccess($this->key, self::COMPANY_NAME);
        $this->assertAccess($this->other_key, self::OTHER_COMPANY_NAME);
        $this->assertRevokedKeysStayRevoked();
    }

    public function testDeleteRevokesTheUsersKeysInEveryCompany()
    {
        DB::statement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'");

        $this->bulk('delete')->assertStatus(200);

        $this->assertNoAccess($this->key);
        $this->assertNoAccess($this->other_key);
        $this->assertRevokedKeysStayRevoked();

        $membership_deleted_at = CompanyUser::withTrashed()->where('user_id', $this->user->id)->where('company_id', $this->company->id)->toBase()->value('deleted_at');

        $this->assertNotNull($membership_deleted_at);

        foreach ([$this->key, $this->other_key] as $key) {
            $key_deleted_at = CompanyToken::withTrashed()->whereKey($key->id)->toBase()->value('deleted_at');

            $this->assertStringStartsNotWith('0000', $key_deleted_at);
            $this->assertEquals($membership_deleted_at, $key_deleted_at);
        }
    }

    public function testDeleteThenRestoreFromTheSameCompanyRestoresAccessInBothCompanies()
    {
        $this->bulk('delete')->assertStatus(200);
        $this->bulk('restore')->assertStatus(200)->assertJsonPath('data.0.id', $this->user->hashed_id);

        $this->assertAccess($this->key, self::COMPANY_NAME);
        $this->assertAccess($this->other_key, self::OTHER_COMPANY_NAME);
        $this->assertRevokedKeysStayRevoked();
        $this->assertFalse(CompanyUser::query()->where('user_id', $this->user->id)->where('company_id', $this->company->id)->first()->trashed());
    }

    public function testDeleteThenRestoreFromAnotherCompanyRestoresAccessThere()
    {
        $this->bulk('delete')->assertStatus(200);
        $this->bulk('restore', $this->other_owner_token)->assertStatus(200)->assertJsonPath('data.0.id', $this->user->hashed_id);

        // Still removed from the company that deleted them, back in the other one.
        $this->ping($this->key)->assertStatus(403)->assertJsonPath('message', self::INVALID_TOKEN);
        $this->assertAccess($this->other_key, self::OTHER_COMPANY_NAME);
        $this->assertRevokedKeysStayRevoked();
    }

    public function testArchiveThenRestoreKeepsRevokedKeysRevoked()
    {
        $this->bulk('archive')->assertStatus(200);

        $this->assertNoAccess($this->key);
        $this->assertNoAccess($this->other_key);

        $this->bulk('restore')->assertStatus(200);

        $this->assertAccess($this->key, self::COMPANY_NAME);
        $this->assertAccess($this->other_key, self::OTHER_COMPANY_NAME);
        $this->assertRevokedKeysStayRevoked();
    }

    public function testEditingAUserKeepsRevokedKeysRevoked()
    {
        $this->editUser()->assertStatus(200);

        $this->assertAccess($this->key, self::COMPANY_NAME);
        $this->assertAccess($this->other_key, self::OTHER_COMPANY_NAME);
        $this->assertRevokedKeysStayRevoked();
    }

    public function testReaddingADeletedUserRestoresAccessButNotRevokedKeys()
    {
        $this->bulk('delete')->assertStatus(200);
        $this->editUser()->assertStatus(200);

        $this->assertAccess($this->key, self::COMPANY_NAME);
        $this->assertAccess($this->other_key, self::OTHER_COMPANY_NAME);
        $this->assertRevokedKeysStayRevoked();
    }

    private function assertRevokedKeysStayRevoked(): void
    {
        foreach ([$this->revoked_key, $this->other_revoked_key] as $key) {
            $this->ping($key)->assertStatus(403)->assertJsonPath('message', self::INVALID_TOKEN);
        }
    }

    private function assertAccess(CompanyToken $key, string $company_name): void
    {
        $this->ping($key)->assertStatus(200)->assertJsonPath('company_name', $company_name);
    }

    private function assertNoAccess(CompanyToken $key): void
    {
        $this->ping($key)->assertStatus(403);
    }

    private function ping(CompanyToken $key)
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $key->token,
        ])->getJson(self::PING_URL);
    }

    private function company(string $name): Company
    {
        $settings = CompanySettings::defaults();
        $settings->name = $name;

        return Company::factory()->create(['account_id' => $this->account->id, 'settings' => $settings]);
    }

    private function attach(User $user, Company $company, bool $owner): void
    {
        $user->companies()->attach($company->id, [
            'account_id' => $this->account->id,
            'is_owner' => $owner,
            'is_admin' => $owner,
            'is_locked' => 0,
            'permissions' => '',
            'notifications' => CompanySettings::notificationAdminDefaults(),
            'settings' => null,
        ]);
    }

    private function token(User $user, Company $company): CompanyToken
    {
        $company_token = new CompanyToken();
        $company_token->user_id = $user->id;
        $company_token->company_id = $company->id;
        $company_token->account_id = $this->account->id;
        $company_token->name = 'test token';
        $company_token->token = Str::random(64);
        $company_token->is_system = true;
        $company_token->save();

        return $company_token;
    }

    private function ownerHeaders(?CompanyToken $owner_token = null): array
    {
        return [
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => ($owner_token ?? $this->owner_token)->token,
            'X-API-PASSWORD' => self::PASSWORD,
        ];
    }

    private function bulk(string $action, ?CompanyToken $owner_token = null)
    {
        return $this->withHeaders($this->ownerHeaders($owner_token))
                    ->postJson('/api/v1/users/bulk?action='.$action, ['ids' => [$this->user->hashed_id]]);
    }

    private function editUser()
    {
        return $this->withHeaders($this->ownerHeaders())->putJson('/api/v1/users/'.$this->user->hashed_id, [
            'first_name' => 'Edited',
            'last_name' => 'User',
            'email' => $this->user->email,
            'company_user' => [
                'is_admin' => false,
                'permissions' => 'view_client',
            ],
        ]);
    }
}
