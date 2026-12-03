<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules;

use InvoiceNinja\GalleryRules\Css\CssRules;
use InvoiceNinja\GalleryRules\Html\HtmlRules;

/**
 * The single rule set for gallery items (PLAN.md sections 4 and 5b). It runs in two places: the
 * gallery at submit (including shares from the apps) and the Invoice Ninja server at import,
 * with the fixture corpus (fixtures/) as its executable spec, so the two can't drift.
 *
 * Correctness and security together: the content must have the shape the server writes
 * (docs/gallery-api.md, "Content, by kind"), stay within size limits, and pass the HTML, CSS and
 * URL rules. Validation rejects; it never strips.
 */
final class Validator
{
    public const KINDS = ['design', 'template', 'email_style', 'portal_style'];

    /** IN's StoreDesignRequest::$valid_entities. */
    public const ENTITIES = ['invoice', 'payment', 'client', 'quote', 'credit', 'purchase_order', 'project', 'task', 'expense'];

    private const DESIGN_SECTIONS = ['includes', 'header', 'body', 'footer'];

    private const OPTIONAL_DESIGN_SECTIONS = ['product', 'task'];

    private const MAX_FIELD_BYTES = 200_000;

    private const MAX_TOTAL_BYTES = 500_000;

    private const MAX_PORTAL_CSS_BYTES = 50_000;

    /**
     * @param  array<array-key, mixed>  $content
     */
    public static function validate(string $kind, array $content): ValidationResult
    {
        if (! in_array($kind, self::KINDS, true)) {
            return new ValidationResult([Finding::error('unknown_kind', 'Unknown kind of template.')]);
        }

        $encoded = json_encode($content);

        if ($encoded === false || strlen($encoded) > self::MAX_TOTAL_BYTES) {
            return new ValidationResult([Finding::error('too_large', 'This template is too large.')]);
        }

        return new ValidationResult(match ($kind) {
            'design' => self::design($content, allowBlocks: true),
            'template' => [...self::design($content, allowBlocks: false), ...self::entities($content)],
            'email_style' => self::emailStyle($content),
            'portal_style' => self::portalStyle($content),
        });
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return list<Finding>
     */
    private static function design(array $content, bool $allowBlocks): array
    {
        $findings = self::unknownKeys($content, $allowBlocks ? ['design', 'blocks'] : ['design', 'entities']);
        $design = $content['design'] ?? null;

        if (! is_array($design)) {
            return [...$findings, Finding::error('missing_field', 'The design is missing.', 'design')];
        }

        $findings = [...$findings, ...self::unknownKeys($design, [...self::DESIGN_SECTIONS, ...self::OPTIONAL_DESIGN_SECTIONS], 'design.')];

        foreach ([...self::DESIGN_SECTIONS, ...self::OPTIONAL_DESIGN_SECTIONS] as $section) {
            $html = $design[$section] ?? null;

            if ($html === null && in_array($section, self::OPTIONAL_DESIGN_SECTIONS, true)) {
                continue;
            }

            if (! is_string($html)) {
                $findings[] = Finding::error('missing_field', "The design's {$section} section is missing.", "design.{$section}");

                continue;
            }

            if (strlen($html) > self::MAX_FIELD_BYTES) {
                $findings[] = Finding::error('too_large', "The {$section} section is too large.", "design.{$section}");

                continue;
            }

            foreach (HtmlRules::check($html) as $finding) {
                $findings[] = $finding->in("design.{$section}");
            }
        }

        if (array_key_exists('blocks', $content)) {
            $findings = [...$findings, ...self::blocks($content['blocks'])];
        }

        return $findings;
    }

    /**
     * Block designs (AP2's visual designer) are JSON, not HTML: any string in them that is a URL
     * must pass the URL rule (image blocks).
     *
     * @return list<Finding>
     */
    private static function blocks(mixed $blocks): array
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return [Finding::error('invalid_field', 'blocks must be a list.', 'blocks')];
        }

        $findings = [];

        array_walk_recursive($blocks, function (mixed $value) use (&$findings): void {
            if (is_string($value) && preg_match('#^\s*((https?:)?//|data:)#i', $value) === 1 && ($code = UrlRule::check($value)) !== null) {
                $findings[] = Finding::error($code, UrlRule::message($code), 'blocks');
            }
        });

        return $findings;
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return list<Finding>
     */
    private static function entities(array $content): array
    {
        $entities = $content['entities'] ?? null;

        if (! is_string($entities) || trim($entities) === '') {
            return [Finding::error('missing_field', 'A template must say which records it runs on.', 'entities')];
        }

        $invalid = array_diff(array_map('trim', explode(',', $entities)), self::ENTITIES);

        return $invalid === [] ? [] : [Finding::error('invalid_entities', 'Unknown record types: '.implode(', ', $invalid).'.', 'entities')];
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return list<Finding>
     */
    private static function emailStyle(array $content): array
    {
        $findings = self::unknownKeys($content, ['email_style_custom']);
        $html = $content['email_style_custom'] ?? null;

        if (! is_string($html) || trim($html) === '') {
            return [...$findings, Finding::error('missing_field', 'The email style is missing.', 'email_style_custom')];
        }

        if (strlen($html) > self::MAX_FIELD_BYTES) {
            return [...$findings, Finding::error('too_large', 'The email style is too large.', 'email_style_custom')];
        }

        // The server str_replaces $body with the message; without it, emails go out empty.
        if (! str_contains($html, '$body')) {
            $findings[] = Finding::error('email_missing_body', 'An email style must contain $body, where the message goes.', 'email_style_custom');
        }

        foreach (HtmlRules::check($html) as $finding) {
            $findings[] = $finding->in('email_style_custom');
        }

        return $findings;
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return list<Finding>
     */
    private static function portalStyle(array $content): array
    {
        $findings = self::unknownKeys($content, ['portal_custom_css']);
        $css = $content['portal_custom_css'] ?? null;

        if (! is_string($css) || trim($css) === '') {
            return [...$findings, Finding::error('missing_field', 'The portal CSS is missing.', 'portal_custom_css')];
        }

        if (strlen($css) > self::MAX_PORTAL_CSS_BYTES) {
            return [...$findings, Finding::error('too_large', 'The portal CSS is too large.', 'portal_custom_css')];
        }

        foreach (CssRules::check($css, CssRules::PORTAL) as $finding) {
            $findings[] = $finding->in('portal_custom_css');
        }

        return $findings;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $allowed
     * @return list<Finding>
     */
    private static function unknownKeys(array $data, array $allowed, string $prefix = ''): array
    {
        $findings = [];

        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowed, true)) {
                $findings[] = Finding::error('unknown_field', "Unexpected field \"{$prefix}{$key}\" (portal head/footer and JavaScript are never carried).", $prefix.$key);
            }
        }

        return $findings;
    }
}
