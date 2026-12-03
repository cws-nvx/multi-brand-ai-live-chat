<?php

namespace App\Agent;

use Illuminate\Support\Facades\DB;

/**
 * The single spend cap (P4-07): one cap for everything - both brands, the
 * eval, the smoke test.
 *
 * Never exceeded: before every model call, the call's WORST-CASE cost is
 * reserved; the call is refused if spent + reserved + worst case would pass
 * the cap. After the call, the reservation is released and the real cost is
 * added. A crash between the two leaves the reservation in place - which can
 * only make the budget stricter (release with `php artisan
 * agent:release-reservations` when nothing is running).
 *
 * Survives a database reset: every real spend is also appended to a small
 * file outside the database (config agent.spend_ledger_path). "Spent" is the
 * HIGHER of the database total and the file total, so `migrate:fresh` can
 * never wipe the counter and let the app pass the cap across resets.
 *
 * No cap configured (AI_SPEND_CAP_USD empty or 0) = no live calls at all.
 */
final class AiBudget
{
    public function capUsd(): ?float
    {
        $cap = config('agent.spend_cap_usd');

        return is_numeric($cap) && (float) $cap > 0 ? (float) $cap : null;
    }

    /** Total real spend so far: the higher of the database and the spend-record file. */
    public function spentUsd(): float
    {
        return max($this->databaseSpentUsd(), $this->ledgerSpentUsd());
    }

    public function databaseSpentUsd(): float
    {
        return (float) (DB::table('ai_budget')->where('id', 1)->value('spent_usd') ?? 0);
    }

    public function reservedUsd(): float
    {
        return (float) (DB::table('ai_budget')->where('id', 1)->value('reserved_usd') ?? 0);
    }

    /**
     * Reserve the worst-case cost of one call. Returns false (and reserves
     * nothing) if that could pass the cap.
     */
    public function reserve(float $worstCaseUsd): bool
    {
        $cap = $this->capUsd();
        if ($cap === null || $worstCaseUsd <= 0) {
            return false;
        }
        $this->ensureLedger();
        $ledgerSpent = $this->ledgerSpentUsd();

        return DB::transaction(function () use ($cap, $worstCaseUsd, $ledgerSpent) {
            $row = DB::table('ai_budget')->where('id', 1)->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $spent = max((float) $row->spent_usd, $ledgerSpent);
            if ($spent + (float) $row->reserved_usd + $worstCaseUsd > $cap) {
                return false;
            }

            DB::update('UPDATE ai_budget SET reserved_usd = reserved_usd + ?, updated_at = now() WHERE id = 1', [round($worstCaseUsd, 6)]);

            return true;
        });
    }

    /** Release a reservation and record what the call really cost. */
    public function settle(float $reservedUsd, float $actualUsd): void
    {
        $actual = round(max(0.0, $actualUsd), 6);
        // Create the record file (with the opening balance) BEFORE this call
        // is added to the database, so it is not counted twice.
        $this->ensureLedger();
        DB::update(
            'UPDATE ai_budget SET reserved_usd = GREATEST(0, reserved_usd - ?), spent_usd = spent_usd + ?, updated_at = now() WHERE id = 1',
            [round($reservedUsd, 6), $actual],
        );

        if ($actual > 0) {
            $this->appendLedger($actual, 'call');
        }
    }

    /**
     * Release every reservation. Only safe when no model call is running;
     * the command checks that first.
     */
    public function releaseAllReservations(): float
    {
        $reserved = $this->reservedUsd();
        DB::update('UPDATE ai_budget SET reserved_usd = 0, updated_at = now() WHERE id = 1');

        return $reserved;
    }

    /**
     * Create the spend-record file if it is missing, carrying over what the
     * database already counted (so nothing spent before is forgotten).
     */
    public function ensureLedger(): void
    {
        $path = $this->ledgerPath();
        if (is_file($path)) {
            return;
        }
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $opening = round($this->databaseSpentUsd(), 6);
        file_put_contents($path, json_encode(['at' => now()->toIso8601String(), 'usd' => $opening, 'what' => 'opening balance carried over from the database'])."\n", FILE_APPEND | LOCK_EX);
    }

    public function ledgerSpentUsd(): float
    {
        $path = $this->ledgerPath();
        if (! is_file($path)) {
            return 0.0;
        }

        $total = 0.0;
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return 0.0;
        }
        flock($handle, LOCK_SH);
        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);
            if (is_array($row) && is_numeric($row['usd'] ?? null)) {
                $total += (float) $row['usd'];
            }
        }
        flock($handle, LOCK_UN);
        fclose($handle);

        return round($total, 6);
    }

    public function ledgerPath(): string
    {
        return (string) config('agent.spend_ledger_path');
    }

    private function appendLedger(float $usd, string $what): void
    {
        file_put_contents($this->ledgerPath(), json_encode(['at' => now()->toIso8601String(), 'usd' => $usd, 'what' => $what])."\n", FILE_APPEND | LOCK_EX);
    }
}
