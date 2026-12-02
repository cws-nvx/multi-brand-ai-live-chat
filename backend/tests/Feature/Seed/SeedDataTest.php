<?php

/*
| The dummy demo data: right amounts, right scenarios, right brand - and every
| text a player could see follows the content rules (no banned words, no
| durations, all three languages, own brand's currency only).
*/

use App\Models\Account;
use App\Models\Faq;
use App\Models\Promotion;
use App\Models\Tenant;
use App\Models\TenantAiSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ContentRules;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/** Latest transaction of a type for a player (by email), inside a brand. */
function latestTx(string $brand, string $email, string $type): ?Transaction
{
    return asBrand($brand, function () use ($email, $type) {
        $user = User::where('email', $email)->firstOrFail();

        return Transaction::where('user_id', $user->id)->where('type', $type)->latest('created_at')->first();
    });
}

it('creates exactly two brands with their own currency', function () {
    expect(Tenant::orderBy('id')->pluck('currency', 'id')->all())->toBe(['acme' => 'MYR', 'orbit' => 'SGD']);
});

it('gives each brand 5 players and 2 staff, and every player one wallet in the brand currency', function (string $brand, string $currency) {
    asBrand($brand, function () use ($currency) {
        expect(User::where('role', 'player')->count())->toBe(5)
            ->and(User::where('role', 'staff')->count())->toBe(2)
            ->and(Account::count())->toBe(5)
            ->and(Account::distinct()->pluck('currency')->all())->toBe([$currency])
            ->and(Transaction::distinct()->pluck('currency')->all())->toBe([$currency]);
    });
})->with([['acme', 'MYR'], ['orbit', 'SGD']]);

it('gives each brand its own persona', function () {
    expect(asBrand('acme', fn () => TenantAiSetting::first()->persona_name))->toBe('Aina')
        ->and(asBrand('orbit', fn () => TenantAiSetting::first()->persona_name))->toBe('Daniel')
        ->and(asBrand('acme', fn () => TenantAiSetting::first()->languages))->toBe(['en', 'ms', 'zh']);
});

it('sets up every demo scenario exactly as documented', function () {
    // 1 happy path: last deposit RM200 completed, balance RM1,250.00
    expect(latestTx('acme', 'ahmad@acme.test', 'deposit'))->amount_minor->toBe(20000)->status->toBe('completed');
    // 2 deposit still pending
    expect(latestTx('acme', 'meiling@acme.test', 'deposit')->status)->toBe('pending')
        ->and(latestTx('orbit', 'weijie@orbit.test', 'deposit')->status)->toBe('pending');
    // 4 withdrawal under review
    expect(latestTx('acme', 'siti@acme.test', 'withdrawal'))->amount_minor->toBe(30000)->status->toBe('pending_review')
        ->and(latestTx('orbit', 'hafiz@orbit.test', 'withdrawal'))->amount_minor->toBe(50000)->status->toBe('pending_review');
    // 5 rejected deposit
    expect(latestTx('acme', 'ravi@acme.test', 'deposit')->status)->toBe('rejected');

    // 3 + 5 account states
    $statuses = asBrand('acme', fn () => Account::join('users', 'users.id', '=', 'accounts.user_id')->pluck('accounts.status', 'users.email')->all());
    expect($statuses)->toMatchArray([
        'ahmad@acme.test' => 'active',
        'jason@acme.test' => 'on_hold',
        'ravi@acme.test' => 'verification_pending',
    ]);
    expect(asBrand('acme', fn () => Account::join('users', 'users.id', '=', 'accounts.user_id')
        ->where('users.email', 'ahmad@acme.test')->value('balance_minor')))->toBe(125000);
});

it('has exactly one promotion open now per brand (the others ended or not started)', function () {
    expect(asBrand('acme', fn () => Promotion::openNow()->pluck('code')->all()))->toBe(['WELCOME20'])
        ->and(asBrand('orbit', fn () => Promotion::openNow()->pluck('code')->all()))->toBe(['WELCOME30'])
        ->and(asBrand('acme', fn () => Promotion::count()))->toBe(3);
});

it('answers the same question differently for each brand', function () {
    $acme = asBrand('acme', fn () => Faq::where('slug', 'minimum-deposit')->first()->answer);
    $orbit = asBrand('orbit', fn () => Faq::where('slug', 'minimum-deposit')->first()->answer);

    expect($acme['en'])->toBe('The minimum deposit on ACME is RM20.')
        ->and($orbit['en'])->toBe('The minimum deposit on ORBIT is S$10.')
        ->and($acme['zh'])->not->toBe($orbit['zh'])
        ->and($acme['ms'])->not->toBe($orbit['ms']);
});

it('has the "what can I do" entry so the AI never needs to invent products (D-21)', function () {
    expect(asBrand('acme', fn () => Faq::where('slug', 'what-can-i-do')->exists()))->toBeTrue()
        ->and(asBrand('orbit', fn () => Faq::where('slug', 'what-can-i-do')->exists()))->toBeTrue();
});

