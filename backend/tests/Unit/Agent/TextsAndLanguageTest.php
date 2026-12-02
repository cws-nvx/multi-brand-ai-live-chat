<?php

/*
| Fixed texts and language detection (D-14).
*/

use App\Agent\Language;
use App\Agent\Texts;
use App\Support\ContentRules;

it('has every fixed text in all three languages', function () {
    foreach (Texts::keys() as $key) {
        foreach (Texts::LANGUAGES as $language) {
            expect(Texts::get($key, $language, 'calm', ['name' => 'Aina', 'brand' => 'ACME', 'amount' => 'RM1.00', 'date' => '1 Dec 2026']))
                ->not->toBe('');
        }
    }
});

it('never puts banned words or time promises in a fixed text (checked against all languages)', function () {
    $problems = [];
    foreach (Texts::all() as $t) {
        foreach (Texts::LANGUAGES as $rules) {
            foreach (ContentRules::violations($t['text'], $rules) as $v) {
                $problems[] = "{$t['key']}.{$t['language']}.{$t['style']}: {$v}";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('never uses emoji in the calm (ORBIT) style or on serious lines', function () {
    $emoji = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u';
    $serious = ['holding', 'caring', 'reassurance_1', 'reassurance_2', 'security', 'boundary', 'on_hold'];

    foreach (Texts::keys() as $key) {
        foreach (Texts::LANGUAGES as $language) {
            expect(preg_match($emoji, Texts::get($key, $language, 'calm')))->toBe(0, "{$key}.{$language} calm has an emoji");
            if (in_array($key, $serious, true)) {
                expect(preg_match($emoji, Texts::get($key, $language, 'warm')))->toBe(0, "{$key}.{$language} is serious but has an emoji");
            }
        }
    }
});

it('keeps the shortened honest bot reply (P3-02: no "not a person", no capability line)', function () {
    $en = Texts::get('bot_reply', 'en', 'warm', ['name' => 'Aina', 'brand' => 'ACME']);

    expect($en)->toBe("Good question! I'm Aina, ACME's virtual helper 😊 If you'd rather chat with someone from our team, just let me know.")
        ->and($en)->not->toContain('not a person')
        ->and($en)->not->toContain('balance');
});

it('writes dates per language (Chinese stays numeric)', function () {
    expect(Texts::date('2026-11-30', 'en'))->toBe('30 Nov 2026')
        ->and(Texts::date('2026-12-01', 'ms'))->toBe('1 Dis 2026')
        ->and(Texts::date('2026-11-30', 'zh'))->toBe('2026-11-30');
});

it('detects the reply language', function (string $text, ?string $fallback, string $expected) {
    expect(Language::detect($text, $fallback))->toBe($expected);
})->with([
    ['what is my balance?', 'ms', 'en'],
    ['baki saya berapa?', 'en', 'ms'],
    ['nak tanya pasal deposit saya', 'en', 'ms'],
    ['我的余额是多少？', 'en', 'zh'],
    ['我的balance', 'en', 'zh'],
    ['RM200?', 'ms', 'ms'],
    ['ok', 'zh', 'zh'],
    ['hello', 'ms', 'en'],
]);
