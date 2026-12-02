<?php

/*
| P2-13 (waiting for staff) + P2-03 (staff keep the chat) + P3-01 (staff win).
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Agent\Model\ModelRequest;
use App\Agent\Model\ModelResult;
use App\Chat\ChatBroadcast;
use App\Chat\ChatService;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\Conversation;
use App\Models\ConversationEvent;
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
    $this->farah = seededUser('farah@acme.test');
});

it('reassures only when the player writes again, at most twice, with different wording', function () {
    playerSends($this->ahmad, 'I want a refund');
    playerSends($this->ahmad, 'hello?');
    playerSends($this->ahmad, 'anyone there?');
    playerSends($this->ahmad, 'hello???');

    expect(aiReplies($this->ahmad))->toBe([
        'Let me look into this for you.',
        "Please hold on, we're looking into this for you.",
        "Thanks for waiting — your message is with us, and we'll reply here.",
    ]);
});

it('never answers questions while the chat is with staff (no instant answers, no bot reply)', function () {
    playerSends($this->ahmad, 'I want a refund');
    playerSends($this->ahmad, 'what is my balance?');
    playerSends($this->ahmad, 'are you a bot?');
    playerSends($this->ahmad, 'any promotions?');

    $replies = aiReplies($this->ahmad);
    expect($replies)->not->toContain('Your balance is RM1,250.00.')
        ->and(implode(' ', $replies))->not->toContain('virtual helper')
        ->and($this->model->requests)->toBe([]);
});

it('sends nothing automatic once a staff member has replied', function () {
    playerSends($this->ahmad, 'I want a refund');
    $conversationId = latestConversation($this->ahmad)->id;
    app('auth')->forgetGuards();
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Hi Ahmad, Farah here.'], loginAs($this->farah))->assertCreated();

    playerSends($this->ahmad, 'ok so?');

    expect(aiReplies($this->ahmad))->toBe(['Let me look into this for you.']);
});

it('raises priority (and sends the caring line) if something serious comes up while waiting', function () {
    playerSends($this->ahmad, 'cancel my withdrawal');
    expect(latestConversation($this->ahmad)->priority)->toBe(0);

    playerSends($this->ahmad, 'I lost all my savings');

    $c = latestConversation($this->ahmad);
    expect($c->priority)->toBe(2)
        ->and($c->handoff_reason)->toBe('wellbeing')
        ->and(aiReplies($this->ahmad))->toContain("I'm sorry you're going through this, and thank you for telling me. I'm here, and I'm looking at how we can best support you.")
        ->and(asBrand('acme', fn () => ConversationEvent::where('type', 'priority_raised')->count()))->toBe(1);
});

it('a staff reply during the turn wins: the automatic answer is dropped (P3-01)', function () {
    $farah = $this->farah;
    $this->model->then(function (ModelRequest $request) use ($farah) {
        // While the "model" is thinking, Farah replies in the staff tab.
        $conversation = Conversation::where('user_id', $request->tools ? test()->ahmad->id : 0)->firstOrFail();
        app(ChatService::class)->staffReply($farah, $conversation, 'Farah here, I have got this.', null);

        return ScriptedModel::answer('An automatic answer that must never be sent.');
    });

    playerSends($this->ahmad, 'tell me something interesting');

    $c = latestConversation($this->ahmad);
    expect(aiReplies($this->ahmad))->toBe([])
        ->and($c->status)->toBe('handed_off')
        ->and($c->assigned_staff_id)->toBe($farah->id)
        ->and(latestTurn($this->ahmad)->route)->toBe('dropped')
        ->and(asBrand('acme', fn () => ConversationEvent::where('type', 'ai_reply_dropped')->count()))->toBe(1);
});

it('with automatic answers switched off: no automatic message at all, straight to staff (P3-08)', function () {
    asBrand('acme', fn () => app(\App\Agent\AiSwitch::class)->set(false, $this->farah, 'test'));

    playerSends($this->ahmad, 'hi');
    playerSends($this->ahmad, 'hello?');

    expect(aiReplies($this->ahmad))->toBe([])
        ->and(latestConversation($this->ahmad)->status)->toBe('handed_off')
        ->and(latestConversation($this->ahmad)->handoff_reason)->toBe('ai_off');
});

it('a closed chat starts fresh with the assistant again', function () {
    playerSends($this->ahmad, 'I want a refund');
    $conversation = latestConversation($this->ahmad);
    asBrand('acme', fn () => app(ChatService::class)->close($conversation, $this->farah));

    playerSends($this->ahmad, 'what is my balance?');

    expect(latestConversation($this->ahmad)->id)->not->toBe($conversation->id)
        ->and(aiReplies($this->ahmad))->toBe(['Your balance is RM1,250.00.']);
});

it('never leaves a chat stuck when something unexpected fails', function () {
    $this->model->then(fn () => throw new RuntimeException('boom'));

    playerSends($this->ahmad, 'tell me something interesting');

    $c = latestConversation($this->ahmad);
    expect($c->status)->toBe('handed_off')
        ->and($c->handoff_reason)->toBe('agent_error')
        ->and(aiReplies($this->ahmad))->toBe(['Let me look into this for you.']);
});
