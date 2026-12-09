<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

/**
 * One curl transfer driven through the multi interface, so its body can be
 * read as it arrives with a bounded wait.
 */
class AnthropicResponse implements UpstreamResponse
{
    /** Seconds to wait for the response headers: well under the app's own wait, so the app never gives up on a turn the server goes on with. */
    private const HEADER_SECONDS = 20;

    /** The most of a refusal's body that is read. */
    private const ERROR_BODY_BYTES = 65536;

    private \CurlMultiHandle $multi;

    private \CurlHandle $handle;

    private string $buffer = '';

    private ?int $status = null;

    /** @var array<string, string> */
    private array $headers = [];

    private bool $headers_done = false;

    private bool $finished = false;

    private ?string $error = null;

    private bool $closed = false;

    /**
     * @param  string $url
     * @param  array<int, string> $headers
     * @param  string $body
     * @return self
     *
     * @throws \RuntimeException when the transfer fails or no headers arrive.
     */
    public static function open(string $url, array $headers, string $body): self
    {
        $response = new self();
        $response->handle = curl_init($url);

        curl_setopt_array($response->handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            // A backstop only: the relay ends the stream at its own deadline.
            CURLOPT_TIMEOUT => (int) config('assistant.stream_seconds') + 60,
            CURLOPT_FOLLOWLOCATION => false,
            // Behind an egress proxy, its "200 Connection established" is not
            // the upstream's status.
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            CURLOPT_HEADERFUNCTION => fn ($handle, string $line) => $response->readHeader($line),
            CURLOPT_WRITEFUNCTION => function ($handle, string $data) use ($response) {
                $response->buffer .= $data;

                return strlen($data);
            },
        ]);

        $response->multi = curl_multi_init();
        curl_multi_add_handle($response->multi, $response->handle);

        $deadline = microtime(true) + self::HEADER_SECONDS;

        while (! $response->headers_done && ! $response->finished && microtime(true) < $deadline) {
            $response->step(1.0);
        }

        if (! $response->headers_done) {
            $error = $response->error ?? 'No response from the upstream.';
            $response->close();

            throw new \RuntimeException($error);
        }

        return $response;
    }

    public function status(): int
    {
        return (int) $this->status;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function body(): string
    {
        $deadline = microtime(true) + 10;

        while (! $this->finished && strlen($this->buffer) < self::ERROR_BODY_BYTES && microtime(true) < $deadline) {
            $this->step(0.5);
        }

        $body = $this->buffer;
        $this->buffer = '';

        return $body;
    }

    public function pump(float $wait): ?string
    {
        if ($this->buffer === '' && ! $this->finished) {
            $this->step($wait);
        }

        if ($this->buffer !== '') {
            $chunk = $this->buffer;
            $this->buffer = '';

            return $chunk;
        }

        return $this->finished ? null : '';
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        // The handle is freed with the object; curl_close() has done nothing
        // since PHP 8.0 and is deprecated in 8.5.
        curl_multi_remove_handle($this->multi, $this->handle);
        curl_multi_close($this->multi);
    }

    public function __destruct()
    {
        if (isset($this->multi)) {
            $this->close();
        }
    }

    /**
     * Runs the transfer, waiting at most $wait seconds for something to
     * happen on the socket.
     */
    private function step(float $wait): void
    {
        $this->exec();

        if ($this->finished || $this->buffer !== '') {
            return;
        }

        if (curl_multi_select($this->multi, $wait) === -1) {
            usleep((int) min(100000, $wait * 1000000));
        }

        $this->exec();
    }

    private function exec(): void
    {
        do {
            $code = curl_multi_exec($this->multi, $running);
        } while ($code === CURLM_CALL_MULTI_PERFORM);

        while (($info = curl_multi_info_read($this->multi)) !== false) {
            if ($info['result'] !== CURLE_OK) {
                $this->error = curl_strerror($info['result']);
            }

            $this->finished = true;
        }

        if (! $running) {
            $this->finished = true;
        }
    }

    private function readHeader(string $line): int
    {
        $trimmed = trim($line);

        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $match)) {
            // A new status line: an interim 1xx response is followed by the real one.
            $this->status = (int) $match[1];
            $this->headers = [];
        } elseif ($trimmed === '') {
            if ($this->status !== null && $this->status >= 200) {
                $this->headers_done = true;
            }
        } elseif (str_contains($trimmed, ':')) {
            [$name, $value] = explode(':', $trimmed, 2);
            $this->headers[strtolower(trim($name))] = trim($value);
        }

        return strlen($line);
    }
}
