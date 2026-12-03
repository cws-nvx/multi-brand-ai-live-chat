<?php

namespace App\Eval;

use App\Models\Tenant;
use App\Models\TenantAiSetting;
use App\Tenancy\TenantContext;
use RuntimeException;

/**
 * Two models side by side (brief Part F second tier, D-06, P5-06): for a
 * comparison run, every brand answers with ONE model only - main AND backup
 * set to the same model, so no other model can mix into its numbers (the
 * "backup switched off" of P5-06).
 *
 * It changes the brands' real model settings for the run, with the same
 * protections as the "AI off" cases:
 *  - before switching, the original settings are written to a note;
 *  - right after the run they are put back and the note removed;
 *  - if the eval crashes, the NEXT run finds the note and restores the
 *    originals first.
 * While a comparison runs, real chats of the dev setup are answered by that
 * model too (dev only - no real players).
 */
final class ModelOverride
{
    public function __construct(private readonly TenantContext $tenant)
    {
    }

    public static function notePath(): string
    {
        return (string) config('eval.model_note_path');
    }

    /** @throws RuntimeException for a model without a known price (its cost could not be bounded) */
    public static function validate(string $model): void
    {
        if (! array_key_exists($model, (array) config('agent.deepseek.prices'))) {
            throw new RuntimeException("Unknown model '{$model}': it has no price in config/agent.php, so its cost cannot be capped. Nothing was sent.");
        }
    }

    /** Put back the original models left behind by an interrupted run. @return list<string> brands repaired */
    public function repair(): array
    {
        $path = self::notePath();
        if (! is_file($path)) {
            return [];
        }
        $note = json_decode((string) file_get_contents($path), true);
        $repaired = [];
        foreach ((array) ($note['originals'] ?? []) as $brand => $models) {
            $this->set((string) $brand, (string) $models['main'], (string) $models['fallback']);
            $repaired[] = (string) $brand;
        }
        @unlink($path);

        return $repaired;
    }

    public function apply(string $model): void
    {
        self::validate($model);
        if (is_file(self::notePath())) {
            throw new RuntimeException('A model note from another run is still there - restore it first (start the eval again).');
        }

        $originals = [];
        foreach (Tenant::query()->pluck('id') as $brand) {
            $settings = $this->tenant->run($brand, fn () => TenantAiSetting::query()->firstOrFail());
            $originals[$brand] = ['main' => $settings->model_main, 'fallback' => $settings->model_fallback];
        }
        if (! is_dir(dirname(self::notePath()))) {
            mkdir(dirname(self::notePath()), 0775, true);
        }
        file_put_contents(self::notePath(), json_encode(['model' => $model, 'originals' => $originals, 'at' => now()->toIso8601String()]), LOCK_EX);

        foreach (array_keys($originals) as $brand) {
            $this->set($brand, $model, $model);
        }
    }

    public function restore(): void
    {
        $this->repair();
    }

    private function set(string $brand, string $main, string $fallback): void
    {
        $this->tenant->run($brand, function () use ($main, $fallback) {
            $settings = TenantAiSetting::query()->firstOrFail();
            $settings->model_main = $main;
            $settings->model_fallback = $fallback;
            $settings->save();
        });
    }
}
