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

namespace App\Http\ValidationRules\Quote;

use App\Models\Quote;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ConvertableQuoteRule implements ValidationRule
{
    public function __construct(private readonly array $ids) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {

        $quotes = Quote::withTrashed()
                        ->whereIn('id', $this->ids)
                        ->company()
                        ->get();

        foreach ($quotes as $quote) {
            if (! $quote->service()->isConvertable()) {
                $fail(ctrans('texts.quote_has_expired'));
            }
        }

    }

}
