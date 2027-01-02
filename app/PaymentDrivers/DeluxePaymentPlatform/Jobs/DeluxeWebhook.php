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

namespace App\PaymentDrivers\DeluxePaymentPlatform\Jobs;

use App\Libraries\MultiDB;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\PaymentDrivers\DeluxePaymentPlatformPaymentDriver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Processes a Deluxe TRANSACTION webhook off the request cycle.
 *
 * Only the transaction ID from the (unsigned) webhook is used: the transaction
 * is looked up through the Deluxe API and the payment recorded from that
 * response. A failed Deluxe API call throws, so the job is retried.
 */
class DeluxeWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $tries = 5;

    public $deleteWhenMissingModels = true;

    public function __construct(
        public string $transaction_id,
        public string $company_key,
        public int $company_gateway_id,
    ) {}

    /**
     * Seconds to wait before each retry.
     */
    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    /**
     * Deluxe can send the same transaction more than once; handle one at a time.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("deluxe-webhook-{$this->transaction_id}"))
            ->releaseAfter(30)
            ->expireAfter(300)];
    }

    public function handle(): void
    {
        MultiDB::findAndSetDbByCompanyKey($this->company_key);

        $company = Company::query()->where('company_key', $this->company_key)->first();

        if (! $company) {
            nlog("Deluxe webhook: company not found for key {$this->company_key}");

            return;
        }

        $company_gateway = CompanyGateway::query()
            ->where('id', $this->company_gateway_id)
            ->where('company_id', $company->id)
            ->first();

        $driver = $company_gateway?->driver();

        if (! $driver instanceof DeluxePaymentPlatformPaymentDriver) {
            nlog("Deluxe webhook: company gateway {$this->company_gateway_id} not found");

            return;
        }

        $result = $driver->init()->processTransactionNotification($this->transaction_id);

        nlog("Deluxe webhook: transaction {$this->transaction_id}: {$result}");
    }
}
