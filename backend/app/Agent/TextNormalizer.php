<?php

namespace App\Agent;

/**
 * Prepares player text for the phrase checks (gates, shortcuts):
 * lower case, full-width letters/digits/punctuation turned into normal ones,
 * invisible characters removed, spaces collapsed.
 *
 * This makes simple disguises ("ＲＥＦＵＮＤ", "re\u{200B}fund") match.
 * Honest limit: without the PHP intl extension there is no full Unicode
 * look-alike folding (e.g. Cyrillic "а" for Latin "a"); that hardening is
 * part of the phase 4 attack work.
 */
final class TextNormalizer
{
    public static function normalize(string $text): string
    {
        // Invisible characters: zero-width space/joiners, word joiner, BOM, soft hyphen.
        $text = preg_replace('/[\x{200B}-\x{200F}\x{2060}\x{FEFF}\x{00AD}]/u', '', $text) ?? $text;
        // Full-width ASCII (Ａ-Ｚ, ０-９, ！？ ...) and the ideographic space -> normal.
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        // Curly apostrophes -> straight, so "I’m" matches "i'm".
        $text = str_replace(["\u{2019}", "\u{2018}", "\u{02BC}"], "'", $text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}
