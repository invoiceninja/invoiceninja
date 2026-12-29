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

namespace Tests\Feature\ClientPortal;

use App\DataMapper\ClientSettings;
use App\DataMapper\CompanySettings;
use App\Http\ViewComposers\PortalComposer;
use App\Livewire\DocumentsTable;
use App\Models\Account;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\User;
use App\Utils\Traits\AppSetup;
use App\Utils\Traits\MakesHash;
use Faker\Factory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentsTest extends TestCase
{
    use DatabaseTransactions;
    use AppSetup;
    use MakesHash;

    private $faker;

    private $account;

    private $user;

    private $company;

    private $client;

    private $contact;

    private $otherClient;

    private $otherContact;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.portal-fixture' => [
            'driver' => 'local',
            'root' => public_path(),
            'url' => 'file://'.public_path(),
        ]]);

        $this->faker = Factory::create();

        $this->account = Account::factory()->create();

        $this->user = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => uniqid('testuser') . '@gmail.com',
        ]);

        $this->company = Company::factory()->create(['account_id' => $this->account->id]);
        $this->company->settings = CompanySettings::defaults();
        $this->company->save();

        $this->client = Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);
        $settings = ClientSettings::defaults();
        $settings->language_id = '1';
        $this->client->settings = $settings;
        $this->client->save();

        $this->contact = ClientContact::factory()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'company_id' => $this->company->id,
        ]);

        $this->otherClient = Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);
        $otherSettings = ClientSettings::defaults();
        $otherSettings->language_id = '1';
        $this->otherClient->settings = $otherSettings;
        $this->otherClient->save();

        $this->otherContact = ClientContact::factory()->create([
            'user_id' => $this->user->id,
            'client_id' => $this->otherClient->id,
            'company_id' => $this->company->id,
        ]);

        $this->withoutMiddleware();
    }

    public static function documentModules(): array
    {
        return [
            'credits' => ['credits', PortalComposer::MODULE_CREDITS],
            'invoices' => ['invoices', PortalComposer::MODULE_INVOICES],
            'projects' => ['projects', PortalComposer::MODULE_PROJECTS],
            'quotes' => ['quotes', PortalComposer::MODULE_QUOTES],
            'recurring invoices' => ['recurringInvoices', PortalComposer::MODULE_RECURRING_INVOICES],
            'tasks' => ['tasks', PortalComposer::MODULE_TASKS],
        ];
    }

    #[DataProvider('documentModules')]
    public function testDisabledDocumentTabsCannotBeSelected(string $resource, int $module): void
    {
        $this->company->enabled_modules &= ~ $module;
        $this->company->save();
        $settings = $this->client->settings;
        $settings->enable_client_portal_tasks = true;
        $this->client->settings = $settings;
        $this->client->save();

        $document = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'name' => 'my-client-document.txt',
        ]);
        $this->client->documents()->save($document);

        $this->actingAs($this->contact->fresh(), 'contact');

        Livewire::test(DocumentsTable::class, ['client_id' => $this->client->id, 'db' => $this->company->db])
            ->call('updateResources', $resource)
            ->assertSet('tab', 'documents')
            ->assertSee($document->name)
            ->assertDontSeeHtml("wire:click=\"updateResources('{$resource}')\"")
            ->set('tab', $resource)
            ->assertSet('tab', 'documents');

        $this->get(route('client.documents.index', ['tab' => $resource]))
            ->assertOk()
            ->assertSee($document->name)
            ->assertDontSeeHtml("wire:click=\"updateResources('{$resource}')\"");
    }

    #[DataProvider('documentModules')]
    public function testEnabledDocumentTabsRemainSelectable(string $resource, int $module): void
    {
        $this->company->enabled_modules = $module;
        $this->company->save();
        $settings = $this->client->settings;
        $settings->enable_client_portal_tasks = true;
        $this->client->settings = $settings;
        $this->client->save();

        $this->actingAs($this->contact->fresh(), 'contact');

        Livewire::test(DocumentsTable::class, ['client_id' => $this->client->id, 'db' => $this->company->db])
            ->call('updateResources', $resource)
            ->assertSet('tab', $resource)
            ->assertSeeHtml("wire:click=\"updateResources('{$resource}')\"");
    }

    public function testTaskAndProjectDocumentsRespectPortalTaskVisibility(): void
    {
        $this->company->enabled_modules = PortalComposer::MODULE_TASKS | PortalComposer::MODULE_PROJECTS;
        $this->company->save();
        $settings = $this->client->settings;
        $settings->enable_client_portal_tasks = false;
        $this->client->settings = $settings;
        $this->client->save();

        $this->actingAs($this->contact->fresh(), 'contact');

        foreach (['tasks', 'projects'] as $resource) {
            Livewire::test(DocumentsTable::class, ['client_id' => $this->client->id, 'db' => $this->company->db])
                ->call('updateResources', $resource)
                ->assertSet('tab', 'documents')
                ->assertDontSeeHtml("wire:click=\"updateResources('{$resource}')\"");

            $this->get(route('client.documents.index', ['tab' => $resource]))
                ->assertOk()
                ->assertDontSeeHtml("wire:click=\"updateResources('{$resource}')\"");
        }
    }

    public function testDownloadMultipleOwnClientDocuments(): void
    {
        $document = Document::factory()->create([
            'disk' => 'portal-fixture',
            'url' => 'favicon.png',
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);

        $this->client->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $this->assertNotEquals(401, $response->getStatusCode());
        $response->assertDownload();
    }

    public function testDownloadMultipleBlocksOtherClientDocuments(): void
    {
        $document = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);

        $this->otherClient->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $response->assertStatus(401);
    }

    public function testDownloadMultipleBlocksPrivateEntityDocuments(): void
    {
        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
        ]);

        $document = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'is_public' => false,
        ]);

        $invoice->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $response->assertStatus(401);
    }

    public function testDownloadMultipleAllowsPublicEntityDocuments(): void
    {
        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
        ]);

        $document = Document::factory()->create([
            'disk' => 'portal-fixture',
            'url' => 'favicon.png',
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'is_public' => true,
        ]);

        $invoice->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $this->assertNotEquals(401, $response->getStatusCode());
        $response->assertDownload();
    }

    public function testDownloadMultipleBlocksOtherClientEntityDocuments(): void
    {
        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->otherClient->id,
        ]);

        $document = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'is_public' => true,
        ]);

        $invoice->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $response->assertStatus(401);
    }

    public function testDownloadMultipleBlocksMixedAuthorizedAndUnauthorized(): void
    {
        $ownDoc = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);
        $this->client->documents()->save($ownDoc);

        $otherDoc = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);
        $this->otherClient->documents()->save($otherDoc);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$ownDoc->hashed_id, $otherDoc->hashed_id],
            ]);

        $response->assertStatus(401);
    }

    public function testDownloadMultipleAllowsPublicCompanyDocuments(): void
    {
        $document = Document::factory()->create([
            'disk' => 'portal-fixture',
            'url' => 'favicon.png',
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'is_public' => true,
        ]);

        $this->company->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $this->assertNotEquals(401, $response->getStatusCode());
        $response->assertDownload();
    }

    public function testDownloadMultipleBlocksPrivateCompanyDocuments(): void
    {
        $document = Document::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'is_public' => false,
        ]);

        $this->company->documents()->save($document);

        $response = $this->actingAs($this->contact, 'contact')
            ->postJson(route('client.documents.download_multiple'), [
                'file_hash' => [$document->hashed_id],
            ]);

        $response->assertStatus(401);
    }
}
