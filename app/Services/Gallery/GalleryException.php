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
 * A gallery import that can't go ahead, with a code the apps can act on.
 */
class GalleryException extends \RuntimeException
{
    public function __construct(public string $error_code, string $message, public int $status)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('not_found', 'No template in the gallery has that ID.', 404);
    }

    public static function unreachable(): self
    {
        return new self('gallery_unreachable', "Your server couldn't get this template from invoiceninja.org. Copy its code from its page instead.", 502);
    }

    public static function disabled(): self
    {
        return new self('disabled', 'Adding from the gallery is turned off on this server.', 503);
    }

    public function response(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->error_code], $this->status);
    }
}
