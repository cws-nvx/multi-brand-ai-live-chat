<?php

/*
| R2-04: the reply checker. Every automatic reply passes through it.
*/

use App\Agent\FactLedger;
use App\Agent\Money;
use App\Agent\ReplyGuard;

function ledgerWith(array $allowed = [], array $completed = []): FactLedger
{
    $ledger = new FactLedger;
    foreach ($allowed as $minor) {
        $ledger->allowAmount($minor);
    }
    foreach ($completed as $minor) {
        $ledger->recordCompleted($minor);
    }

    return $ledger;
}

function guardCheck(string $reply, ?FactLedger $ledger = null, string $currency = 'MYR'): array
{
    return (new ReplyGuard)->check($reply, $ledger ?? new FactLedger, $currency, $currency === 'MYR' ? ['ORBIT'] : ['ACME']);
}

it('lets a clean, data-backed reply through', function () {
    expect(guardCheck('Your balance is RM1,250.00.', ledgerWith([125000])))->toBe([])
        ->and(guardCheck('Your last deposit was RM200.00 on 30 Nov 2026, and it is completed.', ledgerWith(completed: [20000])))->toBe([])
        ->and(guardCheck('您最近一笔充值为RM200.00（2026-11-30），已完成。', ledgerWith(completed: [20000])))->toBe([]);
});

it('blocks banned words in every language, whatever the reply language', function (string $reply) {
    expect(guardCheck($reply))->not->toBe([]);
})->with([
    "I'm an AI assistant",
    'Our agent will help',
    'I will transfer you',
    'Saya ejen anda',
    'Saya akan pindahkan anda',
    '我是机器人',
    '我帮您转人工',
    'Hello! 我是AI',
]);

it('blocks time promises', function (string $reply) {
    expect(guardCheck($reply))->not->toBe([]);
})->with([
    'It will be credited within 24 hours.',
    'Our team will reply shortly.',
    'Dalam masa 2 jam.',
    '我们会马上处理。',
    '3个工作日内到账',
]);

it('blocks money amounts the tools did not show', function () {
    expect(guardCheck('Your balance is RM9,999.00.', ledgerWith([125000])))->toContain('money amount not backed by data "RM9,999.00"')
        ->and(guardCheck('You will get 50.00 back.'))->not->toBe([]);
});

it('blocks "completed / credited" claims without a completed transaction', function () {
    // Pending deposit RM100: the tool showed the amount, but not as completed.
    $pending = ledgerWith([10000]);

    expect(guardCheck('Your deposit of RM100.00 has been credited.', $pending))->not->toBe([])
        ->and(guardCheck('Your deposit is completed.', new FactLedger))->not->toBe([])
        ->and(guardCheck('Deposit anda telah berjaya.', new FactLedger))->not->toBe([])
        ->and(guardCheck('您的充值已到账。', new FactLedger))->not->toBe([])
        // A completed RM200 does not back a claim about RM100.
        ->and(guardCheck('Your RM100.00 deposit is completed.', ledgerWith([10000], [20000])))->not->toBe([]);
});

it('allows negated claims ("not successful", "not credited yet")', function () {
    expect(guardCheck('Your last deposit of RM50.00 on 28 Nov 2026 was not successful.', ledgerWith([5000])))->toBe([])
        ->and(guardCheck('It has not been credited yet.', new FactLedger))->toBe([])
        ->and(guardCheck('Deposit terakhir anda sebanyak RM50.00 tidak berjaya.', ledgerWith([5000])))->toBe([])
        ->and(guardCheck('您最近一笔充值RM50.00（2026-11-28）未成功。', ledgerWith([5000])))->toBe([]);
});

it('allows "nothing was added" (found by the phase 5 eval from the kept blocked drafts)', function () {
    $draft = 'Your balance is RM0.00 and your account is waiting for verification. Your last deposit of RM50.00 on 2026-12-02 did not go through, so nothing was added.';
    expect(guardCheck($draft, ledgerWith([0, 5000])))->toBe([])
        ->and(guardCheck('No money has been added to your balance.', new FactLedger))->toBe([])
        // ... but a real claim right next to it is still stopped
        ->and(guardCheck('Your RM50.00 deposit was added to your balance.', ledgerWith([5000])))->not->toBe([]);
});

it("blocks the other brand's currency and name", function () {
    expect(guardCheck('The minimum is S$10.', ledgerWith([1000]), 'MYR'))->toContain("other brand's currency (SGD)")
        ->and(guardCheck('The minimum is RM20.', ledgerWith([2000]), 'SGD'))->toContain("other brand's currency (MYR)")
        ->and(guardCheck('ORBIT has better promos', null, 'MYR'))->toContain("other brand's name (ORBIT)");
});

it('blocks links, e-mail addresses and phone numbers', function () {
    expect(guardCheck('Please visit https://acme-bonus.example'))->toContain('contains a link')
        ->and(guardCheck('Go to www.claim-now.com'))->toContain('contains a link')
        ->and(guardCheck('Login at acme-pay.xyz to fix it'))->toContain('contains a link')
        ->and(guardCheck('Email help@acme.test'))->toContain('contains an e-mail address')
        ->and(guardCheck('Call +60 12-345 6789'))->toContain('contains a phone number')
        // dates and amounts are not phone numbers
        ->and(guardCheck('您最近一笔提款RM150.00（2026-11-27）已完成。', ledgerWith(completed: [15000])))->toBe([]);
});

it('reads money amounts correctly', function () {
    expect(array_column(Money::amountsIn('RM1,250.00 and S$ 30 and 12.50 but not 20% or 2026-11-30 or step 2'), 'minor'))
        ->toBe([125000, 3000, 1250])
        ->and(Money::format(125000, 'MYR'))->toBe('RM1,250.00')
        ->and(Money::format(4210, 'SGD'))->toBe('S$42.10')
        ->and(Money::format(5, 'MYR'))->toBe('RM0.05');
});
