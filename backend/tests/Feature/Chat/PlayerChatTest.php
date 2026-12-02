<?php

/*
| Player chat API (brief Part G; decisions P2-02, P2-03, P2-05, P2-06, P2-07, P2-12).
*/

use App\Agent\Jobs\ProcessTurn;
use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Message;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    // These tests check the chat layer alone; the agent has its own tests (tests/Feature/Agent).
    Bus::fake([AutoCloseIfIdle::class, ProcessTurn::class]);
    $this->ahmad = seededUser('ahmad@acme.test');
});

it('creates a conversation with the first message and answers 201 with the message', function () {
    $response = $this->postJson('/api/chat/messages', ['body' => 'Hi, what is my balance?'], loginAs($this->ahmad))
        ->assertCreated()
        ->assertJsonPath('message.sender', 'user')
        ->assertJsonPath('message.sender_name', 'Ahmad Faiz')
        ->assertJsonPath('message.body', 'Hi, what is my balance?');

    expect($response->json('message'))->not->toHaveKey('sender_type');

    asBrand('acme', function () {
        $conversation = Conversation::sole();
        expect($conversation->status)->toBe('open')
            ->and($conversation->user_id)->toBe($this->ahmad->id)
            ->and($conversation->waiting_since)->not->toBeNull()
            ->and(ConversationEvent::where('type', 'created')->count())->toBe(1);
    });
});

it('keeps using the same open conversation for later messages', function () {
    $headers = loginAs($this->ahmad);
    $first = $this->postJson('/api/chat/messages', ['body' => 'one'], $headers)->json('message.conversation_id');
    $second = $this->postJson('/api/chat/messages', ['body' => 'two'], $headers)->json('message.conversation_id');

    expect($second)->toBe($first)->and(asBrand('acme', fn () => Conversation::count()))->toBe(1);
});

it('never creates a duplicate when the same message is sent twice (client_message_id)', function () {
    $headers = loginAs($this->ahmad);
    $id = (string) Str::uuid();

    $first = $this->postJson('/api/chat/messages', ['body' => 'hello', 'client_message_id' => $id], $headers)->assertCreated();
    $again = $this->postJson('/api/chat/messages', ['body' => 'hello', 'client_message_id' => $id], $headers)->assertOk();

    expect($again->json('message.id'))->toBe($first->json('message.id'))
        ->and(asBrand('acme', fn () => Message::count()))->toBe(1);
});

it('rejects invalid messages', function (mixed $body) {
    $this->postJson('/api/chat/messages', ['body' => $body], loginAs($this->ahmad))->assertUnprocessable();
})->with([
    'missing' => [null],
    'empty' => [''],
    'only spaces' => ['    '],
    'only control characters' => ["\x00\x07"],
    'too long' => [str_repeat('a', 2001)],
    'not text' => [['array']],
]);

it('accepts exactly 2,000 characters and strips invisible control characters', function () {
    $headers = loginAs($this->ahmad);
    $this->postJson('/api/chat/messages', ['body' => str_repeat('a', 2000)], $headers)->assertCreated();

    $this->postJson('/api/chat/messages', ['body' => "line one\r\nline\x07 two"], $headers)
        ->assertCreated()->assertJsonPath('message.body', "line one\nline two");
});

it('rejects a client_message_id that is not a uuid', function () {
    $this->postJson('/api/chat/messages', ['body' => 'x', 'client_message_id' => "1' OR '1'='1"], loginAs($this->ahmad))
        ->assertUnprocessable();
});

it('limits a player to 20 messages per minute', function () {
    $headers = loginAs($this->ahmad);
    foreach (range(1, 20) as $n) {
        $this->postJson('/api/chat/messages', ['body' => "message {$n}"], $headers)->assertCreated();
    }

    $this->postJson('/api/chat/messages', ['body' => 'one too many'], $headers)->assertStatus(429);
});

it('returns the chat history as one thread across conversations, newest 50', function () {
    $headers = loginAs($this->ahmad);
    asBrand('acme', function () {
        $old = Conversation::create(['user_id' => $this->ahmad->id, 'status' => 'closed', 'closed_at' => now()->subDay()]);
        foreach (range(1, 30) as $n) {
            Message::create(['conversation_id' => $old->id, 'sender_type' => 'user', 'sender_user_id' => $this->ahmad->id, 'body' => "old {$n}"]);
        }
        $new = Conversation::create(['user_id' => $this->ahmad->id, 'status' => 'open']);
        foreach (range(1, 30) as $n) {
            Message::create(['conversation_id' => $new->id, 'sender_type' => 'user', 'sender_user_id' => $this->ahmad->id, 'body' => "new {$n}"]);
        }
    });

    $page = $this->getJson('/api/chat/conversation', $headers)->assertOk();
    $bodies = collect($page->json('messages'))->pluck('body');

    expect($bodies)->toHaveCount(50)
        ->and($bodies->first())->toBe('old 11')
        ->and($bodies->last())->toBe('new 30')
        ->and($page->json('has_more_before'))->toBeTrue()
        ->and(collect($page->json('messages'))->pluck('conversation_id')->unique())->toHaveCount(2);

    $older = $this->getJson('/api/chat/conversation?before_id='.$page->json('messages.0.id'), $headers)->assertOk();
    expect(collect($older->json('messages'))->pluck('body')->all())->toBe(collect(range(1, 10))->map(fn ($n) => "old {$n}")->all())
        ->and($older->json('has_more_before'))->toBeFalse();
});

