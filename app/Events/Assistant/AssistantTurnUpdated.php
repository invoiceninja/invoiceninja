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
 * News of a reply the assistant is writing
 * (App\Services\Assistant\AssistantBroadcaster), on the user's private
 * channel. Sent at once from the job that writes it, never queued again.
 */
class AssistantTurnUpdated implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    /**
     * @param  string $channel The user's channel, without its `private-` prefix (AssistantBroadcaster::channel()).
     * @param  array<string, mixed> $message
     */
    public function __construct(public string $channel, public array $message) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel($this->channel),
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
