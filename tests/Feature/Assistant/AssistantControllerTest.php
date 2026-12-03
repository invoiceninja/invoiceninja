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

namespace Tests\Feature\Assistant;

use App\Models\AssistantWrite;
use App\Models\CompanyUser;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantTools;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * App\Http\Controllers\AssistantController
 */
class AssistantControllerTest extends TestCase
{
    use MakesHash;
    use MockAccountData;
    use DatabaseTransactions;

    private FakeAnthropicClient $upstream;

    private const STREAM = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":1000,\"cache_read_input_tokens\":4000,\"output_tokens\":1}}}\n\n"
        ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"mark_invoices_paid\",\"input\":{}}}\n\n"
        ."event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"tool_use\"},\"usage\":{\"output_tokens\":200}}\n\n"
        ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        DB::table('assistant_settings')->delete();
        Cache::forget('assistant:switches');

        // Hosted, past the beta, on a verified Pro account.
        config([
            'ninja.environment' => 'hosted',
            'mcp.enabled' => true,
            'assistant.api_key' => 'test-key',
            'assistant.offer_writes' => true,
        ]);
        AssistantGate::saveSwitches(['beta' => false]);

        $this->account->account_sms_verified = true;
        $this->account->is_flagged = false;
        $this->account->save();

        $settings = $this->company->settings;
        $settings->enable_ai_assistant = true;
        $this->company->settings = $settings;
        $this->company->save();
    }

    protected function tearDown(): void
    {
        DB::table('assistant_settings')->delete();
        Cache::forget('assistant:switches');

        parent::tearDown();
    }

    private function companyUser(): CompanyUser
    {
        return CompanyUser::query()
            ->where('user_id', $this->user->id)
            ->where('company_id', $this->company->id)
            ->first();
    }

    private function consent(): void
    {
        $company_user = $this->companyUser();
        $company_user->assistant_consent = (object) ['version' => config('assistant.consent_version')];
        $company_user->save();
    }

    /**
     * @param  array{0: int, 1: string, 2?: array<string, string>} ...$responses status, body, headers
     */
    private function fakeUpstream(array ...$responses): void
    {
        $this->upstream = new FakeAnthropicClient($responses);
        $this->app->instance(AnthropicClient::class, $this->upstream);
    }

    private function headers(array $extra = []): array
    {
        return array_merge([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ], $extra);
    }

    private function conversation(): array
    {
        return [
            'tools_hash' => AssistantTools::hash(true),
            'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Which invoices are overdue?']]],
            ],
        ];
    }

    public function testRefreshCarriesTheAssistantAvailability()
    {
        $response = $this->withHeaders($this->headers())->postJson('/api/v1/refresh');

        $response->assertStatus(200);

        $this->assertTrue($response->json('data.0.assistant.available'));
        $this->assertNull($response->json('data.0.assistant.consented_version'));
        $this->assertSame(AssistantTools::hash(true), $response->json('data.0.assistant.tools_hash'));
        $this->assertSame(AssistantTools::hash(false), $response->json('data.0.assistant.tools_hash_read'));
    }

    public function testAReadsOnlyConversationIsOfferedNoChanges()
    {
        $this->assertSame(
            array_column(AssistantTools::definitions(false), 'name'),
            AssistantTools::namesFor(AssistantTools::hash(false)),
        );
        $this->assertNotContains('create_invoice', AssistantTools::namesFor(AssistantTools::hash(false)));
    }

    public function testUnavailableReasonsInOrder()
    {
        $settings = $this->company->settings;
        $settings->enable_ai_assistant = false;
        $this->company->settings = $settings;
        $this->company->save();
        $this->assertSame('company_off', AssistantGate::unavailableReason($this->companyUser()));

        config(['assistant.api_key' => '']);
        $this->assertSame('no_key', AssistantGate::unavailableReason($this->companyUser()));

        config(['mcp.enabled' => false]);
        $this->assertSame('mcp_off', AssistantGate::unavailableReason($this->companyUser()));
    }

    public function testHostedAccountsPassTheBetaAndThePlan()
    {
        // `hasFeature` reads the plan only on the production server.
        config(['ninja.production' => true]);
        AssistantGate::saveSwitches(['beta' => true]);

        $this->account->account_sms_verified = false;
        $this->account->save();
        $this->assertSame('unverified', AssistantGate::unavailableReason($this->companyUser()));

        $this->account->account_sms_verified = true;
        $this->account->save();
        $this->assertSame('not_in_beta', AssistantGate::unavailableReason($this->companyUser()));

        AssistantGate::saveSwitches(['accounts' => [$this->account->key => 'allow']]);
        $this->assertNull(AssistantGate::unavailableReason($this->companyUser()));

        $this->account->plan = 'free';
        $this->account->save();
        $this->assertSame('plan', AssistantGate::unavailableReason($this->companyUser()));

        AssistantGate::saveSwitches(['accounts' => [$this->account->key => 'block'], 'beta' => false]);
        $this->assertSame('not_in_beta', AssistantGate::unavailableReason($this->companyUser()));
    }

    public function testConsentIsRequiredBeforeAnyTurn()
    {
        $this->fakeUpstream();

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'consent_required');

        $this->assertCount(0, $this->upstream->sent);
    }

    public function testConsentAcceptsOnlyTheCurrentVersion()
    {
        config(['assistant.consent_version' => 2]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/consent', ['version' => 1])
            ->assertStatus(426)
            ->assertJsonPath('error_type', 'client_too_old');

        $this->withHeaders($this->headers(['X-CLIENT-PLATFORM' => 'macos']))->postJson('/api/v1/assistant/consent', ['version' => 2])
            ->assertStatus(200)
            ->assertJsonPath('assistant.consented_version', 2);

        $this->assertSame('macos', $this->companyUser()->assistant_consent->platform);

        $this->withHeaders($this->headers())->deleteJson('/api/v1/assistant/consent')
            ->assertStatus(200)
            ->assertJsonPath('assistant.consented_version', null);
    }

    public function testRelaysTheStreamUnchangedAndMetersIt()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM, ['request-id' => 'req_1']]);

        $response = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        $response->assertStatus(200);
        $this->assertSame(self::STREAM, $response->streamedContent());
        $this->assertStringContainsString('text/event-stream', $response->headers->get('Content-Type'));

        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(1, (int) $usage->requests);
        $this->assertSame(200, (int) $usage->output_tokens);
        $this->assertSame(1, (int) $usage->writes_proposed);
        // 1000 input at $4, 4000 cache reads at $0.20, 200 output at $20 per million.
        $this->assertSame(4000 + 800 + 4000, (int) $usage->cost_micros);
    }

    public function testATurnTheUpstreamCutOffIsChargedWhatItReported()
    {
        $this->consent();
        // The stream ends before the model's message_stop.
        $partial = substr(self::STREAM, 0, strpos(self::STREAM, 'event: message_delta'));
        $this->fakeUpstream([200, $partial]);

        $content = $this->withHeaders($this->headers())
            ->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(200)
            ->streamedContent();

        $this->assertStringEndsWith("\n\n", $content);
        $this->assertStringContainsString('event: error', $content);

        // message_start's usage only: 1000 input at $4, 4000 cache reads at
        // $0.20 and 1 output at $20 per million. No minimum on top.
        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(4000 + 800 + 20, (int) $usage->cost_micros);
    }

    public function testATurnStoppedEarlyCostsWhatItRanAtLeast()
    {
        $start = ['input_tokens' => 1000, 'cache_read_input_tokens' => 4000, 'output_tokens' => 1];

        // Replaced or stopped after 300 characters were relayed: about 100
        // output tokens, at the real cache figures.
        $this->assertSame(4000 + 800 + 2000, AssistantMeter::cutOffMicros(
            ['completed' => false, 'ended_by' => 'replaced', 'usage' => $start, 'relayed_chars' => 300, 'model' => 'claude-opus-5-5'],
            'claude-opus-5-5',
            99999,
        ));

        // Nothing arrived at all: the input estimate, no output.
        $this->assertSame(500 * 4, AssistantMeter::cutOffMicros(null, 'claude-opus-5-5', 500));

        // A finished turn, or one the upstream failed, adds nothing.
        $this->assertSame(0, AssistantMeter::cutOffMicros(['completed' => true], 'claude-opus-5-5', 500));
        $this->assertSame(0, AssistantMeter::cutOffMicros(['completed' => false, 'ended_by' => 'upstream_error'], 'claude-opus-5-5', 500));
    }

    public function testTheUpstreamBodyKeepsTheClientsBlocksAndAddsTheServersSettings()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);

        $raw = '{"tools_hash":"'.AssistantTools::hash(true).'","messages":['
            .'{"role":"user","content":[{"type":"text","text":"q"}]},'
            .'{"role":"assistant","content":[{"type":"thinking","thinking":"","signature":"sig"},{"type":"tool_use","id":"tu_1","name":"get_aging_totals","input":{}}]},'
            .'{"role":"user","content":[{"type":"tool_result","tool_use_id":"tu_1","content":"{}"}]}]}';

        $this->withHeaders($this->headers())
            ->call('POST', '/api/v1/assistant/messages', [], [], [], $this->transformHeadersToServerVars($this->headers(['CONTENT_TYPE' => 'application/json'])), $raw)
            ->assertStatus(200)
            ->streamedContent();

        $sent = $this->upstream->sent[0];
        $this->assertStringContainsString('"input":{}', $sent);
        $this->assertStringContainsString('"signature":"sig"', $sent);

        $body = json_decode($sent, true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame(['type' => 'auto'], $body['tool_choice']);
        $this->assertSame('1h', $body['system'][0]['cache_control']['ttl']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertContains('create_invoice', array_column($body['tools'], 'name'));
    }

    public function testRefusesWhatAClientMayNotSend()
    {
        $this->consent();
        $this->fakeUpstream();

        $cases = [
            'a cache marker' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q', 'cache_control' => ['type' => 'ephemeral']]]]],
            'an image' => [['role' => 'user', 'content' => [['type' => 'image', 'source' => []]]]],
            'a system role' => [['role' => 'system', 'content' => [['type' => 'text', 'text' => 'q']]]],
            'an unknown tool' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'delete_everything', 'input' => []]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't', 'content' => 'x']]],
            ],
            'an assistant turn last' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'a']]],
            ],
        ];

        foreach ($cases as $name => $messages) {
            $this->withHeaders($this->headers())
                ->postJson('/api/v1/assistant/messages', ['tools_hash' => AssistantTools::hash(true), 'messages' => $messages])
                ->assertStatus(422, $name);
        }

        $this->assertCount(0, $this->upstream->sent);
    }

    public function testAnOverloadedUpstreamIsBusyAndFreesTheStream()
    {
        $this->consent();
        $this->fakeUpstream(
            [529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'],
            [200, self::STREAM],
        );

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(503)
            ->assertJsonPath('error_type', 'upstream_busy')
            ->assertHeader('Retry-After');

        // The locks were released: the next turn streams.
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(200);
    }

    public function testASecondStreamFromAnotherInstallWaits()
    {
        $this->consent();
        $this->fakeUpstream();

        $key = "assistant:user:{$this->company->company_key}:{$this->user->id}";
        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get());
        Cache::put("{$key}:session", 'install-a', 60);
        // A live stream keeps its heartbeat.
        Cache::put("{$key}:beat", time(), 30);

        try {
            $this->withHeaders($this->headers(['X-Assistant-Session' => 'install-b']))
                ->postJson('/api/v1/assistant/messages', $this->conversation())
                ->assertStatus(409)
                ->assertJsonPath('error_type', 'stream_in_progress');
        } finally {
            $lock->release();
            Cache::forget("{$key}:beat");
        }
    }

    public function testALockWhoseWorkerDiedIsTakenBack()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);

        // A stream whose worker was killed: the lock is held, nothing beats.
        $key = "assistant:user:{$this->company->company_key}:{$this->user->id}";
        $this->assertTrue(Cache::lock($key, 190)->get());
        Cache::put("{$key}:session", 'install-a', 190);

        $response = $this->withHeaders($this->headers(['X-Assistant-Session' => 'install-b']))
            ->postJson('/api/v1/assistant/messages', $this->conversation());

        $response->assertStatus(200);
        $this->assertSame(self::STREAM, $response->streamedContent());
    }

    public function testAConversationPinnedToTheWriteToolsIsRefusedOnceWritesAreOff()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        config(['assistant.offer_writes' => false]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(409)
            ->assertJsonPath('error_type', 'tools_changed')
            ->assertJsonPath('tools_hash', AssistantTools::hash(false));

        // The reads-only set is still served.
        $response = $this->withHeaders($this->headers())->postJson(
            '/api/v1/assistant/messages',
            ['tools_hash' => AssistantTools::hash(false)] + $this->conversation(),
        );
        $response->assertStatus(200);
        $response->streamedContent();
    }

    public function testTheKillSwitchSurvivesAClearedCache()
    {
        $this->consent();
        $this->fakeUpstream();

        $this->artisan('ninja:assistant', ['action' => 'off'])->assertExitCode(0);
        // A deploy's cache:clear.
        Cache::forget('assistant:switches');

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'assistant_disabled');
    }

    public function testATurnInFlightHoldsTheAllowanceAgainstAnother()
    {
        $this->consent();
        $this->fakeUpstream();
        config(['assistant.daily_budget_cents.pro' => 10]);

        // Another turn of this account in flight holds the whole allowance.
        Cache::put('assistant:reserved:'.$this->account->key, [
            'other' => [100000, time() + 120, 999],
        ], 120);

        try {
            // Held, not spent: wait for that turn, not for tomorrow.
            $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
                ->assertStatus(409)
                ->assertJsonPath('error_type', 'stream_in_progress');
        } finally {
            Cache::forget('assistant:reserved:'.$this->account->key);
        }
    }

    public function testTheDailyAllowanceIsEnforced()
    {
        $this->consent();
        $this->fakeUpstream();
        config(['assistant.daily_budget_cents.pro' => 10]);

        DB::table('assistant_usages')->insert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->toDateString(),
            'cost_micros' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'budget_exhausted');
    }

    public function testTheKillSwitchStopsEveryTurn()
    {
        $this->consent();
        $this->fakeUpstream();

        $this->artisan('ninja:assistant', ['action' => 'off'])->assertExitCode(0);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'assistant_disabled');
    }

    public function testAWriteIsLoggedBeforeItRunsAndItsOutcomeAfter()
    {
        $this->consent();

        $response = $this->withHeaders($this->headers(['X-CLIENT-VERSION' => '5.2.0']))->postJson('/api/v1/assistant/writes', [
            'tool' => 'mark_invoices_paid',
            'ids' => ['Wpmbk5ezJn'],
            'tool_use_id' => 'tu_1',
            'args_hash' => 'h',
        ])->assertStatus(200);

        $write_id = $response->json('write_id');
        $write = AssistantWrite::query()->find($this->decodePrimaryKey($write_id));
        $this->assertSame('pending', $write->status);
        $this->assertSame(['Wpmbk5ezJn'], $write->ids);
        $this->assertSame('5.2.0', $write->client_version);

        // Only records the write was for.
        $this->withHeaders($this->headers())->putJson("/api/v1/assistant/writes/{$write_id}", [
            'outcome' => 'done',
            'executed_ids' => ['Other12345'],
        ])->assertStatus(422);

        $this->withHeaders($this->headers())->putJson("/api/v1/assistant/writes/{$write_id}", [
            'outcome' => 'done',
            'executed_ids' => ['Wpmbk5ezJn'],
        ])->assertStatus(200)->assertJsonPath('status', 'done');

        // One outcome per write.
        $this->withHeaders($this->headers())->putJson("/api/v1/assistant/writes/{$write_id}", [
            'outcome' => 'failed',
        ])->assertStatus(422);
    }

    public function testACreateReportsTheRecordItMadeAndABulkChangeItsSkips()
    {
        $this->consent();

        $create = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/writes', [
            'tool' => 'create_invoice',
            'ids' => ['Client1234'],
            'tool_use_id' => 'tu_1',
            'args_hash' => 'h',
        ])->assertStatus(200)->json('write_id');

        $this->withHeaders($this->headers())->putJson("/api/v1/assistant/writes/{$create}", [
            'outcome' => 'done',
            'executed_ids' => ['NewInvoice'],
        ])->assertStatus(200);

        $bulk = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/writes', [
            'tool' => 'mark_invoices_paid',
            'ids' => ['Inv1'],
            'tool_use_id' => 'tu_2',
            'args_hash' => 'h',
        ])->assertStatus(200)->json('write_id');

        // Skipped before it ran: not among the ids it was logged for.
        $this->withHeaders($this->headers())->putJson("/api/v1/assistant/writes/{$bulk}", [
            'outcome' => 'done',
            'executed_ids' => ['Inv1'],
            'skipped_ids' => ['Inv2'],
        ])->assertStatus(200);

        $write = AssistantWrite::query()->find($this->decodePrimaryKey($bulk));
        $this->assertSame(['Inv1'], $write->executed_ids);
        $this->assertSame(['Inv2'], $write->skipped_ids);
    }

    public function testABrowserTheMcpEndpointRefusesIsToldWhy()
    {
        config(['mcp.allowed_origins' => ['https://admin.example.com']]);

        $this->withHeaders($this->headers(['Origin' => 'https://evil.example.com']))->postJson('/api/v1/refresh')
            ->assertStatus(200)
            ->assertJsonPath('data.0.assistant.available', false)
            ->assertJsonPath('data.0.assistant.reason', 'web_origin');

        $this->withHeaders($this->headers(['Origin' => 'https://admin.example.com']))->postJson('/api/v1/refresh')
            ->assertStatus(200)
            ->assertJsonPath('data.0.assistant.available', true);
    }

    public function testASwitchedOffWriteIsRefused()
    {
        $this->consent();
        $write = ['tool' => 'email_invoices', 'ids' => ['a'], 'tool_use_id' => 't', 'args_hash' => 'h'];

        $this->artisan('ninja:assistant', ['action' => 'off', '--tool' => 'email_invoices'])->assertExitCode(0);
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/writes', $write)
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'write_disabled');

        $this->artisan('ninja:assistant', ['action' => 'on', '--tool' => 'email_invoices'])->assertExitCode(0);
        $this->artisan('ninja:assistant', ['action' => 'block-version', '--tool' => 'email_invoices', '--client-version' => '5.2.0'])->assertExitCode(0);
        $this->withHeaders($this->headers(['X-CLIENT-VERSION' => '5.2.0']))->postJson('/api/v1/assistant/writes', $write)
            ->assertStatus(426)
            ->assertJsonPath('error_type', 'client_too_old');

        config(['assistant.offer_writes' => false]);
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/writes', $write)
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'write_disabled');

        $this->assertSame(0, AssistantWrite::query()->where('user_id', $this->user->id)->count());
    }

    public function testAFallbackAttemptIsPricedAtItsOwnModel()
    {
        $cost = AssistantMeter::costMicros([
            'input_tokens' => 10,
            'output_tokens' => 10,
            'iterations' => [
                ['type' => 'message', 'input_tokens' => 1000, 'output_tokens' => 0],
                ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 1000, 'output_tokens' => 100],
            ],
        ], 'claude-opus-5-5');

        // 1000 at $4, then 1000 at $5 and 100 at $25 per million.
        $this->assertSame(4000 + 5000 + 2500, $cost);
    }

    public function testTheToolsOfferNothingTheClientCanNotMap()
    {
        $read_only = array_column(AssistantTools::definitions(false), 'name');
        $this->assertNotContains('create_invoice', $read_only);
        $this->assertNotSame(AssistantTools::hash(false), AssistantTools::hash(true));
        $this->assertSame($read_only, AssistantTools::namesFor(AssistantTools::hash(false)));

        foreach (AssistantTools::definitions(true) as $tool) {
            $this->assertTrue($tool['strict']);
            $this->assertFalse($tool['input_schema']['additionalProperties']);
        }
    }
}
