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

use App\DataMapper\FeesAndLimits;
use App\Factory\ClientGatewayTokenFactory;
use App\Factory\CompanyGatewayFactory;
use App\Factory\CompanyUserFactory;
use App\Models\Account;
use App\Models\ClientGatewayToken;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\CompanyToken;
use App\Models\GatewayType;
use App\Models\User;
use App\Repositories\ClientGatewayTokenRepository;
use App\Utils\Traits\CompanyGatewayFeesAndLimitsSaver;
use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 *
 *  App\Models\CompanyGateway
 */
class CompanyGatewayApiTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;
    use CompanyGatewayFeesAndLimitsSaver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        Session::start();
        Model::reguard();
    }

    public function testCompanyGatewayIdsUpdateWhenAddingNewGateway()
    {
        $settings = $this->company->settings;
        $settings->company_gateway_ids = "Xe0Vjm5ybx,Xe00Aw9Lex,Xe0RpmK3Gb";
        $this->company->settings = $settings;
        $this->company->save();

        $this->assertEquals("Xe0Vjm5ybx,Xe00Aw9Lex,Xe0RpmK3Gb", $this->company->getSetting('company_gateway_ids'));

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $cg = $response->json();

        $cg_id = $cg['data']['id'];

        $this->assertNotNull($cg_id);

        $response->assertStatus(200);        

        $company = $this->company->fresh();

        $settings = $company->settings;

        $this->assertCount(4, explode(',', $company->getSetting('company_gateway_ids')));

        $this->assertStringContainsString($cg_id, $company->getSetting('company_gateway_ids'));

    }

    public function testGatewayListsAndCompanyIncludesConcealConfiguration(): void
    {
        $gateway = $this->createCompanyGateway();
        $gateway->setConfig(['apiKey' => 'private-list-key', 'testMode' => true]);
        $gateway->save();
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);

        $this->getJson('/api/v1/company_gateways/create')->assertOk()->assertJsonPath('data.config', '{}');
        $companyUrl = '/api/v1/companies/'.$this->company->hashed_id;
        foreach ([
            '/api/v1/company_gateways' => 'data',
            '/api/v1/company_gateways?include=gateway' => 'data',
            $companyUrl.'?include=company_gateways.gateway' => 'data.company_gateways',
        ] as $url => $path) {
            $response = $this->getJson($url)->assertOk();
            $row = collect($response->json($path))->firstWhere('id', $gateway->hashed_id);
            $this->assertNotNull($row, $url);
            $this->assertSame('{}', $row['config']);
            $this->assertTrue($row['test_mode']);
            $this->assertStringNotContainsString('private-list-key', $response->getContent());
        }
    }

    public function testBulkActions(): void
    {
        $gateway = $this->createCompanyGateway();
        $gateway->setConfig(['apiKey' => 'private-bulk-key']);
        $gateway->save();

        foreach (['archive', 'restore', 'delete'] as $action) {
            $response = $this->bulkCompanyGateways([$gateway], $action)->assertOk()
                ->assertJsonPath('data.0.id', $gateway->hashed_id)
                ->assertJsonPath('data.0.config', '{}');
            $this->assertStringNotContainsString('private-bulk-key', $response->getContent());
        }
    }

    public function testBulkRestoreRestoresGatewayTokensWithoutRestoringDeletedOrUnrelatedTokens(): void
    {
        $company_gateway = $this->createCompanyGateway();
        $other_company_gateway = $this->createCompanyGateway();

        $token_soft_deleted_with_gateway = $this->createClientGatewayToken($company_gateway);
        $explicitly_deleted_token = $this->createClientGatewayToken($company_gateway);
        $other_gateway_token = $this->createClientGatewayToken($other_company_gateway);

        app(ClientGatewayTokenRepository::class)->delete($explicitly_deleted_token);
        $other_gateway_token->delete();

        $this->bulkCompanyGateways([$company_gateway], 'delete')->assertStatus(200);

        $this->assertDatabaseHas('company_gateways', [
            'id' => $company_gateway->id,
            'is_deleted' => true,
        ]);
        $this->assertSoftDeleted('client_gateway_tokens', ['id' => $token_soft_deleted_with_gateway->id]);
        $this->assertDatabaseHas('client_gateway_tokens', [
            'id' => $token_soft_deleted_with_gateway->id,
            'is_deleted' => false,
        ]);

        $this->bulkCompanyGateways([$company_gateway], 'restore')->assertStatus(200);

        $this->assertNotSoftDeleted('company_gateways', ['id' => $company_gateway->id]);
        $this->assertDatabaseHas('company_gateways', [
            'id' => $company_gateway->id,
            'is_deleted' => false,
        ]);
        $this->assertNotSoftDeleted('client_gateway_tokens', ['id' => $token_soft_deleted_with_gateway->id]);
        $this->assertSoftDeleted('client_gateway_tokens', ['id' => $explicitly_deleted_token->id]);
        $this->assertDatabaseHas('client_gateway_tokens', [
            'id' => $explicitly_deleted_token->id,
            'is_deleted' => true,
        ]);
        $this->assertSoftDeleted('client_gateway_tokens', ['id' => $other_gateway_token->id]);
    }

    public function testBulkRestoreUsesOneSetBasedTokenUpdatePerGateway(): void
    {
        $company_gateways = [
            $this->createCompanyGateway(),
            $this->createCompanyGateway(),
            $this->createCompanyGateway(),
        ];

        for ($token_index = 0; $token_index < 12; $token_index++) {
            $this->createClientGatewayToken($company_gateways[0]);
        }

        for ($token_index = 0; $token_index < 7; $token_index++) {
            $this->createClientGatewayToken($company_gateways[1]);
        }

        $this->bulkCompanyGateways($company_gateways, 'archive')->assertStatus(200);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->bulkCompanyGateways($company_gateways, 'restore');
        $queries = DB::getQueryLog();

        DB::disableQueryLog();

        $response->assertStatus(200);

        $client_gateway_token_queries = collect($queries)
            ->pluck('query')
            ->filter(fn (string $query): bool => str_contains(strtolower($query), 'client_gateway_tokens'));

        $client_gateway_token_selects = $client_gateway_token_queries
            ->filter(fn (string $query): bool => str_starts_with(strtolower(ltrim($query)), 'select'));

        $client_gateway_token_updates = $client_gateway_token_queries
            ->filter(fn (string $query): bool => str_starts_with(strtolower(ltrim($query)), 'update'));

        $query_log = $client_gateway_token_queries->implode(PHP_EOL);

        $this->assertCount(0, $client_gateway_token_selects, $query_log);
        $this->assertCount(count($company_gateways), $client_gateway_token_updates, $query_log);

        foreach ($company_gateways as $company_gateway) {
            $this->assertNotSoftDeleted('company_gateways', ['id' => $company_gateway->id]);
        }

        $this->assertSame(19, ClientGatewayToken::query()
            ->whereIn('company_gateway_id', collect($company_gateways)->pluck('id'))
            ->count());
    }



    public function testCompanyGatewayEndPointsWithIncorrectFields()
    {
        $data = [
            'config' => 'random config',
            'gateway_key' => '',
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(302);
    }

    public function testCompanyGatewayEndPointsWithInvalidFields()
    {
        $data = [
            'config' => 'random config',
            'gateway_key' => '$#%^&*(',
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(302);
    }

    public function testGatewayDetailEndpointsReturnFullConfigurationAndDeleteConcealsIt(): void
    {
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
        $response = $this->postJson('/api/v1/company_gateways', [
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'config' => '{"apiKey":"original-key","testMode":true}',
        ])->assertOk();

        $url = '/api/v1/company_gateways/'.$response->json('data.id');
        $config = $response->json('data.config');
        $this->assertSame('original-key', json_decode($config, true, flags: JSON_THROW_ON_ERROR)['apiKey']);
        $this->getJson($url.'?include=gateway')->assertOk()->assertJsonPath('data.config', $config);
        $this->getJson($url.'/edit')->assertOk()->assertJsonPath('data.config', $config);

        $clone = $this->postJson($url.'/clone')->assertOk()->assertJsonPath('data.config', $config);
        $this->assertNotSame($response->json('data.id'), $clone->json('data.id'));

        $replacement = '{"apiKey":"replacement-key","testMode":false}';
        $this->putJson($url, ['config' => $replacement])->assertOk()->assertJsonPath('data.config', $replacement);
        $this->getJson($url)->assertOk()->assertJsonPath('data.config', $replacement);
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.config', '{}');
    }

    public function testUpdatingAGatewayWithAnEmptyOrOmittedConfigPreservesCredentials(): void
    {
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
        $gateway = $this->createCompanyGateway();
        $gateway->setConfig(['apiKey' => 'keep-this-key']);
        $gateway->save();
        $config = $gateway->getConfigTransformed();
        $url = '/api/v1/company_gateways/'.$gateway->hashed_id;

        foreach (['summary' => ['config' => '{}'], 'empty' => ['config' => ''], 'null' => ['config' => null], 'omitted' => []] as $label => $input) {
            $this->putJson($url, $input + ['gateway_key' => $gateway->gateway_key, 'label' => $label])
                ->assertOk()->assertJsonPath('data.config', $config);
            $saved = $gateway->fresh();
            $this->assertSame($label, $saved->label);
            $this->assertSame($config, $saved->getConfigTransformed());
        }
    }

    public function testGatewayActionsReturnMessagesWithoutCredentials(): void
    {
        // The custom driver can check its configuration without contacting a payment provider.
        $gateway = CompanyGatewayFactory::create($this->company->id, $this->user->id);
        $gateway->gateway_key = '54faab2ab6e3223dbe848b1686490baa';
        $gateway->setConfig(['name' => 'Custom', 'text' => 'private-action-value']);
        $gateway->save();
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
        Bus::fake();

        foreach (['test', 'import_customers'] as $action) {
            $response = $this->postJson("/api/v1/company_gateways/{$gateway->hashed_id}/{$action}")
                ->assertOk()->assertJsonStructure(['message']);
            $this->assertStringNotContainsString('private-action-value', $response->getContent());
        }
    }

    public function testCompanyGatewayEndPoints()
    {
        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $cg = $response->json();

        $cg_id = $cg['data']['id'];

        $this->assertNotNull($cg_id);

        $response->assertStatus(200);

        /* PUT */
        $data = [
            'config' => 'changed',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/company_gateways/'.$cg_id, $data);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->delete("/api/v1/company_gateways/{$cg_id}", $data);

        $response->assertStatus(200);
    }

    public function testCompanyGatewayFeesAndLimitsSuccess()
    {
        $fee = new FeesAndLimits();

        $fee = (array) $fee;

        $fee_and_limit['1'] = ['min_limit' => 1];
        $fee_and_limit['2'] = ['min_limit' => 1];
        $fee_and_limit['3'] = ['min_limit' => 1];
        $fee_and_limit['4'] = ['min_limit' => 1];
        $fee_and_limit['5'] = ['min_limit' => 1];

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_and_limit,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $cg = $response->json();

        $cg_id = $cg['data']['id'];

        $this->assertNotNull($cg_id);

        $cg_fee = $cg['data']['fees_and_limits'];

        $this->assertNotNull($cg_fee);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/company_gateways/'.$this->encodePrimaryKey($cg['data']['id']));

        $cg = $response->json();

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/company_gateways');

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/company_gateways?filter=x');

        $response->assertStatus(200);
    }

    public function testCompanyGatewayFeesAndLimitsFails()
    {
        $fee_and_limit['bank_transfer'] = new FeesAndLimits();

        $fee_and_limit['bank_transfer']->adjust_fee_percent = 10;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_and_limit,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);
    }

    public function testCompanyGatewayArrayBuilder()
    {
        $arr = [
            'min_limit' => 1,
            'max_limit' => 2,
        ];

        $fal = (array) new FeesAndLimits();

        $new_arr = array_replace($fal, $arr);

        $this->assertEquals($arr['min_limit'], $new_arr['min_limit']);
        $this->assertTrue(array_key_exists('fee_amount', $new_arr));
    }

    public function testFeesAndLimitsFeeAmountCalcuation()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 10;
        // $fee->fee_percent = 2;
        // $fee->fee_tax_name1 = 'GST';
        // $fee->fee_tax_rate1 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(10, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD));
    }

    public function testFeesAndLimitsFeePercentCalcuation()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        //$fee->fee_amount = 10;
        $fee->fee_percent = 2;
        // $fee->fee_tax_name1 = 'GST';
        // $fee->fee_tax_rate1 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(0.2, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD));
    }

    public function testFeesAndLimitsFeePercentAndAmountCalcuation()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 10;
        $fee->fee_percent = 2;
        // $fee->fee_tax_name1 = 'GST';
        // $fee->fee_tax_rate1 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(10.2, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD));
    }

    public function testFeesAndLimitsFeePercentAndAmountCalcuationOneHundredPercent()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 0;
        $fee->fee_percent = 100;
        $fee->adjust_fee_percent = false;
        // $fee->fee_tax_name1 = 'GST';
        // $fee->fee_tax_rate1 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(10, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD));
    }

    public function testFeesAndLimitsFeePercentAndAmountCalcuationOneHundredPercentVariationOne()
    {
        $fee = new FeesAndLimits();
        $fee->fee_amount = 0;
        $fee->fee_percent = 10;

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(1, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD));
    }

    public function testFeesAndLimitsFeePercentAndAmountAndTaxCalcuation()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 10;
        // $fee->fee_percent = 2;
        $fee->fee_tax_name1 = 'GST';
        $fee->fee_tax_rate1 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(11, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD, true));
    }

    public function testFeesAndLimitsFeePercentAndAmountAndTaxCalcuationInclusiveTaxes()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 10;
        // $fee->fee_percent = 2;
        $fee->fee_tax_name1 = 'GST';
        $fee->fee_tax_rate1 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(10, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD));
    }

    public function testFeesAndLimitsFeePercentAndAmountAndDoubleTaxCalcuation()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 10;
        // $fee->fee_percent = 2;
        $fee->fee_tax_name1 = 'GST';
        $fee->fee_tax_rate1 = '10.0';
        $fee->fee_tax_name2 = 'GST';
        $fee->fee_tax_rate2 = '10.0';

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(12, $company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD, true));
    }

    public function testCrossCompanyShowCompanyGatewayDenied()
    {
        // Create a company gateway in the first company
        $cg = CompanyGatewayFactory::create($this->company->id, $this->user->id);
        $cg->gateway_key = 'd14dd26a37cecc30fdd65700bfb55b23';
        $cg->save();

        // Create a completely separate account/company/user/token
        $account = Account::factory()->create([
            'hosted_client_count' => 1000,
            'hosted_company_count' => 1000,
        ]);

        $account->num_users = 3;
        $account->save();

        $company = Company::factory()->create([
            'account_id' => $account->id,
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'confirmation_code' => '123',
            'email' => uniqid('testuser') . '@gmail.com',
        ]);

        $cu = CompanyUserFactory::create($user->id, $company->id, $account->id);
        $cu->is_owner = true;
        $cu->is_admin = true;
        $cu->save();

        $other_token = \Illuminate\Support\Str::random(64);

        $company_token = new CompanyToken();
        $company_token->user_id = $user->id;
        $company_token->company_id = $company->id;
        $company_token->account_id = $account->id;
        $company_token->name = 'test token';
        $company_token->token = $other_token;
        $company_token->is_system = true;
        $company_token->save();

        // Attempt to view the first company's gateway using the other company's token
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $other_token,
        ])->get('/api/v1/company_gateways/' . $this->encodePrimaryKey($cg->id));

        $response->assertStatus(403);
    }

    public function testFeesAndLimitsFeePercentAndAmountAndDoubleTaxCalcuationWithFeeCap()
    {
        //{"1":{"min_limit":1,"max_limit":1000000,"fee_amount":10,"fee_percent":2,"fee_tax_name1":"","fee_tax_name2":"","fee_tax_name3":"","fee_tax_rate1":0,"fee_tax_rate2":0,"fee_tax_rate3":0,"fee_cap":10,"adjust_fee_percent":true}}
        $fee = new FeesAndLimits();
        $fee->fee_amount = 10;
        // $fee->fee_percent = 2;
        $fee->fee_tax_name1 = 'GST';
        $fee->fee_tax_rate1 = '10.0';
        $fee->fee_tax_name2 = 'GST';
        $fee->fee_tax_rate2 = '10.0';
        $fee->fee_cap = 1;

        $fee_arr[1] = (array) $fee;

        $data = [
            'config' => 'random config',
            'gateway_key' => '3b6621f970ab18887c4f6dca78d3f8bb',
            'fees_and_limits' => $fee_arr,
        ];

        /* POST */
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/company_gateways', $data);

        $response->assertStatus(200);

        $arr = $response->json();
        $id = $this->decodePrimaryKey($arr['data']['id']);

        $company_gateway = CompanyGateway::find($id);

        $this->assertEquals(1.2, round($company_gateway->calcGatewayFee(10, GatewayType::CREDIT_CARD, true), 1));
    }

    private function createCompanyGateway(): CompanyGateway
    {
        $company_gateway = CompanyGatewayFactory::create($this->company->id, $this->user->id);
        $company_gateway->gateway_key = 'd14dd26a37cecc30fdd65700bfb55b23';
        $company_gateway->save();

        return $company_gateway;
    }

    private function createClientGatewayToken(CompanyGateway $company_gateway): ClientGatewayToken
    {
        $client_gateway_token = ClientGatewayTokenFactory::create($this->company->id);
        $client_gateway_token->client_id = $this->client->id;
        $client_gateway_token->company_gateway_id = $company_gateway->id;
        $client_gateway_token->gateway_type_id = GatewayType::CREDIT_CARD;
        $client_gateway_token->token = $this->faker->uuid();
        $client_gateway_token->save();

        return $client_gateway_token;
    }

    /**
     * @param array<int, CompanyGateway> $company_gateways
     */
    private function bulkCompanyGateways(array $company_gateways, string $action): TestResponse
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/company_gateways/bulk', [
            'action' => $action,
            'ids' => collect($company_gateways)->map->hashed_id->all(),
        ]);
    }
}
