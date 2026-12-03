<?php

namespace App\Agent\Jobs;

use App\Agent\TurnRunner;
use App\Tenancy\Jobs\SetTenantForJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Dispatched (with a ~2 s delay) after every player message (P3-01).
 * Only the job of the latest message in a burst does the work; if a turn is
 * already running in that chat, it waits and tries again.
 */
final class ProcessTurn implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 30;

    public function __construct(
        public readonly string $tenantId,
        public readonly int $conversationId,
        public readonly int $messageId,
    ) {
    }

    public function middleware(): array
    {
        return [new SetTenantForJob($this->tenantId)];
    }

    public function handle(TurnRunner $runner): void
    {
        if ($runner->run($this->conversationId, $this->messageId) === TurnRunner::BUSY) {
            // Another turn is running in this chat: try again shortly. 30 tries
            // x 3 s = 90 s, longer than the 60 s after which a stuck turn is
            // treated as crashed - so a waiting message is never given up on.
            $this->release(3);
        }
    }
}
