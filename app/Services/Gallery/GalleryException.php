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

namespace App\Services\Gallery;

use Illuminate\Http\JsonResponse;

/**
 * A gallery error with the machine code the apps key their own text on
 * (docs/server-gallery-api.md, "Error codes").
 */
class GalleryException extends \RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(public string $error_code, string $message, public int $status, public array $extra = [])
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('not_found', 'No template in the gallery has that ID.', 404);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public static function withdrawn(array $item): self
    {
        $reason = is_string($item['withdrawn_reason'] ?? null) ? $item['withdrawn_reason'] : 'This template was withdrawn from the gallery.';

        return new self('withdrawn', $reason, 410, ['withdrawn_reason' => $reason]);
    }

    public static function unreachable(): self
    {
        return new self('gallery_unreachable', "Your server couldn't reach invoiceninja.org. You can still add it by hand with Copy design code.", 502);
    }

    public static function disabled(): self
    {
        return new self('disabled', 'Adding from the gallery is turned off on this server.', 503);
    }

    public static function proRequired(): self
    {
        return new self('pro_required', 'Custom designs need the Pro plan.', 402);
    }

    public static function requiresNewerVersion(string $version): self
    {
        $short = implode('.', array_slice(explode('.', $version), 0, 2));

        return new self('requires_newer_version', "Requires Invoice Ninja {$short} or newer.", 422, ['requires' => $version]);
    }

    /**
     * @param  list<array{code: string, field: string, message: string}>  $findings
     */
    public static function invalidContent(array $findings): self
    {
        return new self('invalid_content', $findings[0]['message'] ?? 'This template breaks a gallery rule.', 422, ['findings' => $findings]);
    }

    public static function selfHostedOnly(): self
    {
        return new self('self_hosted_only', 'Client portal styles can only be added to self-hosted Invoice Ninja for now.', 422);
    }

    public static function invalid(string $code, string $message): self
    {
        return new self($code, $message, 422);
    }

    public function response(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->error_code, ...$this->extra], $this->status);
    }
}
