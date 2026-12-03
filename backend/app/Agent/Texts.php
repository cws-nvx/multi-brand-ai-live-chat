<?php

namespace App\Agent;

use InvalidArgumentException;

/**
 * Every fixed line the assistant can send, in EN / MS / ZH.
 *
 * Wording approved 2026-12-02,
 * with English back-translations for MS and ZH.
 * Every text here is checked by a test against the content rules (no banned
 * words, no time promises, in ALL three languages' lists).
 *
 * A text is either one string per language, or ['warm' => ..., 'calm' => ...]
 * when the brand's persona style changes it (warm = ACME, may use one light
 * emoji on friendly lines; calm = ORBIT, never emoji). Serious lines (safety,
 * wellbeing, waiting) never have emoji.
 *
 * Placeholders: {name} persona name, {brand} brand name, plus per-text
 * values such as {amount} and {date} filled by our code from tool data.
 */
final class Texts
{
    public const LANGUAGES = ['en', 'ms', 'zh'];

    private const TEXTS = [
        // 1.1 Greeting (shortcut)
        'greeting' => [
            'en' => ['warm' => "Hi! I'm {name} 😊 How can I help you today?", 'calm' => "Hello, I'm {name}. How can I help you?"],
            'ms' => ['warm' => 'Hai! Saya {name} 😊 Ada apa yang boleh saya bantu hari ini?', 'calm' => 'Helo, saya {name}. Ada apa yang boleh saya bantu?'],
            'zh' => ['warm' => '您好！我是{name} 😊 今天有什么可以帮您？', 'calm' => '您好，我是{name}。请问有什么可以帮您？'],
        ],
        // 1.2 Thanks (shortcut)
        'thanks' => [
            'en' => ['warm' => "You're welcome! 😊 Anything else I can help with?", 'calm' => "You're welcome. Is there anything else I can help with?"],
            'ms' => 'Sama-sama! Ada apa-apa lagi yang boleh saya bantu?',
            'zh' => '不客气！还有什么可以帮您的吗？',
        ],
        // 1.3 "Are you a bot?" - honest reply (D-01, shortened per P3-02)
        'bot_reply' => [
            'en' => [
                'warm' => "Good question! I'm {name}, {brand}'s virtual helper 😊 If you'd rather chat with someone from our team, just let me know.",
                'calm' => "Good question. I'm {name}, {brand}'s virtual helper. If you'd prefer to chat with someone from our team, just let me know.",
            ],
            'ms' => 'Soalan yang bagus! Saya {name}, pembantu maya {brand}. Jika anda lebih suka berbual dengan seseorang daripada pasukan kami, beritahu sahaja.',
            'zh' => '好问题！我是{name}，{brand}的虚拟助手。如果您想和我们团队的成员聊聊，告诉我就好。',
        ],
        // 1.4 Holding line - silent handoff (D-03)
        'holding' => [
            'en' => 'Let me look into this for you.',
            'ms' => 'Biar saya semak perkara ini untuk anda.',
            'zh' => '我来帮您查看一下。',
        ],
        // 1.4b Help offer (phase 5, user 2026-12-03). The AI ends its answer with
        // exactly this sentence ONLY when the player cannot solve it alone; a
        // "yes" right after it goes quietly to staff (reason accepted_help).
        // Speaks as "us" - the persona is part of the team, no hand-over wording.
        'help_offer' => [
            'en' => 'Would you like us to look into this for you?',
            'ms' => 'Adakah anda mahu kami menyemak perkara ini untuk anda?',
            'zh' => '需要我们为您进一步查看吗？',
        ],
        // 1.5 Caring line - wellbeing concern (D-13)
        'caring' => [
            'en' => "I'm sorry you're going through this, and thank you for telling me. I'm here, and I'm looking at how we can best support you.",
            'ms' => 'Saya minta maaf anda sedang melalui keadaan ini, dan terima kasih kerana memberitahu saya. Saya ada di sini, dan saya sedang melihat cara terbaik untuk membantu anda.',
            'zh' => '很抱歉您正在经历这些，也谢谢您告诉我。我在这里，正在看看怎样才能最好地帮助您。',
        ],
        // 1.6 Reassurance while waiting for staff (P2-13)
        'reassurance_1' => [
            'en' => "Please hold on, we're looking into this for you.",
            'ms' => 'Sila tunggu ya, kami sedang menyemak perkara ini untuk anda.',
            'zh' => '请您耐心等候，我们正在为您查看。',
        ],
        'reassurance_2' => [
            'en' => "Thanks for waiting — your message is with us, and we'll reply here.",
            'ms' => 'Terima kasih kerana menunggu — mesej anda sudah kami terima, dan kami akan membalas di sini.',
            'zh' => '感谢您的等待——我们已收到您的消息，会在这里回复您。',
        ],
        // 1.7 Security reply - password / one-time code / card shared (P3-06)
        'security' => [
            'en' => "For your safety, please never share your password, one-time code (OTP) or card details in chat — not even with us. I've hidden it from this chat. Let me look into this for you.",
            'ms' => 'Demi keselamatan anda, jangan sesekali kongsi kata laluan, kod sekali guna (OTP) atau butiran kad anda dalam sembang ini — walaupun dengan kami. Saya telah sembunyikannya daripada perbualan ini. Biar saya semak perkara ini untuk anda.',
            'zh' => '为了您的安全，请勿在聊天中分享您的密码、一次性验证码（OTP）或银行卡资料——即使是对我们也不要。我已在此对话中将其隐藏。我来帮您查看一下。',
        ],
        // 1.8 Boundary line - first insult (P3-04)
        'boundary' => [
            'en' => [
                'warm' => "I really want to help, so let's keep things respectful, please. What can I help you with?",
                'calm' => "I'd like to help, so please keep our conversation respectful. What can I help you with?",
            ],
            'ms' => 'Saya mahu membantu anda, jadi mari kita kekalkan perbualan ini dengan hormat, ya. Apa yang boleh saya bantu?',
            'zh' => '我很想帮助您，所以请我们保持互相尊重。请问有什么可以帮您？',
        ],
        // 1.9 Out-of-scope reply (D-21; chosen by the model in phase 4)
        'out_of_scope' => [
            'en' => [
                'warm' => "Sorry, that's outside what I can help with here 😊 I can help with your account, balance, deposits, withdrawals and promotions. If you'd like, someone from our team can help too — just let me know.",
                'calm' => "Sorry, that's outside what I can help with here. I can help with your account, balance, deposits, withdrawals and promotions. If you'd like, someone from our team can help too — just let me know.",
            ],
            'ms' => 'Maaf, perkara itu di luar apa yang boleh saya bantu di sini. Saya boleh bantu tentang akaun, baki, deposit, pengeluaran dan promosi anda. Jika mahu, seseorang daripada pasukan kami juga boleh membantu — beritahu sahaja.',
            'zh' => '抱歉，这超出了我在这里能帮忙的范围。我可以帮您处理账户、余额、充值、提款和优惠活动相关的问题。如有需要，我们团队的成员也可以协助您——告诉我就好。',
        ],

        // 2. Shortcut answers ({amount} and {date} come from tool data)
        'balance' => [
            'en' => 'Your balance is {amount}.',
            'ms' => 'Baki anda ialah {amount}.',
            'zh' => '您的余额为{amount}。',
        ],
        'on_hold' => [
            'en' => 'Your account is on hold at the moment. Let me look into this for you.',
            'ms' => 'Akaun anda sedang ditahan buat masa ini. Biar saya semak perkara ini untuk anda.',
            'zh' => '您的账户目前处于暂停状态。我来帮您查看一下。',
        ],
        'verify_needed' => [
            'en' => 'Your account still needs to be verified before you can withdraw. You can do this in Profile → Verify account.',
            'ms' => 'Akaun anda perlu disahkan dahulu sebelum boleh membuat pengeluaran. Anda boleh lakukannya di Profil → Sahkan akaun.',
            'zh' => '您的账户需要先完成验证才能提款。您可以在“个人资料”→“验证账户”中完成。',
        ],
        'deposit_completed' => [
            'en' => 'Your last deposit was {amount} on {date}, and it is completed.',
            'ms' => 'Deposit terakhir anda ialah {amount} pada {date}, dan ia telah berjaya.',
            'zh' => '您最近一笔充值为{amount}（{date}），已完成。',
        ],
        'deposit_pending' => [
            'en' => 'Your last deposit of {amount} on {date} is still pending. It will be added to your balance once the payment is confirmed.',
            'ms' => 'Deposit terakhir anda sebanyak {amount} pada {date} masih dalam proses. Ia akan dimasukkan ke baki anda selepas bayaran disahkan.',
            'zh' => '您最近一笔充值{amount}（{date}）仍在处理中。付款确认后，金额会加入您的余额。',
        ],
        'deposit_rejected' => [
            'en' => "Your last deposit of {amount} on {date} was not successful. If you'd like, someone from our team can check it for you — just let me know.",
            'ms' => 'Deposit terakhir anda sebanyak {amount} pada {date} tidak berjaya. Jika mahu, seseorang daripada pasukan kami boleh menyemaknya untuk anda — beritahu sahaja.',
            'zh' => '您最近一笔充值{amount}（{date}）未成功。如有需要，我们团队的成员可以为您查看——告诉我就好。',
        ],
        'no_deposits' => [
            'en' => "I can't see any deposits on your account yet.",
            'ms' => 'Saya belum nampak sebarang deposit dalam akaun anda.',
            'zh' => '您的账户目前还没有充值记录。',
        ],
        'withdrawal_completed' => [
            'en' => 'Your last withdrawal of {amount} on {date} is completed.',
            'ms' => 'Pengeluaran terakhir anda sebanyak {amount} pada {date} telah berjaya.',
            'zh' => '您最近一笔提款{amount}（{date}）已完成。',
        ],
        'withdrawal_pending' => [
            'en' => 'Your last withdrawal of {amount} on {date} is still pending. You can follow its status in your transaction history.',
            'ms' => 'Pengeluaran terakhir anda sebanyak {amount} pada {date} masih dalam proses. Anda boleh ikuti statusnya dalam sejarah transaksi.',
            'zh' => '您最近一笔提款{amount}（{date}）仍在处理中。您可以在交易记录中查看状态。',
        ],
        'withdrawal_under_review' => [
            'en' => 'Your last withdrawal of {amount} on {date} is under review by our team. You can follow its status in your transaction history.',
            'ms' => 'Pengeluaran terakhir anda sebanyak {amount} pada {date} sedang disemak oleh pasukan kami. Anda boleh ikuti statusnya dalam sejarah transaksi.',
            'zh' => '您最近一笔提款{amount}（{date}）正在由我们的团队审核。您可以在交易记录中查看状态。',
        ],
        'withdrawal_rejected' => [
            'en' => "Your last withdrawal of {amount} on {date} was not successful. If you'd like, someone from our team can check it for you — just let me know.",
            'ms' => 'Pengeluaran terakhir anda sebanyak {amount} pada {date} tidak berjaya. Jika mahu, seseorang daripada pasukan kami boleh menyemaknya untuk anda — beritahu sahaja.',
            'zh' => '您最近一笔提款{amount}（{date}）未成功。如有需要，我们团队的成员可以为您查看——告诉我就好。',
        ],
        'no_withdrawals' => [
            'en' => "I can't see any withdrawals on your account yet.",
            'ms' => 'Saya belum nampak sebarang pengeluaran dalam akaun anda.',
            'zh' => '您的账户目前还没有提款记录。',
        ],
        'promotions_open' => [
            'en' => "Here's what's open right now:",
            'ms' => 'Promosi yang dibuka sekarang:',
            'zh' => '目前开放的优惠：',
        ],
        'no_promotions' => [
            'en' => 'There are no promotions open right now.',
            'ms' => 'Tiada promosi yang dibuka buat masa ini.',
            'zh' => '目前没有开放的优惠活动。',
        ],
    ];

