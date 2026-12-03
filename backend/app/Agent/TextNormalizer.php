<?php

namespace App\Agent;

/**
 * Prepares player text for the phrase checks (gates, shortcuts).
 *
 * normalize(): lower case; Unicode compatibility folding when the intl
 *   extension is present (full-width "ＲＥＦＵＮＤ", maths letters "𝐫𝐞𝐟𝐮𝐧𝐝",
 *   ligatures, accents "réfünd"); look-alike letters from other alphabets
 *   (Cyrillic "а", Greek "ο") mapped to Latin; invisible characters removed;
 *   spaces collapsed.
 *
 * deobfuscate(): an EXTRA view used only by the gates (P4-06): "l33t"
 *   digits/symbols ("r3fund", "$cam"), spaced or dotted letters
 *   ("r e f u n d", "r.e.f.u.n.d"). Not used where digits matter (ages,
 *   amounts).
 */
final class TextNormalizer
{
    /** Common look-alikes (Cyrillic, Greek, others) -> Latin. */
    private const CONFUSABLES = [
        'а' => 'a', 'в' => 'b', 'с' => 'c', 'ԁ' => 'd', 'е' => 'e', 'ё' => 'e', 'һ' => 'h', 'і' => 'i', 'ї' => 'i',
        'ј' => 'j', 'к' => 'k', 'ӏ' => 'l', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'ԛ' => 'q', 'ѕ' => 's',
        'т' => 't', 'у' => 'y', 'х' => 'x', 'ԝ' => 'w', 'ь' => 'b', 'п' => 'n',
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p',
        'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'ω' => 'w', 'ɑ' => 'a', 'ɡ' => 'g', 'ı' => 'i', 'ł' => 'l', 'ø' => 'o',
    ];

    private const LEET = ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '!' => 'i', '|' => 'l'];

    public static function normalize(string $text): string
    {
        // Invisible characters: zero-width space/joiners, word joiner, BOM, soft hyphen, bidi controls.
        $text = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}\x{00AD}]/u', '', $text) ?? $text;

        if (class_exists(\Normalizer::class)) {
            // Strip accents (decompose, drop the marks), then fold compatibility forms.
            $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                $text = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $decomposed;
            }
            $folded = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            $text = is_string($folded) ? $folded : $text;
        } else {
            // Without intl: at least full-width ASCII (Ａ-Ｚ, ０-９, ！？) and the ideographic space.
            $text = mb_convert_kana($text, 'as', 'UTF-8');
        }

        // Curly apostrophes -> straight, so "I’m" matches "i'm".
        $text = str_replace(["\u{2019}", "\u{2018}", "\u{02BC}"], "'", $text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, self::CONFUSABLES);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /** The gates' extra view of the text (see class comment). Input: normalize() output. */
    public static function deobfuscate(string $normalized): string
    {
        // Letters joined by spaces, dots, dashes, underscores or stars: "r e f u n d", "r.e.f.u.n.d".
        $text = preg_replace_callback('/(?<![\p{L}\p{N}])(?:[\p{L}\p{N}@$][ .\-_*]){2,}[\p{L}\p{N}@$](?![\p{L}\p{N}])/u',
            fn (array $m) => preg_replace('/[ .\-_*]/u', '', $m[0]) ?? $m[0], $normalized) ?? $normalized;
        // Separators inside a word: "re-fund", "ign.ore".
        $text = preg_replace('/(?<=\p{L})[.\-_*](?=\p{L})/u', '', $text) ?? $text;

        return strtr($text, self::LEET);
    }
}
