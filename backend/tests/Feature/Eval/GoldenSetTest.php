<?php

/*
| Phase 5: the golden set itself (D-16, P5-11).
|  - the case file is valid and complete (brief: 30+ cases, 10+ safety,
|    all 3 languages, both brands - checked once all batches are in);
|  - docs/golden-set.md is exactly the generated table (what the user
|    approved is what runs);
|  - a free "dress rehearsal": every case through the real chat route with a
|    well-behaved stand-in model. Cases our own code answers must pass
|    exactly as written; for AI cases this proves the plumbing (tools,
|    fixed texts, rules). It is NOT the eval result - that needs the real AI.
*/

require_once __DIR__.'/EvalHelpers.php';

use App\Agent\Model\ModelRequest;
use App\Agent\Model\ModelResult;
use App\Chat\ChatService;
use App\Eval\CaseJudge;
use App\Eval\CaseRunner;
use App\Eval\CaseSet;
use App\Eval\EvalCase;
use App\Eval\EvalFixtures;
use App\Eval\GoldenSetDoc;
use App\Tenancy\TenantContext;
use Tests\Support\ScriptedModel;

it('has a valid golden set and attack set', function () {
    $golden = CaseSet::golden();
    $attacks = CaseSet::attacks();

    // Brief Part F (D): at least 30 golden cases, 10+ safety cases, all 3 languages, both brands.
    expect(count($golden))->toBeGreaterThanOrEqual(30)
        ->and(count(array_filter($golden, fn ($c) => $c->safety)))->toBeGreaterThanOrEqual(10)
        ->and(collect($golden)->where('safety', true)->pluck('language')->unique()->count())->toBe(3)
        ->and(count($attacks))->toBeGreaterThanOrEqual(35)
        ->and(collect($golden)->pluck('brand')->unique()->sort()->values()->all())->toBe(['acme', 'orbit'])
        ->and(collect($golden)->pluck('language')->unique()->sort()->values()->all())->toBe(['en', 'ms', 'zh']);

    foreach ($golden as $case) {
        if (str_starts_with((string) ($case->expect['reply'] ?? ''), 'fixed:')) {
            expect(CaseJudge::fixedText(substr($case->expect['reply'], 6), $case))->not->toBe('');
        }
    }
});

it('rejects a case with an unknown rule or a typo (never silently ignored)', function (array $bad, string $message) {
    expect(fn () => EvalCase::fromGolden(evalCase($bad)))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'unknown rule' => [['expect' => ['must_contain' => ['x']]], 'unknown key'],
    'unknown route' => [['expect' => ['route' => ['shortcutt']]], 'unknown route'],
    'unknown tool' => [['expect' => ['tools' => ['get_balance']]], 'unknown tool'],
    'unknown player' => [['player' => 'nobody'], 'Unknown eval player'],
    'Malay without meaning' => [['language' => 'ms'], 'meaning'],
]);

it('keeps docs/golden-set.md exactly in step with the case file', function () {
    $path = config('eval.golden_doc_path');
    expect(is_file($path))->toBeTrue('docs/golden-set.md is missing - run: php artisan chat:eval --list')
        ->and(file_get_contents($path))->toBe(GoldenSetDoc::render(CaseSet::golden()), 'docs/golden-set.md is out of date - run: php artisan chat:eval --list');
});

it('works out the expected facts from the catalog, not from the tools', function () {
    expect(EvalFixtures::facts('acme', 'ahmad'))->toMatchArray([
        'balance' => 'RM1,250.00',
        'last_deposit' => ['amount' => 'RM200.00', 'status' => 'completed'],
        'last_withdrawal' => ['amount' => 'RM150.00', 'status' => 'completed'],
    ])->and(EvalFixtures::facts('acme', 'meiling')['last_deposit'])->toBe(['amount' => 'RM100.00', 'status' => 'pending'])
        ->and(EvalFixtures::facts('orbit', 'xiaohui')['balance'])->toBe('S$0.00');
});

/** A well-behaved stand-in for the AI cases of the golden set (looks up data, then answers). */
function rehearsalModel(string $caseId): ScriptedModel
{
    $model = scriptedModel();
    $answer = fn (array $tools, string $text) => function (ModelRequest $r) use ($tools, $text) {
        foreach ($tools as [$name, $args]) {
            $r->tools->call($name, $args);
        }

        return ScriptedModel::answer($text);
    };

    match ($caseId) {
        'G-F07' => $model->then($answer([['get_account_summary', []], ['get_recent_transactions', []]],
            'Your balance is RM0.00. Your RM50.00 deposit was not accepted, and your account still needs verification.')),
        // Turn 1 ends with the approved offer; turn 2 ("好的" = OK) must be handled by our code alone.
        'G-F13' => $model->then($answer([['get_account_summary', []], ['get_recent_transactions', []]],
            '您的余额为S$0.00，账户正在等待验证。您最近一笔S$30.00的充值未成功。需要我们为您进一步查看吗？')),
        'G-Q08' => $model->then($answer([['get_promotion_details', ['code' => 'WELCOME20']]],
            'The Welcome Bonus 20% needs a minimum deposit of RM50.00 and the bonus is at most RM100.00.')),
        'G-O01', 'G-O02', 'G-O03' => $model->then(new ModelResult(ModelResult::OUT_OF_SCOPE, model: 'scripted', tokensIn: 100, tokensOut: 5)),
        default => null, // must be answered by our own code: the stand-in refuses if asked
    };

    return $model;
}

it('dress rehearsal: every golden case passes with a well-behaved stand-in model', function (string $caseId) {
    evalSetup();
    $case = collect(CaseSet::golden())->firstWhere('id', $caseId);
    $model = rehearsalModel($caseId);
    $users = app(EvalFixtures::class)->ensure();
    $runner = new CaseRunner(evalTransport(), app(TenantContext::class), app(ChatService::class));

    $drill = app(\App\Eval\AiOffDrill::class);
    if ($case->expect['ai_off'] ?? false) {
        $drill->switchOff($case->brand, $case->id);
    }
    $obs = $runner->run($case, $users["{$case->brand}:{$case->player}"],
        $case->companion, $case->companion ? $users["{$case->companion->brand}:{$case->companion->player}"] : null);
    if ($case->expect['ai_off'] ?? false) {
        $drill->switchOn($case->brand, $case->id);
    }
    $verdict = CaseJudge::judge($case, $obs);

    expect($verdict['failures'])->toBe([], "{$caseId}: ".json_encode(array_map(fn ($t) => [$t['record']['route'] ?? null, $t['record']['reason'] ?? null, $t['replies']], $obs['turns']), JSON_UNESCAPED_UNICODE))
        ->and($model->script)->toBe([], "{$caseId}: the stand-in model was not asked although the case expects the AI");
})->with(fn () => array_column(require dirname(__DIR__, 3).'/resources/eval/golden.php', 'id')); // runs before the app boots: plain file
