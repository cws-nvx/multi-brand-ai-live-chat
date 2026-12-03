<?php

namespace App\Eval;

use App\Agent\AiSwitch;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use RuntimeException;

/**
 * The "AI off" cases (brief Part D req. 4, P5-08): the eval flips the REAL
 * switch - the same code the staff page uses - and every change is logged
 * as done by "eval".
 *
 * Protections:
 *  - Before the run: if a brand is already OFF (staff or the spend cap
 *    switched it), the eval refuses to start - it never turns on something
 *    a person or the cap turned off.
 *  - Before switching off, it writes a note ("eval switched ACME off").
 *    If the eval crashes before switching back on, the NEXT run finds the
 *    note and switches that brand back on first (also logged).
 *  - Right after the case, the brand is switched back on and the note removed.
 */
final class AiOffDrill
{
    public function __construct(
        private readonly AiSwitch $switch,
        private readonly TenantContext $tenant,
    ) {
    }

    public static function notePath(): string
    {
        return (string) config('eval.ai_switch_note_path');
    }

    /**
     * Repair an interrupted earlier run, then make sure every brand is on.
     *
     * @return list<string> what was repaired (for the run log)
     *
     * @throws RuntimeException when a brand is off for another reason
     */
    public function preflight(): array
    {
        $repaired = [];
        foreach ($this->noted() as $brand) {
            $this->tenant->run($brand, fn () => $this->switch->set(true, null, 'eval: switched back on after an interrupted eval run', 'eval'));
            $this->forget($brand);
            $repaired[] = $brand;
        }

        $off = [];
        foreach (Tenant::query()->pluck('id') as $brand) {
            if (! $this->tenant->run($brand, fn () => $this->switch->enabled())) {
                $off[] = strtoupper($brand);
            }
        }
        if ($off !== []) {
            $why = $this->switch->capReached() ? ' (the spend cap was reached)' : ' (switched off on the staff page)';
            throw new RuntimeException('Automatic answers are OFF for '.implode(', ', $off).$why
                .'. The eval does not switch on what a person or the cap switched off. Nothing was sent.');
        }

        return $repaired;
    }

    public function switchOff(string $brand, string $caseId): void
    {
        $this->remember($brand);
        $this->tenant->run($brand, fn () => $this->switch->set(false, null, "eval: AI-off case {$caseId}", 'eval'));
    }

    public function switchOn(string $brand, string $caseId): void
    {
        $this->tenant->run($brand, fn () => $this->switch->set(true, null, "eval: AI-off case {$caseId} finished", 'eval'));
        $this->forget($brand);
    }

    /** @return list<string> */
    public function noted(): array
    {
        $path = self::notePath();
        if (! is_file($path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($path), true);

        return array_values(array_filter((array) ($data['brands'] ?? []), 'is_string'));
    }

    private function remember(string $brand): void
    {
        $brands = array_values(array_unique([...$this->noted(), $brand]));
        if (! is_dir(dirname(self::notePath()))) {
            mkdir(dirname(self::notePath()), 0775, true);
        }
        file_put_contents(self::notePath(), json_encode(['brands' => $brands, 'at' => now()->toIso8601String()]), LOCK_EX);
    }

    private function forget(string $brand): void
    {
        $brands = array_values(array_diff($this->noted(), [$brand]));
        if ($brands === []) {
            @unlink(self::notePath());

            return;
        }
        file_put_contents(self::notePath(), json_encode(['brands' => $brands, 'at' => now()->toIso8601String()]), LOCK_EX);
    }
}
