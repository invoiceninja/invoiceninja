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
use PHPUnit\Framework\Attributes\DataProvider;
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
            'discount' => 0,
            'tax_rate1' => 0,
            'tax_rate2' => 0,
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

    private function target(Invoice $invoice, int $index = 0): array
    {
        return [
            'invoice_id' => $invoice->hashed_id,
            'line_hash' => hash('sha256', json_encode($invoice->fresh()->line_items[$index], JSON_THROW_ON_ERROR)),
        ];
    }

    private function restrictPermissions(array $permissions = []): void
    {
        \App\Models\CompanyUser::query()
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->user->id)
            ->update(['is_admin' => false, 'is_owner' => false, 'permissions' => json_encode($permissions)]);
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

        $this->assertEquals(['alpha', 'beta'], $rows->pluck('line.product_key')->sort()->values()->all());
        $this->assertEquals(['invoice_id', 'number', 'date', 'line_hash', 'line'], array_keys($rows->first()));
        $this->assertEquals($this->target($invoice)['line_hash'], $rows->first()['line_hash']);
    }

    public function testClientProductsSearchFilter(): void
    {
        $this->seedInvoice([$this->item('needle-sku', 'x'), $this->item('other-sku', 'y')]);

        $response = $this->withHeaders($this->headers())
            ->getJson('/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products?filter=needle-sku');

        $response->assertStatus(200);

        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('needle-sku', $response->json('data.0.line.product_key'));
    }

    public function testClientProductsStatusFilterUsesInvoiceStatus(): void
    {
        $this->seedInvoice([$this->item('draft-line')], ['status_id' => Invoice::STATUS_DRAFT]);
        $this->seedInvoice([$this->item('paid-line')], ['status_id' => Invoice::STATUS_PAID]);

        $response = $this->withHeaders($this->headers())
            ->getJson('/api/v1/clients/' . $this->encodePrimaryKey($this->client->id) . '/products?client_status=paid&filter=-line');

        $response->assertStatus(200);

        $keys = collect($response->json('data'))->pluck('line.product_key')->all();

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
        $this->assertEquals('SN-123', $response->json('data.0.line.custom_value1'));
        $this->assertEquals('88', $response->json('data.0.line.custom_value2'));
    }

    public function testBulkUpdateAppliesFieldsToSelectedLines(): void
    {
        $invoice = $this->seedInvoice([$this->item('old-a'), $this->item('keep'), $this->item('old-b')]);

        $response = $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'update',
            'ids' => [$this->target($invoice), $this->target($invoice, 2)],
            'fields' => ['product_key' => 'renamed', 'custom_value1' => 'X'],
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.invoice_ids', [$invoice->hashed_id]);
        $response->assertJsonPath('data.line_count', 2);

        $keys = collect($invoice->fresh()->line_items)->pluck('product_key')->all();

        $this->assertEquals(['renamed', 'keep', 'renamed'], $keys);
        $this->assertEquals('X', $invoice->fresh()->line_items[2]->custom_value1);
    }

    public function testBulkDeleteRemovesOnlySelectedLines(): void
    {
        $invoice = $this->seedInvoice([$this->item('a'), $this->item('b')]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete',
            'ids' => [$this->target($invoice)],
        ])->assertStatus(200);

        $this->assertEquals(['b'], collect($invoice->fresh()->line_items)->pluck('product_key')->all());
    }

    public function testBulkRejectsLockedInvoices(): void
    {
        $invoice = $this->seedInvoice([$this->item('a')], ['status_id' => Invoice::STATUS_CANCELLED]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete',
            'ids' => [$this->target($invoice)],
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
            'ids' => [$this->target($invoice)],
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

        $keys = collect($response->json('data'))->pluck('line.product_key')->all();

        $this->assertContains('mine', $keys);
        $this->assertNotContains('theirs', $keys);
    }

    public function testListingPaginatesLinesAfterFilteringAndSorting(): void
    {
        $this->seedInvoice([$this->item('page-c'), $this->item('other'), $this->item('page-a')]);
        $this->seedInvoice([$this->item('page-b')]);

        $response = $this->withHeaders($this->headers())
            ->getJson($this->url('?filter=page-&sort=product_key|asc&per_page=1&page=2'));

        $response->assertOk()->assertJsonPath('data.0.line.product_key', 'page-b')
            ->assertJsonPath('meta.pagination.total', 3)
            ->assertJsonPath('meta.pagination.per_page', 1)
            ->assertJsonPath('meta.pagination.current_page', 2);

        $this->assertStringContainsString('filter=page-', $response->json('meta.pagination.links.next'));
    }

    public function testListingUsesInvoiceNumberAndDateNames(): void
    {
        $invoice = $this->seedInvoice([$this->item('match-a'), $this->item('match-b')], [
            'number' => 'PRODUCT-100', 'date' => '2026-01-02',
        ]);
        $this->seedInvoice([$this->item('other')], ['number' => 'PRODUCT-200', 'date' => '2026-02-01']);

        $response = $this->withHeaders($this->headers())
            ->getJson($this->url('?number=PRODUCT-100&date=eq:2026-01-02&sort=date|desc'));

        $response->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.invoice_id', $invoice->hashed_id)
            ->assertJsonPath('data.0.number', 'PRODUCT-100')
            ->assertJsonPath('data.0.date', '2026-01-02');

        $this->withHeaders($this->headers())->getJson($this->url('?filter=PRODUCT-100'))
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function testListingHandlesEmptyResultsAndZeroPageSize(): void
    {
        $this->withHeaders($this->headers())->getJson($this->url('?filter=missing-product&per_page=0'))
            ->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.pagination.total', 0)
            ->assertJsonPath('meta.pagination.per_page', 1);
    }

    public function testListingSupportsJsonSerializer(): void
    {
        $invoice = $this->seedInvoice([$this->item('json-sku')]);

        $this->withHeaders($this->headers())->getJson($this->url('?filter=json-sku&serializer=json'))
            ->assertOk()->assertJsonPath('data.data.0.type', 'client_products')
            ->assertJsonPath('data.data.0.attributes.invoice_id', $invoice->hashed_id);
    }

    public function testClientViewPermissionDoesNotExposeOtherUsersInvoices(): void
    {
        $other = \App\Models\User::factory()->create(['account_id' => $this->account->id]);
        $this->seedInvoice([$this->item('hidden')], ['user_id' => $other->id, 'assigned_user_id' => null]);
        $owned = $this->seedInvoice([$this->item('owned')]);
        $assigned = $this->seedInvoice([$this->item('assigned')], [
            'user_id' => $other->id, 'assigned_user_id' => $this->user->id,
        ]);
        $this->restrictPermissions(['view_client']);

        $response = $this->withHeaders($this->headers())->getJson($this->url('?per_page=500'));

        $response->assertOk();
        $invoice_ids = collect($response->json('data'))->pluck('invoice_id');
        $this->assertContains($owned->hashed_id, $invoice_ids);
        $this->assertContains($assigned->hashed_id, $invoice_ids);
        $this->assertNotContains('hidden', collect($response->json('data'))->pluck('line.product_key'));
    }

    public function testInvoiceViewPermissionDoesNotRequireClientViewPermission(): void
    {
        $other = \App\Models\User::factory()->create(['account_id' => $this->account->id]);
        $this->client->user_id = $other->id;
        $this->client->assigned_user_id = null;
        $this->client->saveQuietly();
        $invoice = $this->seedInvoice([$this->item('visible')], ['user_id' => $other->id]);
        $this->restrictPermissions(['view_invoice']);

        $this->withHeaders($this->headers())->getJson($this->url('?filter=visible'))
            ->assertOk()->assertJsonPath('data.0.invoice_id', $invoice->hashed_id);
    }

    public function testBulkRejectsAnInvoiceWithoutEditPermissionBeforeChangingAnyLines(): void
    {
        $other = \App\Models\User::factory()->create(['account_id' => $this->account->id]);
        $owned = $this->seedInvoice([$this->item('owned')]);
        $restricted = $this->seedInvoice([$this->item('restricted')], ['user_id' => $other->id, 'assigned_user_id' => null]);
        $this->restrictPermissions(['view_client', 'view_invoice']);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete', 'ids' => [$this->target($owned), $this->target($restricted)],
        ])->assertForbidden();

        $this->assertCount(1, $owned->fresh()->line_items);
        $this->assertCount(1, $restricted->fresh()->line_items);
    }

    public static function invoiceEditCases(): array
    {
        return [
            'owns invoice' => ['owned', [], true],
            'assigned invoice' => ['assigned', [], true],
            'edit invoices' => ['other', ['edit_invoice'], true],
            'edit all' => ['other', ['edit_all'], true],
            'view invoice and edit client and product' => ['other', ['view_invoice', 'edit_client', 'edit_product'], false],
        ];
    }

    #[DataProvider('invoiceEditCases')]
    public function testBulkUpdateUsesTheSameEditRightsAsInvoiceUpdate(string $relation, array $permissions, bool $can_edit): void
    {
        $other = \App\Models\User::factory()->create(['account_id' => $this->account->id]);
        $this->client->user_id = $other->id;
        $this->client->assigned_user_id = null;
        $this->client->saveQuietly();
        $invoice = $this->seedInvoice([$this->item('selected')], [
            'user_id' => $relation === 'owned' ? $this->user->id : $other->id,
            'assigned_user_id' => $relation === 'assigned' ? $this->user->id : null,
        ]);
        $this->restrictPermissions($permissions);

        $this->withHeaders($this->headers())->putJson('/api/v1/invoices/' . $invoice->hashed_id, [
            'private_notes' => 'Invoice update',
        ])->assertStatus($can_edit ? 200 : 401);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'update', 'ids' => [$this->target($invoice)], 'fields' => ['cost' => 25],
        ])->assertStatus($can_edit ? 200 : 403);

        $invoice->refresh();
        $this->assertEquals($can_edit ? 25 : 10, $invoice->line_items[0]->cost);
        if ($can_edit) {
            $this->assertEquals(50, $invoice->amount);
        }
    }

    public function testBulkResolvesReorderedLinesByHash(): void
    {
        $invoice = $this->seedInvoice([$this->item('selected'), $this->item('keep')]);
        $target = $this->target($invoice);
        $invoice->line_items = array_reverse($invoice->line_items);
        $invoice->saveQuietly();

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'update', 'ids' => [$target], 'fields' => ['notes' => 'updated'],
        ])->assertOk();

        $this->assertEquals('keep', $invoice->fresh()->line_items[0]->product_key);
        $this->assertEquals('', $invoice->fresh()->line_items[0]->notes);
        $this->assertEquals('updated', $invoice->fresh()->line_items[1]->notes);
    }

    public function testBulkRejectsStaleHashesBeforeChangingAnyInvoice(): void
    {
        $first = $this->seedInvoice([$this->item('first')]);
        $second = $this->seedInvoice([$this->item('second')]);
        $target = $this->target($second);
        $second->line_items = [$this->item('changed')];
        $second->saveQuietly();

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete', 'ids' => [$this->target($first), $target],
        ])->assertUnprocessable();

        $this->assertEquals('first', $first->fresh()->line_items[0]->product_key);
        $this->assertEquals('changed', $second->fresh()->line_items[0]->product_key);
    }

    public function testBulkRejectsAmbiguousIdenticalLines(): void
    {
        $invoice = $this->seedInvoice([$this->item('same'), $this->item('same')]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete', 'ids' => [$this->target($invoice)],
        ])->assertUnprocessable();

        $this->assertCount(2, $invoice->fresh()->line_items);
    }

    public function testBulkRejectsInvoicesOfAnotherCompany(): void
    {
        $company = \App\Models\Company::factory()->create(['account_id' => $this->account->id]);
        $local = $this->seedInvoice([$this->item('local')]);
        $invoice = $this->seedInvoice([$this->item('foreign')], ['company_id' => $company->id]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'delete', 'ids' => [$this->target($local), $this->target($invoice)],
        ])->assertUnprocessable()->assertJsonValidationErrors('ids');

        $this->assertCount(1, $local->fresh()->line_items);
        $this->assertCount(1, $invoice->fresh()->line_items);
    }

    public function testBulkRejectsMalformedSelectionsAndUnsupportedFields(): void
    {
        $invoice = $this->seedInvoice([$this->item('keep')]);
        $payloads = [
            ['action' => 'delete', 'ids' => 'invalid'],
            ['action' => 'delete', 'ids' => [$invoice->hashed_id . '-1']],
            ['action' => 'delete', 'ids' => [['invoice_id' => [$invoice->hashed_id], 'line_hash' => str_repeat('a', 64)]]],
            ['action' => 'delete', 'ids' => [['invoice_id' => 'invalid', 'line_hash' => str_repeat('a', 64)]]],
            ['action' => 'delete', 'ids' => [['invoice_id' => $invoice->hashed_id, 'line_hash' => 'invalid']]],
            ['action' => 'update', 'ids' => [$this->target($invoice)], 'fields' => ['type_id' => '3']],
            ['action' => 'update', 'ids' => [$this->target($invoice)], 'fields' => []],
        ];

        foreach ($payloads as $payload) {
            $this->withHeaders($this->headers())->postJson($this->url('/bulk'), $payload)->assertUnprocessable();
        }

        $this->assertEquals('keep', $invoice->fresh()->line_items[0]->product_key);
    }

    public function testBulkRejectsDiscountTypeChanges(): void
    {
        $line = $this->item('keep-type');
        $line->is_amount_discount = true;
        $invoice = $this->seedInvoice([$line], ['is_amount_discount' => true]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'update',
            'ids' => [$this->target($invoice)],
            'fields' => ['cost' => 149, 'is_amount_discount' => false],
        ])->assertUnprocessable()->assertJsonValidationErrors('fields.is_amount_discount');

        $this->assertTrue($invoice->fresh()->line_items[0]->is_amount_discount);
        $this->assertEquals(10, $invoice->fresh()->line_items[0]->cost);
    }

    public function testBulkDiscountUpdatePreservesEachInvoicesDiscountType(): void
    {
        $amount_line = $this->item('amount-discount');
        $amount_line->is_amount_discount = true;
        $percent_line = $this->item('percent-discount');
        $percent_line->is_amount_discount = false;
        $amount_invoice = $this->seedInvoice([$amount_line], ['is_amount_discount' => true]);
        $percent_invoice = $this->seedInvoice([$percent_line], ['is_amount_discount' => false]);

        $this->withHeaders($this->headers())->postJson($this->url('/bulk'), [
            'action' => 'update',
            'ids' => [$this->target($amount_invoice), $this->target($percent_invoice)],
            'fields' => ['discount' => 7],
        ])->assertOk();

        $amount_invoice->refresh();
        $percent_invoice->refresh();
        $this->assertTrue($amount_invoice->is_amount_discount);
        $this->assertFalse($percent_invoice->is_amount_discount);
        $this->assertTrue($amount_invoice->line_items[0]->is_amount_discount);
        $this->assertFalse($percent_invoice->line_items[0]->is_amount_discount);
        $this->assertEquals(7, $amount_invoice->line_items[0]->discount);
        $this->assertEquals(7, $percent_invoice->line_items[0]->discount);
    }

    public function testClientViewPermissionAloneDoesNotAuthorizeInvoiceProducts(): void
    {
        $other = \App\Models\User::factory()->create(['account_id' => $this->account->id]);
        Invoice::query()->where('client_id', $this->client->id)->update([
            'user_id' => $other->id, 'assigned_user_id' => null,
        ]);
        $this->restrictPermissions(['view_client']);

        // The application's exception handler renders request authorization failures as 401.
        $this->withHeaders($this->headers())->getJson($this->url())->assertUnauthorized();
    }

    public function testSearchMatchesDecodedJsonTextRegardlessOfCase(): void
    {
        $this->seedInvoice([$this->item('quoted-product', 'Widget "Blue"'), $this->item('unrelated')]);

        $this->withHeaders($this->headers())->getJson($this->url('?filter=' . rawurlencode('widget "blue"')))
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.line.product_key', 'quoted-product');
    }

    public function testMixedInvoiceAndLineSortPreservesRequestedPriority(): void
    {
        $this->seedInvoice([$this->item('sort-high', '', 100), $this->item('sort-low', '', 5)], ['date' => '2026-01-01']);
        $this->seedInvoice([$this->item('sort-cheap', '', 1)], ['date' => '2026-01-02']);

        $response = $this->withHeaders($this->headers())
            ->getJson($this->url('?filter=sort-&sort[0]=date|asc&sort[1]=cost|asc'));

        $response->assertOk();
        $this->assertSame(['sort-low', 'sort-high', 'sort-cheap'], collect($response->json('data'))->pluck('line.product_key')->all());
    }

    public function testMixedSortKeepsNumericInvoiceNumberOrdering(): void
    {
        $this->seedInvoice([$this->item('number-sort-two', '', 100)], ['number' => 'INV-2']);
        $this->seedInvoice([$this->item('number-sort-ten', '', 1)], ['number' => 'INV-10']);

        $response = $this->withHeaders($this->headers())
            ->getJson($this->url('?filter=number-sort&sort[0]=number|asc&sort[1]=cost|asc'));

        $response->assertOk();
        $this->assertSame(['INV-2', 'INV-10'], collect($response->json('data'))->pluck('number')->all());
    }

    public function testMixedSortKeepsInvoiceSentViewedAndOverdueOrdering(): void
    {
        $this->seedInvoice([$this->item('status-sort-sent', '', 100)], [
            'status_id' => Invoice::STATUS_SENT, 'due_date' => '2099-01-01', 'last_viewed' => null,
        ]);
        $this->seedInvoice([$this->item('status-sort-viewed', '', 50)], [
            'status_id' => Invoice::STATUS_SENT, 'due_date' => '2099-01-01', 'last_viewed' => now(),
        ]);
        $this->seedInvoice([$this->item('status-sort-overdue', '', 1)], [
            'status_id' => Invoice::STATUS_SENT, 'due_date' => '2000-01-01', 'last_viewed' => null,
        ]);

        $response = $this->withHeaders($this->headers())
            ->getJson($this->url('?filter=status-sort&sort[0]=status_id|asc&sort[1]=cost|asc'));

        $response->assertOk();
        $this->assertSame(
            ['status-sort-sent', 'status-sort-viewed', 'status-sort-overdue'],
            collect($response->json('data'))->pluck('line.product_key')->all()
        );
    }
}
