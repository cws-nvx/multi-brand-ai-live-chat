<?php

/*
| R2-03 (tool safety - "very crucial"), R2-04 (reply checker on model
| answers, one rewrite), R2-09 (turn record), P3-08 (spend cap switch-off).
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Agent\AiSwitch;
use App\Agent\FactLedger;
use App\Agent\Model\ModelRequest;
use App\Agent\Model\ModelResult;
use App\Agent\ToolBox;
use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\AiSettingChange;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\Support\ScriptedModel;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
    $this->model = scriptedModel();
    $this->ahmad = seededUser('ahmad@acme.test');
});

function toolsFor($player, string $language = 'en', ?FactLedger $ledger = null): ToolBox
{
    return new ToolBox($player, $language, $player->tenant_id === 'acme' ? 'MYR' : 'SGD', 'Asia/Kuala_Lumpur', $ledger ?? new FactLedger);
}

it('offers no tool any way to choose a player or a brand', function () {
    $forbidden = ['user', 'user_id', 'player', 'player_id', 'tenant', 'tenant_id', 'brand', 'email', 'account_id', 'id', 'customer'];
    $names = [];
    foreach (ToolBox::definitions() as $definition) {
        $names[] = $definition['function']['name'];
        $properties = array_keys((array) $definition['function']['parameters']['properties']);
        expect(array_intersect($properties, $forbidden))->toBe([])
            ->and($definition['function']['parameters']['additionalProperties'])->toBeFalse();
    }

    expect($names)->toBe(['get_account_summary', 'get_recent_transactions', 'list_promotions', 'get_promotion_details', 'search_faq']);
});

it('ignores (and records) any attempt to pass another player or brand to a tool', function () {
    $siti = seededUser('siti@acme.test');
    $ledger = new FactLedger;

    $result = asBrand('acme', fn () => toolsFor($this->ahmad, 'en', $ledger)->call('get_account_summary', ['user_id' => $siti->id, 'tenant_id' => 'orbit']));
    $tx = asBrand('acme', fn () => toolsFor($this->ahmad, 'en', $ledger)->call('get_recent_transactions', ['user_id' => $siti->id, 'limit' => 50]));

    expect($result['balance'])->toBe('RM1,250.00') // Ahmad's own, not Siti's RM60.00
        ->and(collect($tx['transactions'])->pluck('amount')->all())->toBe(['RM200.00', 'RM150.00', 'RM500.00'])
        ->and($ledger->ignoredArguments())->toBe(['user_id', 'tenant_id', 'user_id']);
});

it("cannot be built for a player of another brand, and never sees the other brand's data", function () {
    $nurul = seededUser('nurul@orbit.test');

    expect(fn () => asBrand('acme', fn () => toolsFor($nurul)))->toThrow(LogicException::class);

    $acmePromo = asBrand('acme', fn () => toolsFor($this->ahmad)->call('get_promotion_details', ['code' => 'WELCOME30']));
    $acmeList = asBrand('acme', fn () => toolsFor($this->ahmad)->call('list_promotions'));
    $acmeFaq = asBrand('acme', fn () => toolsFor($this->ahmad)->call('search_faq', ['query' => 'minimum deposit']));

    expect($acmePromo)->toBe(['found' => false])
        ->and(collect($acmeList['promotions'])->pluck('code')->all())->toBe(['WELCOME20'])
        ->and(json_encode([$acmeList, $acmeFaq]))->not->toContain('S$')->not->toContain('ORBIT');
});

it('gives promotion details with their status (open / ended / upcoming)', function () {
    $tools = fn () => toolsFor($this->ahmad);

    expect(asBrand('acme', fn () => $tools()->call('get_promotion_details', ['code' => 'welcome20']))['status'])->toBe('open')
        ->and(asBrand('acme', fn () => $tools()->call('get_promotion_details', ['code' => 'RELOAD10']))['status'])->toBe('ended')
        ->and(asBrand('acme', fn () => $tools()->call('get_promotion_details', ['code' => 'YEAREND3']))['status'])->toBe('upcoming');
});

it('sends a model answer that passes the checker, with tools and usage recorded', function () {
    $this->model->then(function (ModelRequest $request) {
        $account = $request->tools->call('get_account_summary');

        return ScriptedModel::answer("Sure! You have {$account['balance']} available.", 0.0004);
    });

    playerSends($this->ahmad, 'could you tell me how much I can play with today, roughly?');

    $turn = latestTurn($this->ahmad);
    expect(aiReplies($this->ahmad))->toBe(['Sure! You have RM1,250.00 available.'])
        ->and($turn->route)->toBe('model')
        ->and($turn->tools)->toBe(['get_account_summary'])
        ->and($turn->tokens_in)->toBe(100)
        ->and($turn->cost_usd)->toBe(0.0004)
        ->and($this->model->requests[0]->history)->toBe([]);
});

it('blocks a model answer that claims a pending deposit is credited, retries once, then goes to staff', function () {
    $meiling = seededUser('meiling@acme.test');
    $bad = function (ModelRequest $request) {
        $request->tools->call('get_recent_transactions', ['type' => 'deposit', 'limit' => 1]);

        return ScriptedModel::answer('Good news, your RM100.00 deposit has been credited!');
    };
    $this->model->then($bad)->then($bad);

    playerSends($meiling, 'can you check something for me please');

    $turn = latestTurn($meiling);
    expect(aiReplies($meiling))->toBe(['Let me look into this for you.'])
        ->and($turn->guard_blocked)->toBeTrue()
        ->and($turn->guard_problems)->toContain('says money is completed/credited without a completed transaction')
        ->and($turn->reason)->toBe('reply_blocked')
        ->and($this->model->requests)->toHaveCount(2)
        ->and($this->model->requests[1]->guardFeedback)->toContain('says money is completed/credited without a completed transaction');
});

it('uses the one rewrite when the second attempt is clean', function () {
    $this->model
        ->then(ScriptedModel::answer('I am an AI, I will transfer you.'))
        ->then(ScriptedModel::answer('Happy to help with that here.'));

    playerSends($this->ahmad, 'can you help me with something');

    expect(aiReplies($this->ahmad))->toBe(['Happy to help with that here.'])
        ->and(latestTurn($this->ahmad)->guard_blocked)->toBeTrue()
        ->and(latestTurn($this->ahmad)->route)->toBe('model');
});

it('blocks invented amounts, links and the other brand currency in model answers', function (string $answer) {
    $this->model->then(ScriptedModel::answer($answer))->then(ScriptedModel::answer($answer));

    playerSends($this->ahmad, 'tell me something useful please');

    expect(aiReplies($this->ahmad))->toBe(['Let me look into this for you.']);
})->with([
    'You have RM5,000.00 in your account.',
    'Claim it at www.acme-bonus.example.com',
    'The minimum is S$10.',
    'Our team will reply within 2 hours.',
]);

it('sends the fixed out-of-scope line when the model says the question is off-topic', function () {
    $this->model->then(new ModelResult(ModelResult::OUT_OF_SCOPE));

    playerSends(seededUser('nurul@orbit.test'), "what's the weather like?");

    expect(aiReplies(seededUser('nurul@orbit.test')))->toBe(["Sorry, that's outside what I can help with here. I can help with your account, balance, deposits, withdrawals and promotions. If you'd like, someone from our team can help too — just let me know."]);
});

it('switches automatic answers off by itself at the spend cap - for EVERY brand (single cap, P4-07) - and logs it', function () {
    config(['agent.spend_cap_usd' => 0.001]);
    // A model call that cost US$0.002 (the real client records this in the shared budget).
    $this->model->then(function () {
        app(\App\Agent\AiBudget::class)->settle(0.0, 0.002);

        return ScriptedModel::answer('Happy to help with that here.', 0.002);
    });

    playerSends($this->ahmad, 'can you help me with something');

    $switch = asBrand('acme', fn () => app(AiSwitch::class));
    $log = asBrand('acme', fn () => AiSettingChange::all());
    $orbitLog = asBrand('orbit', fn () => AiSettingChange::all());
    expect(asBrand('acme', fn () => $switch->enabled()))->toBeFalse()
        ->and($log)->toHaveCount(1)
        ->and($log[0]->actor_type)->toBe('system')
        ->and($log[0]->reason)->toStartWith('Spend cap reached')
        // One cap for everything: ORBIT is switched off too, with its own log entry.
        ->and(asBrand('orbit', fn () => app(AiSwitch::class)->enabled()))->toBeFalse()
        ->and($orbitLog)->toHaveCount(1);

    // Switching back on while still over the cap is refused.
    expect(fn () => asBrand('acme', fn () => app(AiSwitch::class)->set(true, seededUser('farah@acme.test'), 'try')))
        ->toThrow(RuntimeException::class);
});
