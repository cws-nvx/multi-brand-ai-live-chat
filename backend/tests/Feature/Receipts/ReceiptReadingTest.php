<?php

/*
| Phase 6 (P6-03): picking amount / date / reference out of what the local
| reader saw, and matching it against the player's own deposits. Unsure
| parts are "unclear" - never guessed.
*/

use App\Receipts\ReceiptExtractor;
use App\Receipts\ReceiptMatcher;

/** Lines as the reader returns them, top to bottom. */
function ocrLines(array $texts, float $confidence = 0.97): array
{
    $lines = [];
    foreach (array_values($texts) as $i => $text) {
        $y = 20 + $i * 30;
        $lines[] = ['text' => $text, 'confidence' => $confidence, 'box' => [[10, $y], [300, $y], [300, $y + 20], [10, $y + 20]]];
    }

    return $lines;
}

it('reads a clear bank receipt (English)', function () {
    $f = ReceiptExtractor::extract(ocrLines([
        'SAMPLE BANK ALPHA', 'Transfer Successful', 'Amount', 'RM 200.00', 'Date: 01/12/2026', 'Reference No: AB12CD34EF',
    ]));

    expect($f['status'])->toBe('read')
        ->and($f['amount'])->toBe(['state' => 'ok', 'minor' => 20000, 'currency' => 'MYR'])
        ->and($f['date'])->toBe(['state' => 'ok', 'value' => '2026-12-01'])
        ->and($f['reference'])->toBe(['state' => 'ok', 'value' => 'AB12CD34EF']);
});

it('reads Malay and Chinese receipts', function () {
    $ms = ReceiptExtractor::extract(ocrLines(['Jumlah: RM1,250.00', 'Tarikh: 1 Dis 2026', 'No. Rujukan: MY7788990011']));
    $zh = ReceiptExtractor::extract(ocrLines(['转账金额 S$ 80.00', '日期 2026年12月1日', '参考号：SG2026120100']));  // amount / date / reference

    expect($ms['amount']['minor'])->toBe(125000)->and($ms['date']['value'])->toBe('2026-12-01')->and($ms['reference']['value'])->toBe('MY7788990011')
        ->and($zh['amount'])->toBe(['state' => 'ok', 'minor' => 8000, 'currency' => 'SGD'])->and($zh['date']['value'])->toBe('2026-12-01')
        ->and($zh['reference']['value'])->toBe('SG2026120100');
});

it('never takes the balance or the fee as the amount', function () {
    $f = ReceiptExtractor::extract(ocrLines(['Amount RM 200.00', 'Fee RM 0.50', 'Available balance RM 3,450.20']));

    expect($f['amount']['minor'])->toBe(20000);
});

it('says "unclear" instead of guessing', function (array $lines, string $field, float $confidence = 0.97) {
    expect(ReceiptExtractor::extract(ocrLines($lines, $confidence))[$field]['state'])->toBe('unclear');
})->with([
    'two different labelled amounts' => [['Amount RM 200.00', 'Total RM 250.00'], 'amount'],
    'blurry (low certainty)' => [['Amount RM 200.00', 'Date 01/12/2026'], 'amount', 0.55],
    'two different dates, none labelled' => [['RM 200.00', '01/12/2026', '03/12/2026'], 'date'],
]);

it('fixes the reader\'s O-for-0 slips inside numbers (seen in our own build test)', function () {
    expect(ReceiptExtractor::extract(ocrLines(['Am0UNT Rm 2O0.00']))['amount'])->toBe(['state' => 'ok', 'minor' => 20000, 'currency' => 'MYR']);
});

it('repairs whole runs of look-alike letters inside a number', function (string $line, int $minor) {
    expect(ReceiptExtractor::extract(ocrLines([$line]))['amount'])->toBe(['state' => 'ok', 'minor' => $minor, 'currency' => 'MYR']);
})->with([
    // Found on the dev setup 2026-12-06: the reader saw these zeros as letters.
    'run of small o (dev check)' => ['Amount: RM2oo.oo', 20000],
    'capital O after a comma and a dot' => ['Amount: RM 1,OOO.OO', 100000],
    'small L straight after the currency' => ['Amount RMl00.00', 10000],
    'Malay label, O after the digit' => ['Jumlah: RM 5O.OO', 5000],
]);

