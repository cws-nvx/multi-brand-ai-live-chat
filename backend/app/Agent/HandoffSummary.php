<?php

namespace App\Agent;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

/**
 * The two-line summary staff see when a chat comes to them (D-15, R2-07).
 * Filled from a fixed pattern - free, instant, and it cannot make things up.
 *
 *   line 1: reason · language · brand        "Money dispute · MS · ACME"
 *   line 2: last message · one useful fact   "\"pulangkan duit…\" · last withdrawal RM300.00 under review"
 */
final class HandoffSummary
{
    private const STATUS_WORDS = [
        'completed' => 'completed',
        'pending' => 'pending',
        'pending_review' => 'under review',
        'rejected' => 'not successful',
    ];

    public static function build(string $reason, string $language, string $brandName, string $lastMessage, User $player, ?string $line2 = null): string
    {
        $line1 = implode(' · ', [HandoffReasons::label($reason), strtoupper($language), $brandName]);
        if ($line2 !== null) {
            // Phase 6: the receipt reading replaces the quote (still exactly two lines).
            return $line1."\n".mb_strimwidth(preg_replace('/\s+/u', ' ', $line2) ?? '', 0, 300, '…');
        }
        $quote = '"'.mb_strimwidth(preg_replace('/\s+/u', ' ', trim($lastMessage)) ?? '', 0, 120, '…').'"';

        return $line1."\n".$quote.' · '.self::fact($player);
    }

    private static function fact(User $player): string
    {
        $account = Account::query()->where('user_id', $player->id)->first();
        $latest = Transaction::query()->where('user_id', $player->id)->orderByDesc('created_at')->orderByDesc('id')->first();

        $parts = [];
        if ($latest !== null) {
            $parts[] = sprintf('last %s %s %s', $latest->type, Money::format($latest->amount_minor, $latest->currency),
                self::STATUS_WORDS[$latest->status] ?? $latest->status);
        } elseif ($account !== null) {
            $parts[] = 'balance '.Money::format($account->balance_minor, $account->currency);
        }
        if ($account !== null && $account->status !== 'active') {
            $parts[] = 'account '.str_replace('_', ' ', $account->status);
        }

        return $parts === [] ? 'no account data' : implode(' · ', $parts);
    }
}
