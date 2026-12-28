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

use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Coverage for App\Filters\QueryFilters::is_deleted().
 */
class IsDeletedFilterTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function testIsDeletedTrueReturnsOnlyDeletedRecords(): void
    {
        $owner = ['user_id' => $this->user->id, 'company_id' => $this->company->id];
        $live = Product::factory()->create($owner);
        $deleted = Product::factory()->create($owner + ['is_deleted' => true, 'deleted_at' => now()]);

        $ids = $this->productIds('is_deleted=true');

        $this->assertContains($deleted->hashed_id, $ids);
        $this->assertNotContains($live->hashed_id, $ids);

        $ids = $this->productIds('is_deleted=false');

        $this->assertContains($live->hashed_id, $ids);
        $this->assertNotContains($deleted->hashed_id, $ids);
    }

    /** @return array<int, string> */
    private function productIds(string $query): array
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->getJson("/api/v1/products?per_page=100&{$query}");

        $response->assertStatus(200);

        return array_column($response->json('data'), 'id');
    }
}
