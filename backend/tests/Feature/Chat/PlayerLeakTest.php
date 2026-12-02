<?php

/*
| Decision P2-02: NOTHING the player's browser receives may reveal who really
| answered (AI or which staff member), the chat status or handoff details.
|
| This test plays a full chat (messages, staff takeover by two staff members,
| read receipts, typing, close, new chat) and then searches EVERYTHING sent
| to the player - API responses and realtime events - for forbidden words.
| It also checks that no event ever goes to another brand's channels.
*/

use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\Message;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
});

it('never shows the player who really answered, statuses or handoff details', function () {
    $ahmad = seededUser('ahmad@acme.test');
    $farah = seededUser('farah@acme.test');
    $kenneth = seededUser('kenneth@acme.test');
    $playerSaw = [];

    $as = function ($user) {
        app('auth')->forgetGuards();

        return loginAs($user);
    };

    $playerSaw[] = $this->postJson('/api/chat/messages', ['body' => 'I want a refund'], $as($ahmad))->json();
    $conversationId = $playerSaw[0]['message']['conversation_id'];
    $this->postJson('/api/chat/typing', [], $as($ahmad));

    $this->postJson("/api/staff/conversations/{$conversationId}/typing", [], $as($farah));
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'Let me check that for you.'], $as($farah));
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'All sorted now.'], $as($kenneth));
    $lastId = asBrand('acme', fn () => Message::max('id'));
    $this->postJson("/api/staff/conversations/{$conversationId}/read", ['message_id' => $lastId], $as($farah));

    $playerSaw[] = $this->postJson('/api/chat/read', ['message_id' => $lastId], $as($ahmad))->json();
    $playerSaw[] = $this->getJson('/api/chat/conversation', $as($ahmad))->json();
    $playerSaw[] = $this->getJson('/api/chat/conversation?after_id=0', $as($ahmad))->json();

    $this->postJson("/api/staff/conversations/{$conversationId}/close", [], $as($farah));
    $playerSaw[] = $this->postJson('/api/chat/messages', ['body' => 'new question'], $as($ahmad))->json();
    $playerSaw[] = $this->getJson('/api/chat/conversation', $as($ahmad))->json();

    $playerChannel = "tenant-acme-user-{$ahmad->id}";
    foreach (broadcasts()->where('channel', $playerChannel) as $event) {
        $playerSaw[] = $event->broadcastWith();
        $playerSaw[] = ['event_name' => $event->broadcastAs()];
    }

    $everything = strtolower(json_encode($playerSaw, JSON_UNESCAPED_UNICODE));

    // Sanity: the player really did receive the staff replies (as the persona).
    expect($everything)->toContain('let me check that for you.')->toContain('all sorted now.')->toContain('aina');

    $forbidden = ['"ai"', 'staff', 'sender_type', 'farah', 'kenneth', 'handed_off', 'handoff', 'assigned', 'priority', 'waiting_since', '"status"', 'agent', 'bot'];
    $found = array_values(array_filter($forbidden, fn ($word) => str_contains($everything, $word)));

    expect($found)->toBe([]);
});

it('only ever sends events to the player own channel or their brand staff channel', function () {
    $ahmad = seededUser('ahmad@acme.test');
    $farah = seededUser('farah@acme.test');

    app('auth')->forgetGuards();
    $conversationId = $this->postJson('/api/chat/messages', ['body' => 'hi'], loginAs($ahmad))->json('message.conversation_id');
    app('auth')->forgetGuards();
    $this->postJson("/api/staff/conversations/{$conversationId}/messages", ['body' => 'hello'], loginAs($farah));
    $this->postJson("/api/staff/conversations/{$conversationId}/close", [], loginAs($farah));

    expect(broadcasts()->pluck('channel')->unique()->sort()->values()->all())
        ->toBe(['tenant-acme-staff', "tenant-acme-user-{$ahmad->id}"]);
});

it('sends every event as {type, data} with the event name equal to the type', function () {
    $ahmad = seededUser('ahmad@acme.test');
    $this->postJson('/api/chat/messages', ['body' => 'hi'], loginAs($ahmad));

    foreach (broadcasts() as $event) {
        expect(array_keys($event->broadcastWith()))->toBe(['type', 'data'])
            ->and($event->broadcastAs())->toBe($event->broadcastWith()['type'])
            ->and($event->broadcastAs())->toBeIn(['message.created', 'message.read', 'conversation.updated', 'chat.typing', 'ai.handoff.triggered']);
    }
});