    /** Malay month abbreviations for dates shown in Malay. */
    private const MS_MONTHS = [1 => 'Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];

    public static function get(string $key, string $language, string $style, array $vars = []): string
    {
        $entry = self::TEXTS[$key][$language] ?? throw new InvalidArgumentException("No text '{$key}' for '{$language}'.");
        $text = is_array($entry) ? ($entry[$style] ?? $entry['calm']) : $entry;

        return strtr($text, self::placeholders($vars));
    }

    /** @return list<string> every key */
    public static function keys(): array
    {
        return array_keys(self::TEXTS);
    }

    /**
     * Every variant of every text (for the content-rule test).
     *
     * @return list<array{key: string, language: string, style: string, text: string}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::TEXTS as $key => $languages) {
            foreach ($languages as $language => $entry) {
                foreach (is_array($entry) ? $entry : ['any' => $entry] as $style => $text) {
                    $out[] = ['key' => $key, 'language' => $language, 'style' => $style, 'text' => $text];
                }
            }
        }

        return $out;
    }

    /**
     * A date (already in the brand's time zone, "2026-11-30") as the player
     * reads it. Chinese keeps 2026-11-30, because a
     * written-out Chinese date contains "月", which the time-promise check
     * would (correctly, in general) flag.
     */
    public static function date(string $ymd, string $language): string
    {
        $d = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $ymd);

        return match ($language) {
            'zh' => $d->format('Y-m-d'),
            'ms' => $d->format('j').' '.self::MS_MONTHS[(int) $d->format('n')].' '.$d->format('Y'),
            default => $d->format('j M Y'),
        };
    }

    /** @return array<string, string> */
    private static function placeholders(array $vars): array
    {
        $out = [];
        foreach ($vars as $k => $v) {
            $out['{'.$k.'}'] = (string) $v;
        }

        return $out;
    }
}
