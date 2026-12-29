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

namespace Tests\Unit\Assistant;

use App\Services\Assistant\AnthropicClient;
use Tests\TestCase;

/**
 * App\Services\Assistant\AnthropicResponse, over a real socket: a local
 * server streams events with pauses between them, so the test sees whether
 * each event is handed over when it arrives and whether a silent upstream
 * reads as "nothing yet" rather than an error.
 */
class AnthropicResponseTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private int $port;

    protected function setUp(): void
    {
        parent::setUp();

        // A port is ours only once the stub itself answers on it: another
        // process may hold the one picked, so try a few.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->port = 18000 + random_int(0, 999);
            $this->server = proc_open(
                [PHP_BINARY, '-d', 'output_buffering=0', '-S', "127.0.0.1:{$this->port}", __DIR__.'/stub_anthropic_server.php'],
                [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes,
            );

            $deadline = microtime(true) + 5;

            while (proc_get_status($this->server)['running'] && microtime(true) < $deadline) {
                $reply = @file_get_contents("http://127.0.0.1:{$this->port}/busy/ping", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 1]]));

                if (is_string($reply) && str_contains($reply, 'overloaded_error')) {
                    break 2;
                }

                usleep(50000);
            }

            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }

        $this->assertNotNull($this->server, 'The stub server did not start.');

        config(['assistant.api_key' => 'test-key']);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        parent::tearDown();
    }

    private function send(string $mode, string $body = '{}')
    {
        config(['assistant.base_url' => "http://127.0.0.1:{$this->port}/{$mode}"]);

        return (new AnthropicClient())->send($body);
    }

    public function testHandsOverEachEventWhenItArrives()
    {
        $started = microtime(true);
        $response = $this->send('stream');

        $this->assertSame(200, $response->status());
        $this->assertSame('req_stream', $response->header('request-id'));

        $chunks = [];
        $quiet = 0;

        while (($chunk = $response->pump(0.5)) !== null) {
            if ($chunk === '') {
                $quiet++;

                continue;
            }

            $chunks[] = [round(microtime(true) - $started, 1), $chunk];
        }

        $this->assertCount(3, $chunks);
        // The first event arrives before the second is even written: it was
        // not held back to fill a buffer.
        $this->assertLessThan(0.9, $chunks[0][0]);
        $this->assertStringContainsString('message_start', $chunks[0][1]);
        $this->assertStringContainsString('message_stop', $chunks[2][1]);
        // The silent seconds read as nothing, several times, not as an error
        // — and each read waits its half second: a pump that returned at
        // once would read nothing dozens of times.
        $this->assertGreaterThanOrEqual(3, $quiet);
        $this->assertLessThanOrEqual(8, $quiet);
        $this->assertNull($response->error());
    }

    public function testReadsARefusal()
    {
        $response = $this->send('busy');

        $this->assertSame(529, $response->status());
        $this->assertSame('overloaded_error', json_decode($response->body(), true)['error']['type']);
    }

    public function testSendsTheKeyVersionAndBetas()
    {
        $response = $this->send('echo', '{"messages":[]}');
        $echo = json_decode($response->body(), true);
        $headers = array_change_key_case($echo['headers']);

        $this->assertSame('test-key', $headers['x-api-key']);
        $this->assertSame(config('assistant.anthropic_version'), $headers['anthropic-version']);
        $this->assertSame(implode(',', config('assistant.betas')), $headers['anthropic-beta']);
        $this->assertSame('{"messages":[]}', $echo['body']);
    }

    public function testAnUpstreamThatIsNotThereFails()
    {
        config(['assistant.base_url' => 'http://127.0.0.1:1']);

        $this->expectException(\RuntimeException::class);

        (new AnthropicClient())->send('{}');
    }
}
