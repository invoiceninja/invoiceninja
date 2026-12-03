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
    private const FORBIDDEN_ELEMENTS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'base', 'portal', 'fencedframe',
        // SVG animation can set an href at render time (<set attributeName="href" to="…">).
        'set', 'animate', 'animatemotion', 'animatetransform', 'animatecolor'];

    /** Attributes that make the renderer fetch something, on any element. */
    private const RESOURCE_ATTRIBUTES = ['src', 'srcset', 'poster', 'background', 'data', 'lowsrc', 'dynsrc', 'formaction', 'action', 'ping', 'archive', 'codebase', 'longdesc', 'manifest', 'icon', 'imagesrcset'];

    /** Elements whose href loads a resource (not a clickable link). */
    private const RESOURCE_HREF_ELEMENTS = ['image', 'use', 'feimage', 'link', 'script', 'tref', 'pattern', 'filter', 'cursor'];

    /** Elements whose href is a clickable link: only its scheme is checked. */
    private const LINK_ELEMENTS = ['a', 'area'];

    /**
     * @return list<Finding>
     */
    public static function check(string $html, int $depth = 0): array
    {
        $findings = [...self::twigFindings($html)];

        $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($html);

        foreach ($fragment->childNodes as $node) {
            $findings = [...$findings, ...self::walk($node, false, $depth)];
        }

        return self::unique($findings);
    }

    /**
     * @return list<Finding>
     */
    private static function walk(DOMNode $node, bool $in_ninja, int $depth): array
    {
        // Outlook reads markup inside conditional comments (<!--[if mso]><img src=…><![endif]-->);
        // other comments are inert, and official templates comment out markup.
        if ($node instanceof \DOMComment) {
            return preg_match('/\[\s*(if|endif)\b/i', $node->data) === 1
                ? [Finding::error('conditional_comment', 'Outlook conditional comments ([if mso]) aren\'t allowed: Outlook shows what\'s inside them.')]
                : [];
        }

        // Inside a ninja block, Invoice Ninja decodes entities before and after Twig, so
        // "&lt;img src=…&gt;" becomes a real tag: check that text as HTML too.
        if ($node instanceof \DOMText) {
            return $in_ninja && $depth < 2 && preg_match('/<[a-z!\/?]/i', $node->data) === 1 ? self::check($node->data, $depth + 1) : [];
        }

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

            // CSS never needs "<". Inside <svg> or <math>, a browser parses a <style>'s content as
            // markup, so an <img> written there would load.
            if (str_contains($node->textContent, '<')) {
                $findings[] = Finding::error('style_markup', 'CSS in a <style> can\'t contain "<".');
            }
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
            } elseif (preg_match('/url\s*\(|\\\\/i', $value) === 1) {
                // SVG presentation attributes take url(): fill, filter, mask, cursor, clip-path…
                $findings = [...$findings, ...CssRules::check($value, CssRules::INLINE)];
            }
        }

        foreach ($node->childNodes as $child) {
            $findings = [...$findings, ...self::walk($child, $in_ninja || $tag === 'ninja', $depth)];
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

        foreach (self::twigBlocks($html) as $block) {
            if (preg_match('#(https?:)?//[a-z0-9.-]+|data:[a-z]+/#i', $block) === 1) {
                $findings[] = Finding::error('twig_url', 'Twig can\'t contain URLs: templates can only load the company logo and fonts.');
            }
            if (preg_match('/\|\s*raw\b/', $block) === 1) {
                $findings[] = Finding::flag('twig_raw', 'Outputs raw HTML with |raw: check what it writes.');
            }
            if (preg_match('/\bimg\s*\(/', $block) === 1) {
                // img() writes an <img> tag at render time: only for the user's own logo.
                $findings[] = preg_match('/^\{\{\s*img\s*\(\s*([\'"]\$company\.logo(_url)?[\'"]|company\.logo(_url)?)\s*(,\s*[\'"][^\'"<>]*[\'"]\s*)?\)\s*\}\}$/', $block) === 1
                    ? Finding::flag('twig_img', 'Uses img() for the company logo.')
                    : Finding::error('twig_img', 'img() can only show the company logo: img(\'$company.logo\').');
            }
            if (preg_match('/markdown_to_html/', $block) === 1) {
                // Markdown can write any tag; built from a string it's a way round the HTML rules.
                $findings[] = preg_match('/[\'"]/', $block) === 1
                    ? Finding::error('twig_markdown', 'markdown_to_html can only format a field, not text written in the template.')
                    : Finding::flag('twig_markdown', 'Formats a field with markdown_to_html: check which field.');
            }
        }

        return $findings;
    }

    /**
     * The {{ }} and {% %} blocks, found in one linear pass (a lazy regex can take minutes on
     * crafted input). An opening tag that never closes runs to the end of the text.
     *
     * @return list<string>
     */
    private static function twigBlocks(string $html): array
    {
        $blocks = [];
        $offset = 0;
        $length = strlen($html);

        while ($offset < $length) {
            $output = strpos($html, '{{', $offset);
            $tag = strpos($html, '{%', $offset);

            if ($output === false && $tag === false) {
                break;
            }

            $start = $output === false ? $tag : ($tag === false ? $output : min($output, $tag));
            $close = $start === $output ? '}}' : '%}';
            $end = strpos($html, $close, $start + 2);
            $end = $end === false ? $length : $end + 2;

            $blocks[] = substr($html, $start, $end - $start);
            $offset = $end;
        }

        return $blocks;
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
