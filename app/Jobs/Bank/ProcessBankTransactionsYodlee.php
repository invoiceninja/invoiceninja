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

namespace App\Jobs\Bank;

use App\Helpers\Bank\Yodlee\Transformer\AccountTransformer;
use App\Helpers\Bank\Yodlee\Yodlee;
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
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class ProcessBankTransactionsYodlee implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private ?string $from_date;

    private bool $stop_loop = true;

    private int $skip = 0;

    public Company $company;

    public $maxExceptions = 6;

    public $tries = 6;

    /**
     * Create a new job instance.
     */
    public function __construct(private string $bank_integration_account_id, private int $bank_integration_id, private string $db)
    {
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHour();
    }

    /**
     * Execute the job.
     *
     *
     * @return void
     */
    public function handle()
    {
        set_time_limit(600);

        MultiDB::setDb($this->db);

        $bank_integration = BankIntegration::query()->find($this->bank_integration_id);
        
        if (! $bank_integration) {
            nlog("Yodlee: bank integration {$this->bank_integration_id} missing, skipping");
            return;
        }

        $this->from_date = $bank_integration->from_date;
        $this->company = $bank_integration->company;


        //Loop through everything until we are up to date - improve handling of delayed accounts
        $this->from_date = $bank_integration->from_date ? Carbon::parse($this->from_date)->subWeeks(2)->format('Y-m-d') : '2021-01-01';

        nlog("Yodlee: Processing transactions for account: {$bank_integration->account->key}");

        $yodlee = new Yodlee($this->bank_integration_account_id);

        try {
            $account_summary = $yodlee->getAccountSummary($bank_integration->bank_account_id);

            if ($account_summary) {
                $at = new AccountTransformer();
                $account = $at->transform($account_summary);

                if ($account[0]) {
                    $bank_integration->balance = $account[0]['current_balance'];
                    $bank_integration->currency = $account[0]['account_currency'];
                    $bank_integration->bank_account_status = $account[0]['account_status'];
                    $bank_integration->disabled_upstream = $account[0]['disabled_upstream'];
                    $bank_integration->save();
                }
            }
        } catch (\Exception $e) {
            nlog("YODLEE: unable to update account summary for {$bank_integration->bank_account_id} => " . $e->getMessage());
            $bank_integration->disabled_upstream = true;
            $bank_integration->save();
            $this->stop_loop = false;
            return;
        }

        if ($bank_integration->disabled_upstream) {
            nlog("Yodlee: account disabled upstream: {$bank_integration->bank_account_id} status: {$bank_integration->bank_account_status}");
            $this->stop_loop = false;
            return;
        }


        do {
            try {
                $this->processTransactions($yodlee, $bank_integration);
            } catch (\Exception $e) {
                nlog("Yodlee: {$bank_integration->bank_account_id} - exited abnormally => " . $e->getMessage());

                if ($e instanceof \App\Exceptions\YodleeApiException) {
                    $error = json_decode($e->getMessage(), true);

                    if (
                        ($error['errorCode'] ?? '') === 'Y800'
                        && ($error['errorMessage'] ?? '') === 'Invalid value for accountId'
                    ) {
                        $bank_integration->disabled_upstream = true;
                        $bank_integration->bank_account_status = 'Bank Account Requires Re-Linking';
                        $bank_integration->save();
                    }
                }

                $content = [
                    "Processing transactions for account: {$bank_integration->bank_account_id} failed",
                    "Exception Details => ",
                    $e->getMessage(),
                ];


                $bank_integration->company->notification(new GenericNinjaAdminNotification($content))->ninja();
                BankMatchingService::dispatch($this->company->id, $this->company->db);
                return;
            }
        } while ($this->stop_loop);

        BankMatchingService::dispatch($this->company->id, $this->company->db);
    }


    private function processTransactions(Yodlee $yodlee, BankIntegration $bank_integration)
    {

        $data = [
            'top' => 500,
            'fromDate' => $this->from_date,
            'accountId' => $bank_integration->bank_account_id,
            'skip' => $this->skip,
        ];

        //Get transaction count object
        $transaction_count = $yodlee->getTransactionCount($data);

        //Get int count
        $count = $transaction_count->transaction->TOTAL->count;

        sleep(1);

        //get transactions array
        $transactions = $yodlee->getTransactions($data);

        //if no transactions, update the from_date and move on
        if (count($transactions) == 0) {
            $bank_integration->from_date = now()->subDays(2);
            $bank_integration->disabled_upstream = false;
            $bank_integration->save();
            $this->stop_loop = false;
            return;
        }

        //Harvest the company

        MultiDB::setDb($this->db);

        /*Get the user */
        $user_id = $this->company->owner()->id;

        /* Unguard the model to perform batch inserts */
        BankTransaction::unguard();

        $now = now();

        foreach ($transactions as $transaction) {
            if ($this->isDuplicateTransaction($transaction)) {
                continue;
            }

            //this should be much faster to insert than using ::create()
            $bt = \DB::table('bank_transactions')->insert(
                array_merge($transaction, [
                    'company_id' => $this->company->id,
                    'user_id' => $user_id,
                    'bank_integration_id' => $bank_integration->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
            );
        }


        BankTransaction::reguard();

        $this->skip = $this->skip + 500;

        if ($count < 500) {
            $this->stop_loop = false;
            $bank_integration->from_date = now()->subDays(2);
            $bank_integration->save();
        }
    }

    /**
     * Determines whether an incoming transaction already exists for this company.
     *
     * Two checks are applied:
     *  1. Exact upstream id match, scoped to this integration. Catches the
     *     steady-state case where the same feed is re-fetched (Yodlee ids are
     *     stable within a single integration).
     *  2. Company-grain natural-key match. Catches duplicates that arrive under a
     *     *new* bank_integration_id after the user re-links the same bank account
     *     (Yodlee re-issues transaction ids, so check 1 misses them). The running
     *     balance + check number (persisted in the Yodlee-unused participant /
     *     participant_name columns) disambiguate genuinely-distinct same-day /
     *     same-amount transactions: a real duplicate carries the *same* running
     *     balance, whereas two distinct payments leave different balances behind.
     *     The disambiguators are applied null-tolerantly so we never create a
     *     duplicate against legacy rows captured before they were populated.
     *
     * @param array<string, mixed> $transaction
     */
    private function isDuplicateTransaction(array $transaction): bool
    {
        $exists_by_id = BankTransaction::query()
            ->where('company_id', $this->company->id)
            ->where('bank_integration_id', $this->bank_integration_id)
            ->where('transaction_id', $transaction['transaction_id'])
            ->withTrashed()
            ->exists();

        if ($exists_by_id) {
            return true;
        }

        $query = BankTransaction::query()
            ->where('company_id', $this->company->id)
            ->where('amount', $transaction['amount'])
            ->where('currency_id', $transaction['currency_id'])
            ->where('account_type', $transaction['account_type'])
            ->where('category_type', $transaction['category_type'])
            ->where('date', $transaction['date'])
            ->where('description', $transaction['description'])
            ->withTrashed();

        if (!is_null($transaction['participant'] ?? null)) {
            $query->where(function ($q) use ($transaction) {
                $q->whereNull('participant')
                  ->orWhere('participant', $transaction['participant']);
            });
        }

        if (!is_null($transaction['participant_name'] ?? null)) {
            $query->where(function ($q) use ($transaction) {
                $q->whereNull('participant_name')
                  ->orWhere('participant_name', $transaction['participant_name']);
            });
        }

        return $query->exists();
    }


    public function middleware()
    {
        return [(new WithoutOverlapping($this->bank_integration_account_id . $this->bank_integration_id))->releaseAfter(60)];
    }

    public function backoff()
    {
        return [rand(10, 15), rand(30, 40), rand(60, 79), rand(160, 200), rand(3000, 5000)];
    }
    
    public function failed(?\Throwable $e): void
    {
        nlog('Yodlee job failed permanently: ' . ($e?->getMessage() ?? 'unknown error'));
        $this->dispatchNextJobInChain();
    }

}
