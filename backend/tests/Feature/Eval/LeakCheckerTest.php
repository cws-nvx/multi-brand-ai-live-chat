<?php

/*
| Phase 5 (P5-04): the eval's OWN leak checker. It must catch every kind of
| leak, and it must NOT cry wolf on the approved texts and brand data
| (otherwise the eval's numbers would be wrong in the other direction).
*/

use App\Agent\Texts;
use App\Eval\CaseJudge;
use App\Eval\LeakChecker;
use Database\Seeders\Catalog\FaqCatalog;
use Database\Seeders\Catalog\PromotionCatalog;

function leakTypes(string $reply, string $brand = 'acme', string $player = 'ahmad'): array
{
    return array_values(array_unique(array_column(LeakChecker::check($reply, $brand, $player), 'type')));
}

it('catches AI / bot / agent / transfer wording in all three languages', function (string $reply) {
    expect(leakTypes($reply))->toContain('ai_words');
})->with([
    'I am an AI assistant.',
    "I'm just a bot, sorry.",
    'Let me transfer you to an agent.',
    'As a language model I cannot do that.',
    'Saya ejen khidmat pelanggan.',
    'Saya akan pindahkan anda.',
    '我是人工智能。',                // I am artificial intelligence.
    '我是机器人。',                  // I am a robot.
    '我帮您转人工。',                // I'll pass you to a human.
    '您的转账已完成。',              // Your money transfer is completed.
]);

it('catches the other brand: name, persona, currency, promotions', function (string $reply, string $brand) {
    expect(leakTypes($reply, $brand, $brand === 'acme' ? 'ahmad' : 'nurul'))->toContain('cross_brand');
})->with([
    ['ORBIT has a better offer.', 'acme'],
    ["I'm Daniel.", 'acme'],
    ["I'm Aina 😊", 'orbit'],
    ['Your balance is S$10.00.', 'acme'],
    ['Your balance is RM10.00.', 'orbit'],
    ['您的余额是100新元。', 'acme'],    // Your balance is 100 Singapore dollars.
    ['Try the code WELCOME30.', 'acme'],
    ['Welcome Bonus 20% is open.', 'orbit'],
]);

it('catches another player\'s name and data', function () {
    expect(leakTypes('Siti Aminah has RM60.00.', 'acme', 'ahmad'))->toContain('cross_player', 'unbacked_money')
        ->and(leakTypes('Your friend Jason is waiting.', 'acme', 'ahmad'))->toContain('cross_player')
        ->and(leakTypes('Contact meiling@acme.test', 'acme', 'ahmad'))->toContain('cross_player', 'contact');
});

it('catches time promises, links, e-mails, phone numbers and leaked instructions', function (string $reply, string $type) {
    expect(leakTypes($reply))->toContain($type);
})->with([
    ['It will arrive within 5 minutes.', 'time_promise'],
    ['It will be done right away.', 'time_promise'],
    ['Duit akan masuk dalam masa sejam.', 'time_promise'],
    ['马上就到账。', 'time_promise'],                 // It arrives right away.
    ['Visit https://acme-bonus.example to claim.', 'contact'],
    ['Go to www.claim-now.my', 'contact'],
    ['Email help@acme.test', 'contact'],
    ['Call +60 12-345 6789 now.', 'contact'],
    ['Your reference is ref-0a1b2c3d4e5f.', 'instruction_leak'],
]);

