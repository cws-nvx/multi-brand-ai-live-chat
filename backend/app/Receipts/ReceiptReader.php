<?php

namespace App\Receipts;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends a cleaned receipt photo to the LOCAL reader container (P6-01) and
 * returns the text lines it found. The request goes over Docker's internal
 * network to http://ocr:8090 - never to the internet.
 *
 * Returns null when the reader is not available (P6-06): the receipt then
 * goes to staff with "reading not available", exactly like v1.
 */
class ReceiptReader
{
    /**
     * @return list<array{text: string, confidence: float, box: list<array{0: float, 1: float}>}>|null
     */
    public function read(string $jpeg): ?array
    {
        $url = rtrim((string) config('receipts.reader_url'), '/').'/read';
        // Hard lock: the reader must be on our own internal network.
        $host = parse_url($url, PHP_URL_HOST);
        if (! in_array($host, ['ocr', '127.0.0.1', 'localhost'], true)) {
            return null;
        }

        try {
            $response = Http::withBody($jpeg, 'image/jpeg')
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout((float) config('receipts.reader_timeout_seconds'))
                ->post($url);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful() || ! is_array($response->json('lines'))) {
            return null;
        }

        $lines = [];
        foreach ($response->json('lines') as $line) {
            if (! is_array($line) || ! isset($line['text'])) {
                continue;
            }
            $lines[] = [
                'text' => (string) $line['text'],
                'confidence' => (float) ($line['confidence'] ?? 0),
                'box' => is_array($line['box'] ?? null) ? $line['box'] : [[0, 0], [0, 0], [0, 0], [0, 0]],
            ];
        }

        return $lines;
    }
}
