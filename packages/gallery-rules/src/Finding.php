<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules;

/**
 * One result of the rules: an ERROR rejects the item (validation rejects, never strips, PLAN.md
 * section 4); a FLAG is for moderation to look at (e.g. a `content:` string in portal CSS).
 * `code` is stable and is what the fixture corpus asserts; `message` is for the creator.
 */
final class Finding
{
    public const ERROR = 'error';

    public const FLAG = 'flag';

    public function __construct(
        public readonly string $severity,
        public readonly string $code,
        public readonly string $message,
        public readonly string $field = '',
    ) {}

    public static function error(string $code, string $message, string $field = ''): self
    {
        return new self(self::ERROR, $code, $message, $field);
    }

    public static function flag(string $code, string $message, string $field = ''): self
    {
        return new self(self::FLAG, $code, $message, $field);
    }

    public function in(string $field): self
    {
        return new self($this->severity, $this->code, $this->message, $field);
    }
}
