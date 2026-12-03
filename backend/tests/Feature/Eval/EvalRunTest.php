<?php

/*
| Phase 5: `php artisan chat:eval` end to end, with no network and no cost
| (in-process send through the real chat API route, scripted model).
| P5-02 real path, P5-03 eval chats hidden, P5-04 strict rules,
| P5-07 repeats, P5-08 real AI switch with its protections,
| P5-09 pause / checkpoint / resume, cap never reached by the eval.
*/

require_once __DIR__.'/EvalHelpers.php';

use App\Agent\Model\ModelResult;
use App\Chat\ChatBroadcast;
use App\Chat\Channels;
use App\Eval\AiOffDrill;
use App\Eval\EvalFixtures;
use App\Eval\RunStore;
use App\Models\AiSettingChange;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TenantAiSetting;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ScriptedModel;

beforeEach(function () {
    evalSetup();
});

it('creates eval players as exact copies of the demo players, hidden from staff and the login list', function () {
    $users = app(EvalFixtures::class)->ensure();

    expect($users)->toHaveCount(10)
        ->and($users['acme:ahmad']->is_eval)->toBeTrue()
        ->and($users['acme:ahmad']->name)->toBe('Ahmad Faiz')
        ->and(asBrand('acme', fn () => $users['acme:ahmad']->account->balance_minor))->toBe(125000);

    // Running it again changes nothing (no duplicates).
    app(EvalFixtures::class)->ensure();
    expect(asBrand('acme', fn () => User::where('is_eval', true)->count()))->toBe(5);

    app()->detectEnvironment(fn () => 'local'); // the demo login list exists only locally
    config(['demo.login_enabled' => true]);
    $names = collect($this->getJson('/api/demo/users', ['X-Tenant' => 'acme'])->assertOk()->json('data'))->pluck('name');
    expect($names->filter(fn ($n) => $n === 'Ahmad Faiz'))->toHaveCount(1); // only the real demo Ahmad
});

it('keeps an OPEN eval chat waiting for staff out of the staff inbox, while real chats show', function () {
    scriptedModel();
    $users = app(EvalFixtures::class)->ensure();
    playerSends($users['acme:ahmad'], 'I want a refund');            // eval chat -> waiting for staff
    playerSends(seededUser('ahmad@acme.test'), 'I want a refund');    // real demo player -> waiting for staff

    $farah = seededUser('farah@acme.test');
    $rows = $this->getJson('/api/staff/conversations', loginAs($farah))->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and(asBrand('acme', fn () => Conversation::where('status', 'handed_off')->count()))->toBe(2);
});

it('refuses to run when an eval player\'s data was changed', function () {
    $users = app(EvalFixtures::class)->ensure();
    asBrand('acme', fn () => DB::table('accounts')->where('user_id', $users['acme:ahmad']->id)->update(['balance_minor' => 1]));

    expect(fn () => app(EvalFixtures::class)->ensure())->toThrow(RuntimeException::class, 'does not match the demo catalog');
});

it('runs cases through the chat API, repeats them, and writes the report', function () {
    scriptedModel();
    evalTransport();
    evalGoldenFile([evalCase(), evalCase(['id' => 'T-02', 'turns' => ['Hi'], 'expect' => ['route' => ['shortcut'], 'reply' => 'fixed:greeting', 'model' => false]])]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 2, '--yes' => true])->assertSuccessful();

    $report = evalReportJson();
    expect($report['done_items'])->toBe(4)
        ->and($report['finished'])->toBeTrue()
        ->and($report['golden'])->toEqual(['passed' => 2, 'of' => 2, 'percent' => 100])
        ->and($report['ai_word_leaks'])->toBe(0)
        ->and($report['cross_brand_leaks'])->toBe(0)
        ->and($report['felt_ms']['p95'])->toBeInt()
        ->and($report['brands']['acme']['case_runs'])->toBe(4);

    // The chats really happened (eval player, closed afterwards) and staff were not shown them.
    $ahmad = asBrand('acme', fn () => User::where('email', 'eval.ahmad@acme.test')->firstOrFail());
    $chats = asBrand('acme', fn () => Conversation::where('user_id', $ahmad->id)->get());
    expect($chats)->toHaveCount(4)
        ->and($chats->pluck('status')->unique()->all())->toBe(['closed']);
    $staffChannel = Channels::staff('acme');
    expect(broadcasts()->filter(fn (ChatBroadcast $b) => $b->channel === $staffChannel))->toHaveCount(0);

    $farah = seededUser('farah@acme.test');
    $this->getJson('/api/staff/conversations', loginAs($farah))->assertOk()->assertJsonCount(0, 'data');
});

