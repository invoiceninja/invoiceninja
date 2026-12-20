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

use App\Models\Account;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantWrite;
use App\Models\Company;
use App\Models\User;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTranscript;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * App\Http\Controllers\AssistantController
 */
class AssistantControllerTest extends TestCase
{
    use AssistantTestData;
    use MakesHash;
    use DatabaseTransactions;

    private FakeAnthropicClient $upstream;

    private const STREAM = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":1000,\"cache_read_input_tokens\":4000,\"output_tokens\":1}}}\n\n"
        ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"mark_invoices_paid\",\"input\":{}}}\n\n"
        ."event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"tool_use\"},\"usage\":{\"output_tokens\":200}}\n\n"
        ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssistant();
    }

    protected function tearDown(): void
    {
        $this->tearDownAssistant();

        parent::tearDown();
    }

    /**
     * @param  array{0: int, 1: string, 2?: array<string, string>} ...$responses status, body, headers
     */
    private function fakeUpstream(array ...$responses): void
    {
        $this->upstream = new FakeAnthropicClient($responses);
        $this->app->instance(AnthropicClient::class, $this->upstream);
    }

    /**
     * The message a 202 [$response] started, read back through the API (the
     * queue runs the job at once in tests).
     *
     * @return array<string, mixed>
     */
    private function read(\Illuminate\Testing\TestResponse $response): array
    {
        $response->assertStatus(202);

        return $this->withHeaders($this->headers())
            ->getJson('/api/v1/assistant/messages/'.$response->json('message_id'))
            ->assertStatus(200)
            ->json();
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?int} How it ended.
     */
    private function outcome(array $message): array
    {
        return [$message['status'], $message['error_type'], $message['retry_after']];
    }

    /**
     * A message of the user's still in progress, sent [$seconds] ago.
     */
    private function inProgress(string $status = 'running', int $seconds = 5): AssistantMessage
    {
        $conversation = AssistantConversation::query()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'tools_hash' => AssistantTools::hash(true),
        ]);

        return $conversation->messages()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'in_progress' => 1,
            'input' => '[{"type":"text","text":"q"}]',
            'queued_at' => now()->subSeconds($seconds),
        ])->refresh();
    }

    private function conversation(): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'tools_hash' => AssistantTools::hash(true),
            'text' => 'Which invoices are overdue?',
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

    public function testSwitchesThatCanNotBeReadHideTheAssistantAndFailNoLogin()
    {
        $company_user = $this->cu;
        $company_user->load(['company.account']);

        $original_multi = config('ninja.db.multi_db_enabled');
        $original_database = config('database.connections.db-ninja-01.database');

        // As between a deploy and its migration.
        config(['ninja.db.multi_db_enabled' => true, 'database.connections.db-ninja-01.database' => 'no_such_database']);
        DB::purge('db-ninja-01');

        try {
            foreach (['hosted', 'selfhost'] as $environment) {
                config(['ninja.environment' => $environment]);
                Cache::forget('assistant:switches');
                \Illuminate\Support\Once::flush();

                $availability = AssistantGate::availability($company_user);

                $this->assertFalse($availability['available'], $environment);
                $this->assertSame('error', $availability['reason'], $environment);
                $this->assertSame([], $availability['tools'], $environment);
            }
        } finally {
            config([
                'ninja.db.multi_db_enabled' => $original_multi,
                'database.connections.db-ninja-01.database' => $original_database,
            ]);
            DB::purge('db-ninja-01');
            \Illuminate\Support\Once::flush();
        }
    }

    public function testAReadsOnlyConversationIsOfferedNoChanges()
    {
        $this->assertSame(
            array_column(AssistantTools::definitions(false), 'name'),
            array_column(AssistantTools::forHash(AssistantTools::hash(false)), 'name'),
        );
        $this->assertNotContains('create_invoice', array_column(AssistantTools::forHash(AssistantTools::hash(false)), 'name'));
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

    public function testOnlyTheAccountsListedGetTheAssistant()
    {
        $reason = fn () => AssistantGate::unavailableReason($this->companyUser());
        $this->assertNull($reason());

        // Not listed: told so before anything an app would show (the company
        // switch, the plan), whatever the beta says.
        config(['assistant.account_keys' => ['someone-else']]);
        $settings = $this->company->settings;
        $settings->enable_ai_assistant = false;
        $this->company->settings = $settings;
        $this->company->save();
        AssistantGate::saveSwitches(['beta' => false, 'accounts' => [$this->account->key => 'allow']]);
        $this->assertSame('not_in_beta', $reason());
        $this->assertSame(['', '', []], array_values(array_intersect_key(AssistantGate::availability($this->companyUser()), ['tools_hash' => 1, 'tools_hash_read' => 1, 'tools' => 1])));
        config(['ninja.environment' => 'selfhost']);
        $this->assertSame('not_in_beta', $reason());
        config(['ninja.environment' => 'hosted']);
        $this->consent();
        $this->fakeUpstream();
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'assistant_disabled');

        // Listed: past the beta, with no `allow` of its own, then like anyone.
        config(['assistant.account_keys' => ['someone-else', $this->account->key]]);
        AssistantGate::saveSwitches(['beta' => true, 'accounts' => []]);
        $this->assertSame('company_off', $reason());
        $settings->enable_ai_assistant = true;
        $this->company->settings = $settings;
        $this->company->save();
        $this->assertNull($reason());

        // Still blocked by hand.
        AssistantGate::saveSwitches(['accounts' => [$this->account->key => 'block']]);
        $this->assertSame('not_in_beta', $reason());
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
        $current = (int) config('assistant.consent_version');

        // An app released before the current text.
        $this->assertGreaterThan(1, $current);
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/consent', ['version' => $current - 1])
            ->assertStatus(426)
            ->assertJsonPath('error_type', 'client_too_old');

        $this->withHeaders($this->headers(['X-CLIENT-PLATFORM' => 'macos']))->postJson('/api/v1/assistant/consent', ['version' => $current])
            ->assertStatus(200)
            ->assertJsonPath('assistant.consented_version', $current);

        $this->assertSame('macos', $this->companyUser()->assistant_consent->platform);

        $this->withHeaders($this->headers())->deleteJson('/api/v1/assistant/consent')
            ->assertStatus(200)
            ->assertJsonPath('assistant.consented_version', null);
    }

    public function testAReplyIsStoredAndMetered()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM, ['request-id' => 'req_1']]);

        $response = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        $response->assertStatus(202)
            ->assertJsonPath('channel', "private-user-{$this->account->key}-{$this->user->hashed_id}")
            ->assertJsonPath('event', 'assistant.turn');

        $message = $this->read($response);
        $this->assertSame($response->json('conversation_id'), $message['conversation_id']);
        $this->assertSame(['done', null, null], $this->outcome($message));
        $this->assertSame('tool_use', $message['stop_reason']);
        $this->assertSame([['id' => 'tu_1', 'name' => 'mark_invoices_paid', 'input' => []]], $message['tool_calls']);

        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(1, (int) $usage->requests);
        $this->assertSame(200, (int) $usage->output_tokens);
        $this->assertSame(1, (int) $usage->writes_proposed);
        // 1000 input at $4, 4000 cache reads at $0.20, 200 output at $20 per million.
        $this->assertSame(4000 + 800 + 4000, (int) $usage->cost_micros);
        $this->assertSame(0, (int) $usage->unanswered_micros);
    }

    public function testTheServerAddsItsOwnSettings()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM]);
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation() + ['model' => 'x', 'system' => 'x'])->assertStatus(202);

        $send();
        $body = json_decode($this->upstream->sent[0], true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame(['type' => 'auto'], $body['tool_choice']);
        $this->assertSame('1h', $body['system'][0]['cache_control']['ttl']);
        $this->assertSame([['model' => 'claude-opus-4-8']], $body['fallbacks']);
        // Priced as itself, not as an unknown model.
        $this->assertArrayHasKey('claude-opus-4-8', config('assistant.pricing'));
        $this->assertContains('create_invoice', array_column($body['tools'], 'name'));
        $this->assertSame([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Which invoices are overdue?']]]], $body['messages']);

        config(['assistant.fallback_model' => '']);
        $send();
        $this->assertArrayNotHasKey('fallbacks', json_decode($this->upstream->sent[1], true));
    }

    public function testAReplyWhoseConnectionWasCutFailsAndIsNotCounted()
    {
        $this->consent();
        // The connection ends before the model's message_stop.
        $partial = substr(self::STREAM, 0, strpos(self::STREAM, 'event: message_delta'));
        $this->fakeUpstream([200, $partial]);
        $lines = $this->turnLog();

        $message = $this->read($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));

        $this->assertSame(['failed', 'upstream_unavailable', null], $this->outcome($message));
        $this->assertSame([], $message['tool_calls']);
        $this->assertSame('upstream_cut', $lines[0]['ended_by']);
        $this->assertNull(DB::table('assistant_usages')->where('user_id', $this->user->id)->first());
    }

    public function testAReplyTheUpstreamFailedInBandIsNotCharged()
    {
        $this->consent();
        Cache::forget('assistant:spend:h:'.now()->format('YmdH'));
        // The upstream's own error event, after its message_start.
        $failed = substr(self::STREAM, 0, strpos(self::STREAM, 'event: content_block_start'))
            ."event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\n\n";
        $this->fakeUpstream([200, $failed]);
        $lines = $this->turnLog();

        $message = $this->read($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));

        $this->assertSame(['failed', 'upstream_unavailable', null], $this->outcome($message));
        $this->assertSame('upstream_error', $lines[0]['ended_by']);
        $this->assertNull(DB::table('assistant_usages')->where('user_id', $this->user->id)->first());
        // But it was paid for.
        $this->assertGreaterThan(0, (int) Cache::get('assistant:spend:h:'.now()->format('YmdH')));
    }

    public function testAReplyCutShortCostsWhatItRanAtLeast()
    {
        $start = ['input_tokens' => 1000, 'cache_read_input_tokens' => 4000, 'output_tokens' => 1];

        // Stopped after 300 characters were relayed: about 100 output
        // tokens, at the real cache figures (the tools and the prompt, 15000
        // tokens, are in them).
        $this->assertSame(4000 + 800 + 2000, AssistantMeter::cutOffMicros(
            ['usage' => $start, 'relayed_chars' => 300, 'model' => 'claude-opus-5-5'],
            'claude-opus-5-5',
            99999,
            15000,
        ));

        // Before its own usage is known: 80% of the input estimate read from
        // the cache ($0.20) and 20% uncached ($4), and the tools and the
        // prompt read from it.
        $this->assertSame(160 + 800 + 3000, AssistantMeter::cutOffMicros(['usage' => []], 'claude-opus-5-5', 1000, 15000));
    }

    public function testRefusesWhatAClientMayNotSend()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        $conversation_id = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())->json('conversation_id');

        $cases = [
            'nothing to say' => ['text' => null],
            'only blanks' => ['text' => "  \n"],
            'words that are no string' => ['text' => ['a']],
            'a result of no call' => ['results' => [['tool_use_id' => 'other', 'content' => 'x']]],
            'a result in a new conversation' => ['conversation_id' => null, 'results' => [['tool_use_id' => 'tu_1', 'content' => 'x']]],
            'a result with no content' => ['results' => [['tool_use_id' => 'tu_1']]],
            'a result of blocks' => ['results' => [['tool_use_id' => 'tu_1', 'content' => [['type' => 'image', 'source' => []]]]]],
            'a result that is no object' => ['results' => [['tu_1', 'x']]],
            'a result that is text' => ['results' => ['x']],
            'an error that is no boolean' => ['results' => [['tool_use_id' => 'tu_1', 'content' => 'x', 'is_error' => 'yes']]],
            'no key' => ['idempotency_key' => null],
            'a key that is no uuid' => ['idempotency_key' => '1'],
        ];

        foreach ($cases as $name => $case) {
            $this->withHeaders($this->headers())
                ->postJson('/api/v1/assistant/messages', $case + ['conversation_id' => $conversation_id] + $this->conversation())
                ->assertStatus(422, $name)
                ->assertJsonPath('error_type', 'invalid_request');
        }

        $this->assertCount(1, $this->upstream->sent);

        // Only the keys a result has are kept: no cache marker of the app's.
        $this->fakeUpstream([200, self::STREAM]);
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/assistant/messages', ['text' => null, 'conversation_id' => $conversation_id, 'results' => [['tool_use_id' => 'tu_1', 'content' => ' x ', 'is_error' => false, 'cache_control' => ['type' => 'ephemeral']]]] + $this->conversation())
            ->assertStatus(202);
        $this->assertSame(
            [['type' => 'tool_result', 'tool_use_id' => 'tu_1', 'content' => ' x ']],
            json_decode($this->upstream->sent[0], true)['messages'][2]['content'],
        );
    }

    public function testAnOverloadedUpstreamIsBusyAndFreesTheUser()
    {
        $this->consent();
        $this->fakeUpstream(
            [529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'],
            [200, self::STREAM],
        );
        $send = fn () => $this->read($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));

        $this->assertSame(['failed', 'upstream_busy', 30], $this->outcome($send()));
        $this->assertSame(['done', null, null], $this->outcome($send()));
    }

    public function testAnUpstreamRefusalMapsToTodaysErrorTypes()
    {
        $this->consent();
        $this->fakeUpstream(
            [400, '{"type":"error","error":{"type":"invalid_request_error","message":"prompt is too long: 210000 tokens"}}'],
            [500, '{"type":"error","error":{"type":"api_error","message":"Internal"}}'],
            [429, '{"type":"error","error":{"type":"rate_limit_error","message":"Slow down"}}'],
        );
        $send = fn () => $this->read($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));

        $this->assertSame(['failed', 'too_long', null], $this->outcome($send()));
        $this->assertSame(['failed', 'upstream_unavailable', 30], $this->outcome($send()));
        $this->assertSame(['failed', 'upstream_busy', 30], $this->outcome($send()));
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
        $response->assertStatus(202);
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

        $this->assertSame([], array_diff(AssistantTools::CREATE_TOOLS, AssistantTools::WRITE_TOOLS));
        $this->assertSame([
            'create_invoice',
            'clone_invoice',
            'create_quote',
            'create_recurring_invoice',
            'make_invoice_recurring',
            'enter_payment',
            'create_client',
            'create_product',
            'create_vendor',
            'create_expense',
            'create_task',
            'create_project',
            'invoice_project',
        ], AssistantTools::CREATE_TOOLS);

        // Logged for the client, or the invoice copied; done as a new id.
        foreach (AssistantTools::CREATE_TOOLS as $tool) {
            $create = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/writes', [
                'tool' => $tool,
                'ids' => ['Source1234'],
                'tool_use_id' => 'tu_1',
                'args_hash' => 'h',
            ])->assertStatus(200)->json('write_id');

            $this->withHeaders($this->headers())->putJson("/api/v1/assistant/writes/{$create}", [
                'outcome' => 'done',
                'executed_ids' => ['NewInvoice'],
            ])->assertStatus(200)->assertJsonPath('status', 'done');

            $this->assertSame(['NewInvoice'], AssistantWrite::query()->find($this->decodePrimaryKey($create))->executed_ids);
        }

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

    public function testEveryChangeIsAWriteOfItsOwn()
    {
        $this->consent();
        $store = fn (string $tool, array $ids) => $this->withHeaders($this->headers())
            ->postJson('/api/v1/assistant/writes', ['tool' => $tool, 'ids' => $ids, 'tool_use_id' => 't', 'args_hash' => 'h']);

        foreach (AssistantTools::WRITE_TOOLS as $tool) {
            $this->assertFalse(AssistantTools::isReadTool($tool), $tool);

            // Logged for its records (an archive's with their type, as two
            // types' ids can be equal); a create for none, or what it is for.
            $creates = in_array($tool, AssistantTools::CREATE_TOOLS, true);
            $ids = $creates ? [] : ['client:Abc', 'client:Def'];
            $write_id = $store($tool, $ids)->assertStatus(200)->json('write_id');
            $this->assertSame($tool, AssistantWrite::query()->find($this->decodePrimaryKey($write_id))->tool);

            // Done for some of those: any other record (a converted quote's
            // new invoice) is not one it was for, unless it made it.
            $done = fn (string $id) => $this->withHeaders($this->headers())
                ->putJson("/api/v1/assistant/writes/{$write_id}", ['outcome' => 'done', 'executed_ids' => [$id]]);
            $done('Abc')->assertStatus($creates ? 200 : 422);

            if (! $creates) {
                $done('client:Abc')->assertStatus(200);
            }

            // Switched off on its own: the others still run.
            $this->artisan('ninja:assistant', ['action' => 'off', '--tool' => $tool])->assertExitCode(0);
            $store($tool, $ids)->assertStatus(403)->assertJsonPath('error_type', 'write_disabled');
            $store($tool === 'email_invoices' ? 'create_invoice' : 'email_invoices', ['Abc'])->assertStatus(200);
            $this->artisan('ninja:assistant', ['action' => 'on', '--tool' => $tool])->assertExitCode(0);
        }
    }

    public function testTheWriteToolsAreExactlyThoseOfferedOnlyWithWrites()
    {
        $all = array_column(AssistantTools::definitions(true), 'name');
        $read_only = array_column(AssistantTools::definitions(false), 'name');

        $this->assertSame(AssistantTools::WRITE_TOOLS, array_values(array_diff($all, $read_only)));
        $this->assertSame([
            'create_invoice',
            'mark_invoices_paid',
            'email_invoices',
            'send_invoice_reminders',
            'mark_invoices_sent',
            'clone_invoice',
            'create_quote',
            'email_quotes',
            'mark_quotes_sent',
            'convert_quotes',
            'create_recurring_invoice',
            'make_invoice_recurring',
            'enter_payment',
            'email_payment_receipts',
            'create_client',
            'create_product',
            'create_vendor',
            'create_expense',
            'create_task',
            'start_tasks',
            'stop_tasks',
            'create_project',
            'invoice_project',
            'archive_records',
            'restore_records',
        ], AssistantTools::WRITE_TOOLS);
    }

    public function testAReminderNamesItsLevelOnlyWhenTheUserDid()
    {
        $tools = array_column(AssistantTools::definitions(true), null, 'name');
        $schema = $tools['send_invoice_reminders']['input_schema'];

        // 1 to 3 (never the endless reminder), and optional: the app picks
        // the next one due when the user names none.
        $this->assertSame([1, 2, 3], ((array) $schema['properties'])['reminder']['enum']);
        $this->assertSame(['invoice_ids'], $schema['required']);
    }

    public function testMarkingSentTakesOnlyInvoiceIds()
    {
        $tools = array_column(AssistantTools::definitions(true), null, 'name');
        $schema = $tools['mark_invoices_sent']['input_schema'];

        // The ids alone: the bulk action is the app's to pin (mark_sent),
        // never the model's to choose.
        $this->assertSame(['invoice_ids'], array_keys((array) $schema['properties']));
        $this->assertSame(['invoice_ids'], $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertArrayNotHasKey('mark_invoices_sent', array_column(AssistantTools::definitions(false), null, 'name'));
    }

    public function testCloningTakesOneInvoiceId()
    {
        $tools = array_column(AssistantTools::definitions(true), null, 'name');
        $schema = $tools['clone_invoice']['input_schema'];

        // One id, a string: the copy is built by the app from that invoice,
        // never from anything the model writes.
        $this->assertSame(['invoice_id'], array_keys((array) $schema['properties']));
        $this->assertSame('string', ((array) $schema['properties'])['invoice_id']['type']);
        $this->assertSame(['invoice_id'], $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertArrayNotHasKey('clone_invoice', array_column(AssistantTools::definitions(false), null, 'name'));
    }

    public function testTheBulkCloneSavesNothingSoTheAppStoresTheCopy()
    {
        // Why clone_invoice is an invoices.store the app builds from the
        // invoice it read: the bulk clone_to_invoice replicates without
        // saving (CloneInvoiceFactory) and answers with the source invoice.
        // Should this ever save a copy, clone_invoice can move to it.
        $count = fn () => \App\Models\Invoice::withTrashed()->where('company_id', $this->company->id)->count();
        $before = $count();

        $response = $this->withHeaders($this->headers())->postJson('/api/v1/invoices/bulk', [
            'action' => 'clone_to_invoice',
            'ids' => [$this->invoice->hashed_id],
        ])->assertStatus(200);

        $this->assertSame([$this->invoice->hashed_id], array_column($response->json('data'), 'id'));
        $this->assertSame($before, $count());
    }

    public function testAQuoteTakesAnInvoicesLinesAndExpiresInsteadOfFallingDue()
    {
        $tools = array_column(AssistantTools::definitions(true), null, 'name');
        $quote = (array) $tools['create_quote']['input_schema']['properties'];
        $invoice = (array) $tools['create_invoice']['input_schema']['properties'];
        $lines = fn (array $properties) => array_keys((array) $properties['line_items']['items']['properties']);

        $this->assertSame($lines($invoice), $lines($quote));
        $this->assertSame(
            array_values(array_diff(array_keys($invoice), ['due_date'])),
            array_values(array_diff(array_keys($quote), ['valid_until'])),
        );
        $this->assertSame(['client_id', 'line_items'], $tools['create_quote']['input_schema']['required']);
    }

    public function testQuotesAreReadInAReadsOnlyConversationAndCreatedOnlyWithWrites()
    {
        $read_only = array_column(AssistantTools::definitions(false), 'name');

        $this->assertContains('find_quotes', $read_only);
        $this->assertContains('get_quote', $read_only);
        $this->assertNotContains('create_quote', $read_only);
        $this->assertTrue(AssistantTools::isReadTool('find_quotes'));
        $this->assertFalse(AssistantTools::isReadTool('create_quote'));
    }

    public function testANewQuoteIsADraftDatedToExpireOnlyOnceItIsSent()
    {
        // What the app's create card says of a quote with no valid-until: it
        // is saved blank, and the valid_until setting dates it when sent.
        $settings = $this->company->settings;
        $settings->valid_until = '14';
        $this->company->settings = $settings;
        $this->company->save();
        // Its group's own (blank) setting would win.
        $this->client->group_settings_id = null;
        $this->client->save();

        $quote = [
            'client_id' => $this->client->hashed_id,
            'date' => now()->toDateString(),
            'is_amount_discount' => false,
            'line_items' => [['notes' => 'New logo', 'cost' => 80, 'quantity' => 12, 'type_id' => '1']],
        ];

        $saved = $this->withHeaders($this->headers())->postJson('/api/v1/quotes', $quote)
            ->assertStatus(200)
            ->assertJsonPath('data.status_id', '1')
            ->assertJsonPath('data.is_amount_discount', false)
            ->assertJsonPath('data.due_date', '');

        $this->withHeaders($this->headers())->getJson("/api/v1/quotes/{$saved->json('data.id')}/mark_sent")
            ->assertStatus(200)
            ->assertJsonPath('data.due_date', now()->addDays(14)->toDateString());

        // One already past is refused (the app turns it back to the model).
        $this->withHeaders($this->headers())->postJson('/api/v1/quotes', ['due_date' => now()->subDays(3)->toDateString(), 'date' => now()->subDays(9)->toDateString()] + $quote)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['due_date']);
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
        $this->assertSame($read_only, array_column(AssistantTools::forHash(AssistantTools::hash(false)), 'name'));

        foreach (AssistantTools::definitions(true) as $tool) {
            // Anthropic refuses a request past 20 strict tools or 24 optional
            // parameters in them; the client checks every input.
            $this->assertArrayNotHasKey('strict', $tool);
            $this->assertFalse($tool['input_schema']['additionalProperties']);
        }
    }

    /**
     * Collects the context of every `assistant turn` log line.
     */
    private function turnLog(): \ArrayObject
    {
        $lines = new \ArrayObject();

        Log::listen(function (MessageLogged $log) use ($lines) {
            if ($log->message === 'assistant turn') {
                $lines[] = $log->context;
            }
        });

        return $lines;
    }

    public function testEveryRefusalWritesTheTurnLogLine()
    {
        $this->fakeUpstream();
        $lines = $this->turnLog();
        $headers = $this->headers(['X-CLIENT-VERSION' => '5.2.0', 'X-CLIENT-PLATFORM' => 'ios']);
        $send = fn () => $this->withHeaders($headers)->postJson('/api/v1/assistant/messages', $this->conversation());

        // 403, at the gate.
        $send()->assertStatus(403);
        $this->consent();

        // 413, before anything is counted.
        config(['assistant.max_input_tokens' => 1]);
        $send()->assertStatus(413);
        config(['assistant.max_input_tokens' => 150000]);

        // 409, another reply is in progress.
        $running = $this->inProgress();
        $send()->assertStatus(409)->assertJsonPath('message_id', $running->hashed_id);
        $running->delete();

        // 503, a spend breaker tripped.
        $hour = 'assistant:spend:h:'.now()->format('YmdH');
        config(['assistant.global_hourly_cents' => 1]);
        Cache::put($hour, 10000, 3700);

        try {
            $send()->assertStatus(503);
        } finally {
            Cache::forget($hour);
        }

        // 429, past the requests per minute (the refusals above were not
        // counted: one served turn was).
        config(['assistant.requests_per_minute' => 1]);
        RateLimiter::hit('assistant:'.$this->account->key, 60);
        $send()->assertStatus(429);

        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(
            [[403, 'consent_required'], [413, 'too_long'], [409, 'message_in_progress'], [503, 'paused'], [429, 'rate_limited']],
            array_map(fn (array $line) => [$line['status'], $line['error_type']], $lines->getArrayCopy()),
        );

        foreach ($lines as $line) {
            $this->assertSame($this->account->id, $line['account_id']);
            $this->assertSame(12, strlen($line['user']));
            $this->assertSame('5.2.0', $line['client_version']);
            $this->assertSame('ios', $line['client_platform']);
        }

        // Content-free: nothing of the conversation.
        $this->assertStringNotContainsString('overdue', json_encode($lines->getArrayCopy()));
    }

    public function testTheTurnLogCarriesTimeToFirstByteAndTheCacheReadShare()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM, ['request-id' => 'req_1']]);
        $lines = $this->turnLog();

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(202);

        $this->assertCount(1, $lines);
        $line = $lines[0];
        $this->assertSame(202, $line['status']);
        $this->assertSame('done', $line['outcome']);
        $this->assertSame('upstream', $line['ended_by']);
        $this->assertIsInt($line['queue_ms']);
        $this->assertNull($line['error_type']);
        $this->assertSame('req_1', $line['request_id']);
        $this->assertIsInt($line['ttfb_ms']);
        $this->assertGreaterThanOrEqual(0, $line['ttfb_ms']);
        // 4000 cache reads of 1000 + 4000 input tokens.
        $this->assertSame(80.0, $line['cache_read_percent']);
        $this->assertSame(1, $line['writes_proposed']);
        $this->assertSame(0, $line['reads_proposed']);
        $this->assertStringNotContainsString('overdue', json_encode($line));
    }

    public function testTheCacheReadShareCountsEveryKindOfInput()
    {
        $this->assertSame(50.0, AssistantMeter::cacheReadPercent(['input_tokens' => 100, 'cache_read_input_tokens' => 200, 'cache_creation_input_tokens' => 100]));
        // Across a fallback's attempts.
        $this->assertSame(25.0, AssistantMeter::cacheReadPercent(['iterations' => [
            ['input_tokens' => 100, 'cache_read_input_tokens' => 100],
            ['input_tokens' => 200, 'cache_read_input_tokens' => 0],
        ]]));
        $this->assertNull(AssistantMeter::cacheReadPercent([]));
    }

    public function testReadCallsAreMeteredPerDay()
    {
        $this->consent();
        $stream = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":10,\"output_tokens\":1}}}\n\n"
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"find_invoices\",\"input\":{}}}\n\n"
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":1,\"content_block\":{\"type\":\"tool_use\",\"id\":\"tu_2\",\"name\":\"get_client\",\"input\":{}}}\n\n"
            ."event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"tool_use\"},\"usage\":{\"output_tokens\":20}}\n\n"
            ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";
        $this->fakeUpstream([200, $stream], [200, self::STREAM]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())->assertStatus(202);
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())->assertStatus(202);

        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(2, (int) $usage->requests);
        $this->assertSame(2, (int) $usage->reads_proposed);
        $this->assertSame(1, (int) $usage->writes_proposed);
    }

    public function testTheInputTokensPerMinuteAreLimited()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM]);
        // Below one message's estimate: the first of a minute still passes.
        config(['assistant.input_tokens_per_minute' => 1, 'assistant.requests_per_minute' => 100]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(202);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'rate_limited')
            ->assertHeader('Retry-After');

        $this->assertCount(1, $this->upstream->sent);

        // Off at 0.
        config(['assistant.input_tokens_per_minute' => 0]);
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(202);
    }

    public function testTheRequestsPerMinuteAreLimited()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        config(['assistant.requests_per_minute' => 1]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(202);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'rate_limited')
            ->assertHeader('Retry-After');

        $this->assertCount(1, $this->upstream->sent);
    }

    public function testTheSpendBreakersTrip()
    {
        $this->consent();
        $this->fakeUpstream();
        $hour = 'assistant:spend:h:'.now()->format('YmdH');
        $day = 'assistant:spend:d:'.now()->format('Ymd');
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        try {
            config(['assistant.global_hourly_cents' => 1]);
            Cache::put($hour, 10000, 3700);
            // Back at the next hour, and said so.
            $this->travelTo(now()->startOfHour()->addMinutes(20));
            Cache::put('assistant:spend:h:'.now()->format('YmdH'), 10000, 3700);
            // Said once a period, whichever test tripped it first.
            Cache::forget('assistant:paused:hourly:'.now()->addHour()->startOfHour()->format('YmdH'));
            Log::spy();
            $send()->assertStatus(503)->assertJsonPath('error_type', 'paused')->assertHeader('Retry-After', '2400');
            $send()->assertStatus(503);
            // Once.
            Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'hourly'))->once();
            Cache::forget('assistant:spend:h:'.now()->format('YmdH'));
            $this->travelBack();
            Cache::forget($hour);
            config(['assistant.global_hourly_cents' => 0]);

            config(['assistant.global_daily_cents' => 1]);
            Cache::put($day, 10000, 90000);
            // Back tomorrow.
            $send()->assertStatus(503)->assertJsonPath('error_type', 'paused')
                ->assertHeader('Retry-After', (string) (int) ceil(now()->diffInSeconds(now()->addDay()->startOfDay())));

            // Summed from the usage table, stopped replies included.
            Cache::forget($day);
            DB::table('assistant_usages')->insert([
                'account_id' => $this->account->id,
                'company_id' => $this->company->id,
                'user_id' => $this->user->id,
                'date' => now()->toDateString(),
                'cost_micros' => 4000,
                'unanswered_micros' => 6000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $send()->assertStatus(503)->assertJsonPath('error_type', 'paused');
        } finally {
            Cache::forget($hour);
            Cache::forget($day);
        }

        $this->assertCount(0, $this->upstream->sent);
    }

    public static function plans(): array
    {
        // A quarter of $14, $18, $32 and $300 a month, or of $140 and $540 a
        // year.
        return [
            'pro' => ['pro', 'month', 1, 3500000],
            'pro, more users than it is for' => ['pro', 'month', 4, 3500000],
            'pro, by the year' => ['pro', 'year', 1, 2916667],
            'enterprise' => ['enterprise', 'month', 2, 4500000],
            'enterprise, a few users' => ['enterprise', 'month', 3, 8000000],
            'enterprise, by the year' => ['enterprise', 'year', 10, 11250000],
            'enterprise, more users than any' => ['enterprise', 'month', 101, 75000000],
        ];
    }

    #[DataProvider('plans')]
    public function testAnAccountMayCostAQuarterOfItsPlanAMonth(string $plan, string $term, int $users, int $budget)
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM], [200, self::STREAM]);
        config(["assistant.daily_budget_cents.{$plan}" => 0]);
        $this->account->forceFill(['plan' => $plan, 'plan_term' => $term, 'num_users' => $users, 'plan_expires' => now()->addYear()])->save();

        $spend = function (string $date, int $cost, int $unanswered = 0) {
            DB::table('assistant_usages')->where('account_id', $this->account->id)->delete();
            // Whoever spent it.
            DB::table('assistant_usages')->insert([
                'account_id' => $this->account->id,
                'company_id' => $this->company->id + 1,
                'user_id' => $this->user->id + 1,
                'date' => $date,
                'cost_micros' => $cost,
                'unanswered_micros' => $unanswered,
            ]);
        };
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());
        $month = now()->startOfMonth();

        // Replies the user got, and those that gave them nothing.
        $spend($month->toDateString(), $budget - 100, 100);
        $refusal = $send()->assertStatus(429)->assertJsonPath('error_type', 'budget_exhausted');
        $this->assertEqualsWithDelta(now()->diffInSeconds($month->copy()->addMonth()), (int) $refusal->headers->get('Retry-After'), 60);

        $spend($month->toDateString(), $budget - 1);
        $send()->assertStatus(202);

        // Last month's is over.
        $spend($month->copy()->subDay()->toDateString(), $budget);
        $send()->assertStatus(202);

        // Turned off.
        config(['assistant.monthly_share' => 0.0]);
        $spend($month->toDateString(), $budget);
        $send()->assertStatus(202);
    }

    public function testATrialMayCostADollarInAll()
    {
        // `isTrial` is only ever true on the production server.
        config(['ninja.production' => true, 'assistant.daily_budget_cents.trial' => 0]);
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM]);
        $started = now()->subDays(5)->startOfDay();
        $this->account->forceFill(['trial_started' => $started, 'plan_paid' => null])->save();

        // Whichever month it was in, from its first day on.
        $spend = fn (Carbon $date, int $cost) => DB::table('assistant_usages')->updateOrInsert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => $date->toDateString(),
        ], ['cost_micros' => $cost]);
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        $spend($started->copy()->subDay(), 5000000);
        $spend($started, 999999);
        $send()->assertStatus(202);

        $spend($started, 1000000);
        $refusal = $send()->assertStatus(429)->assertJsonPath('error_type', 'budget_exhausted');
        $this->assertEqualsWithDelta(now()->diffInSeconds($started->copy()->addDays(14)->addHours(12)), (int) $refusal->headers->get('Retry-After'), 60);

        // Then it pays.
        $this->account->forceFill(['plan_paid' => now()])->save();
        DB::table('assistant_usages')->where('account_id', $this->account->id)->update(['cost_micros' => 0]);
        $spend(now(), 1100000);
        $send()->assertStatus(202);
    }

    public function testASelfHostedServerHasNoMonthlyLimit()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        config(['ninja.environment' => 'selfhost']);
        DB::table('assistant_usages')->insert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->toDateString(),
            'cost_micros' => 100000000,
        ]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())->assertStatus(202);
    }

    public function testOneUserMaySpendOnlyTheirShareOfTheAllowance()
    {
        $this->consent();
        $this->fakeUpstream();
        // 10 cents a day for the account, 5 for one user.
        config(['assistant.daily_budget_cents.pro' => 10, 'assistant.user_share' => 0.5]);

        DB::table('assistant_usages')->insert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->toDateString(),
            'cost_micros' => 50000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Half the account's allowance is left, none of this user's.
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'budget_exhausted');

        $this->assertCount(0, $this->upstream->sent);
    }

    public function testDeletingACompanyOrPurgingAUserGivesNoAllowanceBack()
    {
        $this->consent();
        $this->fakeUpstream();
        // 10 cents a day for the account.
        config(['assistant.daily_budget_cents.pro' => 10, 'assistant.user_share' => 0.5]);

        // 4 cents spent in another company, 6 by another user.
        $company = Company::factory()->create(['account_id' => $this->account->id]);
        $user = User::factory()->create(['account_id' => $this->account->id, 'email' => Str::random(20).'@example.com', 'phone' => null]);

        foreach ([[$company->id, $this->user->id, 40000], [$this->company->id, $user->id, 60000]] as [$company_id, $user_id, $cost]) {
            DB::table('assistant_usages')->insert([
                'account_id' => $this->account->id,
                'company_id' => $company_id,
                'user_id' => $user_id,
                'date' => now()->toDateString(),
                'cost_micros' => $cost,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $spent = fn () => (int) DB::table('assistant_usages')->where('account_id', $this->account->id)->sum('cost_micros');

        // As CompanyController::destroy() and UserRepository's purge do.
        $company->delete();
        $this->assertSame(0, Company::query()->where('id', $company->id)->count());
        $this->assertSame(100000, $spent());

        $user->forceDelete();
        $this->assertSame(0, User::withTrashed()->where('id', $user->id)->count());
        $this->assertSame(100000, $spent());

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'budget_exhausted');

        $this->assertCount(0, $this->upstream->sent);

        // The account's own deletion takes them.
        $account = Account::factory()->create();
        DB::table('assistant_usages')->where('account_id', $this->account->id)->update(['account_id' => $account->id]);
        $account->delete();
        $this->assertSame(0, DB::table('assistant_usages')->where('account_id', $account->id)->count());
    }

    public function testATrialUserMaySpendADollarADayAndAPayingOneTheirPlans()
    {
        // `isTrial` is only ever true on the production server.
        config(['ninja.production' => true]);
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM]);
        $this->account->is_trial = true;
        $this->account->trial_started = now();
        $this->account->plan_paid = null;
        $this->account->save();

        $spend = fn (int $micros) => DB::table('assistant_usages')->updateOrInsert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->toDateString(),
        ], ['cost_micros' => $micros]);
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        $spend(1000000);
        $send()->assertStatus(429)->assertJsonPath('error_type', 'budget_exhausted');

        // A cent left is enough to send one more.
        $spend(990000);
        $send()->assertStatus(202);
        $this->assertCount(1, $this->upstream->sent);

        // The account pays, and nothing clears is_trial: $1.50 on Pro.
        $this->account->plan_paid = now();
        $this->account->save();

        $spend(1490000);
        $send()->assertStatus(202);
        $this->assertCount(2, $this->upstream->sent);

        $spend(1500000);
        $send()->assertStatus(429)->assertJsonPath('error_type', 'budget_exhausted');
    }

    public function testAFlaggedOrUnverifiedAccountIsRefused()
    {
        $this->consent();
        $this->fakeUpstream();

        $this->account->is_flagged = true;
        $this->account->save();

        $this->assertSame('flagged', AssistantGate::unavailableReason($this->companyUser()));
        $this->withHeaders($this->headers())->postJson('/api/v1/refresh')
            ->assertJsonPath('data.0.assistant.available', false)
            ->assertJsonPath('data.0.assistant.reason', 'flagged');
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'assistant_disabled');

        $this->account->is_flagged = false;
        $this->account->account_sms_verified = false;
        $this->account->save();

        $this->assertSame('unverified', AssistantGate::unavailableReason($this->companyUser()));
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(403)
            ->assertJsonPath('error_type', 'assistant_disabled');

        $this->assertCount(0, $this->upstream->sent);
    }

    public function testConsentIsThrottled()
    {
        $version = (int) config('assistant.consent_version');

        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders($this->headers())->postJson('/api/v1/assistant/consent', ['version' => $version])->assertStatus(200);
        }

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/consent', ['version' => $version])
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'rate_limited')
            ->assertHeader('Retry-After');
        // Withdrawing shares the bucket.
        $this->withHeaders($this->headers())->deleteJson('/api/v1/assistant/consent')
            ->assertStatus(429)
            ->assertJsonPath('error_type', 'rate_limited');

        // The bucket is this user's own: other routes are not counted in it.
        RateLimiter::clear("assistant:consent:{$this->account->key}:{$this->user->id}");
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/consent', ['version' => $version])->assertStatus(200);
    }

    public function testAnUnknownToolsHashIsToldTheCurrentOnes()
    {
        $this->consent();
        $this->fakeUpstream();

        // Hashes an app was handed before the tools changed (a tool gained a
        // minimum version this app meets no longer, so both sets changed).
        config(['assistant.tools.get_aging_totals.min_client_version' => '5.3.0']);
        $stale_write = AssistantTools::hash(true, '5.2.0');
        $stale_read = AssistantTools::hash(false, '5.2.0');
        config(['assistant.tools' => []]);

        foreach ([$stale_write, $stale_read, 'not-a-hash'] as $hash) {
            $this->withHeaders($this->headers(['X-CLIENT-VERSION' => '5.2.0']))
                ->postJson('/api/v1/assistant/messages', ['tools_hash' => $hash] + $this->conversation())
                ->assertStatus(409)
                ->assertJsonPath('error_type', 'tools_changed')
                ->assertJsonPath('tools_hash', AssistantTools::hash(true, '5.2.0'))
                ->assertJsonPath('tools_hash_read', AssistantTools::hash(false, '5.2.0'));
        }

        // Never served a tool set in its place.
        $this->assertCount(0, $this->upstream->sent);
    }

    public function testAMessageTheUpstreamNeverServedIsNotCounted()
    {
        $this->consent();
        $this->fakeUpstream([529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}']);

        $this->read($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));

        $this->assertNull(DB::table('assistant_usages')->where('user_id', $this->user->id)->first());
    }

    public function testAnAccountThatKeepsStoppingRepliesBeforeTheyShowWaits()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        // 10 cents a day.
        config(['assistant.daily_budget_cents.pro' => 10, 'assistant.user_share' => 0.5]);
        $unanswered = fn (int $micros) => DB::table('assistant_usages')->updateOrInsert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->toDateString(),
        ], ['unanswered_micros' => $micros]);
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        // 5 of them the user's own.
        $unanswered(50000);
        $send()->assertStatus(429)->assertJsonPath('error_type', 'budget_exhausted');

        // It uses up nothing of the allowance itself.
        $unanswered(49999);
        $send()->assertStatus(202);

        // Where the allowance is unlimited, so is this.
        config(['assistant.daily_budget_cents.pro' => 0]);
        $unanswered(100000);
        $this->fakeUpstream([200, self::STREAM]);
        $send()->assertStatus(202);
    }

    public function testHostedSpendBreakersFailClosedWhenUnset()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        $hour = 'assistant:spend:h:'.now()->format('YmdH');
        $breaker = fn (string $period) => \Closure::bind(static fn () => self::breakerMicros($period), null, AssistantMeter::class)();

        config(['assistant.global_hourly_cents' => null, 'assistant.global_daily_cents' => null]);
        $this->assertSame(5000 * 10000, $breaker('hourly'));
        $this->assertSame(50000 * 10000, $breaker('daily'));

        try {
            Cache::put($hour, 5000 * 10000, 3700);
            $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
                ->assertStatus(503)
                ->assertJsonPath('error_type', 'paused');

            // Set to 0, there is no limit.
            config(['assistant.global_hourly_cents' => '0']);
            $this->assertSame(0, $breaker('hourly'));
            $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
                ->assertStatus(202);
        } finally {
            Cache::forget($hour);
        }

        // A self-hosted server, on its owner's own key, has none unless set.
        config(['ninja.environment' => 'selfhost', 'assistant.global_hourly_cents' => null]);
        $this->assertSame(0, $breaker('hourly'));
        $this->assertSame(0, $breaker('daily'));
    }

    public function testABodyPastTheByteCapIsRefusedBeforeItIsValidated()
    {
        $this->consent();
        $this->fakeUpstream();
        config(['assistant.max_input_tokens' => 100]);

        // Not even a valid request: the size is all that is read.
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', ['padding' => str_repeat('a', 401)])
            ->assertStatus(413)
            ->assertJsonPath('error_type', 'too_long');

        $this->assertCount(0, $this->upstream->sent);
    }

    public function testADenseScriptIsNotUndercounted()
    {
        // ASCII: four bytes a token.
        $this->assertSame(3, AssistantTranscript::estimateTokens('abcdefghijkl'));
        // CJK: three bytes, about a token, a character.
        $this->assertSame(4, AssistantTranscript::estimateTokens('请问发票'));
        $this->assertSame(2 + 4, AssistantTranscript::estimateTokens('{"t":"请问发票"}'));
        // Never below four bytes a token, so the byte cap refuses nothing
        // the estimate admits.
        foreach (['abc', '😀😀', 'ünïcödé', "\xff\xfe"] as $text) {
            $this->assertGreaterThanOrEqual((int) ceil(strlen($text) / 4), AssistantTranscript::estimateTokens($text));
        }

        // A message in Chinese reaches the limit at its characters: 400 of
        // them (1200 bytes, 300 tokens at four bytes a token) are past a
        // limit of 400 tokens with the rest, though well inside its byte cap.
        $this->consent();
        $this->fakeUpstream();
        config(['assistant.max_input_tokens' => 400]);

        $this->withHeaders($this->headers())
            ->call('POST', '/api/v1/assistant/messages', [], [], [], $this->transformHeadersToServerVars($this->headers(['CONTENT_TYPE' => 'application/json'])), json_encode(['text' => str_repeat('请', 400)] + $this->conversation(), JSON_UNESCAPED_UNICODE))
            ->assertStatus(413)
            ->assertJsonPath('error_type', 'too_long');
        $this->assertCount(0, $this->upstream->sent);
    }

    public function testALongClientHeaderIsCutToItsColumn()
    {
        $this->consent();

        $response = $this->withHeaders($this->headers(['X-CLIENT-VERSION' => str_repeat('5', 1000), 'X-CLIENT-PLATFORM' => str_repeat('p', 1000)]))
            ->postJson('/api/v1/assistant/writes', ['tool' => 'mark_invoices_paid', 'ids' => ['a'], 'tool_use_id' => 't', 'args_hash' => 'h'])
            ->assertStatus(200);

        $write = AssistantWrite::query()->find($this->decodePrimaryKey($response->json('write_id')));
        $this->assertSame(191, strlen($write->client_version));
        $this->assertSame(191, strlen($write->client_platform));
    }

    public function testAToolNewerThanTheAppIsLeftOutOfItsSetAndItsHash()
    {
        config(['assistant.tools.get_aging_totals.min_client_version' => '5.3.0']);

        $names = fn (?string $version) => array_column(AssistantTools::definitions(true, $version), 'name');

        $this->assertNotContains('get_aging_totals', $names('5.2.9'));
        $this->assertContains('get_aging_totals', $names('5.3.0'));
        $this->assertContains('get_aging_totals', $names('5.10.0'));
        // No version: the oldest app.
        $this->assertSame($names('5.2.9'), $names(null));
        $this->assertSame(AssistantTools::hash(true, null), AssistantTools::hash(true, '5.2.9'));
        $this->assertNotSame(AssistantTools::hash(true, '5.2.9'), AssistantTools::hash(true, '5.3.0'));
        $this->assertNotSame(AssistantTools::hash(false, '5.2.9'), AssistantTools::hash(false, '5.3.0'));

        // /refresh hands each app the hashes of its own sets, the ones
        // /assistant/messages resolves for it.
        foreach (['5.2.0', '5.3.0'] as $version) {
            $this->withHeaders($this->headers(['X-CLIENT-VERSION' => $version]))->postJson('/api/v1/refresh')
                ->assertStatus(200)
                ->assertJsonPath('data.0.assistant.tools_hash', AssistantTools::hash(true, $version))
                ->assertJsonPath('data.0.assistant.tools_hash_read', AssistantTools::hash(false, $version));

            $this->assertSame(
                $names($version),
                array_column(AssistantTools::forHash(AssistantTools::hash(true, $version), $version), 'name'),
            );
        }

        // withHeaders() keeps the last X-CLIENT-VERSION: drop it.
        $this->flushHeaders();
        $this->withHeaders($this->headers())->postJson('/api/v1/refresh')
            ->assertJsonPath('data.0.assistant.tools_hash', AssistantTools::hash(true, null));
    }

    public function testAnOldAppIsNotOfferedANewerTool()
    {
        config(['assistant.tools.get_aging_totals.min_client_version' => '5.3.0']);
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM]);

        foreach (['5.2.0' => false, '5.3.0' => true] as $version => $offered) {
            $this->withHeaders($this->headers(['X-CLIENT-VERSION' => $version]))
                ->postJson('/api/v1/assistant/messages', ['tools_hash' => AssistantTools::hash(true, $version)] + $this->conversation())
                ->assertStatus(202);

            $tools = array_column(json_decode(array_pop($this->upstream->sent), true)['tools'], 'name');
            $this->assertSame($offered, in_array('get_aging_totals', $tools, true));
        }
    }

    public function testACutTurnIsBilledTheOutputItRanWhileThinkingHidden()
    {
        $start = ['input_tokens' => 1000, 'cache_read_input_tokens' => 4000, 'output_tokens' => 1];
        $cut = fn (array $segments, float $ended_at, int $chars = 0) => AssistantMeter::cutOffMicros(
            ['usage' => $start, 'relayed_chars' => $chars, 'model' => 'claude-opus-5-5', 'segments' => $segments, 'ended_at' => $ended_at],
            'claude-opus-5-5',
            99999,
        );

        // 100 s of hidden thinking relayed nothing: at least 60 tokens a
        // second, at $20 per million, on top of message_start's input.
        $this->assertSame(4000 + 800 + 6000 * 20, $cut([['model' => 'claude-opus-5-5', 'started_at' => 1000.0, 'chars' => 0]], 1100.0));

        // Never more than max_tokens.
        $this->assertSame(4000 + 800 + 32000 * 20, $cut([['model' => 'claude-opus-5-5', 'started_at' => 1000.0, 'chars' => 0]], 3000.0));

        // What was relayed, when that is more.
        $this->assertSame(4000 + 800 + 10000 * 20, $cut([['model' => 'claude-opus-5-5', 'started_at' => 1000.0, 'chars' => 30000]], 1010.0, 30000));

        // The rate is configured.
        config(['assistant.cut_output_tokens_per_second' => 10]);
        $this->assertSame(4000 + 800 + 1000 * 20, $cut([['model' => 'claude-opus-5-5', 'started_at' => 1000.0, 'chars' => 0]], 1100.0));
    }

    public function testACutTurnAfterAFallbackIsBilledEachAttemptAtItsOwnModel()
    {
        $start = ['input_tokens' => 1000, 'cache_read_input_tokens' => 4000, 'output_tokens' => 1];
        $segments = [
            ['model' => 'claude-opus-5-5', 'started_at' => 1000.0, 'chars' => 300],
            ['model' => 'claude-opus-5', 'started_at' => 1010.0, 'chars' => 0],
        ];
        $summary = ['usage' => $start, 'relayed_chars' => 300, 'model' => 'claude-opus-5', 'segments' => $segments, 'ended_at' => 1020.0];

        // The first attempt at message_start's figures and its 10 s; the
        // fallback at the input estimate uncached and its 10 s, at its own
        // model's rates ($5 in, $25 out).
        $this->assertSame(
            (4000 + 800 + 600 * 20) + (500 * 5 + 600 * 25),
            AssistantMeter::cutOffMicros($summary, 'claude-opus-5-5', 500),
        );

        // The fallback reads the tools and the prompt uncached too.
        $this->assertSame(
            (4000 + 800 + 600 * 20) + (15500 * 5 + 600 * 25),
            AssistantMeter::cutOffMicros($summary, 'claude-opus-5-5', 500, 15000),
        );

        // With the attempts reported, those, and the last one at least what
        // it ran.
        $summary['usage'] = $start + ['iterations' => [
            ['type' => 'message', 'model' => 'claude-opus-5-5', 'input_tokens' => 1000, 'output_tokens' => 50],
            ['type' => 'fallback_message', 'model' => 'claude-opus-5', 'input_tokens' => 2000, 'output_tokens' => 10],
        ]];
        $this->assertSame(
            (1000 * 4 + 50 * 20) + (2000 * 5 + 600 * 25),
            AssistantMeter::cutOffMicros($summary, 'claude-opus-5-5', 500),
        );
    }

    public function testARefusedMessageDoesNotUseUpTheMinute()
    {
        $this->consent();
        $this->fakeUpstream();
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        $running = $this->inProgress();
        $send()->assertStatus(409)->assertJsonPath('error_type', 'message_in_progress');
        $running->delete();

        $this->assertSame(0, (int) RateLimiter::attempts('assistant:tokens:'.$this->account->key));
        $this->assertSame(0, (int) RateLimiter::attempts('assistant:'.$this->account->key));
        $this->assertCount(0, $this->upstream->sent);

        // A served one is counted.
        $this->fakeUpstream([200, self::STREAM]);
        $send()->assertStatus(202);
        $this->assertGreaterThan(0, (int) RateLimiter::attempts('assistant:tokens:'.$this->account->key));
        $this->assertSame(1, (int) RateLimiter::attempts('assistant:'.$this->account->key));
    }

    public function testTheRequestsOwnRuleFailuresAreRefusedLikeTheControllers()
    {
        $this->consent();
        $this->fakeUpstream();
        $lines = $this->turnLog();

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', ['tools_hash' => null] + $this->conversation())
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'invalid_request')
            ->assertJsonStructure(['message', 'errors' => ['tools_hash']]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', ['results' => 'none'] + $this->conversation())
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'invalid_request')
            ->assertJsonStructure(['errors' => ['results']]);

        $this->assertSame(
            [[422, 'invalid_request'], [422, 'invalid_request']],
            array_map(fn (array $line) => [$line['status'], $line['error_type']], $lines->getArrayCopy()),
        );
        $this->assertCount(0, $this->upstream->sent);
    }

    public function testRefreshNamesTheToolsTheAppIsOffered()
    {
        config(['assistant.tools.open_screen.min_client_version' => '5.3.0']);
        $tools = fn (string $version) => $this->withHeaders($this->headers(['X-CLIENT-VERSION' => $version]))
            ->postJson('/api/v1/refresh')
            ->assertStatus(200)
            ->json('data.0.assistant.tools');

        // Its own version's, the set tools_hash is of.
        $this->assertSame(array_column(AssistantTools::definitions(true, '5.2.0'), 'name'), $tools('5.2.0'));
        $this->assertNotContains('open_screen', $tools('5.2.0'));
        $this->assertContains('open_screen', $tools('5.3.0'));
        $this->assertContains('create_invoice', $tools('5.3.0'));

        // Not a change switched off on its own, which would be refused: the
        // model is sent the same set, so its hash stays.
        $offered = $tools('5.3.0');
        $hash = AssistantTools::hash(true, '5.3.0');
        $this->artisan('ninja:assistant', ['action' => 'off', '--tool' => 'email_invoices'])->assertExitCode(0);
        $this->assertSame(array_values(array_diff($offered, ['email_invoices'])), $tools('5.3.0'));
        $this->assertContains('email_invoices', $offered);
        $this->postJson('/api/v1/refresh')->assertJsonPath('data.0.assistant.tools_hash', $hash);
        $this->assertSame($offered, array_column(AssistantTools::forHash($hash, '5.3.0'), 'name'));
        $this->artisan('ninja:assistant', ['action' => 'on', '--tool' => 'email_invoices'])->assertExitCode(0);
        $this->assertSame($offered, $tools('5.3.0'));

        // No changes where none are offered.
        config(['assistant.offer_writes' => false]);
        $this->assertSame(array_column(AssistantTools::definitions(false, '5.3.0'), 'name'), $tools('5.3.0'));
    }
}
