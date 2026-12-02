<?php

namespace Database\Seeders\Catalog;

/**
 * Three promotions per brand: one open now, one already ended, one not yet
 * started - so "promotions open now" can be proven (P1-06).
 *
 * Dates are relative to the moment of seeding. Text never states durations
 * (P1-07 b): start/end are stored as dates (facts), not "valid for N days".
 * Every Malay/Chinese line has an English back-translation in docs/seed-data.md.
 */
final class PromotionCatalog
{
    public static function forBrand(string $tenantId): array
    {
        return $tenantId === 'acme' ? self::acme() : self::orbit();
    }

    private static function acme(): array
    {
        return [
            [
                'code' => 'WELCOME20', 'status' => 'open',
                'starts_days' => -7, 'ends_days' => 30,
                'bonus_percent' => 20, 'min_deposit_minor' => 5000, 'max_bonus_minor' => 10000,
                'title' => ['en' => 'Welcome Bonus 20%', 'ms' => 'Bonus Selamat Datang 20%', 'zh' => '新会员欢迎奖金 20%'],
                'summary' => [
                    'en' => 'Get a 20% bonus on your first deposit, up to RM100.',
                    'ms' => 'Dapatkan bonus 20% untuk deposit pertama anda, sehingga RM100.',
                    'zh' => '首次充值可获得20%奖金，最高RM100。',
                ],
                'terms' => [
                    'en' => 'One bonus per account. Minimum deposit RM50. Maximum bonus RM100. Claim the offer before making the deposit.',
                    'ms' => 'Satu bonus bagi setiap akaun. Deposit minimum RM50. Bonus maksimum RM100. Tuntut tawaran sebelum membuat deposit.',
                    'zh' => '每个账户限领一次。最低充值RM50。最高奖金RM100。请在充值前领取此优惠。',
                ],
            ],
            [
                'code' => 'RELOAD10', 'status' => 'ended',
                'starts_days' => -40, 'ends_days' => -3,
                'bonus_percent' => 10, 'min_deposit_minor' => 3000, 'max_bonus_minor' => 5000,
                'title' => ['en' => 'Weekend Reload 10%', 'ms' => 'Tambah Nilai Hujung Minggu 10%', 'zh' => '周末充值奖励 10%'],
                'summary' => [
                    'en' => 'A 10% bonus on weekend deposits, up to RM50.',
                    'ms' => 'Bonus 10% untuk deposit pada hujung minggu, sehingga RM50.',
                    'zh' => '周末充值可获得10%奖金，最高RM50。',
                ],
                'terms' => [
                    'en' => 'Weekend deposits only. Minimum deposit RM30. Maximum bonus RM50.',
                    'ms' => 'Untuk deposit hujung minggu sahaja. Deposit minimum RM30. Bonus maksimum RM50.',
                    'zh' => '仅限周末充值。最低充值RM30。最高奖金RM50。',
                ],
            ],
            [
                'code' => 'YEAREND3', 'status' => 'upcoming',
                'starts_days' => 10, 'ends_days' => 40,
                'bonus_percent' => 3, 'min_deposit_minor' => null, 'max_bonus_minor' => 20000,
                'title' => ['en' => 'Year-End Rebate 3%', 'ms' => 'Rebat Akhir Tahun 3%', 'zh' => '年终返利 3%'],
                'summary' => [
                    'en' => 'Get 3% back on deposits during the year-end event, up to RM200.',
                    'ms' => 'Dapatkan pulangan 3% untuk deposit sepanjang acara akhir tahun, sehingga RM200.',
                    'zh' => '年终活动期间充值可获得3%返利，最高RM200。',
                ],
                'terms' => [
                    'en' => 'One rebate per account during the event. Maximum rebate RM200.',
                    'ms' => 'Satu rebat bagi setiap akaun sepanjang acara. Rebat maksimum RM200.',
                    'zh' => '活动期间每个账户限领一次返利。最高返利RM200。',
                ],
            ],
        ];
    }

    private static function orbit(): array
    {
        return [
            [
                'code' => 'WELCOME30', 'status' => 'open',
                'starts_days' => -5, 'ends_days' => 25,
                'bonus_percent' => 30, 'min_deposit_minor' => 3000, 'max_bonus_minor' => 8000,
                'title' => ['en' => 'Welcome Bonus 30%', 'ms' => 'Bonus Selamat Datang 30%', 'zh' => '新会员欢迎奖金 30%'],
                'summary' => [
                    'en' => 'Get a 30% bonus on your first deposit, up to S$80.',
                    'ms' => 'Dapatkan bonus 30% untuk deposit pertama anda, sehingga S$80.',
                    'zh' => '首次充值可获得30%奖金，最高S$80。',
                ],
                'terms' => [
                    'en' => 'One bonus per account. Minimum deposit S$30. Maximum bonus S$80. Claim the offer before making the deposit.',
                    'ms' => 'Satu bonus bagi setiap akaun. Deposit minimum S$30. Bonus maksimum S$80. Tuntut tawaran sebelum membuat deposit.',
                    'zh' => '每个账户限领一次。最低充值S$30。最高奖金S$80。请在充值前领取此优惠。',
                ],
            ],
            [
                'code' => 'CASHBACK5', 'status' => 'ended',
                'starts_days' => -35, 'ends_days' => -2,
                'bonus_percent' => 5, 'min_deposit_minor' => null, 'max_bonus_minor' => 4000,
                'title' => ['en' => 'Weekly Cashback 5%', 'ms' => 'Pulangan Tunai Mingguan 5%', 'zh' => '每周现金回赠 5%'],
                'summary' => [
                    'en' => 'Get 5% cashback on deposits, up to S$40.',
                    'ms' => 'Dapatkan pulangan tunai 5% untuk deposit, sehingga S$40.',
                    'zh' => '充值可获得5%现金回赠，最高S$40。',
                ],
                'terms' => [
                    'en' => 'Maximum cashback S$40 per account.',
                    'ms' => 'Pulangan tunai maksimum S$40 bagi setiap akaun.',
                    'zh' => '每个账户最高现金回赠S$40。',
                ],
            ],
            [
                'code' => 'NEWYEAR8', 'status' => 'upcoming',
                'starts_days' => 14, 'ends_days' => 45,
                'bonus_percent' => 8, 'min_deposit_minor' => 2000, 'max_bonus_minor' => 4000,
                'title' => ['en' => 'New Year Bonus 8%', 'ms' => 'Bonus Tahun Baru 8%', 'zh' => '新年奖金 8%'],
                'summary' => [
                    'en' => 'Get an 8% bonus on deposits during the New Year event, up to S$40.',
                    'ms' => 'Dapatkan bonus 8% untuk deposit sepanjang acara Tahun Baru, sehingga S$40.',
                    'zh' => '新年活动期间充值可获得8%奖金，最高S$40。',
                ],
                'terms' => [
                    'en' => 'One bonus per account during the event. Minimum deposit S$20. Maximum bonus S$40.',
                    'ms' => 'Satu bonus bagi setiap akaun sepanjang acara. Deposit minimum S$20. Bonus maksimum S$40.',
                    'zh' => '活动期间每个账户限领一次。最低充值S$20。最高奖金S$40。',
                ],
            ],
        ];
    }
}
