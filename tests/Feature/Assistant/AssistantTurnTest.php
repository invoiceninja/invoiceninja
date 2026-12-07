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

use App\Events\Assistant\AssistantTurnUpdated;
use App\Jobs\Assistant\StreamAssistantTurn;
use App\Jobs\Assistant\SweepAssistantTurns;
use App\Models\Account;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantConversation;
use App\Services\Assistant\AssistantLocks;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTurn;
use App\Services\Assistant\AssistantTurnStream;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A turn's delivery: App\Jobs\Assistant\StreamAssistantTurn, the
 * `assistant.turn` socket messages, and GET / DELETE /assistant/turns.
 */
class AssistantTurnTest extends TestCase
{
    use AssistantTestData;
    use DatabaseTransactions;

    private FakeAnthropicClient $upstream;

    /** Words of the conversation and the reply that must never be logged. */
    private const SECRET_QUESTION = 'Which invoices are overdue?';

    private const SECRET_REPLY = 'Acme owes 4200';

    private const START = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":1000,\"cache_read_input_tokens\":4000,\"output_tokens\":1}}}\n\n";

    private const END = "event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"output_tokens\":200}}\n\n"
        ."event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssistant();
        $this->consent();

        Cache::forget('assistant:turns:pending');
        config(['broadcasting.default' => 'log']);
    }

    protected function tearDown(): void
    {
        $this->tearDownAssistant();
        Cache::forget('assistant:turns:pending');

        parent::tearDown();
    }

    /**
     * @param  array{0: int, 1: string|\Closure, 2?: array<string, string>} ...$responses
     */
    private function fakeUpstream(array ...$responses): void
    {
        $this->upstream = new FakeAnthropicClient($responses);
        $this->app->instance(AnthropicClient::class, $this->upstream);
    }

    private function send(array $headers = [], bool $include_writes = true): TestResponse
    {
        return $this->withHeaders($this->headers() + $headers)->postJson('/api/v1/assistant/messages', [
            'tools_hash' => AssistantTools::hash($include_writes),
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => self::SECRET_QUESTION]]]],
        ]);
    }

    private function read(string $turn_id, int $after = 0): TestResponse
    {
        return $this->withHeaders($this->headers())->getJson("/api/v1/assistant/turns/{$turn_id}?after={$after}");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function messages(TestResponse $response): array
    {
        $response->assertStatus(202);

        return $this->read($response->json('turn_id'))->assertStatus(200)->json('messages');
    }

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

    private function outcome(array $messages): array
    {
        $done = end($messages);
        $this->assertTrue($done['done']);

        return [$done['status'], $done['error_type'], $done['retry_after']];
    }

    private function delta(string $text): string
    {
        return "event: content_block_delta\ndata: ".json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]])."\n\n";
    }

    /**
     * A reply of [$count] text deltas of [$size] characters each.
     */
    private function reply(int $count, int $size): string
    {
        $stream = self::START;

        for ($i = 0; $i < $count; $i++) {
            $stream .= $this->delta(str_pad((string) $i, $size, 'a'));
        }

        return $stream.self::END;
    }

    private function userKey(): string
    {
        return "assistant:user:{$this->company->company_key}:{$this->user->id}";
    }

    private function usage(): ?object
    {
        return DB::table('assistant_usages')->where('user_id', $this->user->id)->first();
    }

    /**
     * Every log line, message and context, as text.
     */
    private function logs(): \ArrayObject
    {
        $lines = new \ArrayObject();

        Log::listen(function (MessageLogged $log) use ($lines) {
            $lines[] = $log->message.' '.json_encode($log->context);
        });

        return $lines;
    }

    /**
     * The heartbeat keys forgotten, in order (each lock clears its own as it
     * is released).
     */
    private function beatsForgotten(): \ArrayObject
    {
        $keys = new \ArrayObject();

        Event::listen(ForgettingKey::class, function (ForgettingKey $event) use ($keys) {
            if (str_ends_with($event->key, ':beat')) {
                $keys[] = $event->key;
            }
        });

        return $keys;
    }

    private function assertNothingHeld(): void
    {
        $this->assertSame([], Cache::get('assistant:reserved:'.$this->account->key, []));

        foreach ([$this->userKey(), "assistant:account:{$this->account->key}:0", 'assistant:streams:0'] as $name) {
            $this->assertFalse(Cache::has("{$name}:beat"), $name);
            $lock = Cache::lock($name, 1);
            $this->assertTrue($lock->get(), $name);
            $lock->release();
        }
    }

    private function assertNoContent(\ArrayObject $logs): void
    {
        $text = implode("\n", $logs->getArrayCopy());

        $this->assertStringNotContainsString('overdue', $text);
        $this->assertStringNotContainsString(self::SECRET_REPLY, $text);
    }

    /**
     * The turn's queued job, with the job faked on the bus.
     */
    private function queued(): StreamAssistantTurn
    {
        // On the sync connection (the tests'), dispatched after the response.
        /** @var StreamAssistantTurn $job */
        $job = Bus::dispatched(StreamAssistantTurn::class)->merge(Bus::dispatchedAfterResponse(StreamAssistantTurn::class))->last();
        $this->assertNotNull($job);

        return $job;
    }

    public function testAnAdmittedTurnIsQueuedHoldingItsLocksAndNotItsConversation()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.$this->delta(self::SECRET_REPLY).self::END]);
        config(['assistant.queue' => 'assistant']);

        $response = $this->send()->assertStatus(202)
            ->assertJsonPath('channel', "private-user-{$this->account->key}-{$this->user->hashed_id}")
            ->assertJsonPath('event', 'assistant.turn');

        $job = $this->queued();
        $this->assertSame($response->json('turn_id'), $job->turn_id);
        $this->assertSame(1, $job->tries);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame((int) config('assistant.stream_seconds') + 30, $job->timeout);
        $this->assertSame('assistant', $job->queue);
        // Nothing of the conversation in the payload (nor a failed job's row).
        $this->assertStringNotContainsString('overdue', serialize($job));

        // Admitted: the locks, the reservation and the input's charge are
        // held for the job, and nothing was sent yet.
        $this->assertTrue(Cache::has($this->userKey().':beat'));
        $this->assertFalse(Cache::lock($this->userKey(), 1)->get());
        $this->assertCount(1, Cache::get('assistant:reserved:'.$this->account->key));
        $this->assertSame(1, (int) $this->usage()->requests);
        $this->assertCount(0, $this->upstream->sent);
        $this->read($job->turn_id)->assertStatus(200)->assertJsonPath('messages', [])->assertJsonPath('done', false);

        // A worker takes the locks over by their owners and runs the turn.
        $job->handle();

        $messages = $this->read($job->turn_id)->json('messages');
        $this->assertSame(['completed', null, null], $this->outcome($messages));
        $this->assertStringContainsString(self::SECRET_REPLY, $this->replay($messages));
        $this->assertCount(1, $this->upstream->sent);
        $this->assertNothingHeld();
        // 1000 input at $4, 4000 cache reads at $0.20, 200 output at $20 per million.
        $this->assertSame(4000 + 800 + 4000, (int) $this->usage()->cost_micros);
        $this->assertSame(1, (int) $this->usage()->requests);
    }

    public function testATurnThatCanNotBeQueuedIsRefundedAndReleased()
    {
        $this->fakeUpstream();
        $logs = $this->logs();
        $released = $this->beatsForgotten();
        config(['queue.default' => 'redis']);
        $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new \RuntimeException('queue down '.self::SECRET_QUESTION)));

        $this->send()
            ->assertStatus(503)
            ->assertJsonPath('error_type', 'upstream_unavailable')
            ->assertHeader('Retry-After');

        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(0, (int) ($this->usage()->requests ?? 0));
        $this->assertSame(0, (int) ($this->usage()->cost_micros ?? 0));
        $this->assertCount(3, $released);
        $this->assertNothingHeld();
        $this->assertNull(Cache::get($this->userKey().':turn'));
        $this->assertSame([], AssistantTurn::takeOverdue(-1));
        $this->assertStringContainsString('"queue_error":"RuntimeException"', implode("\n", $logs->getArrayCopy()));
        $this->assertNoContent($logs);
    }

    public function testATurnThatCanNotBeStoredIsRefundedAndReleased()
    {
        $this->fakeUpstream();
        $logs = $this->logs();
        Cache::extend('assistant_failing', fn () => Cache::repository(new class () extends \Illuminate\Cache\ArrayStore {
            public function put($key, $value, $seconds)
            {
                if (str_ends_with($key, ':body')) {
                    throw new \RuntimeException("The cache could not store {$value}");
                }

                return parent::put($key, $value, $seconds);
            }
        }));
        config(['cache.stores.assistant_failing' => ['driver' => 'assistant_failing']]);
        Cache::setDefaultDriver('assistant_failing');

        $this->send()->assertStatus(503)->assertJsonPath('error_type', 'upstream_unavailable');

        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(0, (int) ($this->usage()->requests ?? 0));
        $this->assertSame(0, (int) ($this->usage()->cost_micros ?? 0));
        $this->assertNothingHeld();
        $this->assertNoContent($logs);
    }

    public function testANumberTooBigToSendIsRefusedBeforeAnythingIsHeld()
    {
        $this->fakeUpstream();

        // PHP reads it as infinity, which JSON can not write.
        $raw = '{"tools_hash":"'.AssistantTools::hash(true).'","messages":['
            .'{"role":"user","content":[{"type":"text","text":"q"}]},'
            .'{"role":"assistant","content":[{"type":"tool_use","id":"t","name":"find_invoices","input":{"page":1e999}}]},'
            .'{"role":"user","content":[{"type":"tool_result","tool_use_id":"t","content":"x"}]}]}';

        $this->call('POST', '/api/v1/assistant/messages', [], [], [], $this->transformHeadersToServerVars($this->headers(['CONTENT_TYPE' => 'application/json'])), $raw)
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'invalid_request');

        $this->assertCount(0, $this->upstream->sent);
        $this->assertNull($this->usage());
        $this->assertNothingHeld();
    }

    public function testTheMessagesAreBroadcastOnTheUsersChannelAsStored()
    {
        config(['broadcasting.default' => 'pusher']);
        Event::fake([AssistantTurnUpdated::class]);
        $logs = $this->logs();
        // Data the client must get byte for byte: escaped slashes and
        // unicode, a signature, an empty input object.
        $stream = self::START
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"thinking\",\"thinking\":\"\",\"signature\":\"\"}}\n\n"
            ."event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"signature_delta\",\"signature\":\"EqQBCgIYAhIM1gbcDa9GJwZA2b3hGgxBdjrkzLoky3dl1pkiMOYds+/x0z\\/e==\"}}\n\n"
            ."event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":1,\"delta\":{\"type\":\"text_delta\",\"text\":\"".self::SECRET_REPLY." \\u00e9 \u{1F4B6} <\\/p>\"}}\n\n"
            ."event: content_block_start\ndata: {\"type\":\"content_block_start\",\"index\":2,\"content_block\":{\"type\":\"tool_use\",\"id\":\"tu_1\",\"name\":\"find_invoices\",\"input\":{},\"caller\":{\"type\":\"direct\"}}}\n\n"
            ."event: ping\ndata: {\"type\": \"ping\"}\n\n"
            .self::END;
        $this->fakeUpstream([200, $stream]);

        $messages = $this->messages($this->send());

        // Byte for byte, and no upstream ping.
        $this->assertSame(str_replace("event: ping\ndata: {\"type\": \"ping\"}\n\n", '', $stream), $this->replay($messages));

        $broadcast = [];
        Event::assertDispatched(AssistantTurnUpdated::class, function (AssistantTurnUpdated $event) use (&$broadcast) {
            $this->assertSame("private-user-{$this->account->key}-{$this->user->hashed_id}", $event->broadcastOn()[0]->name);
            $this->assertSame('assistant.turn', $event->broadcastAs());
            $broadcast[] = $event->broadcastWith();

            return true;
        });

        // Every message went out as it was stored, numbered without a gap.
        $this->assertSame($messages, $broadcast);
        $this->assertSame(range(1, count($messages)), array_column($messages, 'seq'));
        $this->assertSame(['completed', null, null], $this->outcome($messages));
        $this->assertNoContent($logs);
    }

    public function testNothingIsBroadcastWithoutASocketServer()
    {
        // The log broadcaster would write the conversation to the log.
        Event::fake([AssistantTurnUpdated::class]);
        $logs = $this->logs();
        $this->fakeUpstream([200, self::START.$this->delta(self::SECRET_REPLY).self::END]);

        $messages = $this->messages($this->send());

        Event::assertNotDispatched(AssistantTurnUpdated::class);
        $this->assertSame(['completed', null, null], $this->outcome($messages));
        $this->assertNoContent($logs);
    }

    public function testABroadcastThatFailsIsDroppedAndLoggedOnceWithoutContent()
    {
        Broadcast::extend('failing', fn () => new class () extends Broadcaster {
            public function auth($request)
            {
            }

            public function validAuthenticationResponse($request, $result)
            {
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new \RuntimeException('Pusher said no to '.json_encode($payload));
            }
        });
        config(['broadcasting.connections.failing' => ['driver' => 'failing'], 'broadcasting.default' => 'failing', 'assistant.message_max_bytes' => 700]);
        $logs = $this->logs();
        $stream = self::START.$this->delta(self::SECRET_REPLY).$this->reply(10, 200);
        $this->fakeUpstream([200, $stream]);

        $messages = $this->messages($this->send());

        // The cache has it all.
        $this->assertGreaterThan(2, count($messages));
        $this->assertSame($stream, $this->replay($messages));
        $failures = array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'assistant broadcast failed'));
        $this->assertCount(1, $failures);
        $this->assertStringStartsWith('assistant broadcast failed: RuntimeException', reset($failures));
        $this->assertNoContent($logs);
    }

    public function testASlowSocketServerIsLeftAlone()
    {
        $broadcaster = new class () extends Broadcaster {
            public int $sent = 0;

            public bool $fails = false;

            public function auth($request)
            {
            }

            public function validAuthenticationResponse($request, $result)
            {
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->sent++;
                usleep(5000);

                if ($this->fails) {
                    throw new \RuntimeException('timed out');
                }
            }
        };
        Broadcast::extend('slow', fn () => $broadcaster);
        config(['broadcasting.connections.slow' => ['driver' => 'slow'], 'broadcasting.default' => 'slow', 'assistant.message_max_bytes' => 700]);

        foreach ([[2000, false], [2000, true], [1, false], [1, true]] as [$slow_ms, $fails]) {
            config(['assistant.broadcast_slow_ms' => $slow_ms]);
            $broadcaster->sent = 0;
            $broadcaster->fails = $fails;
            Cache::forget('assistant:socket_slow');
            $stream = $this->reply(10, 200);
            $this->fakeUpstream([200, $stream]);

            $messages = $this->messages($this->send());

            // Whatever the socket did, the client polls it all.
            $this->assertSame($stream, $this->replay($messages));
            $this->assertSame(['completed', null, null], $this->outcome($messages));
            $this->assertGreaterThan(2, count($messages));
            // A quick failure costs nothing: the next message is tried.
            $this->assertSame($slow_ms === 1 ? 1 : count($messages), $broadcaster->sent);
        }

        // Nor does the next turn wait for it.
        $broadcaster->sent = 0;
        $this->fakeUpstream([200, self::START.self::END]);
        $this->messages($this->send());
        $this->assertSame(0, $broadcaster->sent);

        Cache::forget('assistant:socket_slow');
    }

    public function testEventsAreBatchedUnderTheMessageLimit()
    {
        config(['broadcasting.default' => 'pusher', 'assistant.message_max_bytes' => 700]);
        Event::fake([AssistantTurnUpdated::class]);
        $stream = $this->reply(30, 100);
        $this->fakeUpstream([200, $stream]);

        $messages = $this->messages($this->send());

        $this->assertGreaterThan(3, count($messages));
        $this->assertSame($stream, $this->replay($messages));

        Event::assertDispatched(AssistantTurnUpdated::class, function (AssistantTurnUpdated $event) {
            $message = $event->broadcastWith();
            $this->assertLessThanOrEqual(700, strlen(json_encode($message)));
            // Only the first message (the job started) and the last may be
            // empty.
            $this->assertNotSame([], $message['events'] ?: ($message['done'] || $message['seq'] === 1 ? ['ends'] : []));

            return true;
        });
    }

    public function testAnEventTooBigForAMessageIsAnOverflowMarkerAndFetchedWhole()
    {
        config(['broadcasting.default' => 'pusher', 'assistant.message_max_bytes' => 500]);
        Event::fake([AssistantTurnUpdated::class]);
        $big = $this->delta(str_repeat('b', 1000));
        $stream = self::START.$big.self::END;
        $this->fakeUpstream([200, $stream]);

        $messages = $this->messages($this->send());

        $overflow = [];
        Event::assertDispatched(AssistantTurnUpdated::class, function (AssistantTurnUpdated $event) use (&$overflow) {
            $message = $event->broadcastWith();

            if ($message['overflow'] ?? false) {
                $overflow[] = $message;
            }

            return true;
        });

        $this->assertCount(1, $overflow);
        $this->assertSame([], $overflow[0]['events']);
        $this->assertFalse($overflow[0]['done']);

        // Stored under that seq with its real event, never split.
        $stored = $messages[$overflow[0]['seq'] - 1];
        $this->assertSame($overflow[0]['seq'], $stored['seq']);
        $this->assertArrayNotHasKey('overflow', $stored);
        $this->assertCount(1, $stored['events']);
        $this->assertSame(trim(substr($big, strpos($big, 'data: ') + 6)), $stored['events'][0]['data']);
        $this->assertSame($stream, $this->replay($messages));
    }

    public function testATurnPastItsStoreLimitEndsTooLong()
    {
        config(['assistant.message_max_bytes' => 600, 'assistant.turn_cache_max_bytes' => 2000]);
        $lines = new \ArrayObject();
        Log::listen(function (MessageLogged $log) use ($lines) {
            if ($log->message === 'assistant turn') {
                $lines[] = $log->context;
            }
        });
        $this->fakeUpstream([200, $this->reply(60, 100)]);

        $messages = $this->messages($this->send());

        $this->assertSame(['failed', 'too_long', null], $this->outcome($messages));
        $this->assertLessThanOrEqual(2000 + 200, array_sum(array_map(fn (array $message) => strlen(json_encode($message)), $messages)));
        $this->assertSame('too_long', $lines[0]['ended_by']);
        // The whole reply came in one chunk, so the upstream finished it:
        // billed what it reported (1000 input at $4, 4000 cache reads at
        // $0.20, 200 output at $20 per million), though the client is told
        // it was cut.
        $this->assertSame(4000 + 800 + 4000, (int) $this->usage()->cost_micros);
        $this->assertNothingHeld();
    }

    public function testALastBatchTheStoreCanNotHoldDoesNotReadAsCompleted()
    {
        // It fits a message, but not one that also says how the turn ended:
        // the last message goes after it, and the store has no room for it.
        config(['assistant.message_max_bytes' => 600, 'assistant.turn_cache_max_bytes' => 300]);
        $turn_id = AssistantTurn::create($this->companyUser(), 'body');
        $stream = new AssistantTurnStream($turn_id, AssistantTurn::owner($this->companyUser()), null);
        $stream->push('content_block_delta', str_repeat('a', 440));
        $stream->finish('completed');

        $this->assertSame(['failed', 'too_long', null], $this->outcome($this->read($turn_id)->json('messages')));
    }

    public function testATurnThatFillsItsStoreMidReplyIsStoppedAndBilledWhatItRan()
    {
        config(['assistant.message_max_bytes' => 600, 'assistant.turn_cache_max_bytes' => 2000]);
        // One event a pump: the relay sees the store fill and stops.
        $chunks = [self::START];

        for ($i = 0; $i < 60; $i++) {
            $chunks[] = $this->delta(str_repeat('a', 100));
        }

        $sent = 0;
        $this->fakeUpstream([200, function () use (&$chunks, &$sent) {
            $sent++;

            return array_shift($chunks) ?? null;
        }]);

        $messages = $this->messages($this->send());

        $this->assertSame(['failed', 'too_long', null], $this->outcome($messages));
        // It stopped well before the end of the reply.
        $this->assertLessThan(40, $sent);
        // message_start's input, and at least the output it ran.
        $this->assertGreaterThan(4000 + 800, (int) $this->usage()->cost_micros);
        $this->assertNothingHeld();
    }

    public function testMessagesArePagedAfterASeq()
    {
        config(['assistant.message_max_bytes' => 600]);
        $this->fakeUpstream([200, $this->reply(20, 100)]);

        $response = $this->send()->assertStatus(202);
        $turn_id = $response->json('turn_id');
        $all = $this->read($turn_id)->assertStatus(200)->assertJsonPath('done', true)->json('messages');
        $count = count($all);

        $this->assertGreaterThan(3, $count);
        $this->assertSame(range(1, $count), array_column($all, 'seq'));
        $this->assertSame(array_slice($all, 2), $this->read($turn_id, 2)->json('messages'));
        $this->assertSame([], $this->read($turn_id, $count)->json('messages'));
        $this->assertSame($all, $this->read($turn_id, -5)->json('messages'));
    }

    public function testATurnIsOnlyItsOwnersAndExpires()
    {
        $this->fakeUpstream([200, self::START.self::END]);
        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $key = AssistantTurn::key($turn_id);
        $entry = Cache::get($key);

        $this->read($turn_id)->assertStatus(200);

        // Another user's, another company's, another account's: never told
        // apart from no turn at all.
        foreach (['user_id' => $entry['user_id'] + 1, 'company_id' => $entry['company_id'] + 1, 'account_key' => 'another'] as $field => $value) {
            Cache::put($key, array_merge($entry, [$field => $value]), 60);
            $this->read($turn_id)->assertStatus(404)->assertJsonPath('error_type', 'turn_not_found');
            $this->withHeaders($this->headers())->deleteJson("/api/v1/assistant/turns/{$turn_id}")->assertStatus(404)->assertJsonPath('error_type', 'turn_not_found');
        }

        Cache::put($key, $entry, 60);
        $this->read($turn_id)->assertStatus(200);

        // Expired.
        Cache::forget($key);
        $this->read($turn_id)->assertStatus(404)->assertJsonPath('error_type', 'turn_not_found');

        // Not a turn id.
        $this->read('not-a-turn')->assertStatus(404)->assertJsonPath('error_type', 'turn_not_found');
    }

    public function testTurnReadsAreThrottledButNotMeteredOrCounted()
    {
        $this->fakeUpstream([200, self::START.self::END]);
        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $requests = (int) $this->usage()->requests;
        $attempts = (int) RateLimiter::attempts('assistant:'.$this->account->key);

        for ($i = 0; $i < 3; $i++) {
            $this->read($turn_id)->assertStatus(200);
        }

        $this->assertSame($requests, (int) $this->usage()->requests);
        $this->assertSame($attempts, (int) RateLimiter::attempts('assistant:'.$this->account->key));

        for ($i = 0; $i < 117; $i++) {
            RateLimiter::hit("assistant:turns:{$this->account->key}:{$this->user->id}", 60);
        }

        $this->read($turn_id)->assertStatus(429)->assertJsonPath('error_type', 'rate_limited')->assertHeader('Retry-After');
    }

    public function testADeletedTurnThatHasNotStartedIsCancelledAndNotBilled()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream();
        $released = $this->beatsForgotten();

        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $this->withHeaders($this->headers())->deleteJson("/api/v1/assistant/turns/{$turn_id}")->assertStatus(204);
        // Idempotent.
        $this->withHeaders($this->headers())->deleteJson("/api/v1/assistant/turns/{$turn_id}")->assertStatus(204);

        $this->queued()->handle();

        $messages = $this->read($turn_id)->json('messages');
        $this->assertSame(['cancelled', null, null], $this->outcome($messages));
        $this->assertCount(1, $messages);
        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertSame(0, (int) $this->usage()->cost_micros);
        $this->assertCount(3, $released);
        $this->assertNothingHeld();
    }

    /**
     * A stream that sends its start and some text, then asks for its own
     * turn to stop for [$reason] (as a DELETE or a replacement would, from
     * another request) and goes quiet.
     */
    private function stoppedMidReply(string $reason): \Closure
    {
        $step = 0;

        return function () use (&$step, $reason) {
            $step++;

            if ($step === 1) {
                return self::START.$this->delta(str_repeat('a', 300));
            }

            if ($step === 2) {
                AssistantTurn::cancel((string) Cache::get($this->userKey().':turn'), $reason);
            }

            return '';
        };
    }

    public function testATurnStoppedMidReplyIsCancelledAndBilledWhatItRan()
    {
        $this->fakeUpstream([200, $this->stoppedMidReply('cancelled')]);
        $lines = new \ArrayObject();
        Log::listen(function (MessageLogged $log) use ($lines) {
            if ($log->message === 'assistant turn') {
                $lines[] = $log->context;
            }
        });

        $messages = $this->messages($this->send());

        $this->assertSame(['cancelled', null, null], $this->outcome($messages));
        $this->assertSame(self::START.$this->delta(str_repeat('a', 300)), $this->replay($messages));
        $this->assertSame('client', $lines[0]['ended_by']);
        // message_start's input, and at least the 100 tokens relayed.
        $this->assertGreaterThanOrEqual(4000 + 800 + 2000, (int) $this->usage()->cost_micros);
        $this->assertNothingHeld();
    }

    public function testATurnReplacedMidReplyEndsReplaced()
    {
        $this->fakeUpstream([200, $this->stoppedMidReply('replaced')]);

        $messages = $this->messages($this->send());

        $this->assertSame(['replaced', null, null], $this->outcome($messages));
        $this->assertNothingHeld();
    }

    public function testATurnThatWaitedTooLongForAWorkerIsRefusedBusy()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END]);

        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $job = $this->queued();
        $job->requested_at -= StreamAssistantTurn::queueWaitSeconds() + 1;
        $job->handle();

        $this->assertSame(['refused', 'upstream_busy', 10], $this->outcome($this->read($turn_id)->json('messages')));
        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertNothingHeld();
    }

    public function testATurnWithNoTimeLeftToReplyIsRefusedBusy()
    {
        // A wait as long as the turn itself, as on a self-hosted server.
        config(['assistant.queue_wait_seconds' => 180, 'assistant.stream_seconds' => 180]);
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END]);

        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $job = $this->queued();
        $job->requested_at -= 160;
        $job->handle();

        $this->assertSame(['refused', 'upstream_busy', 10], $this->outcome($this->read($turn_id)->json('messages')));
        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertNothingHeld();
    }

    public function testAnUnreachableUpstreamFailsTheTurnUnbilled()
    {
        $this->app->instance(AnthropicClient::class, new class () extends AnthropicClient {
            public function send(string $body): \App\Services\Assistant\UpstreamResponse
            {
                throw new \RuntimeException('Could not resolve host');
            }
        });

        $messages = $this->messages($this->send());

        $this->assertSame(['failed', 'upstream_unavailable', 30], $this->outcome($messages));
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertNothingHeld();
    }

    public function testAJobThatThrowsReleasesEverythingOnceAndLogsNoContent()
    {
        $step = 0;
        $this->fakeUpstream([200, function () use (&$step) {
            if (++$step === 1) {
                return self::START.$this->delta(self::SECRET_REPLY);
            }

            throw new \RuntimeException('Broken while relaying '.self::SECRET_QUESTION);
        }]);
        $logs = $this->logs();
        $released = $this->beatsForgotten();

        $messages = $this->messages($this->send());

        $this->assertSame(['failed', 'upstream_unavailable', null], $this->outcome($messages));
        // The relay never returned: the provisional charge stands, once.
        $this->assertSame(1, (int) $this->usage()->requests);
        $this->assertSame(AssistantMeter::provisionalMicros($this->queuedInputTokens(), 'claude-opus-5-5', $this->sentPrefixTokens()), (int) $this->usage()->cost_micros);
        $this->assertCount(3, $released);
        $this->assertNothingHeld();
        $this->assertContains(true, array_map(fn (string $line) => str_starts_with($line, 'assistant relay failed: RuntimeException'), $logs->getArrayCopy()));
        $this->assertNoContent($logs);
    }

    /**
     * The input estimate the last turn was admitted on (its log line's
     * provisional charge is that at the input rate).
     */
    private function queuedInputTokens(): int
    {
        $raw = json_encode([
            'tools_hash' => AssistantTools::hash(true),
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => self::SECRET_QUESTION]]]],
        ]);

        return AssistantConversation::estimateTokens($raw);
    }

    /**
     * The estimate of what the server added to the last request it sent: the
     * tools and the prompt.
     */
    private function sentPrefixTokens(): int
    {
        $sent = json_decode($this->upstream->sent[array_key_last($this->upstream->sent)]);

        return AssistantConversation::estimateTokens(json_encode($sent->tools).$sent->system[0]->text);
    }

    public function testTheToolsAndThePromptAreMeteredAndAFinishedTurnIsBilledWhatItReports()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END], [200, self::START.self::END]);
        $tokens = $this->queuedInputTokens();
        $expected = $metered = [];
        $spent = 0;

        foreach (['writes' => true, 'reads' => false] as $set => $include_writes) {
            $this->send([], $include_writes)->assertStatus(202);
            $metered[$set] = [
                'charged' => (int) $this->usage()->cost_micros - $spent,
                'reserved' => array_values(Cache::get('assistant:reserved:'.$this->account->key))[0][0],
            ];

            $this->queued()->handle();
            $prefix = $this->sentPrefixTokens();

            // Charged as it is admitted: the conversation uncached ($4 per
            // million), the rest as a cache read ($0.20). Reserved: all of it
            // at the priciest input rate ($10), and a whole reply ($25).
            $expected[$set] = [
                'charged' => (int) ceil($tokens * 4 + $prefix * 0.2),
                'reserved' => ($tokens + $prefix) * 10 + 32000 * 25,
            ];

            // Finished, it costs what it reported: 1000 input at $4, 4000
            // cache reads at $0.20, 200 output at $20.
            $spent += 4000 + 800 + 4000;
            $this->assertSame($spent, (int) $this->usage()->cost_micros);
        }

        $this->assertSame($expected, $metered);

        // The minute's tokens are the conversations' alone.
        $this->assertSame(2 * $tokens, (int) RateLimiter::attempts('assistant:tokens:'.$this->account->key));
    }

    public function testATurnSentOnlyToBeStoppedIsBilledTheToolsAndThePrompt()
    {
        // Stopped as soon as the upstream answers, before its message_start,
        // again and again: never for next to nothing.
        $stopped = [200, function () {
            AssistantTurn::cancel((string) Cache::get($this->userKey().':turn'), 'cancelled');

            return '';
        }];
        $this->fakeUpstream($stopped, $stopped, $stopped, $stopped);
        $tokens = $this->queuedInputTokens();
        $expected = $billed = [];
        $spent = 0;

        foreach ([true, false, true, false] as $include_writes) {
            $this->assertSame(['cancelled', null, null], $this->outcome($this->messages($this->send([], $include_writes))));
            $billed[] = (int) $this->usage()->cost_micros - $spent;
            $spent = (int) $this->usage()->cost_micros;

            // The conversation four fifths read from the cache ($0.20 per
            // million) and the rest uncached ($4); the tools and the prompt
            // all read from it.
            $expected[] = (int) ceil($tokens * (0.8 * 0.2 + (1 - 0.8) * 4) + $this->sentPrefixTokens() * 0.2);
        }

        $this->assertSame($expected, $billed);
        $this->assertNothingHeld();
    }

    public function testTheFailedHandlerFreesTheTurnAndKeepsItsCharge()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream();
        $logs = $this->logs();

        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        // A timeout: the worker is about to be killed mid-turn.
        $this->queued()->failed(new \RuntimeException('Timed out relaying '.self::SECRET_QUESTION));

        $this->assertSame(['failed', 'upstream_unavailable', null], $this->outcome($this->read($turn_id)->json('messages')));
        $this->assertNothingHeld();
        // A killed worker's turn keeps its input's charge.
        $this->assertSame(1, (int) $this->usage()->requests);
        $this->assertGreaterThan(0, (int) $this->usage()->cost_micros);
        $this->assertContains(true, array_map(fn (string $line) => str_starts_with($line, 'assistant turn job failed: RuntimeException'), $logs->getArrayCopy()));
        $this->assertNoContent($logs);
    }

    public function testRefusalsBeforeTheQueueAreAnsweredAtOnce()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream();

        // Another install's turn holds the user's slot.
        $lock = Cache::lock($this->userKey(), 60);
        $this->assertTrue($lock->get());
        Cache::put($this->userKey().':session', 'install-a', 60);
        Cache::put($this->userKey().':beat', time(), 30);

        try {
            $this->send()->assertStatus(409)->assertJsonPath('error_type', 'stream_in_progress');
        } finally {
            $lock->release();
            Cache::forget($this->userKey().':beat');
        }

        // The server's turns are all running.
        config(['assistant.max_streams' => 0]);
        $this->send()->assertStatus(503)->assertJsonPath('error_type', 'upstream_busy')->assertHeader('Retry-After');

        Bus::assertNotDispatched(StreamAssistantTurn::class);
    }

    public function testOnTheSyncConnectionTheTurnRunsOnceTheResponseIsSent()
    {
        $this->fakeUpstream([200, self::START.$this->delta(self::SECRET_REPLY).self::END]);
        // Registered before the request's own after-response work, so it
        // sees what there was when the 202 went out.
        $seen = null;
        $this->app->terminating(function () use (&$seen) {
            $turn = Cache::get(AssistantTurn::key((string) Cache::get($this->userKey().':turn')));
            $seen ??= [$turn['seq'] ?? null, $turn['done'] ?? null, count($this->upstream->sent)];
        });

        $response = $this->send()->assertStatus(202);

        // Answered before the turn ran: nothing sent upstream, no message.
        $this->assertSame([0, false, 0], $seen);
        // Then it ran, in the same process, after the response.
        $this->assertSame(['completed', null, null], $this->outcome($this->read($response->json('turn_id'))->json('messages')));
        $this->assertCount(1, $this->upstream->sent);
        $this->assertNothingHeld();
        // Picked up: off the list the sweep reads.
        $this->assertSame([], AssistantTurn::takeOverdue(-1));
    }

    public function testOnAQueueConnectionTheTurnIsQueuedAtOnce()
    {
        Bus::fake([StreamAssistantTurn::class]);
        config(['queue.default' => 'redis']);
        $this->fakeUpstream();

        $this->send()->assertStatus(202);

        Bus::assertDispatched(StreamAssistantTurn::class);
        Bus::assertNotDispatchedAfterResponse(StreamAssistantTurn::class);
        $this->assertFalse($this->queued()->runsInline());

        // Its locks and reservation are freed for the tests that follow.
        $this->assertTrue($this->queued()->abandon());
        $this->assertNothingHeld();
    }

    public function testTheWaitForAWorkerIsLongerSelfHostedAndConfigurable()
    {
        config(['assistant.queue_wait_seconds' => null]);
        $this->assertSame(60, StreamAssistantTurn::queueWaitSeconds());
        // Hosted, the locks and the reservation keep their own lives.
        $this->assertSame(AssistantLocks::BEAT_SECONDS, AssistantLocks::admittedBeatSeconds());
        $this->assertSame(AssistantMeter::RESERVATION_SECONDS, AssistantMeter::admittedSeconds());

        // A self-hosted worker may be a cron job that starts once a minute:
        // the locks' first beat and the reservation outlast the longer wait.
        config(['ninja.environment' => 'selfhost']);
        $this->assertSame(120, StreamAssistantTurn::queueWaitSeconds());
        $this->assertSame(150, AssistantLocks::admittedBeatSeconds());
        $this->assertSame(180, AssistantMeter::admittedSeconds());

        config(['ninja.environment' => 'hosted', 'assistant.queue_wait_seconds' => 110]);
        $this->assertSame(110, StreamAssistantTurn::queueWaitSeconds());

        // Never so long that the turn has no time left to reply.
        config(['assistant.queue_wait_seconds' => 500]);
        $this->assertSame(135, StreamAssistantTurn::queueWaitSeconds());

        // A turn that waited longer than the default is still served.
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END]);
        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $job = $this->queued();
        $job->requested_at -= 100;
        $job->handle();

        $this->assertSame(['completed', null, null], $this->outcome($this->read($turn_id)->json('messages')));
        $this->assertNothingHeld();
    }

    public function testTheChannelIsTheUsersOwnAccountsNotTheCompanys()
    {
        config(['broadcasting.default' => 'pusher']);
        Event::fake([AssistantTurnUpdated::class]);
        // A user invited from another account: routes/channels.php
        // authorizes the user's own account key.
        $own = Account::factory()->create();
        $this->user->account_id = $own->id;
        $this->user->save();
        $this->assertNotSame($own->key, $this->account->key);
        $channel = "private-user-{$own->key}-{$this->user->hashed_id}";
        $this->fakeUpstream([200, self::START.self::END]);

        $response = $this->send()->assertStatus(202)->assertJsonPath('channel', $channel);

        $names = [];
        Event::assertDispatched(AssistantTurnUpdated::class, function (AssistantTurnUpdated $event) use (&$names) {
            $names[] = $event->broadcastOn()[0]->name;

            return true;
        });
        $this->assertSame([$channel], array_values(array_unique($names)));
        // Still the company user's turn to read.
        $this->assertSame(['completed', null, null], $this->outcome($this->read($response->json('turn_id'))->json('messages')));
    }

    public function testAPickedUpTurnSaysSoBeforeTheUpstreamIsAsked()
    {
        config(['broadcasting.default' => 'pusher']);
        Event::fake([AssistantTurnUpdated::class]);
        $first = new \ArrayObject();
        $this->app->instance(AnthropicClient::class, new class ($first, fn () => (string) Cache::get($this->userKey().':turn')) extends AnthropicClient {
            public function __construct(private \ArrayObject $first, private \Closure $turn_id)
            {
            }

            public function send(string $body): \App\Services\Assistant\UpstreamResponse
            {
                $this->first['message'] = Cache::get(AssistantTurn::messageKey(($this->turn_id)(), 1));

                throw new \RuntimeException('Could not resolve host');
            }
        });

        $messages = $this->messages($this->send());

        $started = ['turn_id' => $messages[0]['turn_id'], 'seq' => 1, 'events' => [], 'done' => false];
        // Stored (and broadcast) before the upstream was asked.
        $this->assertSame($started, $first['message']);
        $this->assertSame($started, $messages[0]);
        Event::assertDispatched(AssistantTurnUpdated::class, fn (AssistantTurnUpdated $event) => $event->broadcastWith() === $started);
        $this->assertSame(['failed', 'upstream_unavailable', 30], $this->outcome($messages));
        $this->assertCount(2, $messages);
    }

    public function testAReplacementThatCanNotTakeOverStillStopsTheOldTurnUnbilled()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream();
        $old = $this->send(['X-Assistant-Session' => 'install-a'])->assertStatus(202)->json('turn_id');
        $job = $this->queued();

        // The old turn's job has not started, so its lock is not let go
        // within the wait: the replacement is refused...
        $this->send(['X-Assistant-Session' => 'install-a'])->assertStatus(409)->assertJsonPath('error_type', 'stream_in_progress');
        // ...but the old turn stays asked to stop: the install moved on.
        $this->assertSame('replaced', AssistantTurn::cancelReason($old));

        // Picked up, it ends replaced: never sent, never billed, its slot
        // free for the install's retry.
        $job->handle();

        $this->assertSame(['replaced', null, null], $this->outcome($this->read($old)->json('messages')));
        $this->assertCount(0, $this->upstream->sent);
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertSame(0, (int) $this->usage()->cost_micros);
        $this->assertNothingHeld();
    }

    public function testATurnWhoseUserLeftTheCompanyEndsUnsentAndUnbilled()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END]);
        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $job = $this->queued();

        // Removed from the company while the turn waited for a worker.
        $this->companyUser()->forceDelete();
        $job->handle();

        $messages = AssistantTurn::messages($turn_id, Cache::get(AssistantTurn::key($turn_id)), 0);
        $this->assertSame(['refused', 'assistant_disabled', null], $this->outcome($messages));
        $this->assertCount(0, $this->upstream->sent);
        $this->assertNull(Cache::get(AssistantTurn::key($turn_id).':body'));
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertSame(0, (int) $this->usage()->cost_micros);
        $this->assertNothingHeld();
    }

    public function testATurnWhoseJobNeverRanIsSweptUnbilled()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END]);
        $logs = $this->logs();
        $turn_id = $this->send()->assertStatus(202)->json('turn_id');
        $job = $this->queued();

        // Still within the wait for a worker: left alone.
        (new SweepAssistantTurns())->handle();
        $this->read($turn_id)->assertJsonPath('done', false);
        $this->assertSame(1, (int) $this->usage()->requests);

        // Past it and the margin, its locks and reservation still held.
        $this->travel(StreamAssistantTurn::queueWaitSeconds() + StreamAssistantTurn::SWEEP_MARGIN_SECONDS + 5)->seconds();
        (new SweepAssistantTurns())->handle();

        $this->assertSame(['refused', 'upstream_busy', 10], $this->outcome($this->read($turn_id)->json('messages')));
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertSame(0, (int) $this->usage()->cost_micros);
        $this->assertNothingHeld();
        $this->assertNull(Cache::get(AssistantTurn::key($turn_id).':body'));

        // Its job, delivered late after all, does nothing: once is once.
        $job->handle();
        $this->assertCount(0, $this->upstream->sent);
        $this->assertCount(1, $this->read($turn_id)->json('messages'));
        $this->assertSame(0, (int) $this->usage()->requests);
        $this->assertNoContent($logs);
    }

    /**
     * Another turn of the user's, charged 100000 micro dollars and running;
     * then the cache is cleared, with every claim and reservation in it.
     *
     * @return array<string, mixed> The day's usage row.
     */
    private function anotherTurnThenAClearedCache(): array
    {
        $this->assertNull((new AssistantMeter($this->companyUser()))->admit(AssistantMeter::estimateMicros(1000), 100000)[0]);

        // An empty store in place of the tests' shared one.
        Cache::setDefaultDriver('array');
        Cache::flush();

        return (array) $this->usage();
    }

    public function testARefundDeliveredAgainAfterTheCacheIsClearedLeavesAnotherTurnsUsage()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}']);
        $this->send()->assertStatus(202);
        $job = $this->queued();
        $job->handle();
        $this->assertSame(0, (int) $this->usage()->cost_micros);

        $usage = $this->anotherTurnThenAClearedCache();
        $this->assertSame(100000, (int) $usage['cost_micros']);
        $this->assertSame(1, (int) $usage['requests']);

        // Nothing in the cache says it ran: its turn is lost, and refunded.
        $job->handle();
        $this->assertSame($usage, (array) $this->usage());

        // Nor does the sweep's.
        Cache::flush();
        $this->assertTrue($job->abandon());
        $this->assertSame($usage, (array) $this->usage());

        // The spend counters were not moved either.
        $this->assertNull(Cache::get('assistant:spend:h:'.now()->format('YmdH')));
        $this->assertNull(Cache::get('assistant:spend:d:'.now()->format('Ymd')));
    }

    public function testASettledTurnDeliveredAgainAfterTheCacheIsClearedLeavesAnotherTurnsUsage()
    {
        Bus::fake([StreamAssistantTurn::class]);
        $this->fakeUpstream([200, self::START.self::END]);
        $this->send()->assertStatus(202);
        $job = $this->queued();
        $job->handle();
        $this->assertSame(8800, (int) $this->usage()->cost_micros);

        $usage = $this->anotherTurnThenAClearedCache();
        $this->assertSame(108800, (int) $usage['cost_micros']);
        $this->assertSame(2, (int) $usage['requests']);

        // Neither refunded...
        $job->handle();
        $this->assertSame($usage, (array) $this->usage());

        // ...nor settled again.
        AssistantMeter::restore($this->companyUser(), $job->meter_state)
            ->record(['input_tokens' => 1000, 'output_tokens' => 200], 'claude-opus-5-5', 3);
        $this->assertSame($usage, (array) $this->usage());
        $this->assertNull(Cache::get('assistant:spend:h:'.now()->format('YmdH')));
    }
}
