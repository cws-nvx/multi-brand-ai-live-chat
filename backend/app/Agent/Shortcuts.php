<?php

namespace App\Agent;

/**
 * Instant answers without the model (brief "Shortcut", R2-01, R2-02).
 *
 * Only when the turn is ONE short, simple request with a clear match:
 * greeting, thanks, "ok/bye" (no reply), balance, last deposit, last
 * withdrawal, open promotions, or a clear FAQ hit. Two requests in one turn,
 * a "why" about my own data, a long message, or anything unclear -> null,
 * and the turn goes to the model (phase 4) or to staff (phase 3).
 */
final class Shortcuts
{
    public const GREETING = 'greeting';

    public const THANKS = 'thanks';

    public const ACK = 'ack';

    public const BALANCE = 'balance';

    public const LAST_DEPOSIT = 'last_deposit';

    public const LAST_WITHDRAWAL = 'last_withdrawal';

    public const PROMOTIONS = 'promotions';

    public const FAQ = 'faq';

    /** FAQ entries that end with "our team handles this": answer, then quietly to staff. */
    public const STAFF_FAQS = ['account-on-hold', 'change-contact-details'];

    /** FAQ entries that explain HOW to do something. */
    private const HOW_TO_FAQS = ['how-to-deposit', 'how-to-withdraw', 'verify-account', 'claim-promotion'];

    private const GREETING_WORDS = '(hi|hello|hey|hai|helo|hallo|halo|yo|good (morning|afternoon|evening)|selamat (pagi|petang|malam|tengah hari)|assalamualaikum|salam|你好|您好|哈喽|嗨|早上好|晚上好)';

    private const PERSONA_WORDS = '(aina|daniel|there|team)';

    // "How much / how many" asks for a number, not for instructions (found by
    // the phase 5 eval: "how much was my last deposit" got the how-to-deposit FAQ).
    private const HOW_TO = '/\b(how (do|can|to|should|would)|how\b(?! (much|many)\b)|cara|bagaimana|macam ?mana|camne|camana)|如何|怎么|怎样|怎麼/u';

    private const WHY = '/\b(why|kenapa|mengapa|napa)\b|为什么|为何|怎么回事/u';

    // "About MY own data". Not "I"/"me": "anything I should know before I
    // withdraw?" is advice, not a status question (found in the live check).
    private const MINE = '/\b(my|mine|last|latest|recent|status|still|yet|arrived|received|showing|credited|saya|aku|terakhir|status|masuk|sampai|dah|sudah|belum)\b|我的|最近|上一笔|到账|状态|还没/u';

    private const PATTERNS = [
        self::BALANCE => '/\b(balance|bal|baki)\b|余额|餘額|how much (money )?(do i have|is (in|left in) my (account|wallet))|berapa (duit|wang|baki) (saya|aku)|还有多少钱|我有多少钱/u',
        self::LAST_DEPOSIT => '/\b(deposits?|top ?ups?|topups?|reloads?|tambah nilai|credited|dikreditkan)\b|充值|存款|到账|入账/u',
        self::LAST_WITHDRAWAL => '/\b(withdraw\w*|wd|cash ?out|cashout|pengeluaran|keluarkan duit)\b|提款|提现|取款/u',
        self::PROMOTIONS => '/\b(promos?|promotions?|offers?|deals?|bonus(es)?|promosi|tawaran)\b|优惠|活动/u',
    ];

