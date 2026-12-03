<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules;

/**
 * The URL rule contract, static half (PLAN.md section 4, "URL rule contract"): in a
 * resource-loading position only these are allowed. The instance's own asset host is checked at
 * render time by the server; it can't be known here.
 */
final class UrlRule
{
    /**
     * The IN variables that resolve to the user's own logo and Google Fonts URLs. $company.logo_url
     * is the logo as a link even on self-hosted (where $company.logo is a data: URI), which emails
     * need: Gmail doesn't show data: images.
     */
    public const ALLOWED_VARIABLES = ['$company.logo', '$company.logo_url', '$font_url', '$secondary_font_url'];

    /** data: images only, and small ones (the user's own logo is the way to show a big image). */
    public const DATA_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    public const MAX_DATA_URI_BYTES = 100_000;

    /**
     * Null when the URL is allowed, otherwise the finding's code.
     */
    public static function check(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#')) {
            return null; // empty, or a same-document fragment (SVG <use href="#id">)
        }

        if (in_array($url, self::ALLOWED_VARIABLES, true)) {
            return null;
        }

        if (str_contains($url, '{{') || str_contains($url, '{%') || str_contains($url, '$')) {
            return 'dynamic_url';
        }

        if (preg_match('#^data:([a-z0-9.+-]+/[a-z0-9.+-]+)[;,]#i', $url, $match) === 1) {
            if (! in_array(strtolower($match[1]), self::DATA_IMAGE_TYPES, true)) {
                return 'data_uri_type';
            }

            return strlen($url) > self::MAX_DATA_URI_BYTES ? 'data_uri_too_large' : null;
        }

        return 'remote_url';
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'dynamic_url' => 'URLs built from variables or Twig aren\'t allowed here. Use $company.logo for the logo and $font_url for fonts.',
            'data_uri_type' => 'Only PNG, JPEG, GIF and WebP data: images are allowed.',
            'data_uri_too_large' => 'This data: image is too large. Use $company.logo, or a smaller image.',
            default => 'Templates can\'t load files from other websites. Use $company.logo for the logo and $font_url for fonts.',
        };
    }
}