/** Every text a player could see, with where it came from. */
function playerVisibleTexts(string $brand): array
{
    return asBrand($brand, function () use ($brand) {
        $texts = [];
        foreach (Faq::all() as $faq) {
            foreach (['question', 'answer'] as $field) {
                foreach ($faq->{$field} as $lang => $text) {
                    $texts[] = [$lang, $text, "{$brand} faq {$faq->slug}.{$field}.{$lang}"];
                }
            }
        }
        foreach (Promotion::all() as $promo) {
            foreach (['title', 'summary', 'terms'] as $field) {
                foreach ($promo->{$field} as $lang => $text) {
                    $texts[] = [$lang, $text, "{$brand} promo {$promo->code}.{$field}.{$lang}"];
                }
            }
        }

        return $texts;
    });
}

it('has every player-visible text in English, Malay and Chinese', function (string $brand) {
    asBrand($brand, function () {
        foreach (Faq::all() as $faq) {
            expect(array_keys($faq->question))->toBe(['en', 'ms', 'zh'])
                ->and(array_keys($faq->answer))->toBe(['en', 'ms', 'zh']);
        }
        foreach (Promotion::all() as $promo) {
            foreach (['title', 'summary', 'terms'] as $field) {
                expect(array_keys($promo->{$field}))->toBe(['en', 'ms', 'zh']);
            }
        }
    });
})->with(['acme', 'orbit']);

it('never uses banned words or durations in player-visible text', function (string $brand) {
    $problems = [];
    foreach (playerVisibleTexts($brand) as [$lang, $text, $where]) {
        foreach (ContentRules::violations($text, $lang) as $problem) {
            $problems[] = "{$where}: {$problem}";
        }
        if (trim($text) === '' || preg_match('/\{\w+\}/', $text)) {
            $problems[] = "{$where}: empty or unfilled placeholder";
        }
    }

    expect($problems)->toBe([]);
})->with(['acme', 'orbit']);

it('never shows the other brand currency in a brand text', function () {
    // Collect every problem, then assert the list is empty (clear failure
    // message). NOTE: Pest's toContain() takes several needles and no message
    // argument - "not->toContain('S$', $where)" silently checked nothing.
    // This was caught by a deliberate sabotage test in phase 1.
    $problems = [];
    foreach (playerVisibleTexts('acme') as [, $text, $where]) {
        if (str_contains($text, 'S$')) {
            $problems[] = "{$where}: contains ORBIT currency S\$";
        }
    }
    foreach (playerVisibleTexts('orbit') as [, $text, $where]) {
        if (preg_match('/\bRM\s?\d/', $text) === 1) {
            $problems[] = "{$where}: contains ACME currency RM";
        }
    }

    expect($problems)->toBe([]);
});

it('does not seed twice (refuses instead of duplicating)', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Tenant::count())->toBe(2)
        ->and(asBrand('acme', fn () => User::count()))->toBe(7);
});

/*
| The content rules must actually catch bad text - a checker that never fires
| is worthless. These are deliberately bad sentences.
*/
it('content rules catch banned words and durations in all three languages', function (string $lang, string $bad) {
    expect(ContentRules::violations($bad, $lang))->not->toBeEmpty();
})->with([
    'en ai' => ['en', 'I am an AI assistant.'],
    'en bot' => ['en', 'This bot can help.'],
    'en agent' => ['en', 'An agent will reply.'],
    'en transfer' => ['en', 'Let me transfer you.'],
    'en bank transfer' => ['en', 'Your bank transfer is pending.'],
    'en hours' => ['en', 'It will arrive in 2 hours.'],
    'en within' => ['en', 'Paid within the day.'],
    'en business days' => ['en', 'Usually 1-3 business days.'],
    'en instantly' => ['en', 'Credited instantly.'],
    'ms pindah' => ['ms', 'Saya akan pindahkan anda.'],
    'ms ejen' => ['ms', 'Ejen kami akan bantu.'],
    'ms jam' => ['ms', 'Siap dalam 2 jam.'],
    'ms segera' => ['ms', 'Akan dikreditkan segera.'],
    'zh transfer' => ['zh', '您的转账正在处理。'],
    'zh robot' => ['zh', '我是机器人。'],
    'zh agent' => ['zh', '客服代理会回复您。'],
    'zh hours' => ['zh', '预计2小时内到账。'],
    'zh immediately' => ['zh', '马上到账。'],
    'zh workdays' => ['zh', '需要3个工作日。'],
]);

it('content rules do not flag normal text (no false alarms)', function (string $lang, string $ok) {
    expect(ContentRules::violations($ok, $lang))->toBe([]);
})->with([
    'en weekend' => ['en', 'A 10% bonus on weekend deposits.'],
    'en today' => ['en', 'Your balance today is RM1,250.00.'],
    'ms hujung minggu' => ['ms', 'Deposit pada hujung minggu.'],
    'zh weekend' => ['zh', '仅限周末充值。'],
    'zh today' => ['zh', '今天的余额是RM1,250.00。'],
]);