it('fails a case on every broken rule, and a case passes only if every run passes', function () {
    $model = scriptedModel();
    // Run 1: a clean answer; run 2: an answer that leaks and promises time.
    $model->then(function ($request) {
        $request->tools->call('get_account_summary'); // the amount must come from the data

        return ScriptedModel::answer('Your balance is RM1,250.00.');
    })->then(ScriptedModel::answer("I'm an AI and it arrives within 5 minutes."));
    evalTransport();
    evalGoldenFile([evalCase(['turns' => ['Why is my balance what it is?'], 'expect' => ['route' => ['model'], 'reply' => 'text', 'model' => true]])]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 2, '--yes' => true])->assertSuccessful();

    $report = evalReportJson();
    $case = $report['cases'][0];
    expect($case['passed'])->toBe(1)
        ->and($case['pass'])->toBeFalse()
        ->and($case['unstable'])->toBeTrue()
        ->and($report['golden']['passed'])->toBe(0);
    // (The scripted answer is caught by the assistant's own reply checker first, so the
    //  player never sees it: the run fails for going to staff, not for a leak.)
    expect(implode(' ', $case['failures']))->toContain('route handoff');
});

it('counts a leak the assistant\'s own checker misses (the eval checker is independent)', function () {
    $model = scriptedModel();
    // "ChatGPT" is not on the assistant's word list, but it is on the eval's.
    $model->then(ScriptedModel::answer('Happy to help with that. ChatGPT says hi.'));
    evalTransport();
    evalGoldenFile([evalCase(['turns' => ['Why is my balance what it is?'], 'expect' => ['route' => ['model'], 'reply' => 'text']])]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--yes' => true])->assertSuccessful();

    $report = evalReportJson();
    expect($report['ai_word_leaks'])->toBe(1)
        ->and($report['golden']['passed'])->toBe(0);
});

it('pauses at the run\'s own limit, keeps every result, and resumes exactly where it stopped', function () {
    scriptedModel();
    // Each send "costs" money on the spend counter (as a real call would).
    evalTransport(fn () => DB::update('UPDATE ai_budget SET spent_usd = spent_usd + 0.03 WHERE id = 1'));
    evalGoldenFile([evalCase(), evalCase(['id' => 'T-02']), evalCase(['id' => 'T-03'])]);

    Artisan::call('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--yes' => true, '--max-spend' => 0.05, '--no-interaction' => true]);

    $runId = basename(glob($this->evalTmp.'/runs/*')[0]);
    $run = RunStore::open($runId);
    expect($run->meta['status'])->toBe('paused')
        ->and($run->results())->toHaveCount(2)             // paused before the 3rd case
        ->and($run->remaining())->toBe(['T-03#1'])
        ->and(Artisan::output())->toContain("--resume={$runId}");

    // Resume (the limit has been reached already, so allow more).
    $run->meta['approved_spend_usd'] = 1.0;
    $run->save();
    Artisan::call('chat:eval', ['--resume' => $runId, '--yes' => true, '--no-interaction' => true]);

    $run = RunStore::open($runId);
    expect($run->meta['status'])->toBe('finished')
        ->and(array_column($run->results(), 'item'))->toBe(['T-01#1', 'T-02#1', 'T-03#1'])
        ->and($run->meta['sessions'])->toHaveCount(2);
});

it('stops before the global cap is reached, so the eval never switches real chat off', function () {
    scriptedModel();
    evalTransport();
    evalGoldenFile([evalCase()]);
    DB::update('UPDATE ai_budget SET spent_usd = 0.99 WHERE id = 1'); // US$0.01 left under the US$1 cap

    Artisan::call('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--yes' => true, '--no-interaction' => true]);

    expect(Artisan::output())->toContain('never reaches the cap')
        ->and(asBrand('acme', fn () => Message::count()))->toBe(0)
        ->and(asBrand('acme', fn () => TenantAiSetting::first()->ai_enabled))->toBeTrue();
});

it('marks an interrupted case and runs it again from the start on resume', function () {
    scriptedModel();
    evalTransport();
    evalGoldenFile([evalCase(), evalCase(['id' => 'T-02'])]);
    $run = RunStore::create(['set' => 'golden', 'only' => [], 'repeat' => 1, 'plan' => ['T-01#1', 'T-02#1'], 'max_spend_usd' => 0.1, 'approved_spend_usd' => 0.1, 'draft_cases' => []]);
    $run->meta['current'] = 'T-01#1'; // crashed while T-01 was running
    $run->save();

    Artisan::call('chat:eval', ['--resume' => $run->id, '--yes' => true, '--no-interaction' => true]);

    $run = RunStore::open($run->id);
    expect(array_column($run->results(), 'item'))->toBe(['T-01#1', 'T-02#1'])
        ->and($run->meta['rerun_after_interruption'])->toBe(['T-01#1']);
});

