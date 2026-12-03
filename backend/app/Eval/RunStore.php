<?php

namespace App\Eval;

use RuntimeException;

/**
 * Checkpoints (P5-09): every eval run has its own folder
 * (storage/app/eval/runs/<run id>/, git-ignored) with
 *   run.json      - what was asked (sets, cases, repeats, spend limit), the
 *                   planned order, every session's start/end and spend,
 *                   and the item in progress;
 *   results.jsonl - one line per finished case run, written the moment it
 *                   finishes (so a crash, a pause or a restart never loses
 *                   anything already paid for).
 * `chat:eval --resume=<run id>` continues with exactly the items not yet done.
 */
final class RunStore
{
    private function __construct(
        public readonly string $id,
        private readonly string $dir,
        public array $meta,
    ) {
    }

    public static function create(array $meta): self
    {
        $id = now()->format('Ymd-His').'-'.bin2hex(random_bytes(2));
        $dir = rtrim((string) config('eval.runs_path'), '/').'/'.$id;
        if (! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Could not create the checkpoint folder {$dir}.");
        }
        $store = new self($id, $dir, ['id' => $id, 'created_at' => now()->toIso8601String(), 'status' => 'running', 'sessions' => [], 'current' => null] + $meta);
        $store->save();

        return $store;
    }

    public static function open(string $id): self
    {
        if (! preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{4}$/', $id)) {
            throw new RuntimeException("'{$id}' is not a run id.");
        }
        $dir = rtrim((string) config('eval.runs_path'), '/').'/'.$id;
        $meta = is_file("{$dir}/run.json") ? json_decode((string) file_get_contents("{$dir}/run.json"), true) : null;
        if (! is_array($meta)) {
            throw new RuntimeException("No eval run {$id} found.");
        }

        return new self($id, $dir, $meta);
    }

    public function save(): void
    {
        $tmp = "{$this->dir}/run.json.tmp";
        file_put_contents($tmp, json_encode($this->meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        rename($tmp, "{$this->dir}/run.json"); // never a half-written file
    }

    public function append(array $result): void
    {
        file_put_contents("{$this->dir}/results.jsonl", json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<array> */
    public function results(): array
    {
        $path = "{$this->dir}/results.jsonl";
        if (! is_file($path)) {
            return [];
        }
        $rows = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return list<string> planned items not finished yet ("<case id>#<run>") */
    public function remaining(): array
    {
        $done = array_column($this->results(), 'item');

        return array_values(array_diff($this->meta['plan'], $done));
    }

    public function dir(): string
    {
        return $this->dir;
    }
}
