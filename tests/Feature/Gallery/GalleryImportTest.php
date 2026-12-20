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
use App\Services\Gallery\GalleryClient;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Adding templates from the gallery by ID: the server fetches from the gallery only, creates
 * ordinary designs and keeps no gallery data.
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

    private const INVOICE = [
        'design' => ['includes' => '<style>body{margin:0}</style>', 'header' => '<div id="header"></div>', 'body' => '<div id="body"></div>', 'footer' => '<div id="footer"></div>'],
    ];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var array<string, mixed> each set's items, as the gallery sends them */
    private array $sets = [];

    /** @var list<array<string, mixed>> */
    private array $counted = [];

    /** @var list<string> */
    private array $requested = [];

    private bool $down = false;

    /** @var array<string, mixed>|null what GET items answers instead, when set */
    private ?array $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->withoutMiddleware(ThrottleRequests::class);

        config(['ninja.gallery.url' => self::GALLERY, 'ninja.gallery.enabled' => true, 'ninja.app_version' => '5.15.0']);

        $this->items = [
            $this->item('ts2', 'template', 'Color statement', self::STATEMENT),
            $this->item('ledger', 'design', 'Ledger', self::INVOICE),
            $this->item('em4', 'email_style', 'Calm', ['email_style_custom' => '<html><body>$body</body></html>']),
            $this->item('new1', 'template', 'Future statement', self::STATEMENT, ['min_version' => '9.0.0']),
        ];

        $this->sets = ['s-nordic' => [['id' => 'ledger'], ['id' => 'em4'], ['id' => 'ts2']]];

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->requested[] = $request->url();

            if ($this->down) {
                return Http::response('', 500);
            }
            $path = substr($request->url(), strlen(self::GALLERY . '/api/v1/'));

            if ($request->method() === 'POST' && $path === 'imports') {
                $this->counted[] = $request->data();

                return Http::response(null, 204);
            }

            if (preg_match('#^sets/(.+)$#', $path, $set) === 1 && array_key_exists($set[1], $this->sets)) {
                return Http::response(['id' => $set[1], 'name' => 'A set', 'items' => $this->sets[$set[1]]]);
            }

            if (str_starts_with($path, 'items?') && $this->answer !== null) {
                return Http::response($this->answer);
            }

            if (str_starts_with($path, 'items?')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $ids = explode(',', $query['ids']);
                $found = array_values(array_filter($this->items, fn ($item) => in_array($item['id'], $ids, true)));
                $withdrawn = in_array('old1', $ids, true) ? [['id' => 'old1', 'withdrawn_reason' => 'Replaced by Ledger.']] : [];

                return Http::response(['items' => $found, 'missing' => array_values(array_diff($ids, array_column($found, 'id'), ['old1'])), 'withdrawn' => $withdrawn]);
            }

            return Http::response(['error' => ['code' => 'not_found']], 404);
        });
    }

    public function testAddingATemplateCreatesADesign()
    {
        $result = $this->import('ts2')->assertOk()->json('data.0');

        $this->assertSame('added', $result['status']);
        $design = Design::find($this->decodePrimaryKey($result['design_id']));
        $this->assertSame($this->company->id, $design->company_id);
        $this->assertSame('Color statement', $design->name);
        $this->assertTrue((bool) $design->is_template);
        $this->assertSame('client', $design->entities);
        $this->assertSame(self::STATEMENT['design']['body'], $design->design->body);
        $this->assertSame([['items' => [['id' => 'ts2', 'version' => 3]]]], $this->counted);
    }

    public function testAddingAnInvoiceDesignCreatesADesign()
    {
        $result = $this->import('LEDGER')->assertOk()->json('data.0');

        $design = Design::find($this->decodePrimaryKey($result['design_id']));
        $this->assertFalse((bool) $design->is_template);
        $this->assertSame('', $design->entities);
        $this->assertSame(self::INVOICE['design']['includes'], $design->design->includes);
    }

    public function testAVisualDesignKeepsItsBlocksAndSettings()
    {
        $empty = ['includes' => '', 'header' => '', 'body' => '', 'footer' => ''];
        $visual = ['blocks' => [['id' => 'a', 'type' => 'text', 'properties' => ['content' => 'Thank you']]], 'documentSettings' => ['pageSize' => 'a4', 'pageMarginTop' => '14mm'], 'customCss' => 'p { color: red }'];
        $this->items[] = $this->item('vis1', 'design', 'Visual', ['design' => $empty, ...$visual]);
        $this->items[] = $this->item('emp1', 'design', 'Html', [...self::INVOICE, 'blocks' => [], 'customCss' => 'p { color: red }']);

        $design = Design::find($this->decodePrimaryKey($this->import('vis1')->assertOk()->json('data.0.design_id')));
        $this->assertEquals([...$empty, ...$visual], json_decode(json_encode($design->design), true));

        // An empty blocks would hide the HTML.
        $html = Design::find($this->decodePrimaryKey($this->import('emp1')->assertOk()->json('data.0.design_id')));
        $this->assertEquals(self::INVOICE['design'], json_decode(json_encode($html->design), true));
    }

    public function testABlankOrBrokenDesignIsNeverSaved()
    {
        $this->items[] = $this->item('blank', 'design', 'Blank', ['design' => ['includes' => '', 'header' => '', 'body' => ' ', 'footer' => '']]);
        $this->items[] = $this->item('nohtml', 'template', 'No HTML', ['entities' => 'client']);
        $this->items[] = $this->item('nobody', 'design', 'No body', ['design' => ['includes' => '<style></style>', 'header' => '', 'footer' => '']]);
        $this->items[] = $this->item('array', 'design', 'Array', ['design' => [...self::INVOICE['design'], 'body' => ['<div></div>']]]);
        $this->items[] = $this->item('noblocks', 'design', 'No blocks', ['design' => ['includes' => '', 'header' => '', 'body' => '', 'footer' => ''], 'blocks' => 'text']);
        $this->sets['s-mixed'] = [['id' => 'ledger'], ['id' => 'blank']];

        foreach (['blank', 'nohtml', 'nobody', 'array', 'noblocks', 's-mixed'] as $id) {
            $this->import($id)->assertStatus(502)->assertJson(['code' => 'gallery_unreachable']);
        }

        // Nothing from the set is saved either, though Ledger is fine.
        $this->assertSame(0, Design::where('company_id', $this->company->id)->whereIn('name', ['Blank', 'No HTML', 'No body', 'Array', 'No blocks', 'Ledger'])->count());
        $this->assertSame([], $this->counted);
    }

    public function testAddingTwiceKeepsBothWithDistinctNames()
    {
        $this->import('ts2')->assertOk();
        $second = $this->import('ts2')->assertOk()->json('data.0');

        $this->assertSame('Color statement 2', $second['name']);
    }

    public function testASetAddsItsDesignsAndPointsEmailStylesToTheirCode()
    {
        $results = collect($this->import('s-nordic')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('added', $results['ledger']['status']);
        $this->assertSame('added', $results['ts2']['status']);
        $this->assertSame('skipped', $results['em4']['status']);
        $this->assertSame('not_a_design', $results['em4']['code']);
        $this->assertSame(2, Design::where('company_id', $this->company->id)->whereIn('name', ['Ledger', 'Color statement'])->count());
    }

    public function testASetLargerThanTheGalleryTakesAsksForItsFirstFifty()
    {
        $this->sets['s-big'] = array_map(fn (int $n) => ['id' => "big{$n}"], range(1, 60));

        $this->import('s-big');

        parse_str((string) parse_url(collect($this->requested)->last(), PHP_URL_QUERY), $query);
        $this->assertSame(array_map(fn (int $n) => "big{$n}", range(1, GalleryClient::MAX_IDS)), explode(',', $query['ids']));
    }

    public function testAnEmailStyleOnItsOwnIsNotADesign()
    {
        $this->import('em4')->assertStatus(422)->assertJson(['code' => 'not_a_design']);
    }

    public function testUnknownWithdrawnAndTooNewItemsAreRefused()
    {
        $this->import('zz9')->assertNotFound()->assertJson(['code' => 'not_found']);
        $this->import('old1')->assertStatus(410)->assertJson(['code' => 'withdrawn', 'message' => 'Replaced by Ledger.']);
        $this->import('new1')->assertStatus(422)->assertJson(['code' => 'requires_newer_version']);
        $this->assertSame([], $this->counted);
    }

    public function testAnythingThatIsntAnIdNeverReachesTheGallery()
    {
        foreach (['../../etc', 'https://evil.example/x', 'a b', 's-../x'] as $id) {
            $this->import($id)->assertNotFound();
        }

        $this->assertSame([], $this->requested);
    }

    public function testAnUnreachableGalleryIsSaidPlainly()
    {
        $this->down = true;

        $this->import('ts2')->assertStatus(502)->assertJson(['code' => 'gallery_unreachable']);
    }

    public function testAnUnexpectedAnswerFromTheGalleryIsSaidPlainly()
    {
        $this->items[] = ['id' => 'bad1', 'version' => 1, 'kind' => 'design', 'name' => 'No content'];
        $this->sets['s-broken'] = [['name' => 'No ID']];

        $this->import('bad1')->assertStatus(502)->assertJson(['code' => 'gallery_unreachable']);
        $this->import('s-broken')->assertStatus(502)->assertJson(['code' => 'gallery_unreachable']);

        $answers = [
            [],
            ['items' => 'ts2', 'missing' => [], 'withdrawn' => []],
            ['items' => ['ts2'], 'missing' => [], 'withdrawn' => []],
            ['items' => [], 'missing' => [['id' => 'ts2']], 'withdrawn' => []],
        ];

        foreach ($answers as $answer) {
            $this->answer = $answer;

            $this->import('ts2')->assertStatus(502)->assertJson(['code' => 'gallery_unreachable']);
        }

        $this->assertSame([], $this->counted);
    }

    public function testItCanBeTurnedOff()
    {
        config(['ninja.gallery.enabled' => false]);

        $this->import('ts2')->assertStatus(503)->assertJson(['code' => 'disabled']);
        $this->assertSame([], $this->requested);
    }

    public function testOnlyAdminsCanAdd()
    {
        $this->user->company_users()->update(['is_admin' => false, 'is_owner' => false]);

        $this->import('ts2')->assertUnauthorized(); // the server's answer to any failed authorization
    }

    private function import(string $id)
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/gallery/import', ['id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function item(string $id, string $kind, string $name, array $content, array $extra = []): array
    {
        return [
            'id' => $id,
            'version' => 3,
            'kind' => $kind,
            'name' => $name,
            'creator' => ['name' => 'Invoice Ninja', 'official' => true],
            'min_version' => '5.14.0',
            'status' => 'published',
            'content' => $content,
            ...$extra,
        ];
    }
}
