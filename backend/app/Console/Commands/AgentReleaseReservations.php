<?php

namespace App\Console\Commands;

use App\Agent\AiBudget;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Releases cost reservations left behind by a crash (P4-07). A reservation
 * only makes the budget stricter, so leaving one is safe - but it slowly
 * eats into the cap. Refuses while any answer is being prepared.
 *
 *   php artisan agent:release-reservations
 */
final class AgentReleaseReservations extends Command
{
    protected $signature = 'agent:release-reservations';

    protected $description = 'Release cost reservations left by a crash (refuses while any answer is being prepared).';

    public function handle(AiBudget $budget, TenantContext $context): int
    {
        $running = 0;
        foreach (Tenant::query()->pluck('id') as $tenantId) {
            $running += $context->run($tenantId, fn () => Conversation::query()
                ->where('status', Conversation::AI_ANSWERING)
                ->where('turn_started_at', '>', now()->subSeconds((int) config('agent.stale_turn_seconds')))
                ->count());
        }

        if ($running > 0) {
            $this->error("{$running} answer(s) are being prepared right now - nothing released. Try again in a minute.");

            return self::FAILURE;
        }

        $released = $budget->releaseAllReservations();
        $this->info(sprintf('Released US$%.6f of reservations. Spent so far: US$%.6f.', $released, $budget->spentUsd()));

        return self::SUCCESS;
    }
}
