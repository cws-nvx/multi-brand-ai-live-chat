<?php

/*
| Disruption check (2026-12-03): things that could go wrong LATER - a worker
| restarting mid-answer, leftover cost reservations, a database reset wiping
| the spend counter, unclear DeepSeek errors.
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Agent\AiBudget;
use App\Agent\Jobs\ProcessTurn;
use App\Agent\TurnRunner;
use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\Conversation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
    $this->ahmad = seededUser('ahmad@acme.test');
});

it('recovers a turn that was interrupted mid-way: the waiting player gets the holding line and staff take over', function () {
    Bus::fake([AutoCloseIfIdle::class, ProcessTurn::class]);
    $msg = playerSends($this->ahmad, 'can you help me please');
    // Simulate: the worker claimed the turn, then stopped before finishing.
    asBrand('acme', fn () => Conversation::whereKey($msg['conversation_id'])->update([
        'status' => 'ai_answering', 'turn_cursor_message_id' => $msg['id'], 'turn_started_at' => now(),
    ]));
    $runner = app(TurnRunner::class);

    // Re-delivered while the turn could still be running: wait (do nothing).
    expect(asBrand('acme', fn () => $runner->run($msg['conversation_id'], $msg['id'])))->toBe('skipped');

    // Re-delivered after the turn is clearly dead: recover.
    $this->travel(2)->minutes();
    expect(asBrand('acme', fn () => $runner->run($msg['conversation_id'], $msg['id'])))->toBe('done');

    $c = latestConversation($this->ahmad);
    expect($c->status)->toBe('handed_off')
        ->and($c->handoff_reason)->toBe('agent_error')
        ->and(aiReplies($this->ahmad))->toBe(['Biar saya semak perkara ini untuk anda.']); // Ahmad's own language (Malay): "Let me check this for you."
});

it('waits long enough behind a stuck turn before giving up (90 s > 60 s stale limit)', function () {
    $job = new ProcessTurn('acme', 1, 1);

    expect($job->tries * 3)->toBeGreaterThan((int) config('agent.stale_turn_seconds'));
});

it('keeps the spend counter when the database is reset (spend-record file)', function () {
    config(['agent.spend_cap_usd' => 0.01]);
    $budget = app(AiBudget::class);
    $budget->settle(0.0, 0.008);

    // "migrate:fresh": the database forgets what was spent...
    DB::update('UPDATE ai_budget SET spent_usd = 0, reserved_usd = 0 WHERE id = 1');

    // ...but the file does not: the cap still holds.
    expect($budget->databaseSpentUsd())->toBe(0.0)
        ->and($budget->spentUsd())->toEqualWithDelta(0.008, 0.000001)
        ->and($budget->reserve(0.003))->toBeFalse()   // 0.008 + 0.003 > 0.01
        ->and($budget->reserve(0.001))->toBeTrue();
});

it('carries the earlier spend into a new spend-record file without counting it twice', function () {
    DB::update('UPDATE ai_budget SET spent_usd = 0.0124 WHERE id = 1'); // spent before the file existed
    $budget = app(AiBudget::class);

    $budget->settle(0.0, 0.001);

    expect($budget->ledgerSpentUsd())->toEqualWithDelta(0.0134, 0.000001)
        ->and($budget->databaseSpentUsd())->toEqualWithDelta(0.0134, 0.000001)
        ->and($budget->spentUsd())->toEqualWithDelta(0.0134, 0.000001);
});

it('releases leftover reservations, but never while an answer is being prepared', function () {
    config(['agent.spend_cap_usd' => 1.0]);
    $budget = app(AiBudget::class);
    $budget->reserve(0.004); // a crashed call left this behind
    $msg = playerSends(seededUser('siti@acme.test'), 'hi');
    asBrand('acme', fn () => Conversation::whereKey($msg['conversation_id'])->update(['status' => 'ai_answering', 'turn_started_at' => now()]));

    $this->artisan('agent:release-reservations')->assertFailed();
    expect($budget->reservedUsd())->toEqualWithDelta(0.004, 0.000001);

    asBrand('acme', fn () => Conversation::whereKey($msg['conversation_id'])->update(['status' => 'open', 'turn_started_at' => null]));
    $this->artisan('agent:release-reservations')->assertSuccessful();
    expect($budget->reservedUsd())->toBe(0.0);
});

it("logs DeepSeek's own short reason for an error (key scrubbed)", function () {
    config(['agent.deepseek.api_key' => 'test-key-not-real', 'agent.spend_cap_usd' => 1.0]);
    Http::fake(['https://api.deepseek.com/chat/completions' => Http::response(['error' => ['message' => 'Insufficient Balance', 'type' => 'unknown_error']], 402)]);
    Log::spy();

    playerSends($this->ahmad, 'can you help me please');

    Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => $msg === 'Model call failed.'
        && $ctx['failure'] === 'http_402' && $ctx['detail'] === 'Insufficient Balance')->twice();
    expect(latestConversation($this->ahmad)->handoff_reason)->toBe('model_error');
});
