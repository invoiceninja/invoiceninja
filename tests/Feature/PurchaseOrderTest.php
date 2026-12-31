<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature;

use Tests\TestCase;
use App\Utils\Ninja;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Company;
use App\Models\Project;
use App\Helpers\Cache\Atomic;
use App\DataMapper\ClientSettings;
use Tests\MockAccountData;
use Illuminate\Support\Str;
use App\Models\PurchaseOrder;
use App\Utils\Traits\MakesHash;
use App\Models\PurchaseOrderInvitation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Session;
use App\Repositories\ActivityRepository;
use App\Events\PurchaseOrder\PurchaseOrderWasCreated;
use App\Events\PurchaseOrder\PurchaseOrderWasUpdated;
use App\Factory\InvoiceItemFactory;
use App\Services\Email\Email;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;

class PurchaseOrderTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
    }

    public function testEmailingDraftPurchaseOrderDoesNotDoubleBalance(): void
    {
        Bus::fake([Email::class]);

        $item = InvoiceItemFactory::create();
        $item->quantity = 1;
        $item->cost = 1000;

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/purchase_orders', [
            'vendor_id' => $this->vendor->hashed_id,
            'status_id' => PurchaseOrder::STATUS_DRAFT,
            'line_items' => [(array) $item],
        ])->assertStatus(200);

        $purchase_order = PurchaseOrder::findOrFail($this->decodePrimaryKey($response->json('data.id')));

        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $purchase_order->status_id);
        $this->assertEquals(1000, $purchase_order->amount);
        $this->assertEquals(0, $purchase_order->balance);

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/purchase_orders/bulk', [
            'ids' => [$purchase_order->hashed_id],
            'action' => 'email',
        ])->assertStatus(200);

        $purchase_order->refresh();

        $this->assertSame(PurchaseOrder::STATUS_SENT, $purchase_order->status_id);
        $this->assertEquals(1000, $purchase_order->amount);
        $this->assertEquals(1000, $purchase_order->balance);
    }

    public function testPurchaseOrderAcceptsProjectWithMatchingClientOrNoClient(): void
    {
        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);

        foreach ([[], ['client_id' => null], ['client_id' => $this->client->hashed_id]] as $client) {
            $this->postJson('/api/v1/purchase_orders', [
                'vendor_id' => $this->vendor->hashed_id,
                'project_id' => $this->project->hashed_id,
                ...$client,
            ])->assertOk()
                ->assertJsonPath('data.project_id', $this->project->hashed_id)
                ->assertJsonPath('data.client_id', $client['client_id'] ?? '');
        }
    }

    public function testPurchaseOrderRejectsProjectFromAnotherCompany(): void
    {
        $company = Company::factory()->create(['account_id' => $this->account->id]);
        $client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $company->id,
        ]);
        $project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $company->id,
            'client_id' => $client->id,
        ]);

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);

        $this->postJson('/api/v1/purchase_orders', [
            'vendor_id' => $this->vendor->hashed_id,
            'project_id' => $project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->putJson("/api/v1/purchase_orders/{$this->purchase_order->hashed_id}", [
            'project_id' => $project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');
    }

    public function testPurchaseOrderRejectsProjectForAnotherClient(): void
    {
        $other_client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);
        $data = [
            'vendor_id' => $this->vendor->hashed_id,
            'client_id' => $other_client->hashed_id,
            'project_id' => $this->project->hashed_id,
        ];

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);

        $this->postJson('/api/v1/purchase_orders', $data)
            ->assertUnprocessable()->assertJsonValidationErrors('project_id');
        $this->putJson("/api/v1/purchase_orders/{$this->purchase_order->hashed_id}", $data)
            ->assertUnprocessable()->assertJsonValidationErrors('project_id');
    }

    public function testPurchaseOrderUpdateDistinguishesOmittedAndClearedClientAndProject(): void
    {
        $other_client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);
        $this->purchase_order->update(['client_id' => $other_client->id]);
        $url = "/api/v1/purchase_orders/{$this->purchase_order->hashed_id}";
        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);

        $this->putJson($url, [
            'project_id' => $this->project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->putJson($url, [
            'client_id' => null,
            'project_id' => $this->project->hashed_id,
        ])->assertOk()
            ->assertJsonPath('data.client_id', '')
            ->assertJsonPath('data.project_id', $this->project->hashed_id);

        $this->putJson($url, [
            'client_id' => $other_client->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->putJson($url, [
            'client_id' => $other_client->hashed_id,
            'project_id' => null,
        ])->assertOk()
            ->assertJsonPath('data.client_id', $other_client->hashed_id)
            ->assertJsonPath('data.project_id', '');
    }

    public function testExpensePurchaseOrderConversion()
    {

        $p = PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
            'project_id' => $this->project->id,
        ]);

        $expense = $p->service()->expense();

        $this->assertEquals($expense->project_id, $this->project->id);
        $this->assertEquals($expense->client_id, $p->project->client_id);

    }

    public function testCloneInvoiceToPurchaseOrder()
    {
        $purchase_order_design_id = $this->encodePrimaryKey(7);
        $client_settings = ClientSettings::defaults();
        $client_settings->purchase_order_design_id = $purchase_order_design_id;
        $this->client->settings = $client_settings;
        $this->client->save();

        $line_items = $this->invoice->line_items;
        $line_items[0]->cost = 125.50;
        $line_items[0]->product_cost = 47.25;
        $this->invoice->line_items = $line_items;
        $this->invoice->design_id = 5;
        $this->invoice->save();
        $this->invoice->unsetRelation('client');

        $purchase_order_count = PurchaseOrder::count();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/invoices/bulk', [
            'action' => 'convert_to_purchase_order',
            'ids' => [$this->invoice->hashed_id],
        ])->assertStatus(200)
            ->assertJsonPath('data.invoice_id', $this->invoice->hashed_id)
            ->assertJsonPath('data.client_id', $this->client->hashed_id)
            ->assertJsonPath('data.status_id', (string) PurchaseOrder::STATUS_DRAFT)
            ->assertJsonPath('data.vendor_id', '')
            ->assertJsonPath('data.entity_type', 'purchaseOrder')
            ->assertJsonPath('data.design_id', $purchase_order_design_id)
            ->assertJsonPath('data.line_items.0.cost', 47.25)
            ->assertJsonCount(count((array) $this->invoice->line_items), 'data.line_items');

        $this->assertNotSame($this->encodePrimaryKey($this->invoice->design_id), $response->json('data.design_id'));
        $this->assertNotSame(125.50, $response->json('data.line_items.0.cost'));
        $this->assertSame($purchase_order_count, PurchaseOrder::count());

        $purchase_order = $response->json('data');
        $purchase_order['vendor_id'] = $this->vendor->hashed_id;

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/purchase_orders', $purchase_order)
            ->assertStatus(200)
            ->assertJsonPath('data.invoice_id', $this->invoice->hashed_id);

        $purchase_order = PurchaseOrder::find($this->decodePrimaryKey($response->json('data.id')));

        $this->assertSame($this->invoice->id, $purchase_order->invoice_id);
        $this->assertSame(7, $purchase_order->design_id);
        $this->assertSame(47.25, $purchase_order->line_items[0]->cost);
    }

    public function testCloneQuoteToPurchaseOrder()
    {
        $purchase_order_design_id = $this->encodePrimaryKey(7);
        $client_settings = ClientSettings::defaults();
        $client_settings->purchase_order_design_id = $purchase_order_design_id;
        $this->client->settings = $client_settings;
        $this->client->save();

        $line_items = $this->quote->line_items;
        $line_items[0]->cost = 125.50;
        $line_items[0]->product_cost = 47.25;
        $this->quote->line_items = $line_items;
        $this->quote->design_id = 5;
        $this->quote->save();
        $this->quote->unsetRelation('client');

        $purchase_order_count = PurchaseOrder::count();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/quotes/bulk', [
            'action' => 'convert_to_purchase_order',
            'ids' => [$this->quote->hashed_id],
        ])->assertStatus(200)
            ->assertJsonPath('data.quote_id', $this->quote->hashed_id)
            ->assertJsonPath('data.client_id', $this->client->hashed_id)
            ->assertJsonPath('data.status_id', (string) PurchaseOrder::STATUS_DRAFT)
            ->assertJsonPath('data.vendor_id', '')
            ->assertJsonPath('data.entity_type', 'purchaseOrder')
            ->assertJsonPath('data.design_id', $purchase_order_design_id)
            ->assertJsonPath('data.line_items.0.cost', 47.25)
            ->assertJsonCount(count((array) $this->quote->line_items), 'data.line_items');

        $this->assertNotSame($this->encodePrimaryKey($this->quote->design_id), $response->json('data.design_id'));
        $this->assertNotSame(125.50, $response->json('data.line_items.0.cost'));
        $this->assertSame($purchase_order_count, PurchaseOrder::count());

        $purchase_order = $response->json('data');
        $purchase_order['vendor_id'] = $this->vendor->hashed_id;

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/purchase_orders', $purchase_order)
            ->assertStatus(200)
            ->assertJsonPath('data.quote_id', $this->quote->hashed_id);

        $purchase_order = PurchaseOrder::find($this->decodePrimaryKey($response->json('data.id')));

        $this->assertSame($this->quote->id, $purchase_order->quote_id);
        $this->assertSame(7, $purchase_order->design_id);
        $this->assertSame(47.25, $purchase_order->line_items[0]->cost);
    }

    public function testCloneQuoteToPurchaseOrderRequiresOneQuote()
    {
        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/quotes/bulk', [
            'action' => 'convert_to_purchase_order',
            'ids' => [$this->quote->hashed_id, $this->quote->hashed_id],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['ids']);
    }

    public function testCloneInvoiceToPurchaseOrderRequiresOneInvoice()
    {
        try {
            $this->withHeaders([
                'X-API-SECRET' => config('ninja.api_secret'),
                'X-API-TOKEN' => $this->token,
            ])->postJson('/api/v1/invoices/bulk', [
                'action' => 'convert_to_purchase_order',
                'ids' => [$this->invoice->hashed_id, $this->invoice->hashed_id],
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['ids']);
        } finally {
            Atomic::del('127.0.0.1|convert_to_purchase_order|' . $this->company->company_key);
        }
    }


    public function testPurchaseOrderHistory()
    {
        event(new PurchaseOrderWasUpdated($this->purchase_order, $this->company, Ninja::eventVars($this->company, $this->user)));
        event(new PurchaseOrderWasCreated($this->purchase_order, $this->company, Ninja::eventVars($this->company, $this->user)));

        $ar = new ActivityRepository();
        $fields = new \stdClass();
        $fields->user_id = $this->purchase_order->user_id;
        $fields->vendor_id = $this->purchase_order->vendor_id;
        $fields->company_id = $this->purchase_order->company_id;
        $fields->activity_type_id = Activity::UPDATE_PURCHASE_ORDER;
        $fields->purchase_order_id = $this->purchase_order->id;

        $ar->save($fields, $this->purchase_order, Ninja::eventVars($this->company, $this->user));

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/purchase_orders/{$this->purchase_order->hashed_id}?include=activities.history")
        ->assertStatus(200);

        $arr = $response->json();

        $activities = $arr['data']['activities'];

        foreach ($activities as $activity) {
            $this->assertTrue(count($activity['history']) >= 1);
        }

    }

    public function testPurchaseOrderBulkActions()
    {

        $po = PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
        ]);

        $po->service()->createInvitations()->save();

        $i = $po->invitations->first();

        $data = [
            'ids' => [$po->hashed_id],
            'action' => 'download',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson("/api/v1/purchase_orders/bulk", $data);

        $response->assertStatus(200);


        $data = [
            'ids' => [$po->hashed_id],
            'action' => 'archive',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson("/api/v1/purchase_orders/bulk", $data);

        $response->assertStatus(200);

        $data = [
            'ids' => [$po->hashed_id],
            'action' => 'restore',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post("/api/v1/purchase_orders/bulk", $data)
        ->assertStatus(200);

        $data = [
            'ids' => [$po->hashed_id],
            'action' => 'delete',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post("/api/v1/purchase_orders/bulk", $data)
        ->assertStatus(200);


        $data = [
            'ids' => [$po->hashed_id],
            'action' => 'restore',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post("/api/v1/purchase_orders/bulk", $data)
        ->assertStatus(200);


        $data = [
            'ids' => [],
            'action' => 'archive',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post("/api/v1/purchase_orders/bulk", $data)
        ->assertStatus(302);

        $data = [
            'ids' => [$po->hashed_id],
            'action' => '',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post("/api/v1/purchase_orders/bulk", $data)
        ->assertStatus(302);


        $data = [
            'ids' => [$po->hashed_id],
            'action' => 'molly',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post("/api/v1/purchase_orders/bulk", $data)
        ->assertStatus(302);
    }

    public function testPurchaseOrderDownloadPDF()
    {
        $i = $this->purchase_order->invitations->first();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/purchase_order/{$i->key}/download");

        $response->assertStatus(200);
        $this->assertTrue($response->headers->get('content-type') == 'application/pdf');
    }


    public function testPurchaseOrderGetWithClientStatus()
    {
        $purchase_orders = collect([
            'draft' => PurchaseOrder::STATUS_DRAFT,
            'sent' => PurchaseOrder::STATUS_SENT,
            'accepted' => PurchaseOrder::STATUS_ACCEPTED,
            'cancelled' => PurchaseOrder::STATUS_CANCELLED,
        ])->map(fn ($status_id, $status) => PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
            'status_id' => $status_id,
            'number' => 'client-status-' . $status,
            'due_date' => $status === 'sent' ? now()->addDay()->toDateString() : null,
        ]));

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/purchase_orders?' . http_build_query([
            'include' => 'vendor,expense',
            'without_deleted_vendors' => 'true',
            'sort' => 'number|desc',
            'tag_ids' => '',
            'per_page' => 100,
            'page' => 1,
            'filter' => '',
            'status' => 'active,archived,deleted',
            'client_status' => 'draft,sent,accepted,cancelled',
        ]));

        $response->assertStatus(200);

        $ids = array_column($response->json('data'), 'id');

        foreach ($purchase_orders as $purchase_order) {
            $this->assertContains($purchase_order->hashed_id, $ids);
        }
    }

    public function testPurchaseOrderSentClientStatusScopesStatusAndDueDate()
    {
        $sent = PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
            'status_id' => PurchaseOrder::STATUS_SENT,
            'due_date' => null,
        ]);

        $expired_sent = PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
            'status_id' => PurchaseOrder::STATUS_SENT,
            'due_date' => now()->subDay()->toDateString(),
        ]);

        $future_draft = PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
            'status_id' => PurchaseOrder::STATUS_DRAFT,
            'due_date' => now()->addDay()->toDateString(),
        ]);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/purchase_orders?client_status=sent&per_page=100')
            ->assertStatus(200);

        $ids = array_column($response->json('data'), 'id');

        $this->assertContains($sent->hashed_id, $ids);
        $this->assertContains($expired_sent->hashed_id, $ids);
        $this->assertNotContains($future_draft->hashed_id, $ids);
    }

    public function testPostNewPurchaseOrderPdf()
    {
        $purchase_order = [
            'status_id' => 1,
            'discount' => 0,
            'is_amount_discount' => 1,
            'number' => Str::random(10),
            'po_number' => Str::random(5),
            'due_date' => '2022-01-01',
            'date' => '2022-01-01',
            'balance' => 100,
            'amount' => 100,
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'status' => 1,
            'vendor_id' => $this->encodePrimaryKey($this->vendor->id),
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/purchase_orders/', $purchase_order)
            ->assertStatus(200);

        $arr = $response->json();

        $purchase_order = PurchaseOrder::find($this->decodePrimaryKey($arr['data']['id']));

        $this->assertNotNull($purchase_order);

        $x = $purchase_order->service()->markSent()->getPurchaseOrderPdf();

    }

    public function testPurchaseOrderRest()
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/purchase_orders/'.$this->encodePrimaryKey($this->purchase_order->id));

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/purchase_orders/'.$this->encodePrimaryKey($this->purchase_order->id).'/edit');

        $response->assertStatus(200);

        $purchase_order_update = [
            'tax_name1' => 'dippy',
        ];

        $this->assertNotNull($this->purchase_order);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/purchase_orders/'.$this->encodePrimaryKey($this->purchase_order->id), $purchase_order_update)
            ->assertStatus(200);
    }

    public function testPostNewPurchaseOrder()
    {
        $purchase_order = [
            'status_id' => 1,
            'discount' => 0,
            'is_amount_discount' => 1,
            'number' => '34343xx43',
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'status' => 1,
            'vendor_id' => $this->encodePrimaryKey($this->vendor->id),
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/purchase_orders/', $purchase_order)
            ->assertStatus(200);
    }

    public function testPurchaseOrderDelete()
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->delete('/api/v1/purchase_orders/'.$this->encodePrimaryKey($this->purchase_order->id));

        $response->assertStatus(200);
    }

    public function testPurchaseOrderUpdate()
    {
        $data = [
            'status_id' => 1,
            'discount' => 0,
            'is_amount_discount' => 1,
            'number' => '3434343',
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'status' => 1,
            'vendor_id' => $this->encodePrimaryKey($this->vendor->id),
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/purchase_orders/'.$this->encodePrimaryKey($this->purchase_order->id), $data);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/purchase_orders/'.$this->encodePrimaryKey($this->purchase_order->id), $data);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/purchase_orders/', $data);

        $response->assertStatus(302);
    }
}
