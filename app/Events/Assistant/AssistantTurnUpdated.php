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

namespace App\Events\Assistant;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * One message of an assistant turn (App\Services\Assistant\AssistantTurnStream),
 * on the user's private channel. Sent at once from the job that runs the
 * turn, never queued again.
 */
class AssistantTurnUpdated implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    /**
     * @param  string $account_key
     * @param  string $user_hashed_id
     * @param  array<string, mixed> $message
     */
    public function __construct(public string $account_key, public string $user_hashed_id, public array $message) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("user-{$this->account_key}-{$this->user_hashed_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'assistant.turn';
    }

    public function broadcastWith(): array
    {
        return $this->message;
    }
}
