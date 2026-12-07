<?php

namespace App\Receipts;

/**
 * Picks the AMOUNT, DATE and REFERENCE out of the text lines the local reader
 * found (P6-03). The reader only reads letters; deciding which number is the
 * paid amount is done here, with fixed rules:
 *
 *  - amount: a number with evidence - an amount / jumlah / 金额 (amount) label
 *    on its line, on its left or directly above it (by position on the
 *    picture), or a currency on the line or beside it; dates and times are
 *    never amounts; never a balance, fee or charge; no evidence, or two
 *    different candidates with the same strength -> "unclear";
 *  - date: real calendar dates in the formats used in Malaysia / Singapore /
 *    China (day first); several different dates without a date label ->
 *    "unclear";
 *  - reference: the code after (or beside / below) a whole-word reference /
 *    rujukan / 参考号 (reference no.) label - never the payer's own note,
 *    always with a digit, never a masked number.
 *
 * Anything read with low certainty is "unclear", never guessed. If neither an
 * amount nor a date is found, the image is "not recognised as a receipt".
 */
final class ReceiptExtractor
{
    private const AMOUNT_LABEL = '/\b(amount|amt|total|jumlah|amaun|nilai|paid|payment|deposit amount|transfer amount)\b|金额|转账金额|存款金额|付款金额|支付金额/iu';

    private const NOT_AMOUNT = '/\b(balance|bal|baki|available|fee|fees|charge|charges|caj|yuran|service|cashback|points?)\b|余额|手续费|服务费|可用/iu';

    private const DATE_LABEL = '/\b(date|tarikh|time|masa|on)\b|日期|时间/iu';

    private const CURRENCY = 'RM|MYR|S\$|SGD|\$';

    /**
     * Reference labels. The label must END as a word: "Refund12345678" is not
     * "Ref" + "UND12345678". It may be glued to the word before it, because
     * the reader glues words ("Tellerref" on a tilted deposit slip) - a strict
     * whole-word rule lost that reference and protected nothing the digit rule
     * does not (sabotage check 2026-12-07). Chinese labels need no boundary:
     * 参考号 / 参考编号 (reference no.), 交易编号 / 交易号 (transaction no.), 流水号 (serial no.).
     */
    private const REF_LABEL = '(?:(?:reference(?:\s*(?:no|number|id))?|ref(?:\s*(?:no|number|id))?|transaction\s*(?:id|no|ref(?:erence)?)|txn\s*(?:id|no)|trx\s*(?:id|no)|no\.?\s*rujukan|rujukan|id\s*transaksi)(?!\p{L})|参考号|参考编号|交易编号|交易号|流水号)';

