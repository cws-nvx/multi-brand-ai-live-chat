<?php

/*
| POST /api/chat/pusher-auth (brief Part G, decision P2-09):
| a signature only for the caller's own channel in their own brand,
| 403 for everything else.
*/

use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    config([
        'broadcasting.connections.pusher.key' => 'test-key',
        'broadcasting.connections.pusher.secret' => 'test-secret',
        'broadcasting.connections.pusher.app_id' => '123456',
        'broadcasting.connections.pusher.options' => ['cluster' => 'ap1'],
    ]);
    $this->ahmad = seededUser('ahmad@acme.test');
    $this->meiling = seededUser('meiling@acme.test');
    $this->farah = seededUser('farah@acme.test');
    $this->nurul = seededUser('nurul@orbit.test');
});

function askToListen(object $test, $user, string $channel, string $socketId = '1234.5678')
{
    app('auth')->forgetGuards();

    return $test->postJson('/api/chat/pusher-auth', ['socket_id' => $socketId, 'channel_name' => $channel], loginAs($user));
}

it('signs a player own channel with the correct Pusher signature', function () {
    $channel = "private-tenant-acme-user-{$this->ahmad->id}";

    $auth = askToListen($this, $this->ahmad, $channel)->assertOk()->json('auth');

    // Computed independently of the Pusher library: HMAC-SHA256("socket:channel").
    $expected = 'test-key:'.hash_hmac('sha256', "1234.5678:{$channel}", 'test-secret');
    expect($auth)->toBe($expected);
});

it('signs the brand staff channel for staff', function () {
    askToListen($this, $this->farah, 'private-tenant-acme-staff')->assertOk()->assertJsonStructure(['auth']);
});

it('refuses every channel that is not the caller own one (403)', function (string $who, string $channel) {
    $user = $this->{$who};
    $channel = str_replace(['{ahmad}', '{meiling}', '{nurul}'], [$this->ahmad->id, $this->meiling->id, $this->nurul->id], $channel);

    askToListen($this, $user, $channel)->assertForbidden();
})->with([
    'another player in the same brand' => ['ahmad', 'private-tenant-acme-user-{meiling}'],
    'own id but other brand' => ['ahmad', 'private-tenant-orbit-user-{ahmad}'],
    'other brand player channel' => ['ahmad', 'private-tenant-orbit-user-{nurul}'],
    'player asking for staff channel' => ['ahmad', 'private-tenant-acme-staff'],
    'staff asking for a player channel' => ['farah', 'private-tenant-acme-user-{ahmad}'],
    'staff of other brand' => ['nurul', 'private-tenant-acme-staff'],
    'staff channel of other brand' => ['farah', 'private-tenant-orbit-staff'],
    'public channel' => ['ahmad', 'tenant-acme-user-{ahmad}'],
    'presence channel' => ['ahmad', 'presence-tenant-acme-user-{ahmad}'],
    'user id zero' => ['ahmad', 'private-tenant-acme-user-0'],
    'trailing junk' => ['ahmad', 'private-tenant-acme-user-{ahmad}x'],
    'leading zero id' => ['ahmad', 'private-tenant-acme-user-0{ahmad}'],
    'wildcard' => ['ahmad', 'private-tenant-acme-user-*'],
    'injection' => ['ahmad', "private-tenant-acme-user-1' OR '1'='1"],
    'newline trick' => ['ahmad', "private-tenant-acme-user-{ahmad}\nprivate-tenant-acme-staff"],
    'empty' => ['ahmad', ''],
]);

it('refuses a malformed socket id (403)', function (string $socketId) {
    askToListen($this, $this->ahmad, "private-tenant-acme-user-{$this->ahmad->id}", $socketId)->assertForbidden();
})->with(['', 'abc', '1234', '1234.', '1.2.3', '1234.5678:x', '1234.5678\n']);

it('refuses a request made for another brand than the token (401)', function () {
    app('auth')->forgetGuards();
    $token = asBrand('acme', fn () => $this->ahmad->createToken('t')->plainTextToken);

    $this->withToken($token)->postJson('/api/chat/pusher-auth', [
        'socket_id' => '1.1', 'channel_name' => "private-tenant-orbit-user-{$this->ahmad->id}",
    ], ['X-Tenant' => 'orbit'])->assertUnauthorized();
});

it('requires login', function () {
    $this->postJson('/api/chat/pusher-auth', ['socket_id' => '1.1', 'channel_name' => 'private-tenant-acme-staff'], ['X-Tenant' => 'acme'])
        ->assertUnauthorized();
});

it('says realtime is not configured (503) only AFTER the permission check passed', function () {
    config(['broadcasting.connections.pusher.secret' => null]);

    askToListen($this, $this->ahmad, "private-tenant-acme-user-{$this->ahmad->id}")->assertStatus(503);
    askToListen($this, $this->ahmad, "private-tenant-acme-user-{$this->meiling->id}")->assertForbidden();
});
