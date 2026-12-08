<?php

namespace App\Chat;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One realtime event, sent to ONE channel.
 *
 * - Payload is always { "type": ..., "data": ... } and the event name equals
 *   the type (brief, Part G).
 * - The data is prepared in advance (plain arrays, no database models), so the
 *   queue worker that sends it never needs to read the database - and can
 *   never accidentally load another brand's data.
 * - Sent through the queue ("broadcasts"), so a slow or failing Pusher call
 *   never slows down or breaks the request that created it (P2-10).
 *
 * Player and staff channels get SEPARATE instances with different data
 * (player data never says "ai" or "staff" - decision P2-02).
 */
final class ChatBroadcast implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public const MESSAGE_CREATED = 'message.created';

    /** A message staff already have, sent again with new details (a photo's reading) - staff channel only. */
    public const MESSAGE_UPDATED = 'message.updated';

    public const MESSAGE_READ = 'message.read';

    public const CONVERSATION_UPDATED = 'conversation.updated';

    public const CHAT_TYPING = 'chat.typing';

    public const AI_HANDOFF_TRIGGERED = 'ai.handoff.triggered';

    /** Name of the queue that carries realtime events. */
    public string $broadcastQueue = 'broadcasts';

    /**
     * @param  string  $channel  channel name WITHOUT "private-" (see Channels)
     */
    public function __construct(
        public readonly string $type,
        public readonly string $channel,
        public readonly array $data,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
    }

    public function broadcastAs(): string
    {
        return $this->type;
    }

    public function broadcastWith(): array
    {
        return ['type' => $this->type, 'data' => $this->data];
    }

    public function broadcastQueue(): string
    {
        return $this->broadcastQueue;
    }
}
