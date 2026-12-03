<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules\Css;

/**
 * A CSS tokenizer following CSS Syntax Level 3 (https://www.w3.org/TR/css-syntax-3/#tokenization),
 * so the rules see what a browser sees: escapes are decoded (`\75 rl(` is `url(`), comments are
 * dropped, and `url(...)` without quotes becomes one URL token. Works on UTF-8 code points.
 * `sawBackslash` tells portal rules to reject the CSS outright (PLAN.md section 4).
 */
final class Tokenizer
{
    /** @var list<string> */
    private array $chars;

    private int $pos = 0;

    private int $length;

    public bool $sawBackslash = false;

    public function __construct(string $css)
    {
        $css = str_replace(["\r\n", "\r", "\f", "\0"], ["\n", "\n", "\n", "\u{FFFD}"], $css);
        $this->chars = mb_str_split($css, 1, 'UTF-8');
        $this->length = count($this->chars);
        $this->sawBackslash = str_contains($css, '\\');
    }

    /**
     * @return list<Token>
     */
    public static function tokenize(string $css): array
    {
        return (new self($css))->all();
    }

    /**
     * @return list<Token>
     */
    public function all(): array
    {
        $tokens = [];

        while (($token = $this->next()) !== null) {
            $tokens[] = $token;
        }

        return $tokens;
    }

    private function next(): ?Token
    {
        $this->skipComments();

        if ($this->pos >= $this->length) {
            return null;
        }

        $c = $this->chars[$this->pos];

        if (self::isWhitespace($c)) {
            while ($this->pos < $this->length && self::isWhitespace($this->chars[$this->pos])) {
                $this->pos++;
            }

            return new Token(Token::WHITESPACE, ' ');
        }

        if ($c === '"' || $c === "'") {
            $this->pos++;

            return $this->string($c);
        }

        if ($c === '#') {
            if ($this->isNameChar($this->peek(1)) || $this->isValidEscape(1)) {
                $this->pos++;

                return new Token(Token::HASH, $this->name());
            }
            $this->pos++;

            return new Token(Token::DELIM, '#');
        }

        if ($c === '(' || $c === ')' || $c === '[' || $c === ']' || $c === '{' || $c === '}') {
            $this->pos++;

            return new Token($c);
        }

        if ($c === ',' || $c === ':' || $c === ';') {
            $this->pos++;

            return new Token(['', ',' => Token::COMMA, ':' => Token::COLON, ';' => Token::SEMICOLON][$c]);
        }

        if ($c === '+' || $c === '.') {
            if ($this->startsNumber(0)) {
                return $this->numeric();
            }
            $this->pos++;

            return new Token(Token::DELIM, $c);
        }

        if ($c === '-') {
            if ($this->startsNumber(0)) {
                return $this->numeric();
            }
            if ($this->peek(1) === '-' && $this->peek(2) === '>') {
                $this->pos += 3;

                return new Token(Token::CDC);
            }
            if ($this->startsIdentifier(0)) {
                return $this->identLike();
            }
            $this->pos++;

            return new Token(Token::DELIM, '-');
        }

        if ($c === '<' && $this->peek(1) === '!' && $this->peek(2) === '-' && $this->peek(3) === '-') {
            $this->pos += 4;

            return new Token(Token::CDO);
        }

        if ($c === '@') {
            if ($this->startsIdentifier(1)) {
                $this->pos++;

                return new Token(Token::AT_KEYWORD, $this->name());
            }
            $this->pos++;

            return new Token(Token::DELIM, '@');
        }

        if ($c === '\\') {
            if ($this->isValidEscape(0)) {
                return $this->identLike();
            }
            $this->pos++;

            return new Token(Token::DELIM, '\\');
        }

        if (ctype_digit($c)) {
            return $this->numeric();
        }

        if ($this->isNameStart($c)) {
            return $this->identLike();
        }

        $this->pos++;

        return new Token(Token::DELIM, $c);
    }

    private function skipComments(): void
    {
        while ($this->peek(0) === '/' && $this->peek(1) === '*') {
            $end = $this->pos + 2;

            while ($end < $this->length && ! ($this->chars[$end] === '*' && ($this->chars[$end + 1] ?? '') === '/')) {
                $end++;
            }

            $this->pos = min($this->length, $end + 2);
        }
    }

    private function string(string $quote): Token
    {
        $value = '';

        while ($this->pos < $this->length) {
            $c = $this->chars[$this->pos++];

            if ($c === $quote) {
                return new Token(Token::STRING, $value);
            }
            if ($c === "\n") {
                $this->pos--;

                return new Token(Token::BAD_STRING, $value);
            }
            if ($c === '\\') {
                if ($this->pos >= $this->length) {
                    continue;
                }
                if ($this->chars[$this->pos] === "\n") {
                    $this->pos++;

                    continue;
                }
                $value .= $this->escape();

                continue;
            }
            $value .= $c;
        }

        return new Token(Token::STRING, $value);
    }

    private function identLike(): Token
    {
        $name = $this->name();

        if (strtolower($name) === 'url' && $this->peek(0) === '(') {
            $this->pos++;
            $offset = 0;

            while (self::isWhitespace($this->peek($offset)) && self::isWhitespace($this->peek($offset + 1))) {
                $offset++;
            }

            $next = self::isWhitespace($this->peek($offset)) ? $this->peek($offset + 1) : $this->peek($offset);

            if ($next === '"' || $next === "'") {
                return new Token(Token::FUNCTION, $name);
            }

            return $this->url();
        }

        if ($this->peek(0) === '(') {
            $this->pos++;

            return new Token(Token::FUNCTION, $name);
        }

        return new Token(Token::IDENT, $name);
    }

