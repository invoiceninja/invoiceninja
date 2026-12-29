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

namespace Tests\Feature\ClientPortal;

use App\Libraries\MultiDB;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * The client portal's sign-in page uses the company's brand colour, like the signed-in pages.
 */
class PortalSignInBrandColorTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private array $original_databases;

    protected function setUp(): void
    {
        parent::setUp();

        $this->original_databases = MultiDB::$dbs;
        $this->makeTestData();
        // Resolve the company through the connection holding its fixture transaction.
        MultiDB::$dbs = [config('database.default')];
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        MultiDB::$dbs = $this->original_databases;

        parent::tearDown();
    }

    public function testTheSignInButtonUsesTheCompanyBrandColor()
    {
        $settings = $this->company->settings;
        $settings->primary_color = '#0f7b5f';
        $this->company->settings = $settings;
        $this->company->save();

        $this->get(route('client.login', ['company_key' => $this->company->company_key]))
            ->assertOk()
            ->assertSee('--primary-color: #0f7b5f;', false)
            ->assertSee('id="loginBtn" class="button button-primary button-block bg-primary"', false);
    }
}
