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
 * A response from Anthropic whose headers have arrived and whose body may
 * still be streaming.
 */
interface UpstreamResponse
{
    public function status(): int;

    public function header(string $name): string;

    /**
     * The whole body, for a refusal: read to the end (or a cap).
     */
    public function body(): string;

    /**
     * The body bytes that arrived within $wait seconds: '' when none did,
     * null once the body has ended. Never blocks longer than $wait.
     */
    public function pump(float $wait): ?string;

    /**
     * Why the transfer failed, or null.
     */
    public function error(): ?string;

    public function close(): void;
}
