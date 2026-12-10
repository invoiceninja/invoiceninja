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
 * Deleting, restoring or editing a user acts on the user's tokens for the
 * company acted on only, and never revives a token that was deleted on its own.
 *
 *  App\Repositories\UserRepository
 */
class UserTokenScopeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;

    private const PASSWORD = 'ALongAndBriliantPassword';

    private Account $account;

    private Company $company;

    private Company $other_company;

    private CompanyToken $owner_token;

    private User $user;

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

        $settings = CompanySettings::defaults();

        $this->company = Company::factory()->create(['account_id' => $this->account->id, 'settings' => $settings]);
        $this->other_company = Company::factory()->create(['account_id' => $this->account->id, 'settings' => $settings]);

        $owner = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => Str::random(32).'@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make(self::PASSWORD),
        ]);

        $this->attach($owner, $this->company, true);
        $this->attach($owner, $this->other_company, true);

        $this->owner_token = $this->token($owner, $this->company);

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

    private function token(User $user, Company $company, bool $is_system = true): CompanyToken
    {
        $company_token = new CompanyToken();
        $company_token->user_id = $user->id;
        $company_token->company_id = $company->id;
        $company_token->account_id = $this->account->id;
        $company_token->name = 'test token';
        $company_token->token = Str::random(64);
        $company_token->is_system = $is_system;
        $company_token->save();

        return $company_token;
    }

    private function bulk(string $action)
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->owner_token->token,
            'X-API-PASSWORD' => self::PASSWORD,
        ])->postJson('/api/v1/users/bulk?action='.$action, ['ids' => [$this->user->hashed_id]]);
    }

    public function testDeletingAUserLeavesTheirTokensInOtherCompanies()
    {
        $here = $this->token($this->user, $this->company);
        $elsewhere = $this->token($this->user, $this->other_company);

        DB::statement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'");

        $this->bulk('delete')->assertStatus(200);

        $this->assertTrue($here->fresh()->trashed());
        $this->assertFalse($elsewhere->fresh()->trashed());

        $membership_deleted_at = CompanyUser::withTrashed()->where('user_id', $this->user->id)->where('company_id', $this->company->id)->toBase()->value('deleted_at');
        $token_deleted_at = CompanyToken::withTrashed()->whereKey($here->id)->toBase()->value('deleted_at');

        $this->assertNotNull($membership_deleted_at);
        $this->assertStringStartsNotWith('0000', $token_deleted_at);
        $this->assertEquals($membership_deleted_at, $token_deleted_at);
    }

    public function testRestoringAUserDoesNotReviveTokensOfOtherCompanies()
    {
        $here = $this->token($this->user, $this->company);
        $elsewhere = $this->token($this->user, $this->other_company);

        $this->travelTo(now()->subDay());
        $elsewhere->delete();
        CompanyUser::query()->where('user_id', $this->user->id)->where('company_id', $this->other_company->id)->first()->delete();
        $this->travelBack();

        $this->bulk('archive')->assertStatus(200);
        $this->bulk('restore')->assertStatus(200);

        $this->assertFalse($here->fresh()->trashed());
        $this->assertTrue($elsewhere->fresh()->trashed());
    }

    public function testRestoringAUserDoesNotReviveATokenDeletedOnItsOwn()
    {
        $kept = $this->token($this->user, $this->company);
        $revoked = $this->token($this->user, $this->company, false);

        $this->travelTo(now()->subDay());
        $revoked->delete();
        $this->travelBack();

        $this->bulk('archive')->assertStatus(200);
        $this->bulk('restore')->assertStatus(200);

        $this->assertFalse($kept->fresh()->trashed());
        $this->assertTrue($revoked->fresh()->trashed());
    }

    public function testEditingAUserDoesNotReviveTheirDeletedTokens()
    {
        $this->token($this->user, $this->company);
        $revoked = $this->token($this->user, $this->company, false);
        $revoked->delete();

        $data = [
            'first_name' => 'Edited',
            'last_name' => 'User',
            'email' => $this->user->email,
            'company_user' => [
                'is_admin' => false,
                'permissions' => 'view_client',
            ],
        ];

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->owner_token->token,
            'X-API-PASSWORD' => self::PASSWORD,
        ])->putJson('/api/v1/users/'.$this->user->hashed_id, $data)->assertStatus(200);

        $this->assertTrue($revoked->fresh()->trashed());
    }

    public function testReaddingADeletedUserRestoresOnlyTheTokensDeletedWithTheMembership()
    {
        $here = $this->token($this->user, $this->company);
        $revoked = $this->token($this->user, $this->company, false);
        $elsewhere = $this->token($this->user, $this->other_company);

        $this->travelTo(now()->subDay());
        $revoked->delete();
        $this->travelBack();

        $this->bulk('delete')->assertStatus(200);

        $this->assertTrue($here->fresh()->trashed());

        $data = [
            'first_name' => 'Readded',
            'last_name' => 'User',
            'email' => $this->user->email,
            'company_user' => [
                'is_admin' => false,
                'permissions' => 'view_client',
            ],
        ];

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->owner_token->token,
            'X-API-PASSWORD' => self::PASSWORD,
        ])->putJson('/api/v1/users/'.$this->user->hashed_id, $data)->assertStatus(200);

        $this->assertFalse($here->fresh()->trashed());
        $this->assertTrue($revoked->fresh()->trashed());
        $this->assertFalse($elsewhere->fresh()->trashed());
        $this->assertFalse(CompanyUser::query()->where('user_id', $this->user->id)->where('company_id', $this->company->id)->first()->trashed());
    }
}
