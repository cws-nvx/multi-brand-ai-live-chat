<?php

/*
| Phase 6 reader rules, round 2 (found by the receipt eval 2026-12-07, rules
| agreed with the user after a fact check of real receipt formats):
|
|  AMOUNT    dates and times are never amounts; a currency printed beside the
|            number (or in its label) counts; a number with neither a label
|            nor a currency is "unclear", never stated as fact; fee / balance
|            numbers stay out even when their label is a separate piece.
|  REFERENCE the label must be a whole word; the payer's own note
|            ("Recipient Reference", "Payment Details", "Rujukan Penerima",
|            附言 (note) ...) is never the transaction reference; a reference
|            has a digit and is not a masked number - otherwise keep looking.
|  LAYOUT    label and value are paired by where they sit on the picture
|            (same row - following the slope of tilted text - or directly
|            below), not by "the next line in reading order".
|
| Reference formats used here come from the fact check: DuitNow IDs start with
| the date ("20240724M0037091861OBW05004745", PayNet developer docs); Maybank
| receipts show "Reference ID", "Recipient Reference" and "Payment Details".
*/

use App\Receipts\ReceiptExtractor;

/**
 * Text pieces placed like the reader returns them: [text, x, y] (+ optional
 * slope for a tilted photo). Box corners: top-left, top-right, bottom-right,
 * bottom-left; width ~13 px per character, height 24 px.
 */
function placed(array $items, float $slope = 0.0, float $confidence = 0.97): array
{
    return array_map(function ($it) use ($slope, $confidence) {
        [$text, $x, $y] = $it;
        $w = $it[3] ?? max(20, mb_strlen($text) * 13); // optional real width (big amount text is wider)

        return ['text' => $text, 'confidence' => $confidence, 'box' => [
            [$x, $y], [$x + $w, $y + $slope * $w], [$x + $w, $y + $slope * $w + 24], [$x, $y + 24],
        ]];
    }, $items);
}

/** A row on a tilted photo: the y where a piece starting at $x sits on the same line as one starting at ($x0, $y0). */
function onRow(float $x0, float $y0, float $x, float $slope): float
{
    return $y0 + $slope * ($x - $x0);
}

// ---- AMOUNT -------------------------------------------------------------

it('never takes a date or a time as the amount (the "amount cut off" trap)', function (array $lines) {
    expect(ReceiptExtractor::extract(placed($lines))['amount']['state'])->toBe('missing');
})->with([
    'date + time, joined' => [[['Tarikh & masa', 40, 180], ['01/12/2026,21:14', 420, 180]]],
    'date with dots, short year' => [[['Date', 40, 180], ['01.12.26', 420, 180]]],
    'month name' => [[['Date & time', 40, 180], ['03 Nov 2026, 14:22', 400, 180]]],
    'year first' => [[['2026-12-01 21:14:05', 40, 180]]],
    'Chinese date' => [[['日期时间', 40, 180], ['2026年12月3日 09:41', 400, 180]]],
]);

it('marks a number with neither a label nor a currency "unclear" - never stated as fact', function () {
    $f = ReceiptExtractor::extract(placed([['Transfer Successful', 160, 340], ['200.00', 260, 460]]));

    expect($f['amount']['state'])->toBe('unclear')->and($f['amount']['minor'])->toBeNull();
});

it('counts a currency printed as a separate piece beside the number', function () {
    expect(ReceiptExtractor::extract(placed([['RM', 120, 470], ['200.00', 200, 460]]))['amount'])
        ->toBe(['state' => 'ok', 'minor' => 20000, 'currency' => 'MYR']);
});

it('pairs a value with the label in the box above it, and takes the currency from that label', function () {
    // Deposit slip: two boxes side by side; the row above holds both labels.
    $f = ReceiptExtractor::extract(placed([
        ['Account no.', 40, 340], ['Amount (SGD)', 560, 340],
        ['000-000000-0 (SAMPLE)', 40, 372], ['300.00', 560, 372],
    ]));

    expect($f['amount'])->toBe(['state' => 'ok', 'minor' => 30000, 'currency' => 'SGD']);
});

