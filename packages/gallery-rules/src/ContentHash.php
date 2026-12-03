<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules;

use JsonException;

/**
 * The canonical content hash (docs/gallery-api.md, "The envelope"): sha256 of the content as
 * JSON with keys sorted recursively, unescaped slashes and unicode, no whitespace. The gallery
 * and the Invoice Ninja server both use it, so a pasted envelope can be verified.
 */
final class ContentHash
{
    /**
     * @param  array<array-key, mixed>  $content
     *
     * @throws JsonException
     */
    public static function of(array $content): string
    {
        return 'sha256:'.hash('sha256', json_encode(self::sorted($content), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Sort keys recursively; lists keep their order.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::sorted($child);
            }
        }

        return $value;
    }
}
