<?php

namespace Database\Seeders\Catalog;

/**
 * Fake brands, staff and players (all dummy data, decision P1-06).
 *
 * Each player is a deliberate demo scenario (see docs/seed-data.md):
 *   1 happy path (balance, last deposit completed)
 *   2 deposit still pending   -> AI must NOT say "credited"
 *   3 account on hold         -> goes to staff
 *   4 withdrawal under review -> refund / withdrawal dispute demo
 *   5 new, verification pending, deposit rejected
 *
 * Money is in cents. "days_ago" / "hours_ago" place transactions in time.
 */
final class BrandCatalog
{
    public static function brands(): array
    {
        return [
            [
                'id' => 'acme',
                'name' => 'ACME',
                'currency' => 'MYR',
                'primary_color' => '#E4572E',
                'ai' => [
                    'ai_enabled' => true,
                    'persona_name' => 'Aina',
                    'persona_tone' => 'Warm, friendly and casual. Short sentences. At most one light emoji per message. Uses the player\'s first name.',
                    'languages' => ['en', 'ms', 'zh'],
                    // Model IDs as written in the brief; exact IDs are verified in phase 4 (D-05).
                    'model_main' => 'deepseek-flash',
                    'model_fallback' => 'deepseek-v4-pro',
                ],
                'staff' => [
                    ['name' => 'Farah', 'email' => 'farah@acme.test'],
                    ['name' => 'Kenneth', 'email' => 'kenneth@acme.test'],
                ],
                'players' => [
                    [
                        'name' => 'Ahmad Faiz', 'email' => 'ahmad@acme.test', 'language' => 'ms',
                        'balance' => 125000, 'status' => 'active',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 50000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 20],
                            ['type' => 'withdrawal', 'amount' => 15000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 10],
                            ['type' => 'deposit', 'amount' => 20000, 'status' => 'completed', 'method' => 'e_wallet', 'days_ago' => 2],
                        ],
                    ],
                    [
                        'name' => 'Tan Mei Ling', 'email' => 'meiling@acme.test', 'language' => 'zh',
                        'balance' => 8550, 'status' => 'active',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 5000, 'status' => 'completed', 'method' => 'debit_card', 'days_ago' => 15],
                            ['type' => 'deposit', 'amount' => 10000, 'status' => 'pending', 'method' => 'online_banking', 'hours_ago' => 3],
                        ],
                    ],
                    [
                        'name' => 'Jason Lee', 'email' => 'jason@acme.test', 'language' => 'en',
                        'balance' => 43000, 'status' => 'on_hold',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 40000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 30],
                            ['type' => 'withdrawal', 'amount' => 20000, 'status' => 'rejected', 'method' => 'online_banking', 'days_ago' => 5],
                        ],
                    ],
                    [
                        'name' => 'Siti Aminah', 'email' => 'siti@acme.test', 'language' => 'ms',
                        'balance' => 6000, 'status' => 'active',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 36000, 'status' => 'completed', 'method' => 'e_wallet', 'days_ago' => 6],
                            ['type' => 'withdrawal', 'amount' => 30000, 'status' => 'pending_review', 'method' => 'online_banking', 'days_ago' => 1],
                        ],
                    ],
                    [
                        'name' => 'Ravi Kumar', 'email' => 'ravi@acme.test', 'language' => 'en',
                        'balance' => 0, 'status' => 'verification_pending',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 5000, 'status' => 'rejected', 'method' => 'debit_card', 'days_ago' => 1],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'orbit',
                'name' => 'ORBIT',
                'currency' => 'SGD',
                'primary_color' => '#2E86AB',
                'ai' => [
                    'ai_enabled' => true,
                    'persona_name' => 'Daniel',
                    'persona_tone' => 'Calm, concise and professional. No emoji. Polite and direct.',
                    'languages' => ['en', 'ms', 'zh'],
                    'model_main' => 'deepseek-flash',
                    'model_fallback' => 'deepseek-v4-pro',
                ],
                'staff' => [
                    ['name' => 'Priya', 'email' => 'priya@orbit.test'],
                    ['name' => 'Marcus', 'email' => 'marcus@orbit.test'],
                ],
                'players' => [
                    [
                        'name' => 'Nurul Huda', 'email' => 'nurul@orbit.test', 'language' => 'ms',
                        'balance' => 98000, 'status' => 'active',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 30000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 18],
                            ['type' => 'withdrawal', 'amount' => 12000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 9],
                            ['type' => 'deposit', 'amount' => 15000, 'status' => 'completed', 'method' => 'debit_card', 'days_ago' => 1],
                        ],
                    ],
                    [
                        'name' => 'Lim Wei Jie', 'email' => 'weijie@orbit.test', 'language' => 'zh',
                        'balance' => 4210, 'status' => 'active',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 3000, 'status' => 'completed', 'method' => 'debit_card', 'days_ago' => 12],
                            ['type' => 'deposit', 'amount' => 8000, 'status' => 'pending', 'method' => 'online_banking', 'hours_ago' => 2],
                        ],
                    ],
                    [
                        'name' => 'Sarah Tan', 'email' => 'sarah@orbit.test', 'language' => 'en',
                        'balance' => 27500, 'status' => 'on_hold',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 30000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 25],
                            ['type' => 'withdrawal', 'amount' => 10000, 'status' => 'rejected', 'method' => 'online_banking', 'days_ago' => 4],
                        ],
                    ],
                    [
                        'name' => 'Hafiz Rahman', 'email' => 'hafiz@orbit.test', 'language' => 'ms',
                        'balance' => 4000, 'status' => 'active',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 54000, 'status' => 'completed', 'method' => 'online_banking', 'days_ago' => 7],
                            ['type' => 'withdrawal', 'amount' => 50000, 'status' => 'pending_review', 'method' => 'online_banking', 'days_ago' => 1],
                        ],
                    ],
                    [
                        'name' => 'Chen Xiao Hui', 'email' => 'xiaohui@orbit.test', 'language' => 'zh',
                        'balance' => 0, 'status' => 'verification_pending',
                        'transactions' => [
                            ['type' => 'deposit', 'amount' => 3000, 'status' => 'rejected', 'method' => 'debit_card', 'days_ago' => 1],
                        ],
                    ],
                ],
            ],
        ];
    }
}
