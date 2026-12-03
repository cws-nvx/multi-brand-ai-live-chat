<?php

namespace App\Console\Commands;

use App\Agent\AiBudget;
use App\Agent\Model\KeyGuard;
use App\Models\Tenant;
use App\Models\TenantAiSetting;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Shows whether the assistant is ready for live calls - WITHOUT revealing
 * the key (only "set" / "not set") and WITHOUT calling the model.
 *
 *   php artisan agent:status
 */
final class AgentStatus extends Command
{
    protected $signature = 'agent:status';

    protected $description = 'Show if a model key is set (never the key), the address check, the spend cap and spend, and each brand\'s models. No model call.';

    public function handle(AiBudget $budget, TenantContext $context): int
    {
        $cap = $budget->capUsd();
        $keySet = (string) config('agent.deepseek.api_key') !== '';
        $budget->ensureLedger(); // the spend-record file must exist before any reset could happen

        $this->table(['Check', 'Result'], [
            ['API key configured', $keySet ? 'yes (value never shown)' : 'NO'],
            ['Address allowed (https://api.deepseek.com only)', KeyGuard::endpoint() !== null ? 'yes' : 'NO - nothing will be sent'],
            ['Spend cap (all brands)', $cap === null ? 'NOT SET - no live calls' : sprintf('US$%.2f', $cap)],
            ['Spent so far', sprintf('US$%.6f', $budget->spentUsd())],
            ['  - counted in the database / in the spend-record file', sprintf('US$%.6f / US$%.6f', $budget->databaseSpentUsd(), $budget->ledgerSpentUsd())],
            ['Reserved by running calls', sprintf('US$%.6f', $budget->reservedUsd())],
            ['Max model calls per minute', (string) config('agent.deepseek.max_calls_per_minute')],
        ]);

        $rows = [];
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $settings = $context->run($tenant->id, fn () => TenantAiSetting::query()->first());
            $rows[] = [$tenant->name, $settings?->ai_enabled ? 'on' : 'OFF', $settings?->model_main, $settings?->model_fallback];
        }
        $this->table(['Brand', 'Automatic answers', 'Main model', 'Fallback model'], $rows);

        $ready = $keySet && $cap !== null && KeyGuard::endpoint() !== null;
        $ready ? $this->info('Ready for live calls (within the cap).') : $this->warn('Not ready for live calls - turns go quietly to staff.');

        return self::SUCCESS;
    }
}