it('repairs look-alike letters inside a date', function () {
    expect(ReceiptExtractor::extract(ocrLines(['Amount RM 10.00', 'Date: O4/12/2O26']))['date'])->toBe(['state' => 'ok', 'value' => '2026-12-04']);
});

it('leaves real words alone - never turns "No.88" into an amount', function (string $line) {
    expect(ReceiptExtractor::extract(ocrLines([$line]))['amount']['state'])->toBe('missing');
})->with([
    'receipt number' => ['Receipt No.88'],
    'capital NO.' => ['Ref NO.12'],
    'Malay "Bil." (number)' => ['Bil.10'],
    'letters only, no digit (would become "11.00")' => ['Il.oO lo'],
    // Sabotage check 2026-12-06: a word starting with O right after a number
    // ("OFF") must not be eaten by the repair ("2.0OFF" -> "2.00FF" = RM2.00).
    'word right after a number' => ['Promo: save 2.0OFF today'],
]);

it('keeps the real amount when a number word sits next to it', function () {
    expect(ReceiptExtractor::extract(ocrLines(['Receipt No.88', 'Amount RM 50.00']))['amount'])->toBe(['state' => 'ok', 'minor' => 5000, 'currency' => 'MYR']);
});

it('recognises a photo that is not a receipt', function () {
    expect(ReceiptExtractor::extract(ocrLines(['HAPPY BIRTHDAY', 'see you soon']))['status'])->toBe('not_receipt')
        ->and(ReceiptExtractor::extract([])['status'])->toBe('not_receipt');
});

dataset('deposits', [[[
    ['type' => 'deposit', 'amount' => 'RM200.00', 'amount_minor' => 20000, 'status' => 'completed', 'date' => '2026-12-01'],
    ['type' => 'deposit', 'amount' => 'RM100.00', 'amount_minor' => 10000, 'status' => 'pending', 'date' => '2026-12-03'],
]]]);

it('matches against the player\'s own deposits - a hint for staff, never a credit', function (array $deposits) {
    $read = fn (array $lines) => ReceiptExtractor::extract(ocrLines($lines));

    $match = ReceiptMatcher::match($read(['Amount RM 200.00', 'Date 02/12/2026']), $deposits, 'MYR');
    expect($match['result'])->toBe('match')->and($match['text'])->toBe('Matches: deposit RM200.00 on 2026-12-01 (completed)');

    $pending = ReceiptMatcher::match($read(['Amount RM 100.00', 'Date 03/12/2026']), $deposits, 'MYR');
    expect($pending['text'])->toContain('still being processed');

    expect(ReceiptMatcher::match($read(['Amount RM 200.00', 'Date 20/11/2026']), $deposits, 'MYR')['result'])->toBe('no_match')
        ->and(ReceiptMatcher::match($read(['Amount RM 999.00', 'Date 01/12/2026']), $deposits, 'MYR')['text'])->toStartWith("Couldn't match automatically")
        ->and(ReceiptMatcher::match($read(['Amount RM 200.00']), $deposits, 'MYR')['result'])->toBe('possible_match')
        ->and(ReceiptMatcher::match($read(['Amount S$ 200.00', 'Date 01/12/2026']), $deposits, 'MYR')['text'])->toContain('this brand uses MYR')
        ->and(ReceiptMatcher::match($read(['Amount RM 200.00', 'Total RM 300.00']), $deposits, 'MYR')['result'])->toBe('cannot_check');
})->with('deposits');

it('never says "no such deposit" - only "couldn\'t match automatically"', function (array $deposits) {
    $texts = [];
    foreach ([['RM 999.00', 'Date 01/12/2026'], ['Amount RM 200.00', 'Total RM 300.00'], ['Amount S$ 5.00']] as $lines) {
        $texts[] = ReceiptMatcher::match(ReceiptExtractor::extract(ocrLines($lines)), $deposits, 'MYR')['text'];
    }

    expect(implode(' ', $texts))->not->toContain('no such')->not->toContain('does not exist')->not->toContain('fake');
})->with('deposits');
