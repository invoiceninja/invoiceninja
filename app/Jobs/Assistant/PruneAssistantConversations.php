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

namespace App\Jobs\Assistant;

use App\Libraries\MultiDB;
use App\Models\AssistantConversation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Deletes the AI assistant's conversations that are over, with their
 * messages, a few at a time.
 */
class PruneAssistantConversations implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const BATCH = 100;

    public function handle(): void
    {
        foreach (config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [null] as $db) {
            if ($db) {
                MultiDB::setDB($db);
            }

            try {
                do {
                    $deleted = AssistantConversation::query()
                        ->where('updated_at', '<=', AssistantConversation::cutoff())
                        ->limit(self::BATCH)
                        ->delete();
                } while ($deleted === self::BATCH);
            } catch (\Throwable $e) {
                // The other databases' still go.
                report($e);
            }
        }
    }
}
