<?php

namespace App\Agent;

use App\Models\AiSettingChange;
use App\Models\AiTurn;
use App\Models\TenantAiSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The brand's "automatic answers on/off" switch (brief Part D req. 4, P3-08).
 *
 * - Staff can switch it; every change is logged (who, when, why).
 * - When the recorded spend for the brand reaches the cap
 *   (AI_SPEND_CAP_USD), it switches itself off ("system"), also logged.
 * - Switching back on while the spend is still at or over the cap is refused.
 */
final class AiSwitch
{
    public function settings(): TenantAiSetting
    {
        return TenantAiSetting::query()->firstOrFail();
    }

    public function enabled(): bool
    {
        return (bool) TenantAiSetting::query()->value('ai_enabled');
    }

    public function spentUsd(): float
    {
        return round((float) AiTurn::query()->sum('cost_usd'), 6);
    }

    public function capUsd(): ?float
    {
        $cap = config('agent.spend_cap_usd');

        return is_numeric($cap) && (float) $cap > 0 ? (float) $cap : null;
    }

    public function overCap(): bool
    {
        $cap = $this->capUsd();

        return $cap !== null && $this->spentUsd() >= $cap;
    }

    /**
     * @throws RuntimeException when switching on while over the spend cap
     */
    public function set(bool $enabled, ?User $staff, ?string $reason): TenantAiSetting
    {
        if ($enabled && $this->overCap()) {
            throw new RuntimeException('The spend cap has been reached. Raise the cap before switching automatic answers back on.');
        }

        return DB::transaction(function () use ($enabled, $staff, $reason) {
            $settings = TenantAiSetting::query()->lockForUpdate()->firstOrFail();
            if ($settings->ai_enabled === $enabled) {
                return $settings;
            }

            $settings->ai_enabled = $enabled;
            $settings->save();

            AiSettingChange::create([
                'enabled' => $enabled,
                'actor_type' => $staff ? 'staff' : 'system',
                'actor_user_id' => $staff?->id,
                'reason' => $reason === null ? null : mb_substr($reason, 0, 200),
            ]);

            return $settings;
        });
    }

    /** Called after a turn that cost money. True if it switched itself off. */
    public function enforceSpendCap(): bool
    {
        if (! $this->overCap() || ! $this->enabled()) {
            return false;
        }

        $this->set(false, null, sprintf('Spend cap reached: US$%.4f of US$%.2f', $this->spentUsd(), $this->capUsd()));

        return true;
    }
}
