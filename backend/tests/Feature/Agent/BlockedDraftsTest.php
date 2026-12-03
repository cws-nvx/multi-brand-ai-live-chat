<?php

/*
| Phase 5 (2026-12-03): replies our reply checker STOPPED are kept for
| developers only - so a wrong block can be fixed on evidence - and are never
| shown to staff or players.
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\Support\ScriptedModel;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
    $this->meiling = seededUser('meiling@acme.test'); // last deposit still pending
});

it('keeps the stopped draft and the reason in the turn record', function () {
    scriptedModel()
        ->then(ScriptedModel::answer('Good news, your deposit has been credited.'))   // stopped: no completed deposit shown
        ->then(ScriptedModel::answer('Happy to help with your account.'));

    playerSends($this->meiling, 'can you help me with my account please');

    $turn = latestTurn($this->meiling);
    expect(aiReplies($this->meiling))->toBe(['Happy to help with your account.'])
        ->and($turn->blocked_drafts)->toHaveCount(1)
        ->and($turn->blocked_drafts[0]['text'])->toBe('Good news, your deposit has been credited.')
        ->and($turn->blocked_drafts[0]['problems'][0])->toContain('credited');
});

it('never shows a stopped draft to staff or to the player', function () {
    scriptedModel()
        ->then(ScriptedModel::answer('Good news, your deposit has been credited.'))
        ->then(ScriptedModel::answer('Happy to help with your account.'));
    playerSends($this->meiling, 'can you help me with my account please');
    $conversation = latestConversation($this->meiling);

    $staff = $this->getJson("/api/staff/conversations/{$conversation->id}", loginAs(seededUser('farah@acme.test')))->assertOk()->getContent();
    app('auth')->forgetGuards();
    $player = $this->getJson('/api/chat/conversation', loginAs($this->meiling))->assertOk()->getContent();
    $realtime = json_encode(broadcasts()->map(fn ($b) => $b->data)->all());

    foreach ([$staff, $player, $realtime, json_encode(latestTurn($this->meiling))] as $seen) {
        expect($seen)->not->toContain('has been credited')->not->toContain('blocked_drafts');
    }
});
