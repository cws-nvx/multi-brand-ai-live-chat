<?php

/*
| Staff API (brief Part G; decisions P2-01, P2-03, P2-05, P2-10, P2-13 staff side).
*/

use App\Agent\Jobs\ProcessTurn;
use App\Chat\ChatBroadcast;
use App\Chat\ChatService;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Message;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    // These tests check the chat layer alone; the agent has its own tests (tests/Feature/Agent).
    Bus::fake([AutoCloseIfIdle::class, ProcessTurn::class]);
    $this->ahmad = seededUser('ahmad@acme.test');
    $this->farah = seededUser('farah@acme.test');
    $this->kenneth = seededUser('kenneth@acme.test');
});

/** Player sends a message; returns the conversation id. */
function playerSays(object $test, $player, string $body): int
{
    app('auth')->forgetGuards();
    $id = $test->postJson('/api/chat/messages', ['body' => $body], loginAs($player))->json('message.conversation_id');
    app('auth')->forgetGuards();

    return $id;
}

it('lists only this brand open chats in the queue, longest waiting first', function () {
    $siti = seededUser('siti@acme.test');
    $first = playerSays($this, $siti, 'waiting first');
    $this->travel(1)->minutes();
    $second = playerSays($this, $this->ahmad, 'waiting second');
    playerSays($this, seededUser('nurul@orbit.test'), 'other brand');

    $queue = $this->getJson('/api/staff/conversations', loginAs($this->farah))->assertOk()->json('data');

    expect(collect($queue)->pluck('id')->all())->toBe([$first, $second])
        ->and($queue[0]['unread_count'])->toBe(1)
        ->and($queue[0]['last_message']['preview'])->toBe('waiting first');
});

it('puts higher priority first', function () {
    $normal = playerSays($this, $this->ahmad, 'normal');
    $this->travel(1)->minutes();
    $urgent = playerSays($this, seededUser('siti@acme.test'), 'urgent');
    asBrand('acme', fn () => Conversation::whereKey($urgent)->update(['priority' => 1]));

    $queue = $this->getJson('/api/staff/conversations', loginAs($this->farah))->json('data');

    expect(collect($queue)->pluck('id')->all())->toBe([$urgent, $normal]);
});

it('takes the chat over on the first staff reply and records who did it', function () {
    $conversationId = playerSays($this, $this->ahmad, 'I need help');

    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Hi Ahmad, I can help.'], loginAs($this->farah))
        ->assertCreated()
        ->assertJsonPath('message.sender_type', 'staff')
        ->assertJsonPath('message.sender_name', 'Farah');

    asBrand('acme', function () use ($conversationId) {
        $c = Conversation::find($conversationId);
        $takeover = ConversationEvent::where('conversation_id', $conversationId)->where('type', 'taken_over')->sole();
        $reply = Message::where('sender_type', 'staff')->sole();

        expect($c->status)->toBe('handed_off')
            ->and($c->assigned_staff_id)->toBe($this->farah->id)
            ->and($c->waiting_since)->toBeNull()
            ->and($takeover->actor_user_id)->toBe($this->farah->id)
            ->and($takeover->actor_type)->toBe('staff')
            ->and($reply->sender_user_id)->toBe($this->farah->id);
    });
});

it('records the real author of each staff reply, while the player sees the persona', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'From Farah'], loginAs($this->farah));
    app('auth')->forgetGuards();
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'From Kenneth'], loginAs($this->kenneth));

    asBrand('acme', function () {
        expect(Message::where('sender_type', 'staff')->orderBy('id')->pluck('sender_user_id')->all())
            ->toBe([$this->farah->id, $this->kenneth->id])
            ->and(ConversationEvent::where('type', 'taken_over')->count())->toBe(1)
            ->and(Conversation::sole()->assigned_staff_id)->toBe($this->farah->id);
    });

    $toPlayer = broadcasts()->where('channel', "tenant-acme-user-{$this->ahmad->id}")->where('type', 'message.created');
    expect($toPlayer->pluck('data.sender_name')->unique()->all())->toBe(['Ahmad Faiz', 'Aina']);

    app('auth')->forgetGuards();
    $thread = $this->getJson('/api/chat/conversation', loginAs($this->ahmad))->json('messages');
    expect(collect($thread)->where('sender', 'brand')->pluck('sender_name')->unique()->all())->toBe(['Aina']);
});

