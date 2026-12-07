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
use App\Models\AssistantWrite;
use App\Models\Company;
use App\Models\User;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantConversation;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTurn;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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
     * Every stored message of the turn a 202 [$response] started (the
     * queue runs the job at once in tests), read back through the API.
     *
     * @return array<int, array<string, mixed>>
     */
    private function turnMessages(\Illuminate\Testing\TestResponse $response): array
    {
        $response->assertStatus(202);

        return $this->withHeaders($this->headers())
            ->getJson('/api/v1/assistant/turns/'.$response->json('turn_id'))
            ->assertStatus(200)
            ->json('messages');
    }

    /**
     * The SSE text the messages' events were read from.
     *
     * @param  array<int, array<string, mixed>> $messages
     */
    private function replay(array $messages): string
    {
        $text = '';

        foreach ($messages as $message) {
            foreach ($message['events'] as $event) {
                $text .= "event: {$event['event']}\ndata: {$event['data']}\n\n";
            }
        }

        return $text;
    }

    /**
     * The last message's outcome: [status, error_type, retry_after].
     *
     * @param  array<int, array<string, mixed>> $messages
     */
    private function outcome(array $messages): array
    {
        $done = end($messages);
        $this->assertTrue($done['done']);

        return [$done['status'], $done['error_type'], $done['retry_after']];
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

    public function testSwitchesThatCanNotBeReadHideTheAssistantAndFailNoLogin()
    {
        // As between a deploy and its migration.
        config(['ninja.db.multi_db_enabled' => true, 'database.connections.db-ninja-01.database' => 'no_such_database']);
        DB::purge('db-ninja-01');

        foreach (['hosted', 'selfhost'] as $environment) {
            config(['ninja.environment' => $environment]);
            Cache::forget('assistant:switches');
            \Illuminate\Support\Once::flush();

            $availability = AssistantGate::availability($this->companyUser());

            $this->assertFalse($availability['available'], $environment);
            $this->assertSame('error', $availability['reason'], $environment);
            $this->assertSame([], $availability['tools'], $environment);
        }

        DB::purge('db-ninja-01');
        \Illuminate\Support\Once::flush();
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

    public function testRelaysTheStreamUnchangedAndMetersIt()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM, ['request-id' => 'req_1']]);

        $response = $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        $response->assertStatus(202)
            ->assertJsonPath('channel', "private-user-{$this->account->key}-{$this->user->hashed_id}")
            ->assertJsonPath('event', 'assistant.turn');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $response->json('turn_id'));

        $messages = $this->turnMessages($response);
        $this->assertSame(self::STREAM, $this->replay($messages));
        $this->assertSame(['completed', null, null], $this->outcome($messages));

        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(1, (int) $usage->requests);
        $this->assertSame(200, (int) $usage->output_tokens);
        $this->assertSame(1, (int) $usage->writes_proposed);
        // 1000 input at $4, 4000 cache reads at $0.20, 200 output at $20 per million.
        $this->assertSame(4000 + 800 + 4000, (int) $usage->cost_micros);
    }

    public function testATurnWhoseConnectionWasCutIsChargedWhatWasRelayed()
    {
        $this->consent();
        // The connection ends before the model's message_stop, after 300
        // characters of text went out.
        $partial = substr(self::STREAM, 0, strpos(self::STREAM, 'event: message_delta'))
            ."event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":1,\"delta\":{\"type\":\"text_delta\",\"text\":\"".str_repeat('a', 300)."\"}}\n\n";
        $this->fakeUpstream([200, $partial]);
        $lines = $this->turnLog();

        $messages = $this->turnMessages($this->withHeaders($this->headers())
            ->postJson('/api/v1/assistant/messages', $this->conversation()));

        // What arrived, and no error event of the server's own: the outcome
        // says the reply was cut.
        $this->assertSame($partial, $this->replay($messages));
        $this->assertSame(['failed', 'upstream_unavailable', null], $this->outcome($messages));
        $this->assertSame('upstream_cut', $lines[0]['ended_by']);

        // message_start's input: 1000 at $4 and 4000 cache reads at $0.20;
        // about 100 output tokens relayed, at $20 per million.
        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(4000 + 800 + 2000, (int) $usage->cost_micros);
        $this->assertSame(1, (int) $usage->requests);
    }

    public function testATurnTheUpstreamFailedInBandIsChargedWhatItReported()
    {
        $this->consent();
        // The upstream's own error event, after its message_start.
        $failed = substr(self::STREAM, 0, strpos(self::STREAM, 'event: content_block_start'))
            ."event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\n\n";
        $this->fakeUpstream([200, $failed]);
        $lines = $this->turnLog();

        $messages = $this->turnMessages($this->withHeaders($this->headers())
            ->postJson('/api/v1/assistant/messages', $this->conversation()));

        // The upstream's own error event is in the events, as it came.
        $this->assertSame($failed, $this->replay($messages));
        $this->assertSame(['completed', null, null], $this->outcome($messages));
        $this->assertSame('upstream_error', $lines[0]['ended_by']);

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

        // A finished turn, or one the upstream failed in band, adds nothing.
        $this->assertSame(0, AssistantMeter::cutOffMicros(['completed' => true], 'claude-opus-5-5', 500));
        $this->assertSame(0, AssistantMeter::cutOffMicros(['completed' => false, 'ended_by' => 'upstream_error'], 'claude-opus-5-5', 500));

        // A cut connection is billed what was relayed, like a stopped turn.
        $this->assertSame(4000 + 800 + 2000, AssistantMeter::cutOffMicros(
            ['completed' => false, 'ended_by' => 'upstream_cut', 'usage' => $start, 'relayed_chars' => 300, 'model' => 'claude-opus-5-5'],
            'claude-opus-5-5',
            99999,
        ));

        // The tools and the prompt (15000 tokens) are a cache read ($0.20)
        // while the turn's own usage is not known, and in it once it is.
        $cut = fn (?array $summary) => AssistantMeter::cutOffMicros($summary, 'claude-opus-5-5', 500, 0.5, 15000);
        $this->assertSame(500 * 4 + 3000, $cut(null));
        $this->assertSame(250 * 4 + 50 + 3000, $cut(['completed' => false, 'ended_by' => 'client', 'usage' => []]));
        $this->assertSame(4000 + 800 + 2000, $cut(['completed' => false, 'ended_by' => 'client', 'usage' => $start, 'relayed_chars' => 300]));
        $this->assertSame(0, $cut(['completed' => true, 'usage' => $start]));
        $this->assertSame(0, $cut(['completed' => false, 'ended_by' => 'upstream_error', 'usage' => $start]));
    }

    public function testTheWorstCaseIsPricedAtThePriciestInputRate()
    {
        // A 1h cache write ($10 on claude-opus-5) costs more than any
        // uncached input; the reply at the priciest output ($25).
        $this->assertSame(1000 * 10 + 32000 * 25, AssistantMeter::estimateMicros(1000));
    }

    public function testTheUpstreamBodyKeepsTheClientsBlocksAndAddsTheServersSettings()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);

        $raw = '{"tools_hash":"'.AssistantTools::hash(true).'","messages":['
            .'{"role":"user","content":[{"type":"text","text":"q"}]},'
            .'{"role":"assistant","content":['
            .'{"type":"thinking","thinking":"","signature":"sig"},'
            .'{"type":"redacted_thinking","data":"EmwKAhgBEgy3va3pzix/LafPsn4aDFIT2Xlxh0L5L8rLVyIwxtE3rAFBa8cr3qpPkNRj2YfWXGmKDxH4mPnZ5sQ7vB5URj"},'
            .'{"type":"fallback","from":{"model":"claude-opus-5-5"},"to":{"model":"claude-opus-5"},"extra":{"empty_list":[],"empty_object":{},"zero":0.0}},'
            .'{"type":"text","text":"Checking 💶 «totals» </p>\\u00e9"},'
            .'{"type":"tool_use","id":"tu_1","name":"get_aging_totals","input":{},"caller":{"type":"direct"}}]},'
            .'{"role":"user","content":[{"type":"tool_result","tool_use_id":"tu_1","content":"{}"}]}]}';

        $this->withHeaders($this->headers())
            ->call('POST', '/api/v1/assistant/messages', [], [], [], $this->transformHeadersToServerVars($this->headers(['CONTENT_TYPE' => 'application/json'])), $raw)
            ->assertStatus(202);

        $sent = $this->upstream->sent[0];

        // Every block, thinking, redacted_thinking and fallback included,
        // goes upstream exactly as the model produced it: compared decoded
        // to objects, so a `{}` turned `[]` (or a lost field) fails.
        $sent_messages = json_decode($sent)->messages;
        $this->assertEquals(json_decode($raw)->messages, $sent_messages);
        $this->assertInstanceOf(\stdClass::class, $sent_messages[1]->content[4]->input);
        $this->assertInstanceOf(\stdClass::class, $sent_messages[1]->content[2]->extra->empty_object);
        $this->assertSame([], $sent_messages[1]->content[2]->extra->empty_list);
        $this->assertSame(['thinking', 'redacted_thinking', 'fallback', 'text', 'tool_use'], array_column($sent_messages[1]->content, 'type'));

        $body = json_decode($sent, true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame(['type' => 'auto'], $body['tool_choice']);
        $this->assertSame('1h', $body['system'][0]['cache_control']['ttl']);
        $this->assertSame([['model' => 'claude-opus-4-8']], $body['fallbacks']);
        // Priced as itself, not as an unknown model.
        $this->assertArrayHasKey('claude-opus-4-8', config('assistant.pricing'));
        $this->assertContains('create_invoice', array_column($body['tools'], 'name'));

        config(['assistant.fallback_model' => '']);
        $this->fakeUpstream([200, self::STREAM]);
        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())->assertStatus(202);
        $this->assertArrayNotHasKey('fallbacks', json_decode($this->upstream->sent[0], true));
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
            'a tool call made by a tool' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'find_invoices', 'input' => new \stdClass(), 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 's']]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't', 'content' => 'x']]],
            ],
            'a caller that is no object' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'find_invoices', 'input' => new \stdClass(), 'caller' => 1]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't', 'content' => 'x']]],
            ],
            'a caller of no type' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'find_invoices', 'input' => new \stdClass(), 'caller' => ['type' => true]]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't', 'content' => 'x']]],
            ],
            'more than its type on a caller' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'find_invoices', 'input' => new \stdClass(), 'caller' => ['type' => 'direct', 'cache_control' => ['type' => 'ephemeral']]]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't', 'content' => 'x']]],
            ],
            'an assistant turn last' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'a']]],
            ],
        ];

        // Nested where a block-level check would not look.
        $answered = fn (array $result) => [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'find_invoices', 'input' => new \stdClass()]]],
            ['role' => 'user', 'content' => [$result + ['type' => 'tool_result', 'tool_use_id' => 't']]],
        ];
        $cases += [
            'a cache marker in a tool result part' => $answered(['content' => [['type' => 'text', 'text' => 'x', 'cache_control' => ['type' => 'ephemeral']]]]),
            'an image in a tool result' => $answered(['content' => [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AA==']]]]),
            'citations in a tool result part' => $answered(['content' => [['type' => 'text', 'text' => 'x', 'citations' => [['type' => 'char_location']]]]]),
            'a key a tool result may not carry' => $answered(['content' => 'x', 'cache_control' => null, 'source' => 'x']),
            'a document in a tool result' => $answered(['content' => [['type' => 'document', 'source' => ['type' => 'text', 'data' => 'x']]]]),
            'citations on a text block' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q', 'citations' => [['type' => 'char_location']]]]]],
            'a cache marker inside a fallback' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'fallback', 'from' => ['model' => 'a', 'cache_control' => ['type' => 'ephemeral']], 'to' => ['model' => 'b']]]],
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
            ],
            'an image inside a fallback' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
                ['role' => 'assistant', 'content' => [['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b'], 'extra' => [['type' => 'image']]]]],
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'q']]],
            ],
        ];

        foreach ($cases as $name => $messages) {
            $this->withHeaders($this->headers())
                ->postJson('/api/v1/assistant/messages', ['tools_hash' => AssistantTools::hash(true), 'messages' => $messages])
                ->assertStatus(422, $name)
                ->assertJsonPath('error_type', 'invalid_request');
        }

        // A plain tool result passes the same checks.
        $this->fakeUpstream([200, self::STREAM]);
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/assistant/messages', ['tools_hash' => AssistantTools::hash(true), 'messages' => $answered(['content' => [['type' => 'text', 'text' => 'x']], 'is_error' => false])])
            ->assertStatus(202);
        $this->assertCount(1, $this->upstream->sent);
        $this->fakeUpstream();

        $this->assertCount(0, $this->upstream->sent);
    }

    public function testAnOverloadedUpstreamIsBusyAndFreesTheStream()
    {
        $this->consent();
        $this->fakeUpstream(
            [529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'],
            [200, self::STREAM],
        );

        // Refused upstream: the turn ends `refused`, as the HTTP refusal was.
        $messages = $this->turnMessages($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));
        $this->assertSame(['refused', 'upstream_busy', 30], $this->outcome($messages));
        // The job's empty first message (it picked the turn up), then the end.
        $this->assertCount(2, $messages);
        $this->assertSame([], $messages[0]['events']);

        // The locks were released: the next turn streams.
        $messages = $this->turnMessages($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));
        $this->assertSame(['completed', null, null], $this->outcome($messages));
    }

    public function testAnUpstreamRefusalMapsToTodaysErrorTypes()
    {
        $this->consent();
        $this->fakeUpstream(
            [400, '{"type":"error","error":{"type":"invalid_request_error","message":"prompt is too long: 210000 tokens"}}'],
            [500, '{"type":"error","error":{"type":"api_error","message":"Internal"}}'],
            [429, '{"type":"error","error":{"type":"rate_limit_error","message":"Slow down"}}'],
        );
        $send = fn () => $this->turnMessages($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));

        $this->assertSame(['refused', 'too_long', null], $this->outcome($send()));
        $this->assertSame(['refused', 'upstream_unavailable', 30], $this->outcome($send()));
        $this->assertSame(['refused', 'upstream_busy', 30], $this->outcome($send()));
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

        $this->assertSame(self::STREAM, $this->replay($this->turnMessages($response)));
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
        $this->assertSame($read_only, AssistantTools::namesFor(AssistantTools::hash(false)));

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

    private function userStreamKey(): string
    {
        return "assistant:user:{$this->company->company_key}:{$this->user->id}";
    }

    public function testEveryRefusalWritesTheTurnLogLine()
    {
        $this->fakeUpstream();
        $lines = $this->turnLog();
        $headers = $this->headers(['X-CLIENT-VERSION' => '5.2.0', 'X-CLIENT-PLATFORM' => 'ios', 'X-Assistant-Session' => 'install-b']);
        $send = fn () => $this->withHeaders($headers)->postJson('/api/v1/assistant/messages', $this->conversation());

        // 403, at the gate.
        $send()->assertStatus(403);
        $this->consent();

        // 413, before anything is counted.
        config(['assistant.max_input_tokens' => 1]);
        $send()->assertStatus(413);
        config(['assistant.max_input_tokens' => 150000]);

        // 409, another install's stream holds the user's slot.
        $key = $this->userStreamKey();
        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get());
        Cache::put("{$key}:session", 'install-a', 60);
        Cache::put("{$key}:beat", time(), 30);

        try {
            $send()->assertStatus(409);
        } finally {
            $lock->release();
            Cache::forget("{$key}:beat");
        }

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
            [[403, 'consent_required'], [413, 'too_long'], [409, 'stream_in_progress'], [503, 'upstream_busy'], [429, 'rate_limited']],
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
        $this->assertSame('completed', $line['outcome']);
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
        // Below one turn's estimate: the first turn of a minute still passes.
        $estimate = (int) ceil(strlen(json_encode($this->conversation())) / 4);
        config(['assistant.input_tokens_per_minute' => $estimate - 1, 'assistant.requests_per_minute' => 100]);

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
            $send()->assertStatus(503)->assertJsonPath('error_type', 'upstream_busy')->assertHeader('Retry-After');
            Cache::forget($hour);
            config(['assistant.global_hourly_cents' => 0]);

            config(['assistant.global_daily_cents' => 1]);
            Cache::put($day, 10000, 90000);
            $send()->assertStatus(503)->assertJsonPath('error_type', 'upstream_busy');

            // The cache lost the daily counter: it is rebuilt from the usage
            // table, and still trips.
            Cache::forget($day);
            DB::table('assistant_usages')->insert([
                'account_id' => $this->account->id,
                'company_id' => $this->company->id,
                'user_id' => $this->user->id,
                'date' => now()->toDateString(),
                'cost_micros' => 10000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $send()->assertStatus(503)->assertJsonPath('error_type', 'upstream_busy');
        } finally {
            Cache::forget($hour);
            Cache::forget($day);
        }

        $this->assertCount(0, $this->upstream->sent);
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

    public function testATrialUserMaySpendADollarADay()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);
        $this->account->is_trial = true;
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
    }

    public function testTheSameInstallTakesOverItsOwnStream()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);

        // The same install's earlier stream is live (it beats), and its lock
        // frees within seconds, as a stream that was asked to stop does.
        $key = $this->userStreamKey();
        $old = (string) \Illuminate\Support\Str::uuid();
        $this->assertTrue(Cache::lock($key, 4)->get());
        Cache::put("{$key}:session", 'install-a', 60);
        Cache::put("{$key}:beat", time(), 30);
        Cache::put("{$key}:turn", $old, 60);

        $response = $this->withHeaders($this->headers(['X-Assistant-Session' => 'install-a']))
            ->postJson('/api/v1/assistant/messages', $this->conversation());

        $this->assertSame(self::STREAM, $this->replay($this->turnMessages($response)));
        // The old turn was asked to stop, as replaced...
        $this->assertSame('replaced', AssistantTurn::cancelReason($old));
        // ...and the new one never was.
        $this->assertNull(AssistantTurn::cancelReason($response->json('turn_id')));
    }

    public function testAReplacementThatCanNotTakeOverStillStopsTheOldTurn()
    {
        $this->consent();
        $this->fakeUpstream();

        // The same install's earlier turn holds its lock and does not let
        // go within the wait.
        $key = $this->userStreamKey();
        $old = (string) \Illuminate\Support\Str::uuid();
        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get());
        Cache::put("{$key}:session", 'install-a', 60);
        Cache::put("{$key}:beat", time(), 30);
        Cache::put("{$key}:turn", $old, 60);

        try {
            $this->withHeaders($this->headers(['X-Assistant-Session' => 'install-a']))
                ->postJson('/api/v1/assistant/messages', $this->conversation())
                ->assertStatus(409)
                ->assertJsonPath('error_type', 'stream_in_progress');
        } finally {
            $lock->release();
            Cache::forget("{$key}:beat");
        }

        // The install moved on: the old turn ends `replaced` when its job
        // looks (one not started yet is never sent; AssistantTurnTest).
        $this->assertSame('replaced', AssistantTurn::cancelReason($old));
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

    public function testATurnIsBilledItsInputWhenAdmittedAndSettledAfter()
    {
        $this->consent();
        config(['assistant.daily_budget_cents.pro' => 1000]);
        $meter = new AssistantMeter($this->companyUser());
        $usage = fn () => DB::table('assistant_usages')->where('user_id', $this->user->id)->first();

        [$reason, $reservation] = $meter->admit(AssistantMeter::estimateMicros(1000), AssistantMeter::provisionalMicros(1000, 'claude-opus-5-5'));

        $this->assertNull($reason);
        // Billed at once: a worker killed now still bills the input.
        $this->assertSame(1, (int) $usage()->requests);
        $this->assertSame(4000, (int) $usage()->cost_micros);

        // The reservation lives as long as the heartbeat, not the stream.
        $held = Cache::get('assistant:reserved:'.$this->account->key)[$reservation];
        $this->assertLessThanOrEqual(time() + AssistantMeter::RESERVATION_SECONDS, $held[1]);
        $this->assertLessThan(time() + (int) config('assistant.stream_seconds'), $held[1]);

        // Extended as the stream beats.
        Cache::put('assistant:reserved:'.$this->account->key, [$reservation => [$held[0], time() + 5, $held[2]]], 60);
        $meter->extend($reservation);
        $this->assertGreaterThanOrEqual(time() + AssistantMeter::RESERVATION_SECONDS - 1, Cache::get('assistant:reserved:'.$this->account->key)[$reservation][1]);

        // Settled with the difference: mostly cache reads, cheaper than the
        // provisional uncached input. Still one request.
        $cost = $meter->record(['input_tokens' => 100, 'cache_read_input_tokens' => 900, 'output_tokens' => 10], 'claude-opus-5-5', 0);
        $meter->release($reservation);

        $this->assertSame(400 + 180 + 200, $cost);
        $this->assertSame(1, (int) $usage()->requests);
        $this->assertSame($cost, (int) $usage()->cost_micros);
        $this->assertSame(100, (int) $usage()->input_tokens);
        $this->assertSame([], Cache::get('assistant:reserved:'.$this->account->key));
    }

    public function testAChargeIsSettledOnceOnTheDayItWasMade()
    {
        config(['assistant.daily_budget_cents.pro' => 1000]);
        $this->travelTo(now()->startOfDay()->addHours(23));
        $charged_on = now()->toDateString();
        $rows = fn () => DB::table('assistant_usages')->where('user_id', $this->user->id)->get();

        $meter = new AssistantMeter($this->companyUser());
        [$reason, $reservation] = $meter->admit(AssistantMeter::estimateMicros(1000), 4000);
        $this->assertNull($reason);
        $this->assertSame([$reservation => 4000], json_decode($rows()->sole()->pending_charges, true));
        $state = $meter->state();

        // Past midnight, the job that took the turn over, twice.
        $this->travel(2)->hours();

        foreach ([1, 2] as $delivery) {
            $job = AssistantMeter::restore($this->companyUser(), $state);
            $job->record(['input_tokens' => 2000], 'claude-opus-5-5', 1);
            $job->release($reservation);

            // sole(): no row of the new day's.
            $row = $rows()->sole();
            $this->assertSame($charged_on, substr($row->date, 0, 10));
            $this->assertSame(8000, (int) $row->cost_micros);
            $this->assertSame(1, (int) $row->requests);
            $this->assertSame(2000, (int) $row->input_tokens);
            $this->assertSame(1, (int) $row->writes_proposed);
            $this->assertNull($row->pending_charges);
        }
    }

    /**
     * Admits a turn while another of the same user's costs [$input_tokens]
     * and ends between the allowance being summed and the reservation.
     *
     * @return array{0: ?string, 1: ?string} What admit() answered.
     */
    private function admitAsAnotherTurnEnds(int $input_tokens): array
    {
        $other = new AssistantMeter($this->companyUser());
        [$reason, $reservation] = $other->admit(1000, 400);
        $this->assertNull($reason);
        $ended = false;

        // The user's sum is the last one read before the lock.
        DB::listen(function ($query) use ($other, $reservation, $input_tokens, &$ended) {
            if (! $ended && str_contains($query->sql, 'sum(') && str_contains($query->sql, 'user_id')) {
                $ended = true;
                $other->record(['input_tokens' => $input_tokens], 'claude-opus-5-5', 0);
                $other->release($reservation);
            }
        });

        $answer = (new AssistantMeter($this->companyUser()))->admit(1000, 400);
        $this->assertTrue($ended);

        return $answer;
    }

    public function testATurnThatEndsWhileAnotherIsAdmittedIsCounted()
    {
        $key = 'assistant:reserved:'.$this->account->key;
        $usage = fn () => DB::table('assistant_usages')->where('account_id', $this->account->id);

        // It spent the account's allowance (10 cents).
        config(['assistant.daily_budget_cents.pro' => 10, 'assistant.user_share' => 1]);
        $this->assertSame(['budget_exhausted', null], $this->admitAsAnotherTurnEnds(25000));
        // Its own reservation is dropped, and nothing charged.
        $this->assertSame([], Cache::get($key));
        $this->assertSame(1, (int) $usage()->sum('requests'));
        $this->assertSame(100000, (int) $usage()->sum('cost_micros'));

        // It spent the user's share of it.
        $usage()->delete();
        config(['assistant.user_share' => 0.5]);
        $this->assertSame(['budget_exhausted', null], $this->admitAsAnotherTurnEnds(12500));
        $this->assertSame([], Cache::get($key));

        // What it spent and a third turn holds add up to the allowance.
        $usage()->delete();
        config(['assistant.user_share' => 1]);
        Cache::put($key, ['third' => [60000, time() + 120, 0]], 120);
        $this->assertSame(['busy', null], $this->admitAsAnotherTurnEnds(12500));
        $this->assertSame(['third'], array_keys(Cache::get($key)));

        // It left enough.
        Cache::forget($key);
        $usage()->delete();
        $this->assertNull($this->admitAsAnotherTurnEnds(1000)[0]);
        $this->assertSame(4400, (int) $usage()->sum('cost_micros'));
    }

    public function testATurnTheUpstreamNeverServedIsNotBilled()
    {
        $this->consent();
        $this->fakeUpstream([529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}']);

        $messages = $this->turnMessages($this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation()));
        $this->assertSame(['refused', 'upstream_busy', 30], $this->outcome($messages));

        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) ($usage->requests ?? 0));
        $this->assertSame(0, (int) ($usage->cost_micros ?? 0));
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
                ->assertJsonPath('error_type', 'upstream_busy');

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
        $this->assertSame(3, AssistantConversation::estimateTokens('abcdefghijkl'));
        // CJK: three bytes, about a token, a character.
        $this->assertSame(4, AssistantConversation::estimateTokens('请问发票'));
        $this->assertSame(2 + 4, AssistantConversation::estimateTokens('{"t":"请问发票"}'));
        // Never below four bytes a token, so the byte cap refuses nothing
        // the estimate admits.
        foreach (['abc', '😀😀', 'ünïcödé', "\xff\xfe"] as $text) {
            $this->assertGreaterThanOrEqual((int) ceil(strlen($text) / 4), AssistantConversation::estimateTokens($text));
        }

        // A conversation in Chinese reaches the limit at its characters: 400
        // of them (1200 bytes, 300 tokens at four bytes a token) are past a
        // limit of 400 tokens with the rest of the body, though well inside
        // its byte cap.
        $this->consent();
        $this->fakeUpstream();
        $messages = [['role' => 'user', 'content' => [['type' => 'text', 'text' => str_repeat('请', 400)]]]];
        config(['assistant.max_input_tokens' => 400]);

        $this->withHeaders($this->headers())
            ->call('POST', '/api/v1/assistant/messages', [], [], [], $this->transformHeadersToServerVars($this->headers(['CONTENT_TYPE' => 'application/json'])), json_encode(['tools_hash' => AssistantTools::hash(true), 'messages' => $messages], JSON_UNESCAPED_UNICODE))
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
                AssistantTools::namesFor(AssistantTools::hash(true, $version), $version),
            );
        }

        // withHeaders() keeps the last X-CLIENT-VERSION: drop it.
        $this->flushHeaders();
        $this->withHeaders($this->headers())->postJson('/api/v1/refresh')
            ->assertJsonPath('data.0.assistant.tools_hash', AssistantTools::hash(true, null));
    }

    public function testAnOldAppIsNotOfferedANewerToolNorMayItCallIt()
    {
        config(['assistant.tools.get_aging_totals.min_client_version' => '5.3.0']);
        $this->consent();
        $this->fakeUpstream([200, self::STREAM], [200, self::STREAM]);

        $calling = fn (string $version) => [
            'tools_hash' => AssistantTools::hash(true, $version),
            'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'How much am I owed?']]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'get_aging_totals', 'input' => new \stdClass()]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'tu_1', 'content' => '{}']]],
            ],
        ];

        // An old app's conversation is sent the set without the tool.
        $this->withHeaders($this->headers(['X-CLIENT-VERSION' => '5.2.0']))
            ->postJson('/api/v1/assistant/messages', ['tools_hash' => AssistantTools::hash(true, '5.2.0')] + $this->conversation())
            ->assertStatus(202);
        $this->assertNotContains('get_aging_totals', array_column(json_decode($this->upstream->sent[0], true)['tools'], 'name'));

        // A call to it is refused like a call to an unknown tool.
        $this->withHeaders($this->headers(['X-CLIENT-VERSION' => '5.2.0']))
            ->postJson('/api/v1/assistant/messages', $calling('5.2.0'))
            ->assertStatus(422);
        $this->assertCount(1, $this->upstream->sent);

        // A new enough app is offered it and may call it.
        $this->withHeaders($this->headers(['X-CLIENT-VERSION' => '5.3.0']))
            ->postJson('/api/v1/assistant/messages', $calling('5.3.0'))
            ->assertStatus(202);
        $this->assertContains('get_aging_totals', array_column(json_decode($this->upstream->sent[1], true)['tools'], 'name'));
    }

    public function testAReservationOutlivesABlockedWriteAndALapsedOneIsPutBack()
    {
        // Between two extensions at worst: the interval, plus one write
        // blocked for nginx's send_timeout (60 s), with room to spare.
        $this->assertGreaterThanOrEqual(AssistantMeter::EXTEND_SECONDS + 60 + 30, AssistantMeter::RESERVATION_SECONDS);

        $this->consent();
        config(['assistant.daily_budget_cents.pro' => 1000]);
        $key = 'assistant:reserved:'.$this->account->key;
        $meter = new AssistantMeter($this->companyUser());
        $reserve = AssistantMeter::estimateMicros(1000);

        [$reason, $reservation] = $meter->admit($reserve, AssistantMeter::provisionalMicros(1000, 'claude-opus-5-5'));
        $this->assertNull($reason);

        // It lapsed (or the cache lost it) while the stream still ran: the
        // stream's next extension puts it back, whole.
        Cache::put($key, [], 60);
        $meter->extend($reservation);
        $held = Cache::get($key)[$reservation];
        $this->assertSame($reserve, $held[0]);
        $this->assertSame($this->user->id, $held[2]);
        $this->assertGreaterThanOrEqual(time() + AssistantMeter::RESERVATION_SECONDS - 1, $held[1]);

        // Another meter's reservation is only ever refreshed, never made up.
        (new AssistantMeter($this->companyUser()))->extend('not-mine');
        $this->assertArrayNotHasKey('not-mine', Cache::get($key));

        // Released, a late extension does not bring it back.
        $meter->release($reservation);
        $meter->extend($reservation);
        $this->assertSame([], Cache::get($key));
        $meter->refund();
    }

    public function testACutTurnIsBilledTheOutputItRanWhileThinkingHidden()
    {
        $start = ['input_tokens' => 1000, 'cache_read_input_tokens' => 4000, 'output_tokens' => 1];
        $cut = fn (array $segments, float $ended_at, int $chars = 0) => AssistantMeter::cutOffMicros(
            ['completed' => false, 'ended_by' => 'client', 'usage' => $start, 'relayed_chars' => $chars, 'model' => 'claude-opus-5-5', 'segments' => $segments, 'ended_at' => $ended_at],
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

        foreach (['deadline', 'replaced', 'upstream_cut'] as $ended_by) {
            $this->assertSame(4000 + 800 + 600 * 20, AssistantMeter::cutOffMicros(
                ['completed' => false, 'ended_by' => $ended_by, 'usage' => $start, 'relayed_chars' => 0, 'model' => 'claude-opus-5-5', 'segments' => [['model' => 'claude-opus-5-5', 'started_at' => 1000.0, 'chars' => 0]], 'ended_at' => 1010.0],
                'claude-opus-5-5',
                99999,
            ), $ended_by);
        }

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
        $summary = ['completed' => false, 'ended_by' => 'client', 'usage' => $start, 'relayed_chars' => 300, 'model' => 'claude-opus-5', 'segments' => $segments, 'ended_at' => 1020.0];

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
            AssistantMeter::cutOffMicros($summary, 'claude-opus-5-5', 500, null, 15000),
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

    public function testATurnStoppedBeforeItStartedIsBilledAtACacheWeightedRate()
    {
        $this->consent();
        $unstarted = ['completed' => false, 'ended_by' => 'client', 'usage' => []];

        // The default: 80% cache reads ($0.20) and 20% uncached input ($4),
        // about a quarter of the uncached provisional charge.
        $this->assertEqualsWithDelta(1000 * (0.8 * 0.2 + 0.2 * 4), AssistantMeter::cutOffMicros($unstarted, 'claude-opus-5-5', 1000), 1);
        $this->assertSame(AssistantMeter::unstartedMicros(1000, 'claude-opus-5-5', 0.5), AssistantMeter::cutOffMicros($unstarted, 'claude-opus-5-5', 1000, 0.5));

        // A relay that never returned (and a killed worker's provisional
        // charge) stays uncached.
        $this->assertSame(1000 * 4, AssistantMeter::cutOffMicros(null, 'claude-opus-5-5', 1000));

        // The account's own recent share, once it has enough usage.
        $meter = new AssistantMeter($this->companyUser());
        $this->assertNull($meter->cacheReadShare());
        $this->assertSame(AssistantMeter::unstartedMicros(1000, 'claude-opus-5-5'), $meter->cutOff($unstarted, 'claude-opus-5-5', 1000));

        DB::table('assistant_usages')->insert([
            'account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->subDay()->toDateString(),
            'input_tokens' => 25000,
            'cache_read_tokens' => 70000,
            'cache_write_tokens' => 5000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertEqualsWithDelta(0.7, $meter->cacheReadShare(), 0.0001);
        $this->assertSame(AssistantMeter::unstartedMicros(1000, 'claude-opus-5-5', $meter->cacheReadShare()), $meter->cutOff($unstarted, 'claude-opus-5-5', 1000));

        // Only to bill it more: short turns are nearly all tools and prompt,
        // read from the cache, and say nothing of a long conversation's.
        DB::table('assistant_usages')->where('account_id', $this->account->id)->update(['input_tokens' => 200, 'cache_read_tokens' => 29880, 'cache_write_tokens' => 0]);
        $this->assertGreaterThan(0.99, $meter->cacheReadShare());
        $this->assertSame(AssistantMeter::unstartedMicros(150000, 'claude-opus-5-5'), $meter->cutOff($unstarted, 'claude-opus-5-5', 150000));
    }

    public function testARefusedTurnDoesNotSpendTheMinutesBudgets()
    {
        $this->consent();
        $this->fakeUpstream();
        config(['assistant.daily_budget_cents.pro' => 10]);
        $send = fn () => $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation());

        // Refused for a turn in flight that holds the allowance.
        Cache::put('assistant:reserved:'.$this->account->key, ['other' => [100000, time() + 120, 999]], 120);
        $send()->assertStatus(409)->assertJsonPath('error_type', 'stream_in_progress');
        Cache::forget('assistant:reserved:'.$this->account->key);

        // Refused for another install's stream.
        $key = $this->userStreamKey();
        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get());
        Cache::put("{$key}:session", 'install-a', 60);
        Cache::put("{$key}:beat", time(), 30);

        try {
            $send()->assertStatus(409)->assertJsonPath('error_type', 'stream_in_progress');
        } finally {
            $lock->release();
            Cache::forget("{$key}:beat");
        }

        $this->assertSame(0, (int) RateLimiter::attempts('assistant:tokens:'.$this->account->key));
        $this->assertSame(0, (int) RateLimiter::attempts('assistant:'.$this->account->key));
        $this->assertCount(0, $this->upstream->sent);

        // A served turn is counted.
        config(['assistant.daily_budget_cents.pro' => 1000]);
        $this->fakeUpstream([200, self::STREAM]);
        $send()->assertStatus(202);
        $this->assertGreaterThan(0, (int) RateLimiter::attempts('assistant:tokens:'.$this->account->key));
        $this->assertSame(1, (int) RateLimiter::attempts('assistant:'.$this->account->key));
    }

    public function testAChargeTheCacheFailedAfterIsTakenBack()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);

        // The usage row is written, then the spend counter's cache fails.
        Cache::extend('assistant_failing', fn () => Cache::repository(new class () extends \Illuminate\Cache\ArrayStore {
            public function increment($key, $value = 1)
            {
                if (str_contains($key, 'assistant:spend:')) {
                    throw new \RuntimeException('The cache went away.');
                }

                return parent::increment($key, $value);
            }
        }));
        config(['cache.stores.assistant_failing' => ['driver' => 'assistant_failing']]);
        Cache::setDefaultDriver('assistant_failing');

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(503)
            ->assertJsonPath('error_type', 'upstream_busy');

        // Never sent, never billed, nothing held.
        $this->assertCount(0, $this->upstream->sent);
        $usage = DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
        $this->assertSame(0, (int) ($usage->requests ?? 0));
        $this->assertSame(0, (int) ($usage->cost_micros ?? 0));
        $this->assertSame([], Cache::get('assistant:reserved:'.$this->account->key, []));
    }

    public function testTheLocksAreReleasedInTheReverseOrderTheyWereTaken()
    {
        $this->consent();
        $this->fakeUpstream([200, self::STREAM]);

        $released = [];
        Event::listen(\Illuminate\Cache\Events\ForgettingKey::class, function ($event) use (&$released) {
            if (str_ends_with($event->key, ':beat')) {
                $released[] = $event->key;
            }
        });

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', $this->conversation())
            ->assertStatus(202);

        // Server, account, then user: a same-session takeover waits on the
        // user lock alone, and must find the other two free once it has it.
        $this->assertCount(3, $released);
        $this->assertStringStartsWith('assistant:streams:', $released[0]);
        $this->assertStringStartsWith('assistant:account:', $released[1]);
        $this->assertSame($this->userStreamKey().':beat', $released[2]);
    }

    public function testTheRequestsOwnRuleFailuresAreRefusedLikeTheControllers()
    {
        $this->consent();
        $this->fakeUpstream();
        $lines = $this->turnLog();

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', ['messages' => $this->conversation()['messages']])
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'invalid_request')
            ->assertJsonStructure(['message', 'errors' => ['tools_hash']]);

        $this->withHeaders($this->headers())->postJson('/api/v1/assistant/messages', ['tools_hash' => AssistantTools::hash(true), 'messages' => 'none'])
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'invalid_request')
            ->assertJsonStructure(['errors' => ['messages']]);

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
        $this->assertSame($offered, AssistantTools::namesFor($hash, '5.3.0'));
        $this->artisan('ninja:assistant', ['action' => 'on', '--tool' => 'email_invoices'])->assertExitCode(0);
        $this->assertSame($offered, $tools('5.3.0'));

        // No changes where none are offered.
        config(['assistant.offer_writes' => false]);
        $this->assertSame(array_column(AssistantTools::definitions(false, '5.3.0'), 'name'), $tools('5.3.0'));
    }
}
