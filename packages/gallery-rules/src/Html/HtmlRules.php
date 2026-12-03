<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules\Html;

use DOMElement;
use DOMNode;
use InvoiceNinja\GalleryRules\Css\CssRules;
use InvoiceNinja\GalleryRules\Finding;
use InvoiceNinja\GalleryRules\UrlRule;
use Masterminds\HTML5;

/**
 * HTML rules for designs, templates and email styles (PLAN.md section 4), on a real HTML5 parse
 * (the same tree a browser or the PDF renderer builds), not regex:
 * - no scripts, frames, objects, forms, <base> or refresh;
 * - no event handlers or javascript: links;
 * - every resource-loading position follows the URL rule (UrlRule), <style> and style="" through
 *   the CSS rules;
 * - Twig that writes URLs or raw markup is reported, because it can build a URL the static
 *   check can't see (the server's render-time rule is the backstop).
 */
final class HtmlRules
{
    private const FORBIDDEN_ELEMENTS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'base', 'portal', 'fencedframe'];

    /** Attributes that make the renderer fetch something, on any element. */
    private const RESOURCE_ATTRIBUTES = ['src', 'srcset', 'poster', 'background', 'data', 'lowsrc', 'dynsrc', 'formaction', 'action', 'ping', 'archive', 'codebase', 'longdesc', 'manifest', 'icon', 'imagesrcset'];

    /** Elements whose href loads a resource (not a clickable link). */
    private const RESOURCE_HREF_ELEMENTS = ['image', 'use', 'feimage', 'link', 'script', 'tref', 'pattern', 'filter', 'cursor'];

    /** Elements whose href is a clickable link: only its scheme is checked. */
    private const LINK_ELEMENTS = ['a', 'area'];

    /**
     * @return list<Finding>
     */
    public static function check(string $html): array
    {
        $findings = [...self::twigFindings($html)];

        $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($html);

        foreach ($fragment->childNodes as $node) {
            $findings = [...$findings, ...self::walk($node)];
        }

        return self::unique($findings);
    }

    /**
     * @return list<Finding>
     */
    private static function walk(DOMNode $node): array
    {
        if (! $node instanceof DOMElement) {
            return [];
        }

        $findings = [];
        $tag = strtolower($node->localName ?? $node->nodeName);

        if (in_array($tag, self::FORBIDDEN_ELEMENTS, true)) {
            $findings[] = Finding::error('forbidden_element', "<{$tag}> isn't allowed in templates.");
        }

        if ($tag === 'meta' && $node->hasAttribute('http-equiv')) {
            $findings[] = Finding::error('forbidden_element', '<meta http-equiv> isn\'t allowed in templates.');
        }

        if ($tag === 'style') {
            $findings = [...$findings, ...CssRules::check($node->textContent, CssRules::DESIGN)];
        }

        foreach (iterator_to_array($node->attributes ?? []) as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;
            $local = str_contains($name, ':') ? substr($name, strrpos($name, ':') + 1) : $name;

            if (str_starts_with($local, 'on')) {
                $findings[] = Finding::error('event_handler', "Event handlers like {$name}=\"…\" aren't allowed.");
            } elseif ($local === 'srcdoc') {
                $findings[] = Finding::error('forbidden_element', 'srcdoc isn\'t allowed.');
            } elseif ($local === 'style') {
                $findings = [...$findings, ...CssRules::check($value, CssRules::INLINE)];
            } elseif ($local === 'srcset' || $local === 'imagesrcset') {
                foreach (self::srcsetUrls($value) as $url) {
                    $findings = [...$findings, ...self::url($url)];
                }
            } elseif (in_array($local, self::RESOURCE_ATTRIBUTES, true)) {
                $findings = [...$findings, ...self::url($value)];
            } elseif ($local === 'href') {
                if (in_array($tag, self::LINK_ELEMENTS, true)) {
                    $findings = [...$findings, ...self::link($value)];
                } elseif (in_array($tag, self::RESOURCE_HREF_ELEMENTS, true) || str_contains($name, 'xlink')) {
                    $findings = [...$findings, ...self::url($value)];
                }
            }
        }

        foreach ($node->childNodes as $child) {
            $findings = [...$findings, ...self::walk($child)];
        }

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    private static function url(string $url): array
    {
        $code = UrlRule::check($url);

        return $code === null ? [] : [Finding::error($code, UrlRule::message($code))];
    }

    /**
     * A clickable link may go anywhere (phishing is moderation's job), but never run script.
     *
     * @return list<Finding>
     */
    private static function link(string $href): array
    {
        $scheme = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $href));

        foreach (['javascript:', 'vbscript:', 'data:'] as $dangerous) {
            if (str_starts_with($scheme, $dangerous)) {
                return [Finding::error('dangerous_link', "Links can't use {$dangerous} URLs.")];
            }
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private static function srcsetUrls(string $srcset): array
    {
        return array_values(array_filter(array_map(
            fn (string $candidate): string => explode(' ', (string) preg_replace('/\s+/', ' ', trim($candidate)))[0],
            explode(',', $srcset),
        ), fn (string $url): bool => $url !== ''));
    }

    /**
     * Twig can build a URL or a whole tag at render time, out of sight of the HTML parse:
     * a URL literal inside {{ }} / {% %} is an error; raw output and img() are flagged.
     *
     * @return list<Finding>
     */
    private static function twigFindings(string $html): array
    {
        $findings = [];

        if (preg_match_all('/\{\{.*?\}\}|\{%.*?%\}/s', $html, $blocks) > 0) {
            foreach ($blocks[0] as $block) {
                if (preg_match('#(https?:)?//[a-z0-9.-]+|data:[a-z]+/#i', $block) === 1) {
                    $findings[] = Finding::error('twig_url', 'Twig can\'t contain URLs: templates can only load the company logo and fonts.');
                }
                if (preg_match('/\|\s*raw\b/', $block) === 1) {
                    $findings[] = Finding::flag('twig_raw', 'Outputs raw HTML with |raw: check what it writes.');
                }
                if (preg_match('/\bimg\s*\(/', $block) === 1) {
                    $findings[] = Finding::flag('twig_img', 'Uses img(): check it only shows the user\'s own images.');
                }
            }
        }

        return $findings;
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<Finding>
     */
    private static function unique(array $findings): array
    {
        $unique = [];

        foreach ($findings as $finding) {
            $unique[$finding->severity.$finding->code.$finding->message] ??= $finding;
        }

        return array_values($unique);
    }
}
