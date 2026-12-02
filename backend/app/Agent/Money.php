<?php

namespace App\Agent;

use InvalidArgumentException;

/**
 * Money as players see it. Amounts are stored as whole cents (integers) and
 * only ever turned into text here, by our code - never typed by a model.
 */
final class Money
{
    /** Currency code => symbol shown to players (D-13). */
    public const SYMBOLS = ['MYR' => 'RM', 'SGD' => 'S$'];

    public static function format(int $minor, string $currency): string
    {
        $symbol = self::SYMBOLS[$currency] ?? throw new InvalidArgumentException("Unknown currency {$currency}.");

        return sprintf('%s%s.%02d', $symbol, number_format(intdiv($minor, 100)), $minor % 100);
    }

    /**
     * Every money amount written in a text, as cents, e.g. "RM1,250.00",
     * "S$ 30", "MYR 50", and plain "1,250.00".
     *
     * @return list<array{minor: int, symbol: ?string, raw: string}>
     */
    public static function amountsIn(string $text): array
    {
        $found = [];
        $pattern = '/(?<sym>RM|S\$|MYR|SGD|\$)?\s?(?<![\d.,])(?<num>\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d+(?:\.\d{1,2})?)(?![.,]?\d)(?!\s?%)/u';

        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        foreach ($matches as $m) {
            $symbol = ($m['sym'] ?? '') !== '' ? $m['sym'] : null;
            $num = $m['num'];
            // A plain number only counts as money when it has cents ("12.50"):
            // "20%" or "step 2" or a year are not money claims.
            if ($symbol === null && ! str_contains($num, '.')) {
                continue;
            }
            [$whole, $cents] = array_pad(explode('.', str_replace(',', '', $num)), 2, '0');
            $found[] = [
                'minor' => (int) $whole * 100 + (int) str_pad(substr($cents, 0, 2), 2, '0'),
                'symbol' => $symbol,
                'raw' => trim($m[0]),
            ];
        }

        return $found;
    }
}
