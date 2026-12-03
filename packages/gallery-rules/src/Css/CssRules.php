<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules\Css;

use InvoiceNinja\GalleryRules\Finding;
use InvoiceNinja\GalleryRules\UrlRule;

/**
 * CSS rules for every place CSS appears (PLAN.md section 4), run on real tokens:
 * - DESIGN: <style> blocks in PDF designs and templates.
 * - INLINE: style="" attributes in designs (declarations only).
 * - PORTAL: client portal CSS, the strictest: no backslashes at all, no `<`, and flags for UI
 *   redressing (content strings, fixed overlays, high z-index, hiding payment elements).
 */
final class CssRules
{
    public const DESIGN = 'design';

    public const INLINE = 'inline';

    public const PORTAL = 'portal';

    private const PAYMENT_WORDS = ['pay', 'card', 'stripe', 'checkout', 'button', 'btn', 'gateway', 'credit'];

    /**
     * @return list<Finding>
     */
    public static function check(string $css, string $context): array
    {
        $findings = [];
        $tokenizer = new Tokenizer($css);
        $tokens = $tokenizer->all();

        if ($context === self::PORTAL) {
            if ($tokenizer->sawBackslash) {
                $findings[] = Finding::error('css_backslash', 'Client portal CSS can\'t contain backslashes (CSS escapes).');
            }
            if (str_contains($css, '<')) {
                $findings[] = Finding::error('css_markup', 'Client portal CSS can\'t contain "<".');
            }
        } elseif (stripos($css, '</style') !== false) {
            $findings[] = Finding::error('css_markup', 'CSS can\'t close its <style> block.');
        }

        $depth = $context === self::INLINE ? 1 : 0;
        $selector = '';
        $property = null;
        $expectProperty = $context === self::INLINE;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            // Resource loads and dangerous constructs: anywhere.
            if ($token->type === Token::AT_KEYWORD && strtolower($token->value) === 'import') {
                // Designs may @import exactly $font_url (the official templates do); portal CSS never.
                if ($context === self::PORTAL) {
                    $findings[] = Finding::error('css_import', '@import isn\'t allowed in client portal CSS.');
                } else {
                    $target = self::nextSignificant($tokens, $i + 1);

                    if ($target !== null && $target->type === Token::STRING) {
                        $findings = [...$findings, ...self::url($target->value)];
                    } elseif ($target === null || ! in_array($target->type, [Token::URL, Token::FUNCTION], true)) {
                        $findings[] = Finding::error('css_import', 'This @import isn\'t allowed.');
                    }
                }
            } elseif ($token->type === Token::URL) {
                $findings = [...$findings, ...self::url($token->value)];
            } elseif ($token->type === Token::BAD_URL) {
                $findings[] = Finding::error('css_bad_url', 'A malformed url() isn\'t allowed.');
            } elseif ($token->type === Token::FUNCTION) {
                $name = strtolower($token->value);

                if ($name === 'url' || $name === 'src') {
                    $argument = self::nextSignificant($tokens, $i + 1);
                    $findings = $argument !== null && $argument->type === Token::STRING
                        ? [...$findings, ...self::url($argument->value)]
                        : [...$findings, Finding::error('remote_url', UrlRule::message('remote_url'))];
                } elseif (in_array($name, ['image-set', '-webkit-image-set', 'cross-fade', 'element'], true)) {
                    $findings[] = Finding::error('css_image_set', "{$token->value}() isn't allowed.");
                } elseif ($name === 'expression') {
                    $findings[] = Finding::error('css_expression', 'expression() isn\'t allowed.');
                }
            }

            // Structure, for property names and the portal flags.
            if ($token->type === Token::OPEN_CURLY) {
                $depth++;
                $expectProperty = true;
                $property = null;

                continue;
            }
            if ($token->type === Token::CLOSE_CURLY) {
                $depth = max(0, $depth - 1);
                $selector = $depth === 0 ? '' : $selector;
                $expectProperty = $depth > 0;
                $property = null;

                continue;
            }
            if ($token->type === Token::SEMICOLON) {
                $expectProperty = $depth > 0;
                $property = null;

                continue;
            }

            if ($depth === 0 && $context !== self::INLINE) {
                $selector .= $token->value.' ';

                continue;
            }

            if ($expectProperty && $token->type === Token::IDENT && self::nextSignificant($tokens, $i + 1)?->type === Token::COLON) {
                $property = strtolower($token->value);
                $expectProperty = false;

                if (in_array($property, ['behavior', '-moz-binding'], true)) {
                    $findings[] = Finding::error('css_behavior', "The {$token->value} property isn't allowed.");
                }

                continue;
            }

            if ($context === self::PORTAL && $property !== null) {
                $findings = [...$findings, ...self::portalFlags($property, $token, $selector)];
            }
        }

        return self::unique($findings);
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
     * @return list<Finding>
     */
    private static function portalFlags(string $property, Token $token, string $selector): array
    {
        $value = strtolower($token->value);

        return array_values(array_filter([
            $property === 'content' && $token->type === Token::STRING && trim($token->value) !== ''
                ? Finding::flag('css_content_string', 'Adds text with content: check it isn\'t fake payment instructions.') : null,
            $property === 'position' && in_array($value, ['fixed', 'sticky'], true)
                ? Finding::flag('css_fixed_position', 'Uses position: '.$value.': check it doesn\'t cover the page or the payment form.') : null,
            $property === 'z-index' && $token->type === Token::NUMBER && $token->number > 999
                ? Finding::flag('css_high_z_index', 'Very high z-index: check nothing is laid over the payment form.') : null,
            self::hides($property, $token) && self::mentionsPayment($selector)
                ? Finding::flag('css_hides_payment', 'Hides or fades something that looks payment-related: '.trim($selector)) : null,
        ]));
    }

    private static function hides(string $property, Token $token): bool
    {
        $value = strtolower($token->value);

        return ($property === 'display' && $value === 'none')
            || ($property === 'visibility' && $value === 'hidden')
            || ($property === 'opacity' && $token->type === Token::NUMBER && $token->number < 0.2);
    }

    private static function mentionsPayment(string $selector): bool
    {
        $selector = strtolower($selector);

        foreach (self::PAYMENT_WORDS as $word) {
            if (str_contains($selector, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Token>  $tokens
     */
    private static function nextSignificant(array $tokens, int $from): ?Token
    {
        for ($i = $from, $count = count($tokens); $i < $count; $i++) {
            if ($tokens[$i]->type !== Token::WHITESPACE) {
                return $tokens[$i];
            }
        }

        return null;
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