    /**
     * The single instant-answer intent of a turn, or null.
     */
    public static function intent(string $text, ToolBox $tools): ?string
    {
        $t = TextNormalizer::normalize($text);
        if ($t === '' || mb_strlen($t) > (int) config('agent.shortcut_max_chars')) {
            return null;
        }

        // Only a greeting (optionally "hi Aina!").
        if (preg_match('/^'.self::GREETING_WORDS.'( '.self::PERSONA_WORDS.')?[\s!.~,😊🙂👋]*$/u', $t) === 1) {
            return self::GREETING;
        }
        $ack = '(ok|okay|okey|oke|k|kk|alright|noted|got it|great|nice|cool|bye|goodbye|bye bye|see you|cya|baik|faham|好的|好|嗯|知道了|拜拜|再见|收到)';
        $thanks = '(thanks|thank you|thx|ty|tq|tqvm|terima kasih|thank u|谢谢|多谢|感谢|謝謝)( (so much|a lot|very much|banyak|ya|'.self::PERSONA_WORDS.'))*';
        $tail = '[\s!.~,😊🙂🙏👍❤️]*';
        if (preg_match('/^('.$ack.$tail.')*'.$thanks.$tail.'('.$ack.$tail.')*$/u', $t) === 1) {
            return self::THANKS;
        }
        if (preg_match('/^('.$ack.$tail.')+$/u', $t) === 1 || preg_match('/^[\p{So}\p{Sk}\p{P}\s]+$/u', $t) === 1) {
            return self::ACK;
        }

        // A greeting in front of a real question does not count.
        $t = preg_replace('/^'.self::GREETING_WORDS.'( '.self::PERSONA_WORDS.')?[\s!.,~]*/u', '', $t) ?? $t;

        $howTo = preg_match(self::HOW_TO, $t) === 1;
        $why = preg_match(self::WHY, $t) === 1;
        $mine = preg_match(self::MINE, $t) === 1;
        $promoCode = preg_match('/\b[a-z]{3,}\d{1,3}\b/u', $t) === 1;
        $claim = preg_match('/\b(claim|tuntut)\b|领取/u', $t) === 1;

        $intents = [];
        foreach (self::PATTERNS as $intent => $pattern) {
            if (preg_match($pattern, $t) === 1) {
                $intents[] = $intent;
            }
        }

        // "My deposit is not in my balance yet (why?)" is ONE question about
        // the deposit's status, not two questions - the status answer fits.
        $notYet = preg_match('/\b(not|isn\'t|hasn\'t|haven\'t|yet|belum|tak|x|still)\b|没|未|还没/u', $t) === 1;
        if (in_array(self::LAST_DEPOSIT, $intents, true) && in_array(self::BALANCE, $intents, true) && $notYet) {
            $intents = array_values(array_diff($intents, [self::BALANCE]));
        }
        if ($intents === [self::LAST_DEPOSIT] && $why && $notYet && $mine && ! $howTo) {
            return self::LAST_DEPOSIT;
        }

        // Data answers: exactly one topic, about the player's own data,
        // not "how do I..." and not "why..." (those need an explanation).
        if (count($intents) === 1 && ! $howTo && ! $why) {
            $intent = $intents[0];
            if ($intent === self::BALANCE) {
                return self::BALANCE;
            }
            if (in_array($intent, [self::LAST_DEPOSIT, self::LAST_WITHDRAWAL], true) && $mine && ! self::mentionsMinimum($t)) {
                return $intent;
            }
            // "What are the TERMS of the welcome bonus?" needs the details,
            // not the list (found in the live check) -> the model looks them up.
            $details = preg_match('/\b(terms?|details?|conditions?|rules?|requirements?|syarat|terma|peraturan)\b|条款|规则|细节|条件/u', $t) === 1;
            if ($intent === self::PROMOTIONS && ! $claim && ! $promoCode && ! $details) {
                return self::PROMOTIONS;
            }
        }

        // FAQ: a clear best match (and not about two data topics at once).
        // "How to" entries only answer "how" questions: "deposit not in my
        // balance" must not get the deposit instructions.
        $faq = count($intents) <= 1 ? self::clearFaq($t, $tools) : null;
        if ($faq !== null && (! in_array($faq['slug'], self::HOW_TO_FAQS, true) || $howTo)) {
            return self::FAQ;
        }

        return null;
    }

    /**
     * The FAQ entry that clearly answers the question, or null.
     *
     * @return array{slug: string, question: string, answer: string, score: int}|null
     */
    public static function clearFaq(string $text, ToolBox $tools): ?array
    {
        $ranked = $tools->rankFaq($text, 2);
        if ($ranked === []) {
            return null;
        }

        $best = $ranked[0];
        $second = $ranked[1]['score'] ?? 0;

        // Clear = a specific phrase matched and it is clearly ahead.
        return ($best['score'] >= 5 && $best['score'] > $second) ? $best : null;
    }

    private static function mentionsMinimum(string $t): bool
    {
        return preg_match('/\b(min|minimum|paling sikit|terendah)\b|最低|最少/u', $t) === 1;
    }
}
