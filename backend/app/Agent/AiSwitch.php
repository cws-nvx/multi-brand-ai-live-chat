<?php

namespace App\Agent;

use App\Models\AiSettingChange;
use App\Models\AiTurn;
use App\Models\Tenant;
use App\Models\TenantAiSetting;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The brand's "automatic answers on/off" switch (brief Part D req. 4, P3-08).
 *
 * - Staff can switch their brand; every change is logged (who, when, why).
 * - P4-07: ONE spend cap for everything. When the total recorded spend
 *   reaches it, automatic answers switch themselves off for EVERY brand
 *   ("system"), also logged.
 * - Switching back on while the spend is at or over the cap is refused.
 */
final class AiSwitch
{
    public function __construct(
        private readonly AiBudget $budget,
        private readonly TenantContext $tenant,
    ) {
    }

    public function settings(): TenantAiSetting
    {
        return TenantAiSetting::query()->firstOrFail();
    }

    public function enabled(): bool
    {
        return (bool) TenantAiSetting::query()->value('ai_enabled');
    }

    /** What THIS brand's turns cost (shown on its staff page). */
    public function brandSpentUsd(): float
    {
        return round((float) AiTurn::query()->sum('cost_usd'), 6);
    }

    public function capUsd(): ?float
    {
        return $this->budget->capUsd();
    }

    /** At or over the cap. (With no cap configured, live calls are refused anyway.) */
    public function capReached(): bool
    {
        $cap = $this->budget->capUsd();

        return $cap !== null && $this->budget->spentUsd() >= $cap;
    }

    /**
     * @throws RuntimeException when switching on while the spend cap is reached
     */
    public function set(bool $enabled, ?User $staff, ?string $reason, ?string $actorType = null): TenantAiSetting
    {
        if ($enabled && $this->capReached()) {
            throw new RuntimeException('The spend cap has been reached. Raise the cap before switching automatic answers back on.');
        }

        return DB::transaction(function () use ($enabled, $staff, $reason, $actorType) {
            $settings = TenantAiSetting::query()->lockForUpdate()->firstOrFail();
            if ($settings->ai_enabled === $enabled) {
                return $settings;
            }

            $settings->ai_enabled = $enabled;
            $settings->save();

            AiSettingChange::create([
                'enabled' => $enabled,
                // 'eval' = switched by chat:eval for its "AI off" cases (P5-08).
                'actor_type' => $actorType ?? ($staff ? 'staff' : 'system'),
                'actor_user_id' => $staff?->id,
                'reason' => $reason === null ? null : mb_substr($reason, 0, 200),
            ]);

            return $settings;
        });
    }

    /** Called after a call that cost money. True if it switched brands off. */
    public function enforceSpendCap(): bool
    {
        if (! $this->capReached()) {
            return false;
        }

        $reason = sprintf('Spend cap reached: US$%.4f of US$%.2f (all brands)', $this->budget->spentUsd(), $this->budget->capUsd());
        $switched = false;
        foreach (Tenant::query()->pluck('id') as $tenantId) {
            $switched = $this->tenant->run($tenantId, function () use ($reason) {
                if (! $this->enabled()) {
                    return false;
                }
                $this->set(false, null, $reason);

                return true;
            }) || $switched;
        }

        return $switched;
    }
}
