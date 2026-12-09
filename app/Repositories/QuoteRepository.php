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

namespace App\Repositories;

use App\Models\Quote;
use App\Models\QuoteInvitation;
use App\Jobs\Product\UpdateOrCreateProduct;
use App\Services\Quote\QuoteOptions;
use Illuminate\Support\Facades\DB;

/**
 * QuoteRepository.
 */
class QuoteRepository extends BaseRepository
{
    public function save($data, Quote $quote): ?Quote
    {
        if (! $quote->id) {
            return $this->alternativeSave($data, $quote);
        }

        $dispatch_products = DB::transactionLevel() === 0;

        $quote = Quote::query()
                        ->withTrashed()
                        ->where('company_id', $quote->company_id)
                        ->where('id', $quote->id)
                        ->firstOrFail();

        $service = app(QuoteOptions::class);
        $service->assertEditable($quote, $data);
        $quote = $this->alternativeSave($data, $quote);

        if ($quote?->hasOptionSelection() && ! hash_equals($quote->backup->option_selection['revision'], $service->revision($quote))) {
            $quote = $service->invalidateSelection($quote);
        }

        return $quote;
    }

    public function getInvitationByKey($key): ?QuoteInvitation
    {
        return QuoteInvitation::query()->where('key', $key)->first();
    }
}