it('tells the player their messages were read when staff reply', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    Event::fake([ChatBroadcast::class]);

    $reply = $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Hi'], loginAs($this->farah))->json('message.id');

    $read = broadcasts()->where('type', 'message.read')->sole();
    expect($read->channel)->toBe("tenant-acme-user-{$this->ahmad->id}")
        ->and($read->data)->toMatchArray(['reader' => 'brand', 'last_read_message_id' => $reply]);
});

it('schedules the safe auto-close 30 minutes after a staff reply', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Hi'], loginAs($this->farah));

    Bus::assertDispatched(AutoCloseIfIdle::class, fn (AutoCloseIfIdle $job) => $job->conversationId === $conversationId
        && $job->tenantId === 'acme'
        && now()->addMinutes(29)->lessThan($job->delay) && now()->addMinutes(31)->greaterThan($job->delay));
});

describe('auto-close (P2-03)', function () {
    it('closes when nothing happened after the brand message and the player is not waiting', function () {
        $conversationId = playerSays($this, $this->ahmad, 'hello');
        $reply = $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Done!'], loginAs($this->farah))->json('message.id');

        $closed = asBrand('acme', fn () => app(ChatService::class)->autoCloseIfIdle($conversationId, $reply));

        expect($closed)->toBeTrue();
        asBrand('acme', function () use ($conversationId) {
            expect(Conversation::find($conversationId)->status)->toBe('closed')
                ->and(ConversationEvent::where('type', 'auto_closed')->sole()->actor_type)->toBe('system');
        });
    });

    it('never closes a waiting player even when the last message is a brand holding line', function () {
        // Phase 3 case: a handoff sends "Let me look into this for you" (brand
        // side) while the player is still waiting for staff. Only the
        // "player is waiting" rule protects this chat - nothing came after.
        $conversationId = playerSays($this, $this->ahmad, 'I want a refund');
        $holdingId = asBrand('acme', fn () => Message::create([
            'conversation_id' => $conversationId, 'sender_type' => 'ai', 'kind' => 'holding',
            'body' => 'Let me look into this for you.',
        ])->id);

        expect(asBrand('acme', fn () => app(ChatService::class)->autoCloseIfIdle($conversationId, $holdingId)))->toBeFalse()
            ->and(asBrand('acme', fn () => Conversation::find($conversationId)->status))->not->toBe('closed');
    });

    it('never closes while the player is waiting for an answer', function () {
        $conversationId = playerSays($this, $this->ahmad, 'hello');
        $reply = $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Hi'], loginAs($this->farah))->json('message.id');
        playerSays($this, $this->ahmad, 'one more question');

        expect(asBrand('acme', fn () => app(ChatService::class)->autoCloseIfIdle($conversationId, $reply)))->toBeFalse()
            ->and(asBrand('acme', fn () => Conversation::find($conversationId)->status))->toBe('handed_off');
    });
});

it('refuses to reply in a closed chat (409)', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    $headers = loginAs($this->farah);
    $this->postJson("/api/staff/conversations/{$conversationId}/close", [], $headers)->assertOk();

    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'late'], $headers)->assertStatus(409);
});

it('closes a chat, records who closed it, and tells staff only', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    Event::fake([ChatBroadcast::class]);

    $this->postJson("/api/staff/conversations/{$conversationId}/close", [], loginAs($this->farah))
        ->assertOk()->assertJsonPath('conversation.status', 'closed');

    asBrand('acme', fn () => expect(ConversationEvent::where('type', 'closed')->sole()->actor_user_id)->toBe($this->farah->id));
    expect(broadcasts()->pluck('channel')->unique()->all())->toBe(['tenant-acme-staff']);
});

it('starts a new conversation when the player writes after closing, keeping one thread', function () {
    $first = playerSays($this, $this->ahmad, 'first chat');
    $this->postJson("/api/staff/conversations/{$first}/close", [], loginAs($this->farah));
    $second = playerSays($this, $this->ahmad, 'second chat');

    expect($second)->not->toBe($first);
    $thread = $this->getJson('/api/chat/conversation', loginAs($this->ahmad))->json();
    expect(collect($thread['messages'])->pluck('body')->all())->toBe(['first chat', 'second chat'])
        ->and($thread['conversation']['id'])->toBe($second);
});

