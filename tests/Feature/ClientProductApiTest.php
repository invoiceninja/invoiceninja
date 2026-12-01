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

use App\Models\Invoice;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\MockAccountData;
use Tests\TestCase;

class ClientProductApiTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    private function headers(): array
    {
        return [
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ];
    }

    private function seedInvoice(array $line_items, array $attributes = []): Invoice
    {
        $invoice = Invoice::factory()->create(array_merge([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ], $attributes));

        $invoice->line_items = $line_items;
        $invoice->saveQuietly();

        return $invoice;
    }

    private function item(string $key, string $notes = '', $cost = 10, $quantity = 2): \stdClass
    {
        $item = new \stdClass();
        $item->product_key = $key;
        $item->notes = $notes;
        $item->cost = $cost;
        $item->quantity = $quantity;
        $item->line_total = $cost * $quantity;
        $item->type_id = '1';

        return $item;
    }

    public function testClientProductsFlattensLinesAndExcludesBlankProductKeys(): void
    {
        $invoice = $this->seedInvoice([
            $this->item('alpha', 'first'),
            $this->item('', 'no key'),
            $this->item('beta', 'second'),
        ]);

        $response = $this->withHeaders($this->headers())
            ->getJson('/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products?per_page=500');

        $response->assertStatus(200);

        $rows = collect($response->json('data'))
            ->where('invoice_id', $this->encodePrimaryKey($invoice->id));

        $this->assertEquals(['alpha', 'beta'], $rows->pluck('product_key')->sort()->values()->all());
        $this->assertEquals($this->encodePrimaryKey($this->client->id), $rows->first()['client_id']);
    }

    public function testClientProductsSearchFilter(): void
    {
        $this->seedInvoice([$this->item('needle-sku', 'x'), $this->item('other-sku', 'y')]);

        $response = $this->withHeaders($this->headers())
            ->getJson('/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products?filter=needle-sku');

        $response->assertStatus(200);

        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('needle-sku', $response->json('data.0.product_key'));
    }

    public function testClientProductsStatusFilterUsesInvoiceStatus(): void
    {
        $this->seedInvoice([$this->item('draft-line')], ['status_id' => Invoice::STATUS_DRAFT]);
        $this->seedInvoice([$this->item('paid-line')], ['status_id' => Invoice::STATUS_PAID]);

        $response = $this->withHeaders($this->headers())
            ->getJson('/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products?client_status=paid&filter=-line');

        $response->assertStatus(200);

        $keys = collect($response->json('data'))->pluck('product_key')->all();

        $this->assertContains('paid-line', $keys);
        $this->assertNotContains('draft-line', $keys);
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products' . $suffix;
    }

    public function testClientProductsReturnCustomValues(): void
    {
        $item = $this->item('custom-sku');
        $item->custom_value1 = 'SN-123';
        $item->custom_value2 = '88';

        $this->seedInvoice([$item]);

        $response = $this->withHeaders($this->headers())->getJson($this->url() . '?filter=custom-sku');

        $response->assertStatus(200);
        $this->assertEquals('SN-123', $response->json('data.0.custom_value1'));
        $this->assertEquals('88', $response->json('data.0.custom_value2'));
    }

    public function testBulkUpdateAppliesFieldsToSelectedLines(): void
    {
        $invoice = $this->seedInvoice([$this->item('old-a'), $this->item('keep'), $this->item('old-b')]);
        $hash = $this->encodePrimaryKey($invoice->id);

        $response = $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'update',
            'ids' => [$hash . '-1', $hash . '-3'],
            'fields' => ['product_key' => 'renamed', 'custom_value1' => 'X'],
        ]);

        $response->assertStatus(200);

        $keys = collect($invoice->fresh()->line_items)->pluck('product_key')->all();

        $this->assertEquals(['renamed', 'keep', 'renamed'], $keys);
        $this->assertEquals('X', $invoice->fresh()->line_items[2]->custom_value1);
    }

    public function testBulkDeleteRemovesOnlySelectedLines(): void
    {
        $invoice = $this->seedInvoice([$this->item('a'), $this->item('b')]);
        $hash = $this->encodePrimaryKey($invoice->id);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete',
            'ids' => [$hash . '-1'],
        ])->assertStatus(200);

        $this->assertEquals(['b'], collect($invoice->fresh()->line_items)->pluck('product_key')->all());
    }

    public function testBulkRejectsLockedInvoices(): void
    {
        $invoice = $this->seedInvoice([$this->item('a')], ['status_id' => Invoice::STATUS_CANCELLED]);
        $hash = $this->encodePrimaryKey($invoice->id);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete',
            'ids' => [$hash . '-1'],
        ])->assertStatus(422);

        $this->assertCount(1, $invoice->fresh()->line_items);
    }

    public function testBulkRejectsInvoicesOfOtherClients(): void
    {
        $other = \App\Models\Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $invoice = $this->seedInvoice([$this->item('a')], ['client_id' => $other->id]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete',
            'ids' => [$this->encodePrimaryKey($invoice->id) . '-1'],
        ])->assertStatus(422);

        $this->assertCount(1, $invoice->fresh()->line_items);
    }

    public function testClientProductsAreScopedToClient(): void
    {
        $other = \App\Models\Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $this->seedInvoice([$this->item('mine')]);
        $this->seedInvoice([$this->item('theirs')], ['client_id' => $other->id]);

        $response = $this->withHeaders($this->headers())
            ->getJson('/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products?per_page=500');

        $keys = collect($response->json('data'))->pluck('product_key')->all();

        $this->assertContains('mine', $keys);
        $this->assertNotContains('theirs', $keys);
    }
}
