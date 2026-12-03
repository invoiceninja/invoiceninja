<?php

declare(strict_types=1);

namespace InvoiceNinja\GalleryRules;

/**
 * The outcome of validating one item: errors reject it, flags go to moderation.
 */
final class ValidationResult
{
    /**
     * @param  list<Finding>  $findings
     */
    public function __construct(public readonly array $findings) {}

    public function passes(): bool
    {
        return $this->errors() === [];
    }

    /**
     * @return list<Finding>
     */
    public function errors(): array
    {
        return array_values(array_filter($this->findings, fn (Finding $finding): bool => $finding->severity === Finding::ERROR));
    }

    /**
     * @return list<Finding>
     */
    public function flags(): array
    {
        return array_values(array_filter($this->findings, fn (Finding $finding): bool => $finding->severity === Finding::FLAG));
    }

    /**
     * Sorted unique codes of one severity, as the fixture corpus records them.
     *
     * @return list<string>
     */
    public function codes(string $severity): array
    {
        $codes = array_unique(array_map(fn (Finding $finding): string => $finding->code, $severity === Finding::ERROR ? $this->errors() : $this->flags()));
        sort($codes);

        return $codes;
    }
}