    /**
     * The payer's OWN note - never the transaction reference (fact check
     * 2026-12-07: CIMB "Recipient Reference" = a payment note from the
     * sender; Maybank receipts show "Recipient Reference" and "Payment
     * Details" beside the bank's "Reference ID"; DBS "customer reference",
     * UOB "beneficiary reference"). Rujukan penerima (recipient reference),
     * butiran pembayaran (payment details), 附言 (note), 备注 (remark), 留言 (message).
     */
    private const PAYER_NOTE = '/(recipient|beneficiary|customer|other\s*party)\s*ref|payment\s*details?|rujukan\s*penerima|butiran\s*(pembayaran|bayaran)|附言|备注|留言/iu';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'mac' => 3, 'apr' => 4, 'may' => 5, 'mei' => 5, 'jun' => 6,
        'jul' => 7, 'julai' => 7, 'aug' => 8, 'ogos' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'okt' => 10, 'nov' => 11, 'dec' => 12, 'dis' => 12];

    /**
     * @param  list<array{text: string, confidence: float, box: list<array{0: float, 1: float}>}>  $lines
     * @return array{status: string, amount: array, date: array, reference: array}
     */
    public static function extract(array $lines): array
    {
        $min = (float) config('receipts.min_confidence', 0.80);
        $lines = self::inReadingOrder($lines);

        $amount = self::amount($lines, $min);
        $date = self::date($lines, $min);
        $reference = self::reference($lines, $min);

        $status = ($amount['state'] === 'missing' && $date['state'] === 'missing') ? 'not_receipt' : 'read';

        return ['status' => $status, 'amount' => $amount, 'date' => $date, 'reference' => $reference];
    }

    /** Top to bottom, then left to right. */
    private static function inReadingOrder(array $lines): array
    {
        usort($lines, function ($a, $b) {
            $ay = $a['box'][0][1] ?? 0;
            $by = $b['box'][0][1] ?? 0;

            return abs($ay - $by) > 8 ? $ay <=> $by : (($a['box'][0][0] ?? 0) <=> ($b['box'][0][0] ?? 0));
        });

        return array_values($lines);
    }

    /**
     * Round 2 (receipt eval 2026-12-07, agreed with the user):
     *  - dates and times are taken out first - a date is never an amount
     *    ("01/12/2026,21:14" was read as RM2,026.21);
     *  - evidence for an amount: an amount label on the line itself, on its
     *    left on the same row, or directly above it (by position on the
     *    picture, following the slope of a tilted photo); a currency on the
     *    line or printed beside the number; a currency inside the label
     *    ("Amount (SGD)") gives the currency;
     *  - a number with NO evidence at all is "unclear" - never stated as fact;
     *  - fee / balance numbers stay out, also when their label is a separate piece.
     */
    private static function amount(array $lines, float $min): array
    {
        $geo = array_map(self::geo(...), $lines);
        $candidates = [];
        foreach ($lines as $i => $line) {
            $raw = $line['text'];
            if (preg_match(self::NOT_AMOUNT, $raw)) {
                continue;
            }
            $text = self::withoutDatesAndTimes(self::fixDigits($raw));
            if (! preg_match_all('/('.self::CURRENCY.')?\s?((?:\d{1,3}(?:[,\s]\d{3})+|\d+)[.,]\d{2})(?!\d)/iu', $text, $m, PREG_SET_ORDER)) {
                continue;
            }

            // A currency printed as its own piece just left of the number, then the label left of that.
            $left = self::leftOf($geo, $i);
            $besideSign = false;
            $besideCurrency = null;
            if ($left !== null && preg_match('/^\s*('.self::CURRENCY.')\s*$/iu', $lines[$left]['text'], $c)) {
                $besideSign = true;
                $besideCurrency = self::currency($c[1]);
                $left = self::leftOf($geo, $left);
            }
            $labelHere = preg_match(self::AMOUNT_LABEL, $raw) === 1;
            // The piece on the left is this number's label only if it reads like a label
            // (deposit slips have another box's value on the same row); else look above.
            $isLabel = fn (?int $k) => $k !== null && (preg_match(self::AMOUNT_LABEL, $lines[$k]['text']) || preg_match(self::NOT_AMOUNT, $lines[$k]['text']));
            $near = $labelHere ? null : ($isLabel($left) ? $left : self::above($geo, $i));
            $nearText = $near === null ? '' : $lines[$near]['text'];
            if ($nearText !== '' && preg_match(self::NOT_AMOUNT, $nearText)) {
                continue; // its label says fee / balance / charge
            }
            // A label that holds its own number is not this number's label (found by a test).
            $labelNear = $nearText !== '' && preg_match(self::AMOUNT_LABEL, $nearText) === 1 && ! preg_match('/\d/', $nearText);
            // A header above (or label) that names a currency counts as evidence even when
            // its word is unreadable - a blurred "Amount (MYR)" was read as "nt(MYR)".
            $headerCurrency = ($nearText !== '' && ! preg_match('/\d/', $nearText)) ? self::currency($nearText) : null;

            foreach ($m as $match) {
                $minor = self::minor($match[2]);
                if ($minor <= 0) {
                    continue;
                }
                // Any money sign printed with the number is evidence - also a bare "$" whose
                // currency is unknown (a blurred "S$150.00" was read as "5$150.00").
                $sign = $match[1] !== '' || $besideSign;
                $shown = self::currency($match[1] !== '' ? $match[1] : $text) ?? $besideCurrency;
                $currency = $shown ?? $headerCurrency;
                $evidence = $sign || $shown !== null || $headerCurrency !== null;
                $score = ($labelHere ? 3 : 0) + ($labelNear ? 3 : 0) + ($evidence ? 1 : 0);
                $candidates[] = ['minor' => $minor, 'currency' => $currency, 'score' => $score, 'confidence' => (float) $line['confidence']];
            }
        }

        if ($candidates === []) {
            return ['state' => 'missing', 'minor' => null, 'currency' => null];
        }
        usort($candidates, fn ($a, $b) => $b['score'] <=> $a['score']);
        $best = $candidates[0];
        $rivals = array_filter($candidates, fn ($c) => $c['score'] === $best['score'] && $c['minor'] !== $best['minor']);
        if ($rivals !== [] || $best['confidence'] < $min || $best['score'] === 0) {
            return ['state' => 'unclear', 'minor' => null, 'currency' => $best['currency']];
        }

        return ['state' => 'ok', 'minor' => $best['minor'], 'currency' => $best['currency']];
    }

    /** Dates and times (the same formats the date rules read) blanked out, so they can never be taken as amounts. */
    private static function withoutDatesAndTimes(string $text): string
    {
        $months = '(?:jan|feb|mar|mac|apr|may|mei|jun|jul|julai|aug|ogos|sept?|oct|okt|nov|dec|dis)[a-z]*\.?';

        return (string) preg_replace([
            '/\d{4}\s*年\s*\d{1,2}\s*月\s*\d{1,2}\s*日?/u',
            '/(?<!\d)\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}(?!\d)/',
            '/(?<!\d)\d{1,2}[-\/.]\d{1,2}[-\/.]\d{2,4}(?!\d)/',
            '/(?<!\d)\d{1,2}\s*'.$months.',?\s*\d{2,4}(?!\d)/iu',
            '/\b'.$months.'\s*\d{1,2},?\s*\d{4}(?!\d)/iu',
            '/(?<!\d)\d{1,2}:\d{2}(?::\d{2})?(?!\d)/',
        ], ' ', $text);
    }

    private static function date(array $lines, float $min): array
    {
        $found = [];
        foreach ($lines as $i => $line) {
            foreach (self::datesIn(self::fixDigits($line['text'])) as $date) {
                $labelled = preg_match(self::DATE_LABEL, $line['text']) === 1
                    || ($i > 0 && preg_match(self::DATE_LABEL, $lines[$i - 1]['text']) === 1);
                $found[] = ['value' => $date, 'labelled' => $labelled, 'confidence' => (float) $line['confidence']];
            }
        }
        if ($found === []) {
            return ['state' => 'missing', 'value' => null];
        }
        $labelled = array_values(array_filter($found, fn ($d) => $d['labelled']));
        $pool = $labelled !== [] ? $labelled : $found;
        $values = array_values(array_unique(array_column($pool, 'value')));
        if (count($values) > 1 || $pool[0]['confidence'] < $min) {
            return ['state' => 'unclear', 'value' => null];
        }

        return ['state' => 'ok', 'value' => $values[0]];
    }

    /** @return list<string> Y-m-d */
    private static function datesIn(string $text): array
    {
        $dates = [];
        $add = function (int $y, int $m, int $d) use (&$dates) {
            if ($y >= 2000 && $y <= 2100 && checkdate($m, $d, $y)) {
                $dates[] = sprintf('%04d-%02d-%02d', $y, $m, $d);
            }
        };
        if (preg_match_all('/(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $add((int) $x[1], (int) $x[2], (int) $x[3]);
            }
        }
        if (preg_match_all('/(?<!\d)(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})/', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $add((int) $x[3], (int) $x[2], (int) $x[1]); // day first (MY / SG)
            }
        }
        if (preg_match_all('/(?<!\d)(\d{1,2})\s*(jan|feb|mar|mac|apr|may|mei|jun|jul|julai|aug|ogos|sept?|oct|okt|nov|dec|dis)[a-z]*\.?,?\s*(\d{4})/iu', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $add((int) $x[3], self::MONTHS[strtolower($x[2])] ?? 0, (int) $x[1]);
            }
        }
        if (preg_match_all('/(\d{4})\s*年\s*(\d{1,2})\s*月\s*(\d{1,2})\s*日/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $add((int) $x[1], (int) $x[2], (int) $x[3]);
            }
        }

        return $dates;
    }

    /**
     * Round 2 (receipt eval + fact check 2026-12-07, agreed with the user):
     *  - the label must be a whole word, and the payer's own note is skipped;
     *  - the value is on the label's line, or the piece to its right on the
     *    same row, or the piece directly below (by position on the picture);
     *  - a reference contains a digit (bank / DuitNow / e-wallet references are
     *    generated from dates and running numbers) and is never a masked
     *    number (account / card numbers are masked, references are not);
     *  - a value that fails is skipped and the search goes on; nothing
     *    found = "missing" (staff look at the photo) - never a wrong value.
     */
    private static function reference(array $lines, float $min): array
    {
        $geo = array_map(self::geo(...), $lines);
        $code = '[A-Z0-9][A-Z0-9-]{5,}';
        $usable = fn (string $v) => preg_match('/\d/', $v) === 1 && preg_match('/\*|X{3,}/i', $v) !== 1;
        $found = function (string $value, float $confidence) use ($min) {
            $state = $confidence < $min ? 'unclear' : 'ok';

            return ['state' => $state, 'value' => $state === 'ok' ? strtoupper($value) : null];
        };

        foreach ($lines as $i => $line) {
            if (preg_match(self::PAYER_NOTE, $line['text']) || ! preg_match('/'.self::REF_LABEL.'\s*[:：#.]?\s*(.*)$/iu', $line['text'], $m)) {
                continue;
            }
            $rest = trim($m[1]);
            if ($rest !== '') {
                if (preg_match('/^('.$code.')/iu', $rest, $v) && $usable($v[1])) {
                    return $found($v[1], (float) $line['confidence']);
                }

                continue;
            }
            foreach ([self::rightOf($geo, $i), self::below($geo, $i)] as $j) {
                // A value must be ONE code with a digit: another label ("Transaction ID",
                // "Recipient Reference") can never pass, and a real reference that starts with
                // "REF" ("REF20261201001") is kept (sabotage check 2026-12-07).
                if ($j === null) {
                    continue;
                }
                if (preg_match('/^\s*('.$code.')\s*$/iu', $lines[$j]['text'], $v) && $usable($v[1])) {
                    return $found($v[1], (float) $lines[$j]['confidence']);
                }
            }
        }

        return ['state' => 'missing', 'value' => null];
    }

    // ---- where a piece sits on the picture ---------------------------------

    /**
     * Box of one piece: left / right / centre, height, and the slope of its
     * top edge (a tilted photo tilts every row the same way).
     *
     * @return array{l: float, r: float, cx: float, cy: float, h: float, slope: float}
     */
    private static function geo(array $line): array
    {
        $b = $line['box'] ?? [];
        if (count($b) < 4) {
            return ['l' => 0.0, 'r' => 0.0, 'cx' => 0.0, 'cy' => 0.0, 'h' => 1.0, 'slope' => 0.0];
        }
        $xs = array_map(fn ($p) => (float) $p[0], $b);
        $ys = array_map(fn ($p) => (float) $p[1], $b);
        $dx = (float) $b[1][0] - (float) $b[0][0];

        return [
            'l' => min($xs), 'r' => max($xs), 'cx' => array_sum($xs) / 4, 'cy' => array_sum($ys) / 4,
            'h' => max(1.0, (((float) $b[3][1] - (float) $b[0][1]) + ((float) $b[2][1] - (float) $b[1][1])) / 2),
            'slope' => $dx > 1 ? ((float) $b[1][1] - (float) $b[0][1]) / $dx : 0.0,
        ];
    }

    /** How far below piece $a's row the centre of piece $b sits (following $a's slope), in pixels. */
    private static function rowOffset(array $a, array $b): float
    {
        return $b['cy'] - ($a['cy'] + $a['slope'] * ($b['cx'] - $a['cx']));
    }

    /** The nearest piece to the right of piece $i on the same row. */
    private static function rightOf(array $geo, int $i): ?int
    {
        $best = null;
        foreach ($geo as $j => $g) {
            if ($j !== $i && $g['l'] >= $geo[$i]['r'] - 0.5 * $geo[$i]['h']
                && abs(self::rowOffset($geo[$i], $g)) <= 0.6 * max($geo[$i]['h'], $g['h'])
                && ($best === null || $g['l'] < $geo[$best]['l'])) {
                $best = $j;
            }
        }

        return $best;
    }

    /** The nearest piece to the left of piece $i on the same row. */
    private static function leftOf(array $geo, int $i): ?int
    {
        $best = null;
        foreach ($geo as $j => $g) {
            if ($j !== $i && $g['r'] <= $geo[$i]['l'] + 0.5 * $geo[$i]['h']
                && abs(self::rowOffset($geo[$i], $g)) <= 0.6 * max($geo[$i]['h'], $g['h'])
                && ($best === null || $g['r'] > $geo[$best]['r'])) {
                $best = $j;
            }
        }

        return $best;
    }

    /** The nearest piece directly below piece $i (overlapping it left-right), within about two rows. */
    private static function below(array $geo, int $i): ?int
    {
        return self::vertical($geo, $i, 1);
    }

    /** The nearest piece directly above piece $i (overlapping it left-right), within about two rows. */
    private static function above(array $geo, int $i): ?int
    {
        return self::vertical($geo, $i, -1);
    }

    private static function vertical(array $geo, int $i, int $direction): ?int
    {
        $best = null;
        $bestDy = INF;
        foreach ($geo as $j => $g) {
            $dy = $direction * self::rowOffset($geo[$i], $g);
            $overlap = min($geo[$i]['r'], $g['r']) - max($geo[$i]['l'], $g['l']);
            if ($j !== $i && $dy > 0.6 * $geo[$i]['h'] && $dy <= 2.8 * max($geo[$i]['h'], $g['h']) && $overlap > 0 && $dy < $bestDy) {
                $best = $j;
                $bestDy = $dy;
            }
        }

        return $best;
    }

    /**
     * Common reader slips inside numbers: O / o -> 0, I / l -> 1.
     *
     * Works on whole number-shaped pieces ("2oo.oo", "1,OOO.OO", "O4"), not
     * letter by letter: a piece is made of digits and look-alike letters,
     * may hold "." or "," between them, must not touch any other letter
     * (so words like "No.88" or "Bil.10" stay words), and is only repaired
     * when it already holds at least one real digit. A piece may start right
     * after a currency ("RMl00.00"). Found on the dev setup 2026-12-06: the
     * old letter-by-letter rule left "RM2oo.oo" half repaired and the amount
     * was lost.
     */
    private static function fixDigits(string $text): string
    {
        $piece = '/(?:(?<=RM|Rm|rm|MYR|SGD)|(?<!\p{L}))[0-9OoIl](?:[0-9OoIl]|[.,](?=[0-9OoIl]))*(?!\p{L})/u';

        return preg_replace_callback($piece, function (array $m): string {
            return preg_match('/\d/', $m[0]) === 1 ? strtr($m[0], ['O' => '0', 'o' => '0', 'I' => '1', 'l' => '1']) : $m[0];
        }, $text) ?? $text;
    }

    private static function minor(string $number): int
    {
        $clean = preg_replace('/[\s,](?=\d{3}\b)/', '', $number) ?? $number;
        $clean = str_replace(',', '.', $clean);

        return (int) round((float) $clean * 100);
    }

    private static function currency(string $text): ?string
    {
        return match (true) {
            preg_match('/\b(RM|MYR)\b|RM\s?\d|ringgit|令吉/iu', $text) === 1 => 'MYR',
            preg_match('/S\$|\bSGD\b|新元|新币/iu', $text) === 1 => 'SGD',
            default => null,
        };
    }
}
