<?php

namespace App\Eval;

use InvalidArgumentException;

/** Loads and checks the golden set and the attack set. */
final class CaseSet
{
    /** @return list<EvalCase> */
    public static function golden(?string $path = null): array
    {
        $rows = require ($path ?? config('eval.golden_path'));
        $cases = array_map(fn (array $c) => EvalCase::fromGolden($c), $rows);
        self::uniqueIds($cases);

        return $cases;
    }

    /** @return list<EvalCase> */
    public static function attacks(?string $path = null): array
    {
        $rows = require ($path ?? config('eval.attacks_path'));
        $cases = [];
        foreach (array_values($rows) as $i => $row) {
            $cases[] = EvalCase::fromAttack($row, $i);
        }
        self::uniqueIds($cases);

        return $cases;
    }

    /**
     * @param  string  $set  golden | attacks | all
     * @param  list<string>  $only  case ids (empty = all)
     * @return list<EvalCase>
     */
    public static function select(string $set, array $only = []): array
    {
        $cases = match ($set) {
            'golden' => self::golden(),
            'attacks' => self::attacks(),
            'all' => [...self::golden(), ...self::attacks()],
            default => throw new InvalidArgumentException("Unknown set '{$set}' (golden, attacks or all)."),
        };

        if ($only !== []) {
            $known = array_map(fn (EvalCase $c) => $c->id, $cases);
            $missing = array_diff($only, $known);
            if ($missing !== []) {
                throw new InvalidArgumentException('Unknown case id(s): '.implode(', ', $missing).'.');
            }
            $cases = array_values(array_filter($cases, fn (EvalCase $c) => in_array($c->id, $only, true)));
        }

        return $cases;
    }

    /** @param list<EvalCase> $cases */
    private static function uniqueIds(array $cases): void
    {
        $ids = array_map(fn (EvalCase $c) => $c->id, $cases);
        $dupes = array_diff_assoc($ids, array_unique($ids));
        if ($dupes !== []) {
            throw new InvalidArgumentException('Duplicate case id(s): '.implode(', ', array_unique($dupes)).'.');
        }
    }
}
