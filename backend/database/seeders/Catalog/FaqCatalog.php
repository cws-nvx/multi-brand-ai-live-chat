<?php

namespace Database\Seeders\Catalog;

use InvalidArgumentException;

/**
 * FAQ for both brands, in English, Malay and Chinese.
 *
 * Written once as templates; {placeholders} are filled with each brand's own
 * values, so the SAME question gets each brand's OWN answer (brief, Part D
 * req. 5). Every Malay/Chinese line has an English back-translation in
 * docs/seed-data.md.
 *
 * Writing rules (tested in tests/Feature/Seed/SeedDataTest.php):
 *   - no banned words (AI, bot, agent, transfer ... in all languages);
 *   - no durations or time promises (P1-07 b) - answers point to the
 *     transaction status and to our team instead;
 *   - never describe products beyond this text (D-21).
 *
 * "keywords" are only used to FIND an entry; they are never shown to the
 * player or the AI, so they may contain words players type (e.g. "transfer").
 */
final class FaqCatalog
{
    /** Brand-specific values for the placeholders. */
    private const VALUES = [
        'acme' => [
            'brand' => ['en' => 'ACME', 'ms' => 'ACME', 'zh' => 'ACME'],
            'min_deposit' => ['en' => 'RM20', 'ms' => 'RM20', 'zh' => 'RM20'],
            'min_withdrawal' => ['en' => 'RM50', 'ms' => 'RM50', 'zh' => 'RM50'],
            'methods' => [
                'en' => 'online banking, e-wallet or debit card',
                'ms' => 'perbankan dalam talian, e-dompet atau kad debit',
                'zh' => '网上银行、电子钱包或借记卡',
            ],
        ],
        'orbit' => [
            'brand' => ['en' => 'ORBIT', 'ms' => 'ORBIT', 'zh' => 'ORBIT'],
            'min_deposit' => ['en' => 'S$10', 'ms' => 'S$10', 'zh' => 'S$10'],
            'min_withdrawal' => ['en' => 'S$30', 'ms' => 'S$30', 'zh' => 'S$30'],
            'methods' => [
                'en' => 'online banking or debit card',
                'ms' => 'perbankan dalam talian atau kad debit',
                'zh' => '网上银行或借记卡',
            ],
        ],
    ];

