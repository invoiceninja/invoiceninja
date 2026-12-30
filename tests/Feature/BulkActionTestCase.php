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

use App\Factory\CompanyUserFactory;
use App\Models\Account;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyToken;
use App\Models\User;
use App\Models\Vendor;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

abstract class BulkActionTestCase extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;

    protected Account $account;
    protected Company $company;
    protected User $adminUser;
    protected User $restrictedUser;
    protected Client $client;
    protected Vendor $vendor;
    protected string $adminToken;
    protected string $restrictedToken;

    protected function setUp(): void
    {
        parent::setUp();

        if (\App\Models\Country::count() == 0) {
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--force' => true]);
        }

        $this->account = Account::factory()->create([
            'hosted_client_count' => 1000,
            'hosted_company_count' => 1000,
            'account_sms_verified' => true,
        ]);
        // Hosted restore stops once active users reach num_users. These tests
        // create extra users and then restore a two-record selection.
        $this->account->num_users = 10;
        $this->account->save();

        $this->company = Company::factory()->create([
            'account_id' => $this->account->id,
        ]);

        // Admin user - owns the entities
        $this->adminUser = User::factory()->create([
            'account_id' => $this->account->id,
            'confirmation_code' => '123',
            'email' => uniqid('testuser') . '@gmail.com',
        ]);

        $adminCu = CompanyUserFactory::create($this->adminUser->id, $this->company->id, $this->account->id);
        $adminCu->is_owner = true;
        $adminCu->is_admin = true;
        $adminCu->save();

        $this->adminToken = \Illuminate\Support\Str::random(64);
        $adminCompanyToken = new CompanyToken();
        $adminCompanyToken->user_id = $this->adminUser->id;
        $adminCompanyToken->company_id = $this->company->id;
        $adminCompanyToken->account_id = $this->account->id;
        $adminCompanyToken->name = 'admin test token';
        $adminCompanyToken->token = $this->adminToken;
        $adminCompanyToken->is_system = true;
        $adminCompanyToken->save();

        // Restricted user - no view_invoice/view_credit/view_quote permissions
        $this->restrictedUser = User::factory()->create([
            'account_id' => $this->account->id,
            'confirmation_code' => '123',
            'email' => uniqid('testuser') . '@gmail.com',
        ]);

        $restrictedCu = CompanyUserFactory::create($this->restrictedUser->id, $this->company->id, $this->account->id);
        $restrictedCu->is_owner = false;
        $restrictedCu->is_admin = false;
        $restrictedCu->is_locked = false;
        $restrictedCu->permissions = '[]';
        $restrictedCu->save();

        $this->restrictedToken = \Illuminate\Support\Str::random(64);
        $restrictedCompanyToken = new CompanyToken();
        $restrictedCompanyToken->user_id = $this->restrictedUser->id;
        $restrictedCompanyToken->company_id = $this->company->id;
        $restrictedCompanyToken->account_id = $this->account->id;
        $restrictedCompanyToken->name = 'restricted test token';
        $restrictedCompanyToken->token = $this->restrictedToken;
        $restrictedCompanyToken->is_system = true;
        $restrictedCompanyToken->save();

        // Client owned by admin
        $this->client = Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
        ]);

        $this->vendor = Vendor::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'currency_id' => 1,
        ]);
    }

    protected function apiHeaders(string $token): array
    {
        return [
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $token,
        ];
    }

}
