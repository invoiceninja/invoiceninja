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

namespace App\Jobs\Invoice;

use App\Models\PurchaseOrder;
use App\Models\Quote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class InjectSignature implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private ?string $selection_key = null;

    /**
     * Create a new job instance.
     *
     * @param \App\Models\Invoice | \App\Models\Quote | \App\Models\Credit | \App\Models\PurchaseOrder $entity
     * @param int $contact_id
     * @param string $signature
     * @param string $ip
     */
    public function __construct(public \App\Models\Invoice|\App\Models\Quote|\App\Models\Credit|\App\Models\PurchaseOrder $entity, private int $contact_id, private string $signature, private ?string $ip)
    {
        $this->selection_key = $entity instanceof Quote ? ($entity->backup?->option_selection['key'] ?? null) : null;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        if ($this->selection_key !== null) {
            DB::transaction(function () {
                $quote = $this->entity->newQuery()->withTrashed()->whereKey($this->entity->id)->lockForUpdate()->first();
                if (($quote?->backup?->option_selection['key'] ?? null) === $this->selection_key) {
                    $this->entity = $quote;
                    $this->injectSignature();
                }
            });
            return;
        }

        $this->injectSignature();
    }

    private function injectSignature(): void
    {
        $invitation = false;

        if ($this->entity instanceof PurchaseOrder) {
            $invitation = $this->entity->invitations()->where('vendor_contact_id', $this->contact_id)->first();

            if (!$invitation) {
                $invitation = $this->entity->invitations->first();
            }

        } else {

            $invitation = $this->entity->invitations()->where('client_contact_id', $this->contact_id)->first();

            if (!$invitation) {
                $invitation = $this->entity->invitations->first();
            }
        }

        if (! $invitation) {
            return;
        }

        $invitation->signature_base64 = $this->signature;
        $invitation->signature_date = now();
        $invitation->signature_ip = $this->ip;
        $invitation->save();

    }
}
