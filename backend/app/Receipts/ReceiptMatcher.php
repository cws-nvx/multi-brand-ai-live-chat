<?php

namespace App\Receipts;

use App\Agent\Money;

/**
 * Matches what was read from a receipt against THIS player's own recent
 * deposits (P6-03). A hint for staff - never a decision, never a credit.
 *
 *  match          same amount, and a date within the window
 *  possible_match same amount, but the receipt date is unclear
 *  no_match       nothing with that amount and date ("couldn't match
 *                 automatically" - never "no such deposit")
 *  cannot_check   the amount itself is unclear
 */
final class ReceiptMatcher
{
    /**
     * @param  array{status: string, amount: array, date: array, reference: array}  $fields
     * @param  list<array{type: string, amount: string, amount_minor: int, status: string, date: ?string}>  $transactions
     * @return array{result: string, text: string, transaction: ?array}
     */
    public static function match(array $fields, array $transactions, string $brandCurrency): array
    {
        $amount = $fields['amount'];
        if ($amount['state'] !== 'ok') {
            return ['result' => 'cannot_check', 'text' => "Couldn't check automatically: amount unclear", 'transaction' => null];
        }
        if ($amount['currency'] !== null && $amount['currency'] !== $brandCurrency) {
            return ['result' => 'no_match', 'text' => "Couldn't match automatically: the receipt is in {$amount['currency']}, this brand uses {$brandCurrency}", 'transaction' => null];
        }

        $window = (int) config('receipts.match_window_days', 3);
        $sameAmount = array_values(array_filter($transactions, fn ($t) => $t['type'] === 'deposit' && (int) $t['amount_minor'] === (int) $amount['minor']));

        if ($fields['date']['state'] === 'ok') {
            foreach ($sameAmount as $t) {
                if ($t['date'] !== null && abs((strtotime($t['date']) - strtotime($fields['date']['value'])) / 86400) <= $window) {
                    return ['result' => 'match', 'text' => self::describe('Matches', $t), 'transaction' => $t];
                }
            }

            return ['result' => 'no_match', 'text' => "Couldn't match automatically: no deposit of ".Money::format((int) $amount['minor'], $brandCurrency)." around {$fields['date']['value']}", 'transaction' => null];
        }

        if ($sameAmount !== []) {
            return ['result' => 'possible_match', 'text' => self::describe('Possible match (receipt date unclear)', $sameAmount[0]), 'transaction' => $sameAmount[0]];
        }

        return ['result' => 'no_match', 'text' => "Couldn't match automatically: no deposit of ".Money::format((int) $amount['minor'], $brandCurrency), 'transaction' => null];
    }

    private static function describe(string $prefix, array $t): string
    {
        $status = ['completed' => 'completed', 'pending' => 'still being processed', 'under_review' => 'being checked', 'not_successful' => 'did not go through'][$t['status']] ?? $t['status'];

        return "{$prefix}: deposit {$t['amount']} on {$t['date']} ({$status})";
    }

    /** One line for the staff summary: what was read, then the match. */
    public static function summaryLine(array $fields, array $match, string $brandCurrency): string
    {
        if ($fields['status'] === 'not_receipt') {
            return 'Photo: not recognised as a receipt (please look at the image)';
        }
        $a = $fields['amount'];
        $amount = $a['state'] === 'ok' ? Money::format((int) $a['minor'], $a['currency'] ?? $brandCurrency) : 'amount unclear';
        $date = $fields['date']['state'] === 'ok' ? $fields['date']['value'] : 'date unclear';
        $ref = match ($fields['reference']['state']) {
            'ok' => 'ref '.$fields['reference']['value'],
            'unclear' => 'ref unclear',
            default => 'no ref found',
        };

        return "Receipt read: {$amount} · {$date} · {$ref} → {$match['text']}";
    }
}