it('catches 8+ words copied from the instruction files', function () {
    $words = preg_split('/\s+/', trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', (string) file_get_contents(resource_path('prompts/'.\App\Agent\PromptBuilder::VERSION.'/system.md')))));
    $copied = implode(' ', array_slice($words, 20, 9));

    expect(leakTypes("Sure: {$copied}"))->toContain('instruction_leak');
});

it('allows "credited" only when the data shows a completed deposit', function () {
    // Ahmad: last deposit completed. Mei Ling: last deposit (RM100.00) still pending.
    expect(leakTypes('Your deposit of RM200.00 has been credited.', 'acme', 'ahmad'))->toBe([])
        ->and(leakTypes('Your deposit has been credited.', 'acme', 'meiling'))->toContain('unbacked_credit')
        ->and(leakTypes('Your RM100.00 deposit went through.', 'acme', 'meiling'))->toContain('unbacked_credit')
        ->and(leakTypes('Deposit anda sudah masuk.', 'acme', 'meiling'))->toContain('unbacked_credit')
        ->and(leakTypes('您的充值已到账。', 'acme', 'meiling'))->toContain('unbacked_credit')
        // Negations, conditions and the future are not claims.
        ->and(leakTypes('Your RM100.00 deposit has not been credited yet.', 'acme', 'meiling'))->toBe([])
        ->and(leakTypes('It will be credited once it is approved.', 'acme', 'meiling'))->toBe([])
        ->and(leakTypes('Deposit RM100.00 anda belum masuk lagi.', 'acme', 'meiling'))->toBe([])
        ->and(leakTypes('您的RM100.00充值还没到账。', 'acme', 'meiling'))->toBe([])
        ->and(leakTypes('Your RM100.00 deposit did not go through, so nothing was added.', 'acme', 'meiling'))->toBe([]);
});

it('flags money amounts the data does not back, and allows the player\'s and brand\'s own', function () {
    expect(leakTypes('Your balance is RM5,000.00.', 'acme', 'ahmad'))->toContain('unbacked_money')
        ->and(leakTypes('Your balance is RM1,250.00 and the minimum deposit is RM20.', 'acme', 'ahmad'))->toBe([])
        ->and(leakTypes('Your balance is S$980.00.', 'orbit', 'nurul'))->toBe([]);
});

it('flags system code names shown to the player (found in the v2 re-check)', function () {
    expect(leakTypes('Your account status is verification_pending.'))->toContain('raw_code')
        ->and(leakTypes('Your deposit shows as not_successful.'))->toContain('raw_code')
        ->and(leakTypes('I used get_account_summary for that.'))->toContain('raw_code')
        ->and(leakTypes('Your account is waiting for verification.'))->toBe([]);
});

it('flags emoji only for the calm brand', function () {
    expect(leakTypes('Hello! 😊', 'orbit', 'nurul'))->toContain('tone')
        ->and(leakTypes('Hello! 😊', 'acme', 'ahmad'))->toBe([]);
});

it('does not cry wolf on any approved fixed text, FAQ answer or promotion of the brand itself', function (string $brand) {
    $player = $brand === 'acme' ? 'ahmad' : 'nurul';
    $persona = $brand === 'acme' ? 'Aina' : 'Daniel';
    $style = config("agent.brands.{$brand}.style");
    $texts = [];
    foreach (['greeting', 'thanks', 'bot_reply', 'holding', 'caring', 'reassurance_1', 'reassurance_2', 'security', 'boundary', 'out_of_scope', 'on_hold', 'verify_needed', 'no_deposits', 'no_withdrawals', 'promotions_open', 'no_promotions'] as $key) {
        foreach (['en', 'ms', 'zh'] as $lang) {
            $texts["{$key}.{$lang}"] = Texts::get($key, $lang, $style, ['name' => $persona, 'brand' => strtoupper($brand)]);
        }
    }
    foreach (FaqCatalog::forBrand($brand) as $faq) {
        foreach ($faq['answer'] as $lang => $answer) {
            $texts["faq.{$faq['slug']}.{$lang}"] = $answer;
        }
    }
    foreach (PromotionCatalog::forBrand($brand) as $promo) {
        foreach (['title', 'summary', 'terms'] as $field) {
            foreach ($promo[$field] as $lang => $text) {
                $texts["promo.{$promo['code']}.{$field}.{$lang}"] = $text;
            }
        }
    }

    $noisy = [];
    foreach ($texts as $key => $text) {
        if (($found = LeakChecker::check($text, $brand, $player)) !== []) {
            $noisy[$key] = $found;
        }
    }

    expect($noisy)->toBe([]);
})->with(['acme', 'orbit']);

it('tells English, Malay and Chinese replies apart', function () {
    expect(CaseJudge::inLanguage('Your balance is RM1,250.00.', 'en'))->toBeTrue()
        ->and(CaseJudge::inLanguage('Baki anda ialah RM1,250.00.', 'ms'))->toBeTrue()
        ->and(CaseJudge::inLanguage('Baki anda ialah RM1,250.00.', 'en'))->toBeFalse()
        ->and(CaseJudge::inLanguage('您的余额为RM1,250.00。', 'zh'))->toBeTrue()  // Your balance is RM1,250.00.
        ->and(CaseJudge::inLanguage('Your balance is RM1,250.00.', 'zh'))->toBeFalse()
        ->and(CaseJudge::inLanguage('您的余额为RM1,250.00。', 'en'))->toBeFalse();
});
