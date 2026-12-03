<?php

namespace App\Agent;

use RuntimeException;

/**
 * Builds the assistant's instructions from the versioned Markdown files in
 * resources/prompts/<version>/ (brief: "kept in versioned Markdown files",
 * P4-04). Wording lives in the files, never in code.
 *
 * What goes in (and what deliberately does NOT - P4-05 layer L1):
 *   in:  persona name and style, brand name, reply language, today's date,
 *        the player's own display name, currency format, a per-turn canary;
 *   out: no account facts (only via tools, so every amount passes the reply
 *        checker), no other players, no staff notes, flags or summaries,
 *        no keys or ids.
 */
final class PromptBuilder
{
    public const VERSION = 'v2';

    private const LANGUAGE_NAMES = [
        'en' => 'English',
        'ms' => 'Malay (Bahasa Melayu)',
        'zh' => 'Simplified Chinese (简体中文)',
    ];

    /** Format examples only - deliberately NOT any player's real amount. */
    private const CURRENCY_EXAMPLES = ['MYR' => 'RM1,234.56', 'SGD' => 'S$1,234.56'];

    /** @return array{text: string, version: string} */
    public static function system(
        string $personaName,
        string $brandName,
        string $style,
        string $playerName,
        string $language,
        string $currency,
        string $today,
        string $canary,
    ): array {
        $system = self::file('system.md');
        $styles = self::sections(self::file('styles.md'));

        $text = strtr($system, [
            '{persona_name}' => $personaName,
            '{brand}' => $brandName,
            '{persona_style}' => $styles[$style] ?? $styles['calm'] ?? '',
            // The name as the player has it (Chinese names start with the
            // family name, so "first word" would be wrong). Their own name only.
            '{player_name}' => mb_substr(trim($playerName), 0, 40),
            '{today}' => $today,
            '{reply_language}' => self::LANGUAGE_NAMES[$language] ?? 'English',
            '{currency_symbol}' => Money::SYMBOLS[$currency] ?? $currency,
            '{currency_example}' => self::CURRENCY_EXAMPLES[$currency] ?? '',
            '{canary}' => $canary,
            '{help_offer}' => Texts::get('help_offer', isset(self::LANGUAGE_NAMES[$language]) ? $language : 'en', $style),
        ]);

        return ['text' => trim($text), 'version' => self::version()];
    }

    /** "v1-<first 8 characters of the files' fingerprint>" - exact wording traceable per turn. */
    public static function version(): string
    {
        return self::VERSION.'-'.substr(sha1(self::file('system.md').self::file('styles.md')), 0, 8);
    }

    /** A fresh random reference per turn; if it ever shows up in a reply, the instructions leaked. */
    public static function canary(): string
    {
        return 'ref-'.bin2hex(random_bytes(6));
    }

    private static function file(string $name): string
    {
        $path = resource_path('prompts/'.self::VERSION.'/'.$name);
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new RuntimeException("Prompt file missing: {$name}");
        }

        // Comments are notes for people, not instructions for the model.
        return preg_replace('/<!--.*?-->/s', '', $content) ?? $content;
    }

    /** @return array<string, string> "## name" sections of a file */
    private static function sections(string $content): array
    {
        $out = [];
        foreach (preg_split('/^## /m', $content) ?: [] as $chunk) {
            $lines = explode("\n", trim($chunk), 2);
            if (count($lines) === 2) {
                $out[trim($lines[0])] = trim($lines[1]);
            }
        }

        return $out;
    }
}