it('replays only the messages after a given id (reconnect)', function () {
    $headers = loginAs($this->ahmad);
    $first = $this->postJson('/api/chat/messages', ['body' => 'one'], $headers)->json('message.id');
    $this->postJson('/api/chat/messages', ['body' => 'two'], $headers);
    $this->postJson('/api/chat/messages', ['body' => 'three'], $headers);

    $replay = $this->getJson("/api/chat/conversation?after_id={$first}", $headers)->assertOk();

    expect(collect($replay->json('messages'))->pluck('body')->all())->toBe(['two', 'three']);
});

it('shows a player only their own messages', function () {
    $this->postJson('/api/chat/messages', ['body' => 'from Ahmad'], loginAs($this->ahmad));
    $meiling = seededUser('meiling@acme.test');
    app('auth')->forgetGuards();

    $thread = $this->getJson('/api/chat/conversation', loginAs($meiling))->assertOk();

    expect($thread->json('messages'))->toBe([])->and($thread->json('conversation'))->toBeNull();
});

it('announces a new message: player view to the player channel, full view to the staff channel', function () {
    $this->postJson('/api/chat/messages', ['body' => 'hello'], loginAs($this->ahmad));

    $sent = broadcasts();
    $toPlayer = $sent->firstWhere('channel', "tenant-acme-user-{$this->ahmad->id}");
    $toStaff = $sent->where('channel', 'tenant-acme-staff')->firstWhere('type', 'message.created');

    expect($toPlayer->type)->toBe('message.created')
        ->and($toPlayer->broadcastAs())->toBe('message.created')
        ->and($toPlayer->broadcastWith())->toHaveKeys(['type', 'data'])
        ->and($toPlayer->data['sender'])->toBe('user')
        ->and($toPlayer->data)->not->toHaveKey('sender_type')
        ->and($toStaff->data['sender_type'])->toBe('user')
        ->and($sent->where('channel', 'tenant-acme-staff')->pluck('type'))->toContain('conversation.updated');
});

it('marks messages as read and tells staff, never moving backwards', function () {
    $headers = loginAs($this->ahmad);
    $one = $this->postJson('/api/chat/messages', ['body' => 'one'], $headers)->json('message.id');
    $two = $this->postJson('/api/chat/messages', ['body' => 'two'], $headers)->json('message.id');

    $this->postJson('/api/chat/read', ['message_id' => $two], $headers)->assertOk();
    $this->postJson('/api/chat/read', ['message_id' => $one], $headers)->assertOk();

    expect(asBrand('acme', fn () => Conversation::sole()->user_last_read_message_id))->toBe($two);
    $read = broadcasts()->where('type', 'message.read');
    expect($read)->toHaveCount(1)
        ->and($read->first()->channel)->toBe('tenant-acme-staff')
        ->and($read->first()->data)->toMatchArray(['reader' => 'user', 'last_read_message_id' => $two]);
});

it('cannot mark another player message as read', function () {
    $siti = seededUser('siti@acme.test');
    $sitiMessage = $this->postJson('/api/chat/messages', ['body' => 'Siti here'], loginAs($siti))->json('message.id');
    app('auth')->forgetGuards();

    $this->postJson('/api/chat/read', ['message_id' => $sitiMessage], loginAs($this->ahmad))->assertNotFound();
});

it('sends a typing signal to staff only', function () {
    $headers = loginAs($this->ahmad);
    $this->postJson('/api/chat/messages', ['body' => 'hello'], $headers);
    Event::fake([ChatBroadcast::class]);

    $this->postJson('/api/chat/typing', [], $headers)->assertOk();

    $typing = broadcasts()->sole();
    expect($typing->type)->toBe('chat.typing')
        ->and($typing->channel)->toBe('tenant-acme-staff')
        ->and($typing->data)->toMatchArray(['who' => 'user', 'name' => 'Ahmad Faiz']);
});

it('keeps staff out of the player API', function () {
    $farah = seededUser('farah@acme.test');

    $this->postJson('/api/chat/messages', ['body' => 'hi'], loginAs($farah))->assertForbidden();
    $this->getJson('/api/chat/conversation', loginAs($farah))->assertForbidden();
});

it('requires login', function () {
    $this->postJson('/api/chat/messages', ['body' => 'hi'], ['X-Tenant' => 'acme'])->assertUnauthorized();
});
