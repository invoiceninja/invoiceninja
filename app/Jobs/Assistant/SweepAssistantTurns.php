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

use App\Services\Assistant\AssistantTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Ends the assistant turns whose job never ran (its queue lost it, or the
 * process that was to run it after its response died): refused busy,
 * their provisional charge refunded, their reservation and locks released
 * (StreamAssistantTurn::abandon()).
 *
 * Only turns queued longer than the wait for a worker and a margin are
 * looked at, from the short list of turns not yet picked up
 * (AssistantTurn::takeOverdue()), never the whole cache; a turn whose job
 * started meanwhile is left to it.
 */
class SweepAssistantTurns implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        $overdue = AssistantTurn::takeOverdue(StreamAssistantTurn::queueWaitSeconds() + StreamAssistantTurn::SWEEP_MARGIN_SECONDS);

        foreach ($overdue as $job) {
            $job->abandon();
        }
    }
}
