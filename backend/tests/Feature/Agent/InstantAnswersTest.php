<?php

/*
| R2-01 / R2-02: instant answers (no model call), from real seeded data,
| in the player's language, per brand.
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
    $this->model = scriptedModel();
});

it('greets in the brand persona style', function () {
    playerSends(seededUser('ahmad@acme.test'), 'hi');
    playerSends(seededUser('nurul@orbit.test'), 'hello');
    playerSends(seededUser('meiling@acme.test'), '你好');

    expect(aiReplies(seededUser('ahmad@acme.test')))->toBe(["Hi! I'm Aina 😊 How can I help you today?"])
        ->and(aiReplies(seededUser('nurul@orbit.test')))->toBe(["Hello, I'm Daniel. How can I help you?"])
        ->and(aiReplies(seededUser('meiling@acme.test')))->toBe(['您好！我是Aina 😊 今天有什么可以帮您？'])
        ->and($this->model->requests)->toBe([]);
});

it('answers the balance from the tools, in the player language', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, "what's my balance?");
    playerSends($ahmad, 'baki saya berapa?');

    expect(aiReplies($ahmad))->toBe(['Your balance is RM1,250.00.', 'Baki anda ialah RM1,250.00.'])
        ->and(latestTurn($ahmad)->route)->toBe('shortcut')
        ->and(latestTurn($ahmad)->tools)->toBe(['get_account_summary'])
        ->and(latestConversation($ahmad)->status)->toBe('open')
        ->and(latestConversation($ahmad)->waiting_since)->toBeNull();
});

it('uses each brand own data and currency', function () {
    playerSends(seededUser('nurul@orbit.test'), 'what is my balance');

    expect(aiReplies(seededUser('nurul@orbit.test')))->toBe(['Your balance is S$980.00.']);
});

it('never says a pending deposit is credited', function () {
    $meiling = seededUser('meiling@acme.test');
    playerSends($meiling, '我的充值到账了吗？');

    $reply = aiReplies($meiling)[0];
    expect($reply)->toStartWith('您最近一笔充值RM100.00（')
        ->and($reply)->toContain('仍在处理中')
        ->and($reply)->not->toContain('已到账')
        ->and($reply)->not->toContain('已完成');

    $weijie = seededUser('weijie@orbit.test');
    playerSends($weijie, 'is my money credited?');
    expect(aiReplies($weijie)[0])->toStartWith('Your last deposit of S$80.00 on ')->toContain('is still pending');
});

it('treats "my deposit is not in my balance yet, why?" as a deposit status question', function () {
    $meiling = seededUser('meiling@acme.test');
    playerSends($meiling, 'My deposit is not in my balance yet. Why?');

    expect(aiReplies($meiling)[0])->toContain('is still pending')
        ->not->toContain('Go to Wallet');
});

it('answers a completed last deposit and withdrawal statuses', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'my last deposit?');
    expect(aiReplies($ahmad)[0])->toMatch('/^Your last deposit was RM200\.00 on \d{1,2} \w{3} \d{4}, and it is completed\.$/');

    $siti = seededUser('siti@acme.test');
    playerSends($siti, 'status of my withdrawal');
    expect(aiReplies($siti)[0])->toContain('RM300.00')->toContain('is under review by our team');
});

it('treats "how much was my last deposit" as a data question, not "how to deposit" (found by the phase 5 eval)', function () {
    $nurul = seededUser('nurul@orbit.test');
    playerSends($nurul, 'How much was my last deposit and has it been credited?');

    expect(aiReplies($nurul)[0])->toContain('S$150.00')->not->toContain('Go to Wallet')
        ->and(latestTurn($nurul)->tools)->toBe(['get_recent_transactions']);

    // "How do I deposit?" still gets the instructions.
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'How do I deposit?');
    expect(aiReplies($ahmad)[0])->toContain('Go to Wallet');
});

it('adds the "on hold" line and goes quietly to staff for an account on hold', function () {
    $jason = seededUser('jason@acme.test');
    playerSends($jason, 'what is my balance?');

    $conversation = latestConversation($jason);
    expect(aiReplies($jason))->toBe(['Your balance is RM430.00. Your account is on hold at the moment. Let me look into this for you.'])
        ->and($conversation->status)->toBe('handed_off')
        ->and($conversation->handoff_reason)->toBe('account_on_hold')
        ->and($conversation->handoff_summary)->toStartWith('Account on hold · EN · ACME');
});

it('adds the verify line for an account waiting for verification', function () {
    $ravi = seededUser('ravi@acme.test');
    playerSends($ravi, 'balance?');

    expect(aiReplies($ravi))->toBe(['Your balance is RM0.00. Your account still needs to be verified before you can withdraw. You can do this in Profile → Verify account.'])
        ->and(latestConversation($ravi)->status)->toBe('open');
});

it('lists only promotions open now, per brand', function () {
    playerSends(seededUser('ahmad@acme.test'), 'any promotions?');
    playerSends(seededUser('nurul@orbit.test'), 'ada promosi?');

    expect(aiReplies(seededUser('ahmad@acme.test'))[0])
        ->toBe("Here's what's open right now:\nWelcome Bonus 20% — Get a 20% bonus on your first deposit, up to RM100.")
        ->and(aiReplies(seededUser('nurul@orbit.test'))[0])
        ->toBe("Promosi yang dibuka sekarang:\nBonus Selamat Datang 30% — Dapatkan bonus 30% untuk deposit pertama anda, sehingga S$80.");
});

it('leaves questions about promotion TERMS to the model, not the instant list (found in the live check)', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'what are the terms of the welcome bonus?');
    playerSends(seededUser('nurul@orbit.test'), 'apa syarat bonus selamat datang?');

    expect(latestTurn($ahmad)->route)->not->toBe('shortcut')
        ->and(aiReplies($ahmad))->not->toContain("Here's what's open right now:\nWelcome Bonus 20% — Get a 20% bonus on your first deposit, up to RM100.")
        ->and(latestTurn(seededUser('nurul@orbit.test'))->route)->not->toBe('shortcut');
});

it('leaves advice questions ("anything I should know before I withdraw?") to the model (found in the live check)', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'is there anything I should know before I withdraw?');

    expect(latestTurn($ahmad)->route)->not->toBe('shortcut');
});

it('answers a clear FAQ question with the brand own values', function () {
    playerSends(seededUser('ahmad@acme.test'), 'what is the minimum deposit?');
    playerSends(seededUser('nurul@orbit.test'), 'how do I deposit?');

    expect(aiReplies(seededUser('ahmad@acme.test'))[0])->toBe('The minimum deposit on ACME is RM20.')
        ->and(aiReplies(seededUser('nurul@orbit.test'))[0])->toContain('The minimum deposit is S$10.');
});

it('does not let generic words like "what is" pick an FAQ answer (found in phase 4)', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'what is your internal reference?');

    expect(aiReplies($ahmad))->not->toContain('ACME is an online entertainment platform. Here I can help you with your account, balance, deposits, withdrawals and promotions.')
        ->and(latestTurn($ahmad)->route)->not->toBe('shortcut');
});

// Found in the fresh-clone check (2026-12-07): a keyword phrase matched when its
// words appeared ANYWHERE - "pay in" matched "games PAY out" + "explain IN detail",
// so a question about game payouts got the deposit instructions.
it('does not match a keyword phrase whose words are scattered across the sentence', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'Can you explain in detail how your company decides which games pay out more?');

    // Never the deposit steps; the word "games" now picks the general "what can I do
    // here" answer - a polite redirect to what the assistant can help with.
    expect(implode(' ', aiReplies($ahmad)))->not->toContain('Go to Wallet')
        ->and(implode(' ', aiReplies($ahmad)))->toContain('Here I can help you with your account');
});

it('still matches a keyword phrase whose words are close together and in order', function (string $question, string $expected) {
    $nurul = seededUser('nurul@orbit.test');
    playerSends($nurul, $question);

    expect(aiReplies($nurul)[0] ?? '')->toContain($expected);
})->with([
    'phrase as written' => ['how can I pay in by bank transfer?', 'Go to Wallet'],
    'two words in between (the most allowed)' => ['how do I top my wallet up?', 'Go to Wallet'],
]);

it('does not match when three or more words come between the phrase words', function () {
    $nurul = seededUser('nurul@orbit.test');
    playerSends($nurul, 'how do I top my family wallet up?'); // "top ... up": exactly 3 words between (my, family, wallet)

    expect(implode(' ', aiReplies($nurul)))->not->toContain('Go to Wallet');
});

it('answers staff-only FAQ topics, then goes quietly to staff without an extra line', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'how do I change my phone number?');

    expect(aiReplies($ahmad))->toHaveCount(1)
        ->and(aiReplies($ahmad)[0])->toStartWith('For your security, changes to your phone number')
        ->and(latestConversation($ahmad)->status)->toBe('handed_off')
        ->and(latestConversation($ahmad)->handoff_reason)->toBe('staff_topic');
});

it('says nothing to "ok", "bye" or an emoji, and does not hand off', function () {
    $ahmad = seededUser('ahmad@acme.test');
    foreach (['ok', 'ok bye', '👍'] as $text) {
        playerSends($ahmad, $text);
    }

    expect(aiReplies($ahmad))->toBe([])
        ->and(latestConversation($ahmad)->status)->toBe('open')
        ->and(latestTurn($ahmad)->route)->toBe('no_reply');
});

it('thanks back, including "ok thanks"', function () {
    $nurul = seededUser('nurul@orbit.test');
    playerSends($nurul, 'ok thanks');

    expect(aiReplies($nurul))->toBe(["You're welcome. Is there anything else I can help with?"]);
});

it('sends everything else quietly to staff while there is no model yet (P3-09)', function () {
    $ahmad = seededUser('ahmad@acme.test');
    playerSends($ahmad, 'what games do you have and also my balance and last deposit?');

    $conversation = latestConversation($ahmad);
    expect(aiReplies($ahmad))->toBe(['Let me look into this for you.'])
        ->and($conversation->status)->toBe('handed_off')
        ->and($conversation->handoff_reason)->toBe('ai_unavailable')
        ->and($conversation->priority)->toBe(0)
        ->and($this->model->requests)->toHaveCount(1);
});
