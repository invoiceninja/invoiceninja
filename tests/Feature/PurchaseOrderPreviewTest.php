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

namespace Tests\Feature;

use App\Models\Design;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * A custom design's preview on a purchase order shows the vendor, like the real purchase order PDF.
 */
class PurchaseOrderPreviewTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->vendor->name = 'Cascade Print & Paper';
        $this->vendor->save();
    }

    public function testTheDesignPreviewOfAPurchaseOrderShowsTheVendor()
    {
        $this->preview([
            'entity' => 'purchase_order',
            'entity_id' => $this->encodePrimaryKey($this->purchase_order->id),
            'body' => '',
        ])->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    public function testTheBlankPreviewShowsTheVendor()
    {
        $this->preview([])->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    public function testTheGeneralPreviewOfAPurchaseOrderShowsTheVendor()
    {
        $this->preview([
            'entity' => 'purchase_order',
            'entity_id' => $this->encodePrimaryKey($this->purchase_order->id),
        ], '/api/v1/preview')->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    public function testTheGeneralBlankPreviewOfAPurchaseOrderShowsTheVendor()
    {
        $this->preview(['entity' => 'purchase_order', 'entity_id' => '-1'], '/api/v1/preview')
            ->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    private function preview(array $data, string $url = '/api/v1/preview/purchase_order')
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson($url.'?html=true', [
            ...$data,
            'design' => ['design' => (array) Design::find(1)->design],
        ]);
    }
}
