<?php

namespace App\Chat\Jobs;

use App\Chat\ChatService;
use App\Tenancy\Jobs\SetTenantForJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Scheduled after every brand-side message (P2-03). When it runs it closes
 * the chat ONLY if nothing happened since that message and the player is not
 * waiting for an answer. Otherwise it does nothing - a newer message will
 * have scheduled its own check.
 */
final class AutoCloseIfIdle implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $tenantId,
        public readonly int $conversationId,
        public readonly int $lastBrandMessageId,
    ) {
    }

    public function middleware(): array
    {
        return [new SetTenantForJob($this->tenantId)];
    }

    public function handle(ChatService $chat): void
    {
        $chat->autoCloseIfIdle($this->conversationId, $this->lastBrandMessageId);
    }
}
