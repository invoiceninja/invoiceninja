<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2025. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Jobs\Bank;

use App\Helpers\Bank\EnableBanking\EnableBanking;
use App\Libraries\MultiDB;
use App\Models\BankIntegration;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Notifications\Ninja\GenericNinjaAdminNotification;
use App\Services\Bank\BankMatchingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessBankTransactionsEnableBanking implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private BankIntegration $bank_integration;

    private ?string $from_date;

    public Company $company;
    public EnableBanking $enablebanking;
    public bool $enablebanking_account = false;

    /**
     * Create a new job instance.
     */
    public function __construct(BankIntegration $bank_integration)
    {
        $this->bank_integration = $bank_integration;
        $this->from_date = $bank_integration->from_date ?: now()->subDays(90);
        $this->company = $this->bank_integration->company;
    }

    /**
     * Execute the job.
     *
     *
     * @return void
     */
    public function handle()
    {
        if ($this->bank_integration->integration_type != BankIntegration::INTEGRATION_TYPE_ENABLEBANKING) {
            throw new \Exception("Invalid BankIntegration Type");
        }

        if (!(config('ninja.enablebanking.application_id') && config('ninja.enablebanking.key_path'))) {
            throw new \Exception("Missing credentials for bank_integration service enablebanking");
        }

        $this->enablebanking = new EnableBanking();

        set_time_limit(0);

        nlog("EnableBanking: Processing transactions for account: {$this->bank_integration->account->key}");

        // UPDATE ACCOUNT
        try {
            // updateAccount() sets $this->enablebanking_account only when the session is still active
            $this->updateAccount();
        } catch (\Exception $e) {
            nlog("EnableBanking: {$this->bank_integration->nordigen_account_id} - exited abnormally => " . $e->getMessage());

            $content = [
                "Processing transactions for account: {$this->bank_integration->nordigen_account_id} failed",
                "Exception Details => ",
                $e->getMessage(),
            ];

            $this->bank_integration->company->notification(new GenericNinjaAdminNotification($content))->ninja();

            sleep(1);
            throw $e;
        }

        if (!$this->enablebanking_account) {
            return;
        }

        // UPDATE TRANSACTIONS
        try {
            $this->processTransactions();
        } catch (\Exception $e) {
            nlog("EnableBanking: {$this->bank_integration->nordigen_account_id} - exited abnormally => " . $e->getMessage());

            $content = [
                "Processing transactions for account: {$this->bank_integration->nordigen_account_id} failed",
                "Exception Details => ",
                $e->getMessage(),
            ];

            $this->bank_integration->company->notification(new GenericNinjaAdminNotification($content))->ninja();

            throw $e;
        }

        // Perform Matching
        BankMatchingService::dispatch($this->company->id, $this->company->db);
    }

    private function updateAccount()
    {
        // The session id is stored in requisition_id (reused Nordigen column). Without it the
        // integration can never sync again, so it has to be reconnected.
        if (empty($this->bank_integration->requisition_id)) {
            $this->disable('INVALID');

            return;
        }

        $status = $this->enablebanking->sessionStatus($this->bank_integration->requisition_id);

        // Final status (expired, revoked by the user, closed, ...): disable and ask to reconnect.
        // The session status also covers the consent expiry (valid_until).
        if (in_array($status, EnableBanking::SESSION_TERMINAL_STATUSES, true)) {
            $this->disable($status);

            $this->enablebanking->disabledAccountEmail($this->bank_integration);

            return;
        }

        // Not (yet) authorized or the status could not be read (rate limit, server error,
        // timeout): transient. Leave the integration untouched and retry on the next cycle.
        if ($status !== 'AUTHORIZED') {
            nlog("EnableBanking: session {$this->bank_integration->requisition_id} status == " . ($status ?? 'unknown') . ', retrying later');

            return;
        }

        $this->enablebanking_account = true;
        $this->bank_integration->disabled_upstream = false;
        $this->bank_integration->bank_account_status = "READY";
        $this->bank_integration->save();

    }

    private function disable(string $status): void
    {
        $this->bank_integration->disabled_upstream = true;
        $this->bank_integration->bank_account_status = $status;
        $this->bank_integration->save();

        nlog("EnableBanking: session '{$this->bank_integration->requisition_id}' inactive (status={$status}) for account: {$this->bank_integration->nordigen_account_id}");
    }

    private function processTransactions()
    {
        //Get transactions
        $transactions = $this->enablebanking->getTransactions(
            $this->company,
            $this->bank_integration->nordigen_account_id,
            $this->from_date
        );

        //if no transactions, update the from_date and move on
        if (count($transactions) == 0) {

            $this->bank_integration->from_date = now()->subDays(5);
            $this->bank_integration->disabled_upstream = false;
            $this->bank_integration->save();

            return;
        }

        //Harvest the company

        MultiDB::setDb($this->company->db);

        /*Get the user */
        $user_id = $this->company->owner()->id;

        /* Unguard the model to perform batch inserts */
        BankTransaction::unguard();

        $now = now();

        $stale = $this->staleCandidates($transactions);

        foreach ($transactions as $transaction) {

            // Check if transaction already exists
            if (BankTransaction::where('company_id', $this->company->id)
                ->where('nordigen_transaction_id', $transaction['nordigen_transaction_id'])
                ->where('bank_integration_id', $this->bank_integration->id)
                ->where('is_deleted', 0)
                ->withTrashed()
                ->exists()) {
                continue;
            }

            // The bank may have corrected a booked transaction (booking date, order within a day),
            // which changes a generated entry_reference. Re-key the stored row instead of importing
            // the same transaction a second time.
            if ($this->rekeyStaleTransaction($stale, $transaction)) {
                continue;
            }

            //this should be much faster to insert than using ::create()
            \DB::table('bank_transactions')->insert(
                array_merge($transaction, [
                    'company_id' => $this->company->id,
                    'user_id' => $user_id,
                    'bank_integration_id' => $this->bank_integration->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
            );

        }

        $this->bank_integration->from_date = now()->subDays(5);
        $this->bank_integration->save();
    }

    /**
     * Stored transactions inside the fetched window that the bank no longer returns under
     * their stored identifier. Everything the bank still returns is in the batch, so these
     * are the only rows that can be an earlier copy of a re-referenced transaction.
     *
     * Only the columns needed for the comparison are read, and the batch ids are filtered in
     * PHP (no large IN clause, which can hit the bindings limit on some databases).
     *
     * @param array $transactions the transformed batch
     * @return array<int, object>
     */
    private function staleCandidates(array $transactions): array
    {
        $in_batch = array_flip(array_column($transactions, 'nordigen_transaction_id'));

        return \DB::table('bank_transactions')
            ->where('company_id', $this->company->id)
            ->where('bank_integration_id', $this->bank_integration->id)
            ->where('is_deleted', 0)
            ->where('date', '>=', \Carbon\Carbon::parse($this->from_date)->format('Y-m-d'))
            ->get(['id', 'nordigen_transaction_id', 'amount', 'base_type', 'currency_id', 'description'])
            ->reject(fn ($row) => isset($in_batch[$row->nordigen_transaction_id]))
            ->values()
            ->all();
    }

    /**
     * Re-key a stored row that is the same transaction as $transaction under a new reference.
     * A stored row is claimed at most once, so genuinely distinct but identical-looking
     * transactions are never merged.
     */
    private function rekeyStaleTransaction(array &$stale, array $transaction): bool
    {
        foreach ($stale as $key => $candidate) {
            if ((float) $candidate->amount !== (float) $transaction['amount']
                || $candidate->base_type !== $transaction['base_type']
                || (int) $candidate->currency_id !== (int) $transaction['currency_id']
                || (string) $candidate->description !== (string) $transaction['description']) {
                continue;
            }

            \DB::table('bank_transactions')->where('id', $candidate->id)->update([
                'nordigen_transaction_id' => $transaction['nordigen_transaction_id'],
                'date' => $transaction['date'],
                'updated_at' => now(),
            ]);

            unset($stale[$key]);

            return true;
        }

        return false;
    }
}
