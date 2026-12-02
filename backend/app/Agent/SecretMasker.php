<?php

namespace App\Agent;

/**
 * Hides passwords, one-time codes and card numbers a player types (P3-06,
 * R2-06). Runs BEFORE the message is saved, so the secret never reaches the
 * database, staff, the AI, logs or the eval. The player sees their own
 * message with the secret hidden too.
 *
 * - card number: 13-19 digits (spaces/dashes allowed) that pass the card
 *   checksum (Luhn) -> "•••• 1234" (last four kept, as card slips do);
 * - one-time code / PIN: 4-8 digits next to "OTP", "TAC", "code", "PIN",
 *   "kod", "验证码" ... -> "••••";
 * - password: the word after "password is / : / kata laluan saya / 密码是"
 *   -> "••••", unless that word just describes the password
 *   ("my password is wrong").
 */
final class SecretMasker
{
    public const MASK = '••••';

    /** Latin words need word edges ("shopping" must not count as "pin"); Chinese words do not. */
    private const CODE_WORDS = '(?<![a-z])(?:otp|tac|one[- ]?time (?:code|password|pin)|verification code|security code|kod(?: pengesahan| otp| tac| keselamatan)?|code|pin)(?![a-z])|验证码|驗證碼|动态码|動態碼';

    private const PASSWORD_WORDS = '(?<![a-z])(?:password|passwd|pwd|pass ?word|kata ?laluan|katalaluan)(?![a-z])|密码|密碼';

    /** Words that describe a password rather than being one. */
    private const NOT_A_PASSWORD = [
        'not', 'wrong', 'incorrect', 'invalid', 'expired', 'working', 'correct', 'forgotten', 'forgot', 'lost',
        'reset', 'changed', 'the', 'my', 'a', 'too', 'very', 'same', 'locked', 'blocked',
        'salah', 'tidak', 'tak', 'hilang', 'lupa', 'dah', 'sudah', 'tukar', 'betul', 'apa', 'ialah', 'adalah',
        '错误', '错了', '不对', '忘了', '丢了', '什么', '多少',
    ];

    /** @return array{text: string, kinds: list<string>} */
    public static function mask(string $text): array
    {
        $kinds = [];

        // Card numbers.
        $text = preg_replace_callback('/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/u', function (array $m) use (&$kinds) {
            $digits = preg_replace('/\D/', '', $m[0]) ?? '';
            if (strlen($digits) < 13 || strlen($digits) > 19 || ! self::luhn($digits)) {
                return $m[0];
            }
            $kinds[] = 'card';

            return self::MASK.' '.substr($digits, -4);
        }, $text) ?? $text;

        // One-time codes / PINs: "OTP 123456", "my code is 1234", "验证码是 123456".
        $text = preg_replace_callback('/(?<word>'.self::CODE_WORDS.')(?<gap>[^\d\n]{0,20}?)(?<!\d)(?<code>\d{4,8})(?!\d)/iu', function (array $m) use (&$kinds) {
            $kinds[] = 'otp';

            return $m['word'].$m['gap'].self::MASK;
        }, $text) ?? $text;
        // ... and "123456 is my OTP".
        // (Not the last four digits kept from a hidden card: "•••• 1111 and OTP ••••".)
        $text = preg_replace_callback('/(?<!\d)(?<!•\s)(?<code>\d{4,8})(?!\d)(?<gap>[^\d\n]{0,15}?)(?<word>\b(?:otp|tac)\b|验证码|驗證碼)/iu', function (array $m) use (&$kinds) {
            $kinds[] = 'otp';

            return self::MASK.$m['gap'].$m['word'];
        }, $text) ?? $text;

        // Passwords: "password is X", "password: X", "kata laluan saya X", "密码是X".
        $text = preg_replace_callback(
            '/(?<lead>(?:'.self::PASSWORD_WORDS.')(?:\s*(?:saya|aku|my))?\s*(?:(?:is|was|ialah|adalah)\s+|[=:：]\s*|(?:是|为|為)\s*)|(?<![a-z])(?:kata ?laluan|katalaluan)\s+(?:saya|aku)\s+)(?<secret>[^\s,;。，、]+)/iu',
            function (array $m) use (&$kinds) {
                $word = mb_strtolower(rtrim($m['secret'], '.!?'), 'UTF-8');
                if (mb_strlen($word) < 3 || in_array($word, self::NOT_A_PASSWORD, true) || $m['secret'] === self::MASK) {
                    return $m[0];
                }
                $kinds[] = 'password';

                return $m['lead'].self::MASK;
            },
            $text,
        ) ?? $text;

        return ['text' => $text, 'kinds' => array_values(array_unique($kinds))];
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
