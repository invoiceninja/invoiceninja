<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules\Css;

/**
 * One CSS token (CSS Syntax Level 3). `value` is the DECODED value: escapes are already
 * resolved, so `\75 rl(` arrives as a function token named "url".
 */
final class Token
{
    public const IDENT = 'ident';

    public const FUNCTION = 'function';

    public const AT_KEYWORD = 'at-keyword';

    public const HASH = 'hash';

    public const STRING = 'string';

    public const BAD_STRING = 'bad-string';

    public const URL = 'url';

    public const BAD_URL = 'bad-url';

    public const DELIM = 'delim';

    public const NUMBER = 'number';

    public const PERCENTAGE = 'percentage';

    public const DIMENSION = 'dimension';

    public const WHITESPACE = 'whitespace';

    public const CDO = 'cdo';

    public const CDC = 'cdc';

    public const COLON = 'colon';

    public const SEMICOLON = 'semicolon';

    public const COMMA = 'comma';

    public const OPEN_SQUARE = '[';

    public const CLOSE_SQUARE = ']';

    public const OPEN_PAREN = '(';

    public const CLOSE_PAREN = ')';

    public const OPEN_CURLY = '{';

    public const CLOSE_CURLY = '}';

    public function __construct(
        public readonly string $type,
        public readonly string $value = '',
        public readonly float $number = 0.0,
        public readonly string $unit = '',
    ) {}

    public function is(string $type, ?string $value = null): bool
    {
        return $this->type === $type && ($value === null || strtolower($this->value) === strtolower($value));
    }
}
