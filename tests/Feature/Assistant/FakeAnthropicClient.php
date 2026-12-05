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

use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\UpstreamResponse;

/**
 * Answers each turn with the next canned response, and keeps the bodies it
 * was sent. A response's body is the whole stream, sent in one chunk, or a
 * script: called on every pump, it returns the next chunk, '' for none yet,
 * or null at the end (and may throw, as a failing transport does).
 */
class FakeAnthropicClient extends AnthropicClient
{
    /** @var array<int, string> */
    public array $sent = [];

    /**
     * @param  array<int, array{0: int, 1: string|\Closure, 2?: array<string, string>}> $responses status, body or script, headers
     */
    public function __construct(private array $responses)
    {
    }

    public function send(string $body): UpstreamResponse
    {
        $this->sent[] = $body;
        [$status, $data, $headers] = array_shift($this->responses) + [2 => []];

        return new class ($status, $data, $headers) implements UpstreamResponse {
            public function __construct(private int $status, private string|\Closure $data, private array $headers)
            {
            }

            public function status(): int
            {
                return $this->status;
            }

            public function header(string $name): string
            {
                return $this->headers[$name] ?? '';
            }

            public function body(): string
            {
                return is_string($this->data) ? $this->data : '';
            }

            public function pump(float $wait): ?string
            {
                if ($this->data instanceof \Closure) {
                    $chunk = ($this->data)();

                    if ($chunk === '') {
                        usleep(20000);
                    }

                    return $chunk;
                }

                if ($this->data === '') {
                    return null;
                }

                $chunk = $this->data;
                $this->data = '';

                return $chunk;
            }

            public function error(): ?string
            {
                return null;
            }

            public function close(): void
            {
            }
        };
    }
}