it('keeps read receipts per conversation in the player thread (an old chat stays read)', function () {
    $first = playerSays($this, $this->ahmad, 'old question');
    $this->postJson("/api/staff/conversations/{$first}/messages", ['body' => 'answered'], loginAs($this->farah));
    $this->postJson("/api/staff/conversations/{$first}/close", [], loginAs($this->farah));
    $second = playerSays($this, $this->ahmad, 'new question, not read yet');

    $thread = $this->getJson('/api/chat/conversation', loginAs($this->ahmad))->json();
    $oldQuestionId = collect($thread['messages'])->firstWhere('body', 'old question')['id'];
    $newQuestionId = collect($thread['messages'])->firstWhere('body', 'new question, not read yet')['id'];

    expect($thread['brand_read'][(string) $first])->toBeGreaterThanOrEqual($oldQuestionId)
        ->and($thread['brand_read'][(string) $second] ?? null)->toBeNull()
        ->and($newQuestionId)->toBeGreaterThan($oldQuestionId);
});

it('shows staff the full truth: messages, timeline, earlier chats and the persona tone', function () {
    $first = playerSays($this, $this->ahmad, 'old chat');
    $this->postJson("/api/staff/conversations/{$first}/close", [], loginAs($this->farah));
    $current = playerSays($this, $this->ahmad, 'new chat');
    $this->postJson("/api/staff/conversations/{$current}/messages", ['body' => 'Hi!'], loginAs($this->farah));

    $view = $this->getJson("/api/staff/conversations/{$current}", loginAs($this->farah))->assertOk()->json();

    expect(collect($view['messages'])->pluck('sender_type')->all())->toBe(['user', 'staff'])
        ->and(collect($view['timeline'])->pluck('type')->all())->toBe(['created', 'taken_over'])
        ->and($view['timeline'][1]['actor_name'])->toBe('Farah')
        ->and(collect($view['earlier_conversations'])->pluck('id')->all())->toBe([$first])
        ->and($view['persona']['name'])->toBe('Aina')
        ->and($view['persona']['tone'])->toContain('Warm');
});

it('marks messages read for staff and tells the player as "brand"', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    $messageId = asBrand('acme', fn () => Message::sole()->id);
    Event::fake([ChatBroadcast::class]);

    $this->postJson("/api/staff/conversations/{$conversationId}/read", ['message_id' => $messageId], loginAs($this->farah))->assertOk();

    $read = broadcasts()->firstWhere('type', 'message.read');
    expect($read->channel)->toBe("tenant-acme-user-{$this->ahmad->id}")
        ->and($read->data)->toMatchArray(['reader' => 'brand', 'last_read_message_id' => $messageId]);
});

it('shows the persona typing to the player (only when staff really type)', function () {
    $conversationId = playerSays($this, $this->ahmad, 'hello');
    Event::fake([ChatBroadcast::class]);

    $this->postJson("/api/staff/conversations/{$conversationId}/typing", [], loginAs($this->farah))->assertOk();

    $typing = broadcasts()->sole();
    expect($typing->channel)->toBe("tenant-acme-user-{$this->ahmad->id}")
        ->and($typing->data)->toMatchArray(['who' => 'brand', 'name' => 'Aina']);
});

it('gives 404 for another brand conversation, whatever the action', function (string $method, string $suffix) {
    $orbitConversation = playerSays($this, seededUser('nurul@orbit.test'), 'orbit chat');

    $this->json($method, "/api/staff/conversations/{$orbitConversation}{$suffix}", ['body' => 'x', 'message_id' => 1], loginAs($this->farah))
        ->assertNotFound();
})->with([
    'view' => ['GET', ''],
    'reply' => ['POST', '/messages'],
    'read' => ['POST', '/read'],
    'typing' => ['POST', '/typing'],
    'close' => ['POST', '/close'],
]);

it('keeps players out of the staff API', function () {
    $this->getJson('/api/staff/conversations', loginAs($this->ahmad))->assertForbidden();
});

it('never edits or deletes a message or timeline entry', function () {
    playerSays($this, $this->ahmad, 'original');

    asBrand('acme', function () {
        $message = Message::sole();
        expect(fn () => $message->update(['body' => 'changed']))->toThrow(LogicException::class)
            ->and(fn () => $message->delete())->toThrow(LogicException::class)
            ->and(fn () => ConversationEvent::first()->delete())->toThrow(LogicException::class)
            ->and(Message::sole()->body)->toBe('original');
    });
});

it('enforces one open conversation per player in the database itself', function () {
    playerSays($this, $this->ahmad, 'hello');

    asBrand('acme', fn () => Conversation::create(['user_id' => $this->ahmad->id, 'status' => 'open']));
})->throws(\Illuminate\Database\UniqueConstraintViolationException::class);
