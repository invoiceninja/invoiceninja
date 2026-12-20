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

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Models\Account;
use App\Models\AssistantWrite;
use Illuminate\Console\Command;

class AssistantWritesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ninja:assistant-writes
                            {--account= : An account key}
                            {--since= : The earliest date, YYYY-MM-DD; defaults to 7 days ago}
                            {--tool= : Only this write tool}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'List the changes users approved in the AI assistant, with the records they touched';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $since = $this->option('since') ? now()->parse((string) $this->option('since'))->startOfDay() : now()->subDays(7)->startOfDay();
        $rows = [];

        foreach (config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [null] as $db) {
            if ($db) {
                MultiDB::setDB($db);
            }

            $account_id = null;

            if ($this->option('account')) {
                $account = Account::query()->where('key', $this->option('account'))->first();

                if (! $account) {
                    continue;
                }

                $account_id = $account->id;
            }

            AssistantWrite::query()
                ->where('created_at', '>=', $since)
                ->when($account_id, fn ($query) => $query->where('account_id', $account_id))
                ->when($this->option('tool'), fn ($query) => $query->where('tool', $this->option('tool')))
                ->lazyById()
                ->each(function (AssistantWrite $write) use (&$rows) {
                    $rows[] = [
                        $write->created_at->toDateTimeString(),
                        $write->account_id,
                        $write->company_id,
                        $write->user_id,
                        $write->token_id,
                        $write->tool,
                        $write->status,
                        implode(',', $write->ids ?? []),
                        implode(',', $write->executed_ids ?? []),
                        implode(',', $write->skipped_ids ?? []),
                        $write->client_version,
                    ];
                });
        }

        $this->table(['created', 'account', 'company', 'user', 'token', 'tool', 'status', 'ids', 'executed', 'skipped', 'client'], $rows);

        return self::SUCCESS;
    }
}