    private function url(): Token
    {
        $value = '';
        $this->skipWhitespace();

        while ($this->pos < $this->length) {
            $c = $this->chars[$this->pos++];

            if ($c === ')') {
                return new Token(Token::URL, $value);
            }
            if (self::isWhitespace($c)) {
                $this->skipWhitespace();

                if ($this->peek(0) === ')' || $this->pos >= $this->length) {
                    $this->pos++;

                    return new Token(Token::URL, $value);
                }

                return $this->badUrl($value);
            }
            if ($c === '"' || $c === "'" || $c === '(' || self::isNonPrintable($c)) {
                return $this->badUrl($value);
            }
            if ($c === '\\') {
                if ($this->isValidEscape(-1)) {
                    $value .= $this->escape();

                    continue;
                }

                return $this->badUrl($value);
            }
            $value .= $c;
        }

        return new Token(Token::URL, $value);
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->length && self::isWhitespace($this->chars[$this->pos])) {
            $this->pos++;
        }
    }

    private function badUrl(string $value): Token
    {
        while ($this->pos < $this->length) {
            $c = $this->chars[$this->pos++];

            if ($c === ')') {
                break;
            }
            if ($c === '\\' && $this->isValidEscape(-1)) {
                $this->escape();
            }
        }

        return new Token(Token::BAD_URL, $value);
    }

    private function numeric(): Token
    {
        $repr = '';

        if (in_array($this->peek(0), ['+', '-'], true)) {
            $repr .= $this->chars[$this->pos++];
        }
        while (ctype_digit($this->peek(0))) {
            $repr .= $this->chars[$this->pos++];
        }
        if ($this->peek(0) === '.' && ctype_digit($this->peek(1))) {
            $repr .= $this->chars[$this->pos++];
            while (ctype_digit($this->peek(0))) {
                $repr .= $this->chars[$this->pos++];
            }
        }
        if (in_array($this->peek(0), ['e', 'E'], true) && (ctype_digit($this->peek(1)) || (in_array($this->peek(1), ['+', '-'], true) && ctype_digit($this->peek(2))))) {
            $repr .= $this->chars[$this->pos++];
            if (in_array($this->peek(0), ['+', '-'], true)) {
                $repr .= $this->chars[$this->pos++];
            }
            while (ctype_digit($this->peek(0))) {
                $repr .= $this->chars[$this->pos++];
            }
        }

        $number = (float) $repr;

        if ($this->startsIdentifier(0)) {
            return new Token(Token::DIMENSION, $repr, $number, $this->name());
        }
        if ($this->peek(0) === '%') {
            $this->pos++;

            return new Token(Token::PERCENTAGE, $repr, $number);
        }

        return new Token(Token::NUMBER, $repr, $number);
    }

    private function name(): string
    {
        $name = '';

        while ($this->pos < $this->length) {
            $c = $this->chars[$this->pos];

            if ($this->isNameChar($c)) {
                $name .= $c;
                $this->pos++;
            } elseif ($this->isValidEscape(0)) {
                $this->pos++;
                $name .= $this->escape();
            } else {
                break;
            }
        }

        return $name;
    }

    /**
     * Consumes an escape (the backslash is already consumed) and returns the decoded character.
     */
    private function escape(): string
    {
        if ($this->pos >= $this->length) {
            return "\u{FFFD}";
        }

        $c = $this->chars[$this->pos++];

        if (ctype_xdigit($c)) {
            $hex = $c;
            while (strlen($hex) < 6 && ctype_xdigit($this->peek(0))) {
                $hex .= $this->chars[$this->pos++];
            }
            if (self::isWhitespace($this->peek(0))) {
                $this->pos++;
            }
            $code = (int) hexdec($hex);

            return ($code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) ? "\u{FFFD}" : mb_chr($code, 'UTF-8');
        }

        return $c;
    }

    private function isValidEscape(int $offset): bool
    {
        return $this->peek($offset) === '\\' && $this->peek($offset + 1) !== "\n" && $this->peek($offset + 1) !== '';
    }

    private function startsIdentifier(int $offset): bool
    {
        $c = $this->peek($offset);

        if ($c === '-') {
            return $this->isNameStart($this->peek($offset + 1)) || $this->peek($offset + 1) === '-' || $this->isValidEscape($offset + 1);
        }

        return $this->isNameStart($c) || $this->isValidEscape($offset);
    }

    private function startsNumber(int $offset): bool
    {
        $c = $this->peek($offset);

        if ($c === '+' || $c === '-') {
            return ctype_digit($this->peek($offset + 1)) || ($this->peek($offset + 1) === '.' && ctype_digit($this->peek($offset + 2)));
        }
        if ($c === '.') {
            return ctype_digit($this->peek($offset + 1));
        }

        return ctype_digit($c);
    }

    private function peek(int $offset): string
    {
        return $this->chars[$this->pos + $offset] ?? '';
    }

    private function isNameStart(string $c): bool
    {
        return $c !== '' && (ctype_alpha($c) || $c === '_' || strlen($c) > 1);
    }

    private function isNameChar(string $c): bool
    {
        return $this->isNameStart($c) || ctype_digit($c) || $c === '-';
    }

    private static function isWhitespace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n";
    }

    private static function isNonPrintable(string $c): bool
    {
        $o = mb_ord($c, 'UTF-8');

        return $o !== false && ($o <= 0x08 || $o === 0x0B || ($o >= 0x0E && $o <= 0x1F) || $o === 0x7F);
    }
}