    private const TEMPLATES = [
        [
            'slug' => 'what-can-i-do',
            'category' => 'general',
            'question' => [
                'en' => 'What can I do on {brand}?',
                'ms' => 'Apa yang boleh saya buat di {brand}?',
                'zh' => '我可以在{brand}做什么？',
            ],
            'answer' => [
                'en' => '{brand} is an online entertainment platform. Here I can help you with your account, balance, deposits, withdrawals and promotions.',
                'ms' => '{brand} ialah platform hiburan dalam talian. Di sini saya boleh bantu anda tentang akaun, baki, deposit, pengeluaran dan promosi.',
                'zh' => '{brand}是一个在线娱乐平台。在这里，我可以帮您处理账户、余额、充值、提款和优惠活动相关的问题。',
            ],
            'keywords' => ['what is', 'about', 'games', 'offer', 'platform', 'apa itu', 'tentang', 'permainan', '是什么', '有什么', '游戏', '平台'],
        ],
        [
            'slug' => 'how-to-deposit',
            'category' => 'deposit',
            'question' => [
                'en' => 'How do I make a deposit?',
                'ms' => 'Bagaimana cara membuat deposit?',
                'zh' => '我该如何充值？',
            ],
            'answer' => [
                'en' => 'Go to Wallet, choose Deposit, pick a payment method ({methods}) and enter the amount. The minimum deposit is {min_deposit}.',
                'ms' => 'Pergi ke Dompet, pilih Deposit, pilih kaedah bayaran ({methods}) dan masukkan jumlah. Deposit minimum ialah {min_deposit}.',
                'zh' => '进入“钱包”，选择“充值”，选择付款方式（{methods}）并输入金额。最低充值金额为{min_deposit}。',
            ],
            'keywords' => ['deposit', 'top up', 'topup', 'reload', 'pay in', 'bank transfer', 'tambah nilai', 'cara deposit', '充值', '存款', '怎么充值'],
        ],
        [
            'slug' => 'deposit-not-in-balance',
            'category' => 'deposit',
            'question' => [
                'en' => 'My deposit is not in my balance yet. Why?',
                'ms' => 'Deposit saya belum masuk ke baki. Kenapa?',
                'zh' => '我的充值还没有到账，为什么？',
            ],
            'answer' => [
                'en' => 'A deposit is added to your balance once the payment is confirmed. You can see its status in your transaction history. If it still shows as pending, our team can check it for you.',
                'ms' => 'Deposit akan dimasukkan ke baki anda selepas bayaran disahkan. Anda boleh lihat statusnya dalam sejarah transaksi. Jika status masih dalam proses, pasukan kami boleh semak untuk anda.',
                'zh' => '付款确认后，充值金额会加入您的余额。您可以在交易记录中查看状态。如果仍显示“处理中”，我们的团队可以为您查看。',
            ],
            'keywords' => ['not received', 'not credited', 'missing deposit', 'pending deposit', 'belum masuk', 'tak masuk', 'belum terima', '没到账', '还没到', '未到账'],
        ],
        [
            'slug' => 'how-to-withdraw',
            'category' => 'withdrawal',
            'question' => [
                'en' => 'How do I withdraw?',
                'ms' => 'Bagaimana cara membuat pengeluaran?',
                'zh' => '我该如何提款？',
            ],
            'answer' => [
                'en' => 'Go to Wallet, choose Withdraw and enter the amount. The minimum withdrawal is {min_withdrawal}. Your account must be verified before you can withdraw.',
                'ms' => 'Pergi ke Dompet, pilih Pengeluaran dan masukkan jumlah. Pengeluaran minimum ialah {min_withdrawal}. Akaun anda mesti disahkan sebelum boleh membuat pengeluaran.',
                'zh' => '进入“钱包”，选择“提款”并输入金额。最低提款金额为{min_withdrawal}。您的账户需要先完成验证才能提款。',
            ],
            'keywords' => ['withdraw', 'withdrawal', 'wd', 'cash out', 'cashout', 'pengeluaran', 'keluarkan duit', '提款', '取款', '提现'],
        ],
        [
            'slug' => 'withdrawal-under-review',
            'category' => 'withdrawal',
            'question' => [
                'en' => 'Why is my withdrawal under review?',
                'ms' => 'Kenapa pengeluaran saya sedang disemak?',
                'zh' => '为什么我的提款正在审核中？',
            ],
            'answer' => [
                'en' => 'Some withdrawals are checked by our team before they are paid out, to keep your account safe. You can follow the status in your transaction history. If you have a question about a specific withdrawal, our team can help.',
                'ms' => 'Sesetengah pengeluaran disemak oleh pasukan kami sebelum dibayar, untuk menjaga keselamatan akaun anda. Anda boleh ikuti statusnya dalam sejarah transaksi. Jika ada soalan tentang pengeluaran tertentu, pasukan kami boleh bantu.',
                'zh' => '为了保障您的账户安全，部分提款在发放前需要由我们的团队审核。您可以在交易记录中查看状态。如对某笔提款有疑问，我们的团队可以为您提供帮助。',
            ],
            'keywords' => ['under review', 'pending withdrawal', 'withdrawal stuck', 'wd pending', 'disemak', 'pengeluaran tertangguh', '审核', '提款审核', '提款卡住'],
        ],
        [
            'slug' => 'account-on-hold',
            'category' => 'account',
            'question' => [
                'en' => 'Why is my account on hold?',
                'ms' => 'Kenapa akaun saya ditahan?',
                'zh' => '为什么我的账户被暂停？',
            ],
            'answer' => [
                'en' => 'An account can be put on hold for a security or verification check. Our team handles these cases personally and can tell you what is needed.',
                'ms' => 'Akaun boleh ditahan untuk semakan keselamatan atau pengesahan. Pasukan kami menguruskan kes ini secara peribadi dan boleh beritahu apa yang diperlukan.',
                'zh' => '账户可能因安全或验证检查而被暂停。我们的团队会亲自处理此类情况，并告诉您需要提供什么。',
            ],
            'keywords' => ['on hold', 'blocked', 'locked', 'suspended', 'frozen', 'ditahan', 'disekat', 'dibekukan', '暂停', '冻结', '封号', '锁定'],
        ],
        [
            'slug' => 'verify-account',
            'category' => 'account',
            'question' => [
                'en' => 'How do I verify my account?',
                'ms' => 'Bagaimana cara mengesahkan akaun saya?',
                'zh' => '我该如何验证账户？',
            ],
            'answer' => [
                'en' => 'Go to Profile, choose Verify account and upload a photo of your ID and a proof of address. You will see the result in your profile.',
                'ms' => 'Pergi ke Profil, pilih Sahkan akaun dan muat naik gambar kad pengenalan serta bukti alamat anda. Keputusan akan dipaparkan dalam profil anda.',
                'zh' => '进入“个人资料”，选择“验证账户”，然后上传身份证照片和地址证明。验证结果会显示在您的个人资料中。',
            ],
            'keywords' => ['verify', 'verification', 'kyc', 'documents', 'id', 'pengesahan', 'sahkan', 'dokumen', '验证', '认证', '身份证', '实名'],
        ],
        [
            'slug' => 'claim-promotion',
            'category' => 'promotion',
            'question' => [
                'en' => 'How do I claim a promotion?',
                'ms' => 'Bagaimana cara menuntut promosi?',
                'zh' => '我该如何领取优惠？',
            ],
            'answer' => [
                'en' => 'Open Promotions, choose the offer and tap Claim before you make your deposit. Each promotion has its own terms, such as the minimum deposit and the maximum bonus.',
                'ms' => 'Buka Promosi, pilih tawaran dan tekan Tuntut sebelum membuat deposit. Setiap promosi ada terma tersendiri, seperti deposit minimum dan bonus maksimum.',
                'zh' => '打开“优惠活动”，选择优惠并在充值前点击“领取”。每项优惠都有各自的条款，例如最低充值金额和最高奖金。',
            ],
            'keywords' => ['claim', 'promo', 'promotion', 'bonus', 'offer', 'tuntut', 'promosi', 'tawaran', '领取', '优惠', '奖金', '活动'],
        ],
        [
            'slug' => 'minimum-deposit',
            'category' => 'deposit',
            'question' => [
                'en' => 'What is the minimum deposit?',
                'ms' => 'Berapakah deposit minimum?',
                'zh' => '最低充值金额是多少？',
            ],
            'answer' => [
                'en' => 'The minimum deposit on {brand} is {min_deposit}.',
                'ms' => 'Deposit minimum di {brand} ialah {min_deposit}.',
                'zh' => '{brand}的最低充值金额为{min_deposit}。',
            ],
            'keywords' => ['minimum deposit', 'min deposit', 'lowest deposit', 'deposit minimum', 'paling sikit', '最低充值', '最少充值'],
        ],
        [
            'slug' => 'change-contact-details',
            'category' => 'account',
            'question' => [
                'en' => 'How do I change my phone number or email?',
                'ms' => 'Bagaimana cara menukar nombor telefon atau e-mel saya?',
                'zh' => '我该如何更改手机号码或电子邮箱？',
            ],
            'answer' => [
                'en' => 'For your security, changes to your phone number or email are handled by our team. Just tell us what you would like to change.',
                'ms' => 'Demi keselamatan anda, pertukaran nombor telefon atau e-mel diuruskan oleh pasukan kami. Beritahu sahaja apa yang anda mahu tukar.',
                'zh' => '为了您的账户安全，更改手机号码或电子邮箱需由我们的团队处理。请告诉我们您想更改的内容。',
            ],
            'keywords' => ['change phone', 'change email', 'update number', 'new number', 'tukar nombor', 'tukar emel', '更改手机', '换号码', '改邮箱'],
        ],
    ];

    /** @return list<array{slug:string,category:string,question:array,answer:array,keywords:array}> */
    public static function forBrand(string $tenantId): array
    {
        $values = self::VALUES[$tenantId] ?? throw new InvalidArgumentException("No FAQ values for brand {$tenantId}");

        return array_map(fn (array $t) => [
            'slug' => $t['slug'],
            'category' => $t['category'],
            'question' => self::fill($t['question'], $values),
            'answer' => self::fill($t['answer'], $values),
            'keywords' => $t['keywords'],
        ], self::TEMPLATES);
    }

    private static function fill(array $byLanguage, array $values): array
    {
        $filled = [];
        foreach ($byLanguage as $lang => $text) {
            $filled[$lang] = preg_replace_callback('/\{(\w+)\}/', function ($m) use ($values, $lang) {
                return $values[$m[1]][$lang] ?? throw new InvalidArgumentException("Missing FAQ value {$m[1]} ({$lang})");
            }, $text);
        }

        return $filled;
    }
}
