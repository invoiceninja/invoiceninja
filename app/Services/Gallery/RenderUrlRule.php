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

use InvoiceNinja\GalleryRules\Css\Token;
use InvoiceNinja\GalleryRules\Css\Tokenizer;

/**
 * The render-time URL rule for designs added from the gallery (PLAN.md 5a, user-portal repo):
 * after Twig and the final $variable pass, every resource-loading URL that isn't a data: image,
 * this instance's own asset host or this render's exact font URLs is removed, so a template
 * can't load a tracking pixel or send data out, even with a URL it built at render time.
 * Clickable <a href> links are kept. It runs after Purify, on the HTML the PDF is made from.
 */
class RenderUrlRule
{
    /** Attributes that make the renderer fetch something. */
    private const RESOURCE_ATTRIBUTES = ['src', 'srcset', 'poster', 'background', 'data', 'lowsrc', 'dynsrc', 'imagesrcset'];

    /** Removed outright: they run script, embed other documents or redirect. */
    private const FORBIDDEN_ELEMENTS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'portal', 'fencedframe', 'set', 'animate', 'animatemotion', 'animatetransform'];

    /** Elements whose href is a clickable link. Every other href loads a resource. */
    private const LINK_ELEMENTS = ['a', 'area'];

    /** CSS functions whose string arguments are URLs. */
    private const URL_FUNCTIONS = ['url', 'src', 'image-set', '-webkit-image-set'];

    /**
     * @param  list<string>  $hosts  this instance's own asset hosts (lowercase)
     * @param  list<string>  $urls  exact URLs allowed for this render ($font_url, $secondary_font_url)
     */
    public function __construct(private array $hosts, private array $urls = [])
    {
        $this->hosts = array_values(array_unique(array_filter(array_map('strtolower', $hosts))));
        $this->urls = array_values(array_unique(array_filter($urls)));
    }

    /**
     * The hosts and font URLs this instance allows for a render with these settings.
     */
    public static function forSettings(object $settings, ?string $logo_url = null): self
    {
        $hosts = array_map(fn ($url) => parse_url((string) $url, PHP_URL_HOST), [config('ninja.app_url'), url(''), asset(''), $logo_url]);

        $fonts = array_map(
            fn ($font) => $font ? (\App\Utils\Helpers::resolveFont($font)['url'] ?? null) : null,
            [$settings->primary_font ?? null, $settings->secondary_font ?? null]
        );

        return new self(array_values(array_filter($hosts)), array_values(array_filter($fonts)));
    }

    public function apply(string $html): string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return '';
        }

        $changed = false;

        foreach (iterator_to_array($document->getElementsByTagName('*')) as $element) {
            /** @var \DOMElement $element */
            $tag = strtolower($element->localName ?? $element->nodeName);

            // Purify removes these too, unless a self-hoster turned it off (disable_purify_html):
            // a gallery design never gets to run script in the PDF renderer.
            if (in_array($tag, self::FORBIDDEN_ELEMENTS, true) || ($tag === 'meta' && $element->hasAttribute('http-equiv'))) {
                $element->parentNode?->removeChild($element);
                $changed = true;

                continue;
            }

            if ($tag === 'style') {
                $css = $this->css($element->textContent, $changed);

                if ($changed && $css !== $element->textContent) {
                    $element->textContent = $css;
                }

                continue;
            }

            if ($tag === 'link') {
                if (! $this->allowed((string) $element->getAttribute('href'))) {
                    $element->parentNode?->removeChild($element);
                    $changed = true;
                }

                continue;
            }

            foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
                $name = strtolower($attribute->nodeName);
                $local = str_contains($name, ':') ? substr($name, strrpos($name, ':') + 1) : $name;
                $value = (string) $attribute->nodeValue;

                if (str_starts_with($local, 'on') || ($local === 'href' && preg_match('/^\s*(javascript|vbscript|data):/i', $value) === 1)) {
                    $element->removeAttribute($attribute->nodeName);
                    $changed = true;
                } elseif ($local === 'style') {
                    $css = $this->css($value, $changed);

                    if ($css !== $value) {
                        $element->setAttribute($attribute->nodeName, $css);
                    }
                } elseif (in_array($local, ['srcset', 'imagesrcset'], true)) {
                    if (array_filter($this->srcset($value), fn ($url) => ! $this->allowed($url))) {
                        $element->removeAttribute($attribute->nodeName);
                        $changed = true;
                    }
                } elseif (in_array($local, self::RESOURCE_ATTRIBUTES, true) || ($local === 'href' && ! in_array($tag, self::LINK_ELEMENTS, true))) {
                    if (! $this->allowed($value)) {
                        $element->removeAttribute($attribute->nodeName);
                        $changed = true;
                    }
                }
            }
        }

        if (! $changed) {
            return $html;
        }

        return (string) preg_replace('/^<\?xml encoding="UTF-8">/', '', (string) $document->saveHTML());
    }

    /**
     * A URL a resource may load: empty, a fragment, a data: image, an allowed exact URL or an
     * absolute http(s) URL on one of this instance's hosts.
     */
    public function allowed(string $url): bool
    {
        $url = trim(preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? '');

        if ($url === '' || str_starts_with($url, '#')) {
            return true;
        }

        if (in_array($url, $this->urls, true)) {
            return true;
        }

        if (preg_match('#^data:image/(png|jpe?g|gif|webp)[;,]#i', $url) === 1) {
            return true;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array(strtolower($parts['host'] ?? ''), $this->hosts, true);
    }

    /**
     * The CSS unchanged when every URL in it is allowed; otherwise rebuilt from its tokens with
     * those URLs emptied and their @import rules dropped. Escapes are decoded like a browser
     * does, so "\75 rl(…)" is seen as url(…).
     */
    private function css(string $css, bool &$changed): string
    {
        if (! preg_match('/url|src|image-set|@import|\\\\/i', $css)) {
            return $css;
        }

        $tokens = Tokenizer::tokenize($css);
        $blocked = false;
        $out = [];
        $depth = 0; // nesting inside a URL function
        $skip_import = false;

        foreach ($tokens as $i => $token) {
            if ($skip_import) {
                if ($token->type === Token::SEMICOLON) {
                    $skip_import = false;
                }

                continue;
            }

            if ($token->type === Token::AT_KEYWORD && strtolower($token->value) === 'import') {
                $target = $this->nextValue($tokens, $i);

                if ($target === null || ! $this->allowed($target)) {
                    $blocked = $skip_import = true;

                    continue;
                }
            }

            if ($token->type === Token::URL && ! $this->allowed($token->value)) {
                $blocked = true;
                $token = new Token(Token::URL, '');
            } elseif ($token->type === Token::FUNCTION && in_array(strtolower($token->value), self::URL_FUNCTIONS, true)) {
                $depth++;
            } elseif ($depth > 0 && $token->type === Token::OPEN_PAREN) {
                $depth++;
            } elseif ($depth > 0 && $token->type === Token::CLOSE_PAREN) {
                $depth--;
            } elseif ($depth > 0 && $token->type === Token::STRING && ! $this->allowed($token->value)) {
                $blocked = true;
                $token = new Token(Token::STRING, '');
            } elseif (in_array($token->type, [Token::BAD_URL, Token::BAD_STRING], true)) {
                $blocked = true;

                continue;
            }

            $out[] = $token;
        }

        if (! $blocked) {
            return $css;
        }

        $changed = true;

        return implode('', array_map(fn (Token $token) => $this->serialize($token), $out));
    }

    /**
     * The URL an @import points at: the next string or url() token.
     *
     * @param  list<Token>  $tokens
     */
    private function nextValue(array $tokens, int $i): ?string
    {
        for ($j = $i + 1; $j < count($tokens); $j++) {
            $token = $tokens[$j];

            if ($token->type === Token::WHITESPACE || ($token->type === Token::FUNCTION && strtolower($token->value) === 'url')) {
                continue;
            }

            return in_array($token->type, [Token::STRING, Token::URL], true) ? $token->value : null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function srcset(string $srcset): array
    {
        return array_values(array_filter(array_map(
            fn ($candidate) => explode(' ', (string) preg_replace('/\s+/', ' ', trim($candidate)))[0],
            explode(',', $srcset)
        )));
    }

    private function serialize(Token $token): string
    {
        return match ($token->type) {
            Token::IDENT => $this->ident($token->value),
            Token::FUNCTION => $this->ident($token->value) . '(',
            Token::AT_KEYWORD => '@' . $this->ident($token->value),
            Token::HASH => '#' . $this->ident($token->value),
            Token::STRING => '"' . $this->escape($token->value) . '"',
            Token::URL => 'url("' . $this->escape($token->value) . '")',
            Token::DIMENSION => $token->value . $this->ident($token->unit),
            Token::PERCENTAGE => $token->value . '%',
            Token::NUMBER, Token::DELIM => $token->value,
            Token::WHITESPACE => ' ',
            Token::COLON => ':',
            Token::SEMICOLON => ';',
            Token::COMMA => ',',
            Token::OPEN_SQUARE, Token::CLOSE_SQUARE, Token::OPEN_PAREN, Token::CLOSE_PAREN, Token::OPEN_CURLY, Token::CLOSE_CURLY => $token->type,
            default => '',
        };
    }

    private function ident(string $name): string
    {
        return (string) preg_replace_callback('/[^a-zA-Z0-9_\-\x{80}-\x{10FFFF}]/u', fn ($m) => '\\' . dechex(mb_ord($m[0])) . ' ', $name);
    }

    private function escape(string $value): string
    {
        return (string) preg_replace_callback('/["\\\\\n\r\f<>]/', fn ($m) => '\\' . dechex(ord($m[0])) . ' ', $value);
    }
}