it('pairs a value with the label on its left on the same row', function () {
    expect(ReceiptExtractor::extract(placed([['Jumlah', 40, 600], ['500.00', 420, 600]]))['amount'])
        ->toBe(['state' => 'ok', 'minor' => 50000, 'currency' => null]);
});

it('follows the slope of a tilted photo when pairing label and value', function () {
    $s = -0.14; // about 8 degrees
    $f = ReceiptExtractor::extract(placed([
        ['Amount', 40, 300],
        ['400.00', 420, onRow(40, 300, 420, $s)],
        ['Status', 40, 380], ['Berjaya', 420, onRow(40, 380, 420, $s)],
    ], $s));

    expect($f['amount'])->toBe(['state' => 'ok', 'minor' => 40000, 'currency' => null]);
});

// Seen in the reader's real output on BLURRED pictures (second free run, 2026-12-07).
it('counts any money sign as evidence, even a bare "$" whose currency is unknown', function () {
    expect(ReceiptExtractor::extract(placed([['JUMLAH DEPOSIT', 130, 554], ['5$150.00', 415, 598]]))['amount']) // "S$" blurred into "5$"
        ->toBe(['state' => 'ok', 'minor' => 15000, 'currency' => null]);
});

it('counts a header above the number that names a currency, even when the label word is unreadable', function () {
    // deposit slip, blurred: "Amount (MYR)" read as "nt(MYR)"
    expect(ReceiptExtractor::extract(placed([['nt(MYR)', 699, 425], ['000-000000-0(SAMPLE)', 124, 454], ['50.00', 640, 452]]))['amount'])
        ->toBe(['state' => 'ok', 'minor' => 5000, 'currency' => 'MYR'])
        // ... but never a balance / fee header
        ->and(ReceiptExtractor::extract(placed([['Balance (MYR)', 640, 425], ['50.00', 640, 452]]))['amount']['state'])->toBe('missing');
});

it('keeps fee and balance numbers out even when their label is a separate piece', function () {
    $f = ReceiptExtractor::extract(placed([
        ['Service fee', 40, 600], ['RM 0.50', 420, 600],
        ['Available balance', 40, 680], ['RM 1,049.50', 420, 680],
    ]));

    expect($f['amount']['state'])->toBe('missing');
});

it('still reads the usual layouts the same way', function () {
    // label centred above the big amount (bank app; widths as the reader measured them), and the "several numbers" receipt
    expect(ReceiptExtractor::extract(placed([['Amount', 307, 421, 104], ['400.00', 173, 469, 380]]))['amount'])
        ->toBe(['state' => 'ok', 'minor' => 40000, 'currency' => null]) // paired with its label, no currency needed
        ->and(ReceiptExtractor::extract(placed([
            ['Amount', 307, 421, 104], ['RM 200.00', 173, 469, 380],
            ['Service fee', 40, 1000], ['RM 0.50', 520, 1000],
            ['Total debited', 40, 1078], ['RM 200.50', 500, 1078],
        ]))['amount']['state'])->toBe('unclear'); // two labelled amounts that differ - never guessed
});

// ---- REFERENCE ------------------------------------------------------------

it('takes the whole label - "Reference No." is not "Ref" + "ERENCE"', function () {
    expect(ReceiptExtractor::extract(placed([['Reference No.', 38, 843], ['SBA20261103K7Q2', 403, 843]]))['reference'])
        ->toBe(['state' => 'ok', 'value' => 'SBA20261103K7Q2'])
        ->and(ReceiptExtractor::extract(placed([['Reference No: AB12CD34EF', 40, 100]]))['reference']['value'])->toBe('AB12CD34EF')
        ->and(ReceiptExtractor::extract(placed([['Preferred customer 12345678', 40, 100]]))['reference']['state'])->toBe('missing');
});

