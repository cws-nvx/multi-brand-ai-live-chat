<?php

namespace App\Eval\Receipts;

use RuntimeException;

/**
 * The dummy receipt list (resources/eval/receipts/manifest.json, written by
 * scripts/receipts/generate.py): every picture, what is really printed on it
 * ("truth"), the eval test player it belongs to and its sha256 fingerprint.
 */
final class ReceiptManifest
{
    public static function folder(): string
    {
        return (string) config('eval.receipts_path', resource_path('eval/receipts'));
    }

    /** @return list<array<string, mixed>> */
    public static function entries(): array
    {
        $path = self::folder().'/manifest.json';
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $files = is_array($data) ? ($data['files'] ?? null) : null;
        if (! is_array($files) || $files === []) {
            throw new RuntimeException('The dummy receipt list is missing - run: docker compose --profile tools run --rm receipt-tools');
        }
        foreach ($files as $entry) {
            foreach (['file', 'sha256', 'brand', 'player', 'kind', 'lang', 'variant', 'truth'] as $key) {
                if (! array_key_exists($key, $entry)) {
                    throw new RuntimeException("The dummy receipt list is damaged ({$key} missing).");
                }
            }
        }

        return array_values($files);
    }

    /** @return array<string, mixed> */
    public static function find(string $file): array
    {
        foreach (self::entries() as $entry) {
            if ($entry['file'] === $file) {
                return $entry;
            }
        }

        throw new RuntimeException("{$file} is not in the dummy receipt list.");
    }

    /** The picture's bytes - only if its fingerprint still matches the list. */
    public static function bytes(string $file): string
    {
        $entry = self::find($file);
        $path = self::folder().'/'.$entry['file'];
        $bytes = is_file($path) ? (string) file_get_contents($path) : '';
        if ($bytes === '' || ! hash_equals((string) $entry['sha256'], hash('sha256', $bytes))) {
            throw new RuntimeException("{$file} does not match its fingerprint in the dummy receipt list.");
        }

        return $bytes;
    }
}
