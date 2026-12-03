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
 * Sends one streaming Messages API request to Anthropic.
 *
 * Plain curl rather than the SDK or Guzzle: the conversation's blocks are
 * relayed as the client sent them, and the reply must be relayed as each
 * event arrives. Guzzle's streaming handler reads a chunked body through
 * PHP's dechunk filter, which holds bytes back until 8 KB or its read
 * timeout, and throws on that timeout; curl's multi interface hands over
 * every byte when it arrives and lets the relay wait a bounded time.
 */
class AnthropicClient
{
    /**
     * @param  string $body The JSON request body.
     * @return UpstreamResponse Once its headers have arrived.
     *
     * @throws \RuntimeException when no response arrives.
     */
    public function send(string $body): UpstreamResponse
    {
        return AnthropicResponse::open(
            rtrim((string) config('assistant.base_url'), '/').'/v1/messages',
            [
                'x-api-key: '.config('assistant.api_key'),
                'anthropic-version: '.config('assistant.anthropic_version'),
                'anthropic-beta: '.implode(',', config('assistant.betas')),
                'content-type: application/json',
                'accept: text/event-stream',
                // A large body would otherwise wait a second for "100 Continue".
                'expect:',
            ],
            $body,
        );
    }
}