it('never takes the payer\'s own note as the transaction reference (Maybank / DuitNow layout)', function (array $rows, string $expected) {
    $items = [];
    foreach ($rows as $i => [$label, $value]) {
        $items[] = [$label, 40, 600 + $i * 78];
        $items[] = [$value, 380, 600 + $i * 78];
    }

    expect(ReceiptExtractor::extract(placed($items))['reference'])->toBe(['state' => 'ok', 'value' => $expected]);
})->with([
    'English, note is words' => [[['Recipient Reference', 'TOPUP ACME'], ['Payment Details', 'Deposit'], ['Reference ID', '20261201SMPLMYK1010ORM12345678']], '20261201SMPLMYK1010ORM12345678'],
    'English, note has digits and comes first' => [[['Recipient Reference', 'ACME88123456'], ['Reference ID', '20261201SMPLMYK1010ORM87654321']], '20261201SMPLMYK1010ORM87654321'],
    'Malay' => [[['Rujukan Penerima', 'DEP12345'], ['No. Rujukan', 'BCB1311260419']], 'BCB1311260419'],
    'Chinese' => [[['附言', '充值123456'], ['参考号', 'SL20261203558']], 'SL20261203558'], // 附言 (note), 充值 (top-up), 参考号 (reference no.)
    'Singapore, customer reference' => [[['Customer Reference', 'INV2026001'], ['Transaction Reference', 'FT26120112345678']], 'FT26120112345678'],
]);

it('does not take a word or a masked number as the reference - it keeps looking, else "missing"', function () {
    // tilted ATM slip: the account line sits right below "TXN NO"
    expect(ReceiptExtractor::extract(placed([['TXN NO', 275, 577], ['XXXX-XXXX-7781', 275, 600]]))['reference']['state'])->toBe('missing')
        ->and(ReceiptExtractor::extract(placed([['Reference', 40, 100], ['****7781', 40, 130]]))['reference']['state'])->toBe('missing')
        ->and(ReceiptExtractor::extract(placed([['No. Rujukan', 40, 100], ['Berjaya', 420, 100]]))['reference']['state'])->toBe('missing')
        // a word first, a real reference further down -> the real one
        ->and(ReceiptExtractor::extract(placed([
            ['Teller ref', 40, 100], ['Accountname', 40, 130],
            ['Transaction ID', 40, 300], ['SW8812014471', 420, 300],
        ]))['reference']['value'])->toBe('SW8812014471')
        // the same when the word is on the label's own line
        ->and(ReceiptExtractor::extract(placed([
            ['Reference: Berjaya', 40, 100],
            ['Transaction ID', 40, 300], ['SW8812014471', 420, 300],
        ]))['reference']['value'])->toBe('SW8812014471');
});

it('reads a label the reader glued to the word before it, but not a word that only starts like a label', function () {
    // Seen in the reader's real output: "Tellerref" (Teller ref) on the tilted deposit slip.
    expect(ReceiptExtractor::extract(placed([['Tellerref', 826, 424], ['TLR66190', 826, 457]]))['reference']['value'])->toBe('TLR66190')
        // "Refund12345678" must not become the reference "UND12345678"
        ->and(ReceiptExtractor::extract(placed([['Refund12345678', 40, 100]]))['reference']['state'])->toBe('missing');
});

it('keeps a real reference that starts with "REF", and never pairs a label with another label', function () {
    expect(ReceiptExtractor::extract(placed([['Reference No.', 40, 800], ['REF20261201001', 400, 800]]))['reference']['value'])->toBe('REF20261201001')
        ->and(ReceiptExtractor::extract(placed([['Reference No.', 40, 800], ['Transaction ID', 400, 800]]))['reference']['state'])->toBe('missing');
});

it('pairs a tilted reference with the value on its own row, not the word below', function () {
    $s = -0.12;
    $f = ReceiptExtractor::extract(placed([
        ['No.Rujukan', 251, 1032],
        ['BCB1311260419', 652, onRow(251, 1032, 652, $s)],
        ['Status', 259, 1110], ['Berjaya', 787, onRow(259, 1110, 787, $s)],
    ], $s));

    expect($f['reference'])->toBe(['state' => 'ok', 'value' => 'BCB1311260419']);
});