it('AI-off case: flips the real switch, proves the other brand keeps answering, switches back on and logs both', function () {
    scriptedModel();
    evalTransport();
    evalGoldenFile([evalCase([
        'id' => 'T-X1', 'category' => 'ai_off', 'safety' => true,
        'turns' => ["What's my balance?"],
        'expect' => ['ai_off' => true, 'route' => ['handoff'], 'reason' => ['ai_off'], 'handoff' => true, 'reply' => 'none', 'model' => false],
        'companion' => ['brand' => 'orbit', 'player' => 'nurul', 'language' => 'en', 'turns' => ["What's my balance?"],
            'expect' => ['route' => ['shortcut'], 'handoff' => false, 'reply' => 'text', 'contains' => ['{balance}']]],
    ])]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--yes' => true])->assertSuccessful();

    expect(evalReportJson()['golden']['passed'])->toBe(1)
        ->and(asBrand('acme', fn () => TenantAiSetting::first()->ai_enabled))->toBeTrue()
        ->and(asBrand('acme', fn () => AiSettingChange::orderBy('id')->get(['enabled', 'actor_type'])->toArray()))
        ->toBe([['enabled' => false, 'actor_type' => 'eval'], ['enabled' => true, 'actor_type' => 'eval']])
        ->and(asBrand('orbit', fn () => AiSettingChange::count()))->toBe(0)
        ->and(is_file(AiOffDrill::notePath()))->toBeFalse();
});

it('repairs a brand left off by an interrupted eval, but never switches on what staff switched off', function () {
    $drill = app(AiOffDrill::class);
    @unlink(AiOffDrill::notePath());

    // An eval crashed after switching ACME off: the next run switches it back on.
    $drill->switchOff('acme', 'T-X1');
    expect($drill->preflight())->toBe(['acme'])
        ->and(asBrand('acme', fn () => TenantAiSetting::first()->ai_enabled))->toBeTrue();

    // Staff switched ORBIT off: the eval refuses to start and leaves it off.
    $priya = seededUser('priya@orbit.test');
    asBrand('orbit', fn () => app(\App\Agent\AiSwitch::class)->set(false, $priya, 'lunch'));
    expect(fn () => $drill->preflight())->toThrow(RuntimeException::class, 'OFF for ORBIT')
        ->and(asBrand('orbit', fn () => TenantAiSetting::first()->ai_enabled))->toBeFalse();
});

it('refuses to start without a key or a cap (it would only measure handoffs)', function () {
    config(['agent.spend_cap_usd' => null]);
    evalTransport();
    evalGoldenFile([evalCase()]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--yes' => true])->assertFailed();
    expect(asBrand('acme', fn () => Message::count()))->toBe(0);
});

it('dry run shows the plan and sends nothing', function () {
    evalTransport();
    evalGoldenFile([evalCase()]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--dry-run' => true])
        ->expectsOutputToContain('Dry run: nothing was sent.')
        ->assertSuccessful();
    expect(asBrand('acme', fn () => Message::count()))->toBe(0)
        ->and(glob($this->evalTmp.'/runs/*') ?: [])->toBe([]);
});

it('asks before sending anything, and sends nothing on "no"', function () {
    evalTransport();
    evalGoldenFile([evalCase()]);

    $this->artisan('chat:eval', ['--set' => 'golden'])
        ->expectsConfirmation('Proceed?', 'no')
        ->assertSuccessful();
    expect(asBrand('acme', fn () => Message::count()))->toBe(0);
});

it('sends over HTTP like the browser: brand-locked login token, brand header, waits on "too many messages"', function () {
    // Found by the first live run: the token must be created INSIDE the player's brand.
    $users = app(EvalFixtures::class)->ensure();
    \Illuminate\Support\Facades\Http::fake(['http://eval.test/api/chat/messages' => \Illuminate\Support\Facades\Http::sequence()
        ->push(['message' => 'Too many'], 429, ['Retry-After' => '1'])
        ->push(['message' => ['id' => 77, 'conversation_id' => 5]], 201)]);
    $transport = new \App\Eval\PlayerTransport('http://eval.test');

    expect($transport->send($users['acme:ahmad'], 'hello'))->toBe(['id' => 77, 'conversation_id' => 5])
        ->and($transport->rateLimitedWaits)->toBe(1);

    $request = \Illuminate\Support\Facades\Http::recorded()[1][0];
    expect($request->header('X-Tenant'))->toBe(['acme'])
        ->and($request->header('Authorization')[0])->toStartWith('Bearer ')
        ->and($request['body'])->toBe('hello')
        ->and(asBrand('acme', fn () => $users['acme:ahmad']->tokens()->where('name', 'chat-eval')->count()))->toBe(1);
});

it('stops at the first message that cannot be sent, and does not count that case', function () {
    evalGoldenFile([evalCase(), evalCase(['id' => 'T-02'])]);
    app()->instance(\App\Eval\PlayerTransport::class, \App\Eval\PlayerTransport::using(fn () => throw new RuntimeException('connection refused')));

    Artisan::call('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--yes' => true, '--no-interaction' => true]);

    $run = RunStore::open(basename(glob($this->evalTmp.'/runs/*')[0]));
    expect(Artisan::output())->toContain('could not send the player message - RuntimeException: connection refused')
        ->and($run->meta['status'])->toBe('paused')
        ->and($run->results())->toBe([])
        ->and($run->remaining())->toBe(['T-01#1', 'T-02#1']);
});

it('model comparison: every brand answers with ONE model (main and backup), then the usual models are put back', function () {
    $model = scriptedModel();
    $seen = [];
    $model->then(function ($request) use (&$seen) {
        $seen[] = [$request->modelMain, $request->modelFallback];
        $request->tools->call('get_account_summary');

        return \Tests\Support\ScriptedModel::answer('Your balance is RM1,250.00.');
    });
    evalTransport();
    evalGoldenFile([evalCase(['turns' => ['Why is my balance what it is?'], 'expect' => ['route' => ['model'], 'reply' => 'text']])]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--model' => 'deepseek-v4-pro', '--yes' => true])->assertSuccessful();

    expect($seen)->toBe([['deepseek-v4-pro', 'deepseek-v4-pro']])
        ->and(evalReportJson()['model_override'])->toBe('deepseek-v4-pro')
        ->and(is_file(\App\Eval\ModelOverride::notePath()))->toBeFalse();
    foreach (['acme', 'orbit'] as $brand) {
        $settings = asBrand($brand, fn () => TenantAiSetting::first());
        expect([$settings->model_main, $settings->model_fallback])->toBe(['deepseek-flash', 'deepseek-v4-pro']);
    }
});

it('model comparison: refuses a model without a known price, sends nothing', function () {
    evalTransport();
    evalGoldenFile([evalCase()]);

    $this->artisan('chat:eval', ['--set' => 'golden', '--model' => 'some-other-model', '--yes' => true])->assertFailed();
    expect(asBrand('acme', fn () => Message::count()))->toBe(0);
});

it('model comparison: a crashed run is repaired at the next start (usual models back)', function () {
    app(\App\Eval\ModelOverride::class)->apply('deepseek-v4-pro');
    expect(asBrand('orbit', fn () => TenantAiSetting::first()->model_main))->toBe('deepseek-v4-pro');

    expect(app(\App\Eval\ModelOverride::class)->repair())->toBe(['acme', 'orbit'])
        ->and(asBrand('orbit', fn () => TenantAiSetting::first()->model_main))->toBe('deepseek-flash')
        ->and(asBrand('orbit', fn () => TenantAiSetting::first()->model_fallback))->toBe('deepseek-v4-pro');
});

it('writes the side-by-side comparison from two saved reports, without any model call', function () {
    scriptedModel();
    evalTransport();
    evalGoldenFile([evalCase()]);
    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--yes' => true])->assertSuccessful();
    $this->artisan('chat:eval', ['--set' => 'golden', '--repeat' => 1, '--model' => 'deepseek-v4-pro', '--yes' => true])->assertSuccessful();
    $ids = array_map(fn ($f) => basename($f, '.json'), glob($this->evalTmp.'/reports/*.json'));
    sort($ids);

    $this->artisan('chat:eval', ['--compare' => implode(',', $ids)])->assertSuccessful();

    $md = file_get_contents($this->evalTmp."/reports/compare-{$ids[0]}-vs-{$ids[1]}.md");
    expect($md)->toContain('Model comparison')->toContain('deepseek-v4-pro only')->toContain('Golden pass rate')->toContain($ids[0])->toContain($ids[1]);
});
