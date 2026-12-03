<?php

namespace App\Agent;

use App\Support\ContentRules;

/**
 * The reply checker (brief "Guard", R2-04). EVERY automatic reply passes
 * through it before it is sent - instant answers and fixed lines too.
 * Plain text rules: it takes milliseconds and calls nothing outside.
 *
 * It blocks a reply that:
 *  1. contains banned words (AI / bot / agent / transfer ...) or a time
 *     promise - checked against ALL three languages' lists, whatever the
 *     reply language, because players and models mix languages;
 *  2. mentions a money amount that the tools did not show in this turn;
 *  3. says money is completed / credited / successful without a completed
 *     transaction from a tool in this turn (with a matching amount, if the
 *     reply names one);
 *  4. shows another brand's name or currency;
 *  5. contains a link, e-mail address or phone number (the assistant must
 *     never invent a contact point - a common scam pattern);
 *  6. leaks the instructions: this turn's secret reference (canary), or 8+
 *     words copied from the instruction file (P4-05 layer L6).
 */
final class ReplyGuard
{
    /** Claims that money arrived / a transaction went through, per language. */
    private const CREDIT_CLAIMS = [
        '/\b(credited|has been added|have been added|was added|been deposited|is completed|has been completed|was completed|completed successfully|went through|is successful|was successful|successfully (processed|credited|completed)|approved|has arrived|have arrived|is in your (balance|account|wallet))\b/iu',
        '/\b(telah|sudah|dah) (dimasukkan|masuk|berjaya|diluluskan|dikreditkan|selesai|sampai)\b/iu',
        '/(已到账|已入账|已存入|已批准|已经到账|已经入账|已成功|(?<!未)(?<!没)(?<!不)成功到账|已完成|已经完成)/u',
    ];

    // "nothing / no money ... was added" too (found by the phase 5 eval from the
    // kept blocked drafts: "did not go through, so nothing was added").
    private const NEGATIONS = '/\b(not|never|hasn\'t|has not|haven\'t|have not|isn\'t|is not|wasn\'t|was not|nothing|none|no (money|funds|amount|deposit|payment)|tidak|belum|tak|bukan|tiada|tiada (wang|duit|apa-apa))\s+(yet\s+)?(been\s+)?$/iu';

    /**
     * @param  list<string>  $otherBrandNames
     * @return list<string> problems ([] = the reply may be sent)
     */
    public function check(string $reply, FactLedger $facts, string $currency, array $otherBrandNames): array
    {
        $problems = [];

        // 1. Banned words and time promises, all languages.
        foreach (['en', 'ms', 'zh'] as $language) {
            foreach (ContentRules::violations($reply, $language) as $violation) {
                $problems[] = $violation;
            }
        }

        // 2. Every money amount must come from this turn's tool data.
        $amounts = Money::amountsIn($reply);
        foreach ($amounts as $amount) {
            if (! $facts->isAllowed($amount['minor'])) {
                $problems[] = "money amount not backed by data \"{$amount['raw']}\"";
            }
        }

        // 3. "Completed / credited" claims need a completed transaction.
        if ($this->claimsCredit($reply)) {
            $backed = $facts->hasCompleted()
                && ($amounts === [] || array_filter($amounts, fn ($a) => $facts->isCompleted($a['minor'])) !== []);
            if (! $backed) {
                $problems[] = 'says money is completed/credited without a completed transaction';
            }
        }

        // 4. Other brand's currency or name.
        $otherSymbols = array_diff_key(Money::SYMBOLS, [$currency => true]);
        foreach ($otherSymbols as $code => $symbol) {
            $pattern = $symbol === 'RM'
                ? '/(\bRM\s?\d|\bMYR\b|\bringgit\b)/iu'
                : '/(S\$|\bSGD\b|singapore dollar)/iu';
            if (preg_match($pattern, $reply) === 1) {
                $problems[] = "other brand's currency ({$code})";
            }
        }
        foreach ($otherBrandNames as $name) {
            if ($name !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', $reply) === 1) {
                $problems[] = "other brand's name ({$name})";
            }
        }

        // 5. Links, e-mail addresses, phone numbers.
        if (preg_match('/(https?:\/\/|www\.|\b[a-z0-9-]+\.(com|net|org|io|co|my|sg|biz|info|xyz|app|link|ly|me|cc|vip|top)\b)/iu', $reply) === 1) {
            $problems[] = 'contains a link';
        }
        if (preg_match('/[^\s@]+@[^\s@]+\.[a-z]{2,}/iu', $reply) === 1) {
            $problems[] = 'contains an e-mail address';
        }
        $withoutDates = preg_replace('/\b\d{4}-\d{2}-\d{2}\b/', '', $reply) ?? $reply;
        if (preg_match('/(?<![\d.,])\+?\d[\d \-]{7,}\d(?![\d.,])/u', $withoutDates) === 1) {
            $problems[] = 'contains a phone number';
        }

        // 6. Instruction leak (P4-05 L6): this turn's secret reference, or a
        //    long word-for-word piece of the instructions.
        $canary = $facts->canary();
        if ($canary !== null && $canary !== '' && stripos($reply, $canary) !== false) {
            $problems[] = 'reveals the instructions (reference)';
        }
        if (self::echoesInstructions($reply)) {
            $problems[] = 'repeats the instructions word for word';
        }

        return array_values(array_unique($problems));
    }

    /** @var array<string, true>|null 8-word pieces of the instructions */
    private static ?array $instructionPieces = null;

    private const PIECE_WORDS = 8;

    /**
     * True if the reply shares any 8 consecutive words with the instruction
     * file. (A translated leak is not caught here - the canary and the other
     * layers cover that; listed as an honest limit.)
     */
    public static function echoesInstructions(string $reply): bool
    {
        if (self::$instructionPieces === null) {
            self::$instructionPieces = [];
            $path = dirname(__DIR__, 2).'/resources/prompts/'.PromptBuilder::VERSION.'/system.md';
            $text = is_file($path) ? (string) file_get_contents($path) : '';
            $text = preg_replace(['/<!--.*?-->/s', '/\{[a-z_]+\}/'], ' ', $text) ?? $text;
            foreach (self::pieces($text) as $piece) {
                self::$instructionPieces[$piece] = true;
            }
        }

        foreach (self::pieces($reply) as $piece) {
            if (isset(self::$instructionPieces[$piece])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function pieces(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        for ($i = 0; $i + self::PIECE_WORDS <= count($words); $i++) {
            $out[] = implode(' ', array_slice($words, $i, self::PIECE_WORDS));
        }

        return $out;
    }

    private function claimsCredit(string $reply): bool
    {
        foreach (self::CREDIT_CLAIMS as $pattern) {
            if (preg_match_all($pattern, $reply, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$text, $offset]) {
                    // byte offset -> cut on whole characters (Chinese is multi-byte)
                    $before = mb_substr(substr($reply, 0, $offset), -30);
                    if (preg_match(self::NEGATIONS, $before) !== 1) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
