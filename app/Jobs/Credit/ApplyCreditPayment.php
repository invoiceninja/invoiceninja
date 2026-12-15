<?php

/**
 * Credit Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Credit Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Jobs\Credit;

use App\Utils\Number;
use App\Models\Credit;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Carbon;
use App\DataMapper\InvoiceItem;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ApplyCreditPayment implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $credit;

    public $payment;

    public $amount;

    /**
     * Create a new job instance.
     *
     * @param Credit $credit
     * @param Payment $payment
     * @param float $amount
     */
    public function __construct(Credit $credit, Payment $payment, float $amount)
    {
        $this->credit = $credit;
        $this->payment = $payment;
        $this->amount = $amount;
    }

    /**
     * Execute the job.
     *
     * @return bool True when the credit application was recorded.
     */
    public function handle(): bool
    {
        // The repository already inserts the paymentable with the correct amount.
        // Do not rewrite earlier applications for the same payment and credit.

        $this->credit = $this->credit->fresh() ?? $this->credit;
        $credit_balance = $this->credit->balance;

        if ($this->amount > $credit_balance) {
            return false;
        }

        $item_date = Carbon::parse($this->payment->date)->format($this->payment->client->date_format());
        $invoice_numbers = $this->payment->invoices()->pluck('number')->implode(',');

        $item = new InvoiceItem();
        $item->quantity = 0;
        $item->cost = $this->amount * -1;
        $item->notes = "{$item_date} - " . ctrans('texts.credit_payment', ['invoice_number' => $invoice_numbers]) . " " . Number::formatMoney($this->amount, $this->payment->client);
        $item->type_id = "1";

        $line_items = $this->credit->line_items;
        $line_items[] = $item;
        $this->credit->line_items = $line_items;

        if ($this->amount == $credit_balance) { //total credit applied.
            $this->credit
                ->service()
                ->markSent()
                ->setStatus(Credit::STATUS_APPLIED)
                ->adjustBalance($this->amount * -1)
                ->updatePaidToDate($this->amount)
                ->save();
        } else { //partial credit applied
            $this->credit
                ->service()
                ->markSent()
                ->setStatus(Credit::STATUS_PARTIAL)
                ->adjustBalance($this->amount * -1)
                ->updatePaidToDate($this->amount)
                ->save();
        }

        //22-08-2022
        $this->credit
             ->client
             ->fresh()
             ->service()
             ->adjustCreditBalance($this->amount * -1)
             ->save();

        /* Update Payment Applied Amount*/
        $this->payment->save();

        return true;
    }
}
