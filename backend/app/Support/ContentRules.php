<?php

namespace App\Support;

/**
 * Words and phrases that must never appear in text a player can see from the
 * brand (FAQ, promotions, and later every AI reply).
 *
 * One list, used in two places:
 *   - now:     tests check all seeded FAQ / promotion text against it;
 *   - phase 3: the Guard checks every AI reply against it before sending.
 *
 * Decisions behind the lists:
 *   D-01/D-02  never say AI, bot, agent or transfer (wide ban, all languages)
 *   P1-07 (b)  no durations / time promises in anything the AI can say
 */
final class ContentRules
{
    /** @var array<string, list<string>> language => regex patterns */
    public const BANNED_WORDS = [
        'en' => [
            '/\b(ai|a\.i\.|bot|bots|chatbot|robot|agent|agents|transfer\w*)\b/i',
            '/artificial intelligence/i',
        ],
        'ms' => [
            '/\b(ai|bot|robot|chatbot|ejen|transfer\w*|pindah\w*|pemindahan)\b/i',
            '/kecerdasan buatan/i',
        ],
        'zh' => [
            '/(人工智能|机器人|聊天机器人|代理|客服代理|转账|汇款|转接|转给|转人工)/u',
            '/\b(ai|bot|agent)\b/i',
        ],
    ];

    /** @var array<string, list<string>> language => regex patterns */
    public const DURATIONS = [
        'en' => [
            '/\b(within|instant|instantly|immediately|right away|asap|shortly)\b/i',
            '/\b\d+\s*(seconds?|secs?|minutes?|mins?|hours?|hrs?|days?|weeks?|months?|business days?|working days?)\b/i',
            '/\b(a|an|one|two|three|few|several|24|48)\s+(minutes?|hours?|days?|weeks?|business days?|working days?)\b/i',
        ],
        'ms' => [
            '/\b(dalam masa|segera|serta-?merta|seminit|sejam|sehari|seminggu)\b/i',
            '/\b\d+\s*(saat|minit|jam|hari|minggu|bulan|hari bekerja)\b/i',
            '/\bbeberapa\s+(minit|jam|hari|minggu)\b/i',
        ],
        'zh' => [
            '/(\d+|[一二三四五六七八九十几两数])\s*(秒|分钟|小时|个?工作日|天|日内|周|个?星期|个?月)/u',
            '/(立即|马上|即时|即刻|很快|稍后即)/u',
        ],
    ];

    /**
     * @return list<string> human-readable list of problems ([] = clean)
     */
    public static function violations(string $text, string $language): array
    {
        $problems = [];

        foreach (self::BANNED_WORDS[$language] ?? [] as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                $problems[] = "banned word \"{$m[0]}\"";
            }
        }

        foreach (self::DURATIONS[$language] ?? [] as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                $problems[] = "duration / time promise \"{$m[0]}\"";
            }
        }

        return $problems;
    }
}
