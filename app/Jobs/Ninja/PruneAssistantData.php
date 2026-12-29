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

namespace App\Jobs\Ninja;

use App\Libraries\MultiDB;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Removes the AI assistant's usage rows and write log after 13 months.
 */
class PruneAssistantData implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function handle(): void
    {
        foreach (config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [null] as $db) {
            if ($db) {
                MultiDB::setDB($db);
            }

            $cutoff = now()->subMonths(13);

            DB::table('assistant_usages')->where('date', '<', $cutoff->toDateString())->delete();
            DB::table('assistant_writes')->where('created_at', '<', $cutoff)->delete();
        }
    }
}
