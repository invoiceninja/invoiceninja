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

namespace Tests\Feature\Gallery;

use App\Models\Design;
use App\Models\GalleryImport;
use App\Models\GroupSetting;
use App\Models\Invoice;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvoiceNinja\GalleryRules\ContentHash;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Adding templates from the gallery (docs/server-gallery-api.md): the server fetches only from
 * the gallery, checks the rules again, creates the copy, applies "Use it for" at a level with
 * a backup, and can undo it.
 */
class GalleryImportTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;
    use MockAccountData;

    private const GALLERY = 'https://gallery.test';

    private const STATEMENT = [
        'design' => ['includes' => '<style>table{width:100%}</style>', 'header' => '', 'body' => '<ninja><table>{% for invoice in invoices %}<tr><td>{{ invoice.number }}</td></tr>{% endfor %}</table></ninja>', 'footer' => ''],
        'entities' => 'client',
    ];

    private const EMAIL = ['email_style_custom' => '<html><body><div class="wrap">$body</div></body></html>'];

    private const PORTAL = ['portal_custom_css' => ':root{--portal-primary:#1863dc}'];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<array<string, mixed>> */
    private array $counted = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->withoutMiddleware(ThrottleRequests::class);

        config(['ninja.gallery.url' => self::GALLERY, 'ninja.gallery.enabled' => true, 'ninja.app_version' => '5.15.0']);
        Cache::forget('gallery:reachable');

        $this->items = [
            $this->item('ts2', 'template', 'Color statement', ['statement'], self::STATEMENT),
            $this->item('em4', 'email_style', 'Calm', ['email'], self::EMAIL),
            $this->item('pt1', 'portal_style', 'Airy', ['portal'], self::PORTAL),
            $this->item('new1', 'template', 'Future statement', ['statement'], self::STATEMENT, ['min_version' => '9.0.0']),
            $this->item('bad1', 'template', 'Remote statement', ['statement'], ['design' => ['includes' => '', 'header' => '', 'body' => '<img src="https://evil.example/x.png">', 'footer' => ''], 'entities' => 'client']),
        ];

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = substr($request->url(), strlen(self::GALLERY . '/api/v1/'));

            if ($request->method() === 'POST' && $path === 'imports') {
                $this->counted[] = $request->data();

                return Http::response(null, 204);
            }

            if ($path === 'categories') {
                return Http::response(['categories' => []]);
            }

            if (str_starts_with($path, 'items?')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                $ids = explode(',', $query['ids']);
                $found = array_values(array_filter($this->items, fn ($item) => in_array($item['id'], $ids, true)));

                return Http::response(['items' => $found, 'missing' => array_values(array_diff($ids, array_column($found, 'id'))), 'withdrawn' => []]);
            }

            if (preg_match('#^items/([a-z0-9]+)(?:/versions/(\d+))?$#', $path, $match)) {
                foreach ($this->items as $item) {
                    if ($item['id'] === $match[1] && (! isset($match[2]) || (int) $match[2] === $item['version'])) {
                        return $item['status'] === 'withdrawn'
                            ? Http::response(['error' => ['code' => 'withdrawn', 'message' => 'Withdrawn.', 'item' => $item]], 410)
                            : Http::response($item);
                    }
                }

                return Http::response(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404);
            }

            return Http::response(['error' => ['code' => 'not_found']], 404);
        });
    }

    public function testStatusTellsTheAppsTheGalleryIsHere()
    {
        $this->api('get', '/api/v1/gallery/status')
            ->assertOk()
            ->assertJson(['enabled' => true, 'gallery_url' => self::GALLERY, 'server_version' => '5.15.0', 'reachable' => true]);
    }

    public function testItemsDescribeWhatAddingWouldDoHere()
    {
        $response = $this->api('get', '/api/v1/gallery/items?ids=ts2,new1,zz9')->assertOk();

        $ts2 = collect($response->json('data'))->firstWhere('item.id', 'ts2');
        $this->assertArrayNotHasKey('content', $ts2['item']);
        $this->assertTrue($ts2['compatible']);
        $this->assertSame(['ok' => true, 'reason' => null], $ts2['allowed']);
        $this->assertSame('statement', $ts2['use_for'][0]['target']);
        $this->assertSame('statement_design_id', $ts2['use_for'][0]['setting']);
        $this->assertTrue($ts2['use_for'][0]['checked']);

        $new1 = collect($response->json('data'))->firstWhere('item.id', 'new1');
        $this->assertFalse($new1['compatible']);
        $this->assertSame('9.0.0', $new1['requires']);
        $this->assertSame('requires_newer_version', $new1['allowed']['reason']);

        $this->assertSame(['zz9'], $response->json('missing'));
    }

    public function testAddingAStatementCreatesACopyAndUsesItForStatements()
    {
        $response = $this->import(['ids' => ['ts2'], 'use_for' => ['ts2' => ['statement']]])->assertOk();

        $result = $response->json('data.0');
        $this->assertSame('added', $result['status']);
        $this->assertSame(['statement_design_id'], $result['applied']);

        $design = Design::find($this->decodePrimaryKey($result['design_id']));
        $this->assertSame('Color statement (Invoice Ninja)', $design->name);
        $this->assertTrue((bool) $design->is_template);
        $this->assertSame('client', $design->entities);
        $this->assertSame(self::STATEMENT['design']['body'], $design->design->body);
        $this->assertSame($design->hashed_id, $this->company->fresh()->settings->statement_design_id);

        $import = GalleryImport::where('company_id', $this->company->id)->sole();
        $this->assertSame('gallery', $import->source);
        $this->assertSame(3, $import->version);
        $this->assertSame(ContentHash::of(self::STATEMENT), $import->content_hash);

        // Counted once on the gallery, with nothing about the company.
        $this->assertSame([['items' => [['id' => 'ts2', 'version' => 3]]]], $this->counted);

        // A second copy gets a number, and isn't counted again today.
        $second = $this->import(['ids' => ['ts2']])->json('data.0');
        $this->assertSame('Color statement (Invoice Ninja) 2', Design::find($this->decodePrimaryKey($second['design_id']))->name);
        $this->assertCount(1, $this->counted);
    }

    public function testAddingForOneClientChangesOnlyThatClientAndUndoPutsItBack()
    {
        $company_statement = $this->company->settings->statement_design_id;

        $result = $this->import([
            'ids' => ['ts2'],
            'use_for' => ['ts2' => ['statement']],
            'level' => 'client:' . $this->client->hashed_id,
        ])->json('data.0');

        $this->assertSame($result['design_id'], $this->client->fresh()->settings->statement_design_id);
        $this->assertSame($company_statement, $this->company->fresh()->settings->statement_design_id);

        $this->api('post', "/api/v1/gallery/imports/{$result['import_id']}/undo")->assertOk()->assertJson(['undone' => true, 'kept' => []]);

        $this->assertObjectNotHasProperty('statement_design_id', $this->client->fresh()->settings);
        $this->assertTrue(Design::withTrashed()->find($this->decodePrimaryKey($result['design_id']))->trashed());
        $this->assertSame('undone', GalleryImport::where('company_id', $this->company->id)->sole()->status);
    }

    public function testAddingForAGroupShowsTheClientsThatKeepTheirOwn()
    {
        $group = new GroupSetting();
        $group->company_id = $this->company->id;
        $group->user_id = $this->user->id;
        $group->name = 'Retail';
        $group->settings = (object) ['entity' => \App\Models\Client::class];
        $group->save();
        $this->client->group_settings_id = $group->id;
        $settings = $this->client->settings;
        $settings->statement_design_id = 'Wpmbk5ezJn';
        $this->client->settings = $settings;
        $this->client->save();

        $use_for = $this->api('get', '/api/v1/gallery/items?ids=ts2&level=group:' . $group->hashed_id)->assertOk()->json('data.0.use_for.0');

        $this->assertSame('company', $use_for['inherited_from']);
        $this->assertSame(1, $use_for['overridden_below']);
    }

    public function testUndoIsRefusedOnceTheCopyIsOnADocument()
    {
        $result = $this->import(['ids' => ['ts2']])->json('data.0');

        Invoice::where('id', $this->invoice->id)->update(['design_id' => $this->decodePrimaryKey($result['design_id'])]);

        $this->api('post', "/api/v1/gallery/imports/{$result['import_id']}/undo")->assertStatus(409)->assertJson(['code' => 'cannot_undo']);
    }

    public function testUndoLeavesASettingChangedSinceAlone()
    {
        $result = $this->import(['ids' => ['ts2'], 'use_for' => ['ts2' => ['statement']]])->json('data.0');

        $settings = $this->company->fresh()->settings;
        $settings->statement_design_id = 'Wpmbk5ezJn';
        $this->company->settings = $settings;
        $this->company->save();

        $this->api('post', "/api/v1/gallery/imports/{$result['import_id']}/undo")->assertOk()->assertJson(['kept' => ['statement_design_id']]);
        $this->assertSame('Wpmbk5ezJn', $this->company->fresh()->settings->statement_design_id);
    }

    public function testAnEmailStyleIsUsedRightAwayAndCanBeRestored()
    {
        $settings = $this->company->settings;
        $settings->email_style = 'light';
        $this->company->settings = $settings;
        $this->company->save();

        $result = $this->import(['ids' => ['em4']])->json('data.0');

        $company = $this->company->fresh();
        $this->assertNull($result['design_id']);
        $this->assertSame('custom', $company->settings->email_style);
        $this->assertSame(self::EMAIL['email_style_custom'], $company->settings->email_style_custom);

        $this->api('post', "/api/v1/gallery/imports/{$result['import_id']}/restore")->assertOk()->assertJson(['restored' => ['email_style' => 'light']]);
        $this->assertSame('light', $this->company->fresh()->settings->email_style);
    }

    public function testTheRulesRunAgainHereAndNothingIsCreated()
    {
        $designs = Design::count();

        $result = $this->import(['ids' => ['bad1'], 'use_for' => ['bad1' => ['statement']]])->json('data.0');

        $this->assertSame('failed', $result['status']);
        $this->assertSame('invalid_content', $result['code']);
        $this->assertSame($designs, Design::count());
        $this->assertSame(0, GalleryImport::where('company_id', $this->company->id)->count());
    }

    public function testItemsThatCantBeAddedSayWhy()
    {
        $this->items[0]['status'] = 'withdrawn';
        $this->items[0]['withdrawn_reason'] = 'Withdrawn for security reasons.';

        $results = collect($this->import(['ids' => ['ts2', 'new1', 'zz9']])->json('data'))->keyBy('id');

        $this->assertSame('withdrawn', $results['ts2']['code']);
        $this->assertSame('Withdrawn for security reasons.', $results['ts2']['withdrawn_reason']);
        $this->assertSame('requires_newer_version', $results['new1']['code']);
        $this->assertSame('not_found', $results['zz9']['code']);
    }

    public function testUseForIsLimitedToWhatTheItemWasCheckedFor()
    {
        $result = $this->import(['ids' => ['ts2'], 'use_for' => ['ts2' => ['invoice']]])->json('data.0');

        $this->assertSame('invalid_use_for', $result['code']);
    }

    public function testPortalStylesAreSelfHostedOnlyForNow()
    {
        config(['ninja.environment' => 'hosted']);

        $this->assertSame('self_hosted_only', $this->import(['ids' => ['pt1']])->json('data.0.code'));
    }

    public function testAPortalStyleForOneClientNeedsTheSignInAcknowledgement()
    {
        config(['ninja.environment' => 'selfhost']);
        $level = 'client:' . $this->client->hashed_id;

        $this->assertSame('acknowledgement_required', $this->import(['ids' => ['pt1'], 'level' => $level])->json('data.0.code'));

        $result = $this->import(['ids' => ['pt1'], 'level' => $level, 'acknowledged' => ['portal_signin_keeps_company_look']])->json('data.0');
        $this->assertSame('added', $result['status']);
        $this->assertSame(self::PORTAL['portal_custom_css'], $this->client->fresh()->settings->portal_custom_css);
    }

    public function testAVerifiedEnvelopeIsTrackedAndATamperedOneIsPasted()
    {
        $envelope = ['gallery' => ['id' => 'ts2', 'version' => 3, 'hash' => ContentHash::of(self::STATEMENT)], 'kind' => 'template', 'content' => self::STATEMENT];

        $first = $this->import(['data' => $envelope]);
        $this->assertSame('gallery', $first->json('data.0.source'), (string) $first->getContent());

        $envelope['content']['design']['body'] = '<ninja>{{ invoices|length }} invoices</ninja>';
        $result = $this->import(['data' => $envelope])->json('data.0');

        $this->assertSame('added', $result['status']);
        $this->assertSame('pasted', $result['source']);
        $this->assertCount(1, $this->counted); // pasted items are never counted
    }

    public function testPastedContentFromAnywhereFollowsTheSameRules()
    {
        $this->assertSame('invalid_content', $this->import(['data' => '<style>@import url(https://evil.example/x.css)</style>$body', 'kind' => 'email_style'])->json('data.0.code'));

        $exported = ['name' => 'My invoice', 'design' => ['includes' => '', 'header' => '', 'body' => '<div>$client.name</div>', 'footer' => ''], 'is_template' => false];
        $result = $this->import(['data' => $exported, 'use_for' => ['invoice']])->json('data.0');

        $this->assertSame('added', $result['status']);
        $this->assertSame($result['design_id'], $this->company->fresh()->settings->invoice_design_id);
    }

    public function testOnlyAdminsCanAdd()
    {
        $this->user->company_users()->update(['is_admin' => false, 'is_owner' => false]);

        $this->import(['ids' => ['ts2']])->assertUnauthorized(); // the server's answer to any failed authorization
    }

    public function testTheAddedTabListsWhatThisCompanyAdded()
    {
        $this->import(['ids' => ['ts2']]);

        $added = $this->api('get', '/api/v1/gallery/imports')->assertOk()->json('data.0');

        $this->assertSame('ts2', $added['id']);
        $this->assertSame('Color statement (Invoice Ninja)', $added['design_name']);
        $this->assertFalse($added['content_changed']);
        $this->assertTrue($added['can_undo']);
    }

    public function testAnAdminCanRemoveTheProtection()
    {
        $result = $this->import(['ids' => ['ts2']])->json('data.0');

        $this->api('post', "/api/v1/gallery/imports/{$result['import_id']}/remove-protection")->assertOk();

        $this->assertFalse(GalleryImport::protects(Design::find($this->decodePrimaryKey($result['design_id']))));
    }

    public function testATurnedOffGalleryRefuses()
    {
        config(['ninja.gallery.enabled' => false]);

        $this->import(['ids' => ['ts2']])->assertStatus(503)->assertJson(['code' => 'disabled']);
    }

    public function testAPreviewRendersWithoutSavingAnything()
    {
        $designs = Design::count();

        $html = $this->api('post', '/api/v1/gallery/preview?html=true', ['id' => 'ts2'])->assertOk()->getContent();
        $this->assertStringContainsString('<table', $html);

        $this->api('post', '/api/v1/gallery/preview', ['id' => 'ts2'])->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $design = ['name' => 'Mine', 'design' => ['includes' => '', 'header' => '', 'body' => '<div class="mine">$client.name</div>', 'footer' => '']];
        $this->assertStringContainsString('class="mine"', $this->api('post', '/api/v1/gallery/preview?html=true', ['data' => $design])->assertOk()->getContent());

        $this->assertSame($designs, Design::count());
        $this->assertSame(0, GalleryImport::where('company_id', $this->company->id)->count());
    }

    public function testAnEmailStylePreviewIsTheStyledEmail()
    {
        $html = $this->api('post', '/api/v1/gallery/preview', ['id' => 'em4'])->assertOk()->json('html');

        $this->assertStringContainsString('<div class="wrap">', $html);
        $this->assertStringNotContainsString('$body', $html);
    }

    public function testAPreviewFollowsTheRulesToo()
    {
        $this->api('post', '/api/v1/gallery/preview', ['id' => 'bad1'])->assertStatus(422)->assertJson(['code' => 'invalid_content']);
        $this->api('post', '/api/v1/gallery/preview', ['id' => 'pt1'])->assertOk()->assertJson(['url' => null]);
    }

    private function import(array $data)
    {
        return $this->api('post', '/api/v1/gallery/import', $data);
    }

    private function api(string $method, string $url, array $data = [])
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->{$method . 'Json'}($url, $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $id, string $kind, string $name, array $works_for, array $content, array $extra = []): array
    {
        return [
            'id' => $id,
            'version' => 3,
            'kind' => $kind,
            'name' => $name,
            'creator' => ['name' => 'Invoice Ninja', 'official' => true],
            'works_for' => $works_for,
            'adapts_to' => ['language' => false],
            'min_version' => '5.14.0',
            'status' => 'published',
            'withdrawn_reason' => null,
            'content_hash' => ContentHash::of($content),
            'content' => $content,
            ...$extra,
        ];
    }
}
