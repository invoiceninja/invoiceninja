<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\Client;

use App\Models\Account;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\User;
use App\Models\TransactionEvent;
use App\Services\Client\Merge;
use App\Services\EDocument\Standards\France\FranceReportingEventType;
use App\Services\EDocument\Standards\France\FranceReportingStatus;
use App\Services\EDocument\Standards\France\FranceScopeInvalidationRecorder;
use App\Utils\Traits\AppSetup;
use Faker\Factory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ClientMergeTest extends TestCase
{
    use DatabaseTransactions;
    use AppSetup;

    private $user;

    private $company;

    private $account;

    public $client;

    private $primary_contact;

    public $faker;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('db:seed');

        $this->faker = Factory::create();
    }

    public function testSearchingForContacts()
    {
        $account = Account::factory()->create();

        $this->user = User::factory()->create([
            'account_id' => $account->id,
            'email' => uniqid('testuser') . '@gmail.com',
        ]);

        $this->company = Company::factory()->create([
            'account_id' => $account->id,
        ]);

        $this->client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $this->primary_contact = ClientContact::factory()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'company_id' => $this->company->id,
            'is_primary' => 1,
        ]);

        ClientContact::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'company_id' => $this->company->id,
        ]);

        ClientContact::factory()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'company_id' => $this->company->id,
            'email' => 'search@gmail.com',
        ]);

        $this->assertEquals(4, $this->client->contacts->count());
        $this->assertTrue($this->client->contacts->contains(function ($contact) {
            return $contact->email == 'search@gmail.com';
        }));

        $this->assertFalse($this->client->contacts->contains(function ($contact) {
            return $contact->email == 'false@gmail.com';
        }));
    }

    public function testMergeClients()
    {
        $account = Account::factory()->create();

        $user = User::factory()->create([
            'account_id' => $account->id,
            'email' => uniqid('testuser') . '@gmail.com',
        ]);

        $company = Company::factory()->create([
            'account_id' => $account->id,
        ]);

        $client = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);

        $primary_contact = ClientContact::factory()->create([
            'user_id' => $user->id,
            'client_id' => $client->id,
            'company_id' => $company->id,
            'is_primary' => 1,
        ]);

        ClientContact::factory()->count(2)->create([
            'user_id' => $user->id,
            'client_id' => $client->id,
            'company_id' => $company->id,
        ]);

        ClientContact::factory()->create([
            'user_id' => $user->id,
            'client_id' => $client->id,
            'company_id' => $company->id,
            'email' => 'search@gmail.com',
        ]);
        //4contacts

        $mergable_client = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);

        $primary_contact = ClientContact::factory()->create([
            'user_id' => $user->id,
            'client_id' => $mergable_client->id,
            'company_id' => $company->id,
            'is_primary' => 1,
        ]);

        ClientContact::factory()->count(2)->create([
            'user_id' => $user->id,
            'client_id' => $mergable_client->id,
            'company_id' => $company->id,
        ]);

        ClientContact::factory()->create([
            'user_id' => $user->id,
            'client_id' => $mergable_client->id,
            'company_id' => $company->id,
            'email' => 'search@gmail.com',
        ]);
        //4 contacts

        $this->assertEquals(4, $client->contacts->count());
        $this->assertEquals(4, $mergable_client->contacts->count());

        $client = $client->service()->merge($mergable_client)->save();

        // nlog($client->contacts->fresh()->toArray());
        // $this->assertEquals(7, $client->fresh()->contacts->count());
    }

    public function test_merge_reassigns_regulator_accepted_france_reporting_history(): void
    {
        [$company, $user] = $this->companyAndUser();
        $target = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);
        $source = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);
        $event = $this->acceptedSnapshot($company, $source);

        (new Merge($target, $source))->run();

        $this->assertSame($target->id, $event->fresh()->client_id);
        $this->assertNull(Client::withTrashed()->find($source->id));
    }

    public function test_merge_rolls_back_entirely_when_a_downstream_failure_occurs(): void
    {
        [$company, $user] = $this->companyAndUser();

        $settings = $company->settings;
        $settings->france_reporting_enabled = true;
        $company->settings = $settings;
        $company->save();

        $target = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);
        $source = Client::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);
        $contact = ClientContact::factory()->create([
            'user_id' => $user->id,
            'client_id' => $source->id,
            'company_id' => $company->id,
            'is_primary' => 1,
        ]);
        $event = $this->acceptedSnapshot($company, $source);

        $recorder = \Mockery::mock(FranceScopeInvalidationRecorder::class);
        $recorder->shouldReceive('recordAndDispatch')
            ->andThrow(new \RuntimeException('merge failure'));
        $this->app->instance(FranceScopeInvalidationRecorder::class, $recorder);

        try {
            (new Merge($target, $source))->run();
            $this->fail('Expected the merge to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('merge failure', $e->getMessage());
        }

        $this->assertNotNull(Client::withTrashed()->find($source->id));
        $this->assertSame($source->id, $event->fresh()->client_id);
        $this->assertSame($source->id, $contact->fresh()->client_id);
    }

    /** @return array{0: Company, 1: User} */
    private function companyAndUser(): array
    {
        $account = Account::factory()->create();
        $user = User::factory()->create([
            'account_id' => $account->id,
            'email' => uniqid('testuser') . '@gmail.com',
        ]);
        $company = Company::factory()->create(['account_id' => $account->id]);

        return [$company, $user];
    }

    private function acceptedSnapshot(Company $company, Client $client): TransactionEvent
    {
        return TransactionEvent::create([
            'company_id' => $company->id,
            'client_id' => $client->id,
            'invoice_id' => 0,
            'payment_id' => 0,
            'credit_id' => 0,
            'event_id' => FranceReportingEventType::TransactionSnapshot->value,
            'timestamp' => now()->timestamp,
            'period' => '2026-09-20',
            'payment_status' => FranceReportingStatus::Accepted->value,
            'reporting_data' => null,
            'payment_request' => [
                'role' => 'projection_snapshot',
                'subject_key' => 'invoice:1',
            ],
        ]);
    }
}
