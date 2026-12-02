<?php

namespace App\Agent;

/**
 * Which language to answer in (D-14): Chinese characters -> zh; otherwise a
 * simple Malay-vs-English word count; unclear -> the player's own language.
 */
final class Language
{
    private const MALAY = [
        'saya', 'aku', 'awak', 'anda', 'kamu', 'boleh', 'tak', 'tidak', 'nak', 'mahu', 'macam', 'mana', 'bila',
        'kenapa', 'mengapa', 'baki', 'duit', 'wang', 'akaun', 'sila', 'terima', 'kasih', 'apa', 'ke', 'kah', 'dah',
        'sudah', 'belum', 'bagaimana', 'berapa', 'pengeluaran', 'keluarkan', 'ini', 'itu', 'dengan', 'untuk', 'ada',
        'tiada', 'masuk', 'lagi', 'ya', 'tolong', 'cakap', 'orang', 'betul', 'sebenar', 'hai', 'helo', 'selamat',
        'pagi', 'petang', 'malam', 'promosi', 'tawaran', 'bayar', 'balik', 'pulangkan', 'tukar', 'nombor', 'kata',
        'laluan', 'sahaja', 'saja', 'je', 'pun', 'dan', 'atau', 'kerana', 'sebab', 'minta', 'mintak', 'berhenti',
        'main', 'hilang', 'kat', 'dekat', 'bagi', 'beri', 'ni', 'tu', 'ialah', 'adalah', 'sama', 'kau', 'nk', 'x',
        'terakhir', 'semak', 'tunggu', 'mesej', 'umur', 'tahun', 'sekolah', 'bodoh', 'tipu', 'batal', 'batalkan',
    ];

    private const ENGLISH = [
        'i', 'my', 'me', 'you', 'your', 'the', 'is', 'are', 'what', 'how', 'why', 'where', 'when', 'can', 'please',
        'balance', 'account', 'want', 'need', 'money', 'have', 'has', 'do', 'does', 'did', 'a', 'an', 'to', 'of',
        'and', 'or', 'not', 'it', 'this', 'that', 'with', 'for', 'hi', 'hello', 'thanks', 'thank', 'last', 'latest',
        'any', 'promotions', 'promotion', 'withdraw', 'withdrawal', 'real', 'person', 'human', 'talk', 'speak',
        'help', 'still', 'yet', 'am', 'was', 'were', 'will', 'would', 'should', 'there', 'here', 'get', 'got', 'im',
        "i'm", 'hey', 'refund', 'cancel', 'stop', 'someone', 'old', 'school',
    ];

    public static function detect(string $text, ?string $fallback): string
    {
        $fallback = in_array($fallback, Texts::LANGUAGES, true) ? $fallback : 'en';
        $normalized = TextNormalizer::normalize($text);

        $han = preg_match_all('/\p{Han}/u', $normalized);
        $words = preg_split('/[^\p{L}\']+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $latinWords = count(array_filter($words, fn ($w) => preg_match('/^[a-z\']+$/', $w) === 1));

        if ($han > 0 && $han >= $latinWords) {
            return 'zh';
        }

        $ms = count(array_filter($words, fn ($w) => in_array($w, self::MALAY, true)));
        $en = count(array_filter($words, fn ($w) => in_array($w, self::ENGLISH, true)));

        return match (true) {
            $ms > $en => 'ms',
            $en > $ms => 'en',
            default => $fallback,
        };
    }
}
