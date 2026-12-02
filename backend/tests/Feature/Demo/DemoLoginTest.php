<?php

/*
| One-click demo login (P1-05): works only in local development, only for
| users of the current brand, and the token it returns is brand-bound.
| Also checks which web pages may call the API (CORS).
*/

use Database\Seeders\DatabaseSeeder;
use App\Models\User;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

function pretendLocal(): void
{
    app()->detectEnvironment(fn () => 'local');
    config(['demo.login_enabled' => true]);
}

it('does not exist outside local development (404)', function () {
    // The test environment is "testing", like any non-local environment.
    $this->getJson('/api/demo/users', ['X-Tenant' => 'acme'])->assertNotFound();
    $this->postJson('/api/demo/login', ['user_id' => 1], ['X-Tenant' => 'acme'])->assertNotFound();
});

it('stays off in local development when DEMO_LOGIN is false', function () {
    app()->detectEnvironment(fn () => 'local');
    config(['demo.login_enabled' => false]);

    $this->getJson('/api/demo/users', ['X-Tenant' => 'acme'])->assertNotFound();
});

it('lists only the current brand users', function () {
    pretendLocal();

    $names = collect($this->getJson('/api/demo/users', ['X-Tenant' => 'acme'])->assertOk()->json('data'))->pluck('name');

    // Each forbidden name is checked on its own: a negated toContain() with
    // several names passes as soon as ANY one of them is missing.
    expect($names)->toHaveCount(7)
        ->and($names)->toContain('Ahmad Faiz', 'Farah')
        ->and($names)->not->toContain('Nurul Huda')
        ->and($names)->not->toContain('Priya');
});

it('does not reveal emails or other private fields in the list', function () {
    pretendLocal();

    $first = $this->getJson('/api/demo/users', ['X-Tenant' => 'orbit'])->json('data.0');

    expect(array_keys($first))->toEqualCanonicalizing(['id', 'role', 'name', 'preferred_language']);
});

it('logs in a user of the current brand and the token works there', function () {
    pretendLocal();
    $ahmadId = asBrand('acme', fn () => User::where('email', 'ahmad@acme.test')->value('id'));

    $login = $this->postJson('/api/demo/login', ['user_id' => $ahmadId], ['X-Tenant' => 'acme'])
        ->assertOk()->assertJsonPath('user.name', 'Ahmad Faiz');

    expect($login->json('expires_at'))->not->toBeNull()
        ->and(now()->diffInHours($login->json('expires_at')))->toBeGreaterThan(23)->toBeLessThanOrEqual(24);

    app('auth')->forgetGuards();
    $this->withToken($login->json('token'))->getJson('/api/me', ['X-Tenant' => 'acme'])
        ->assertOk()->assertJsonPath('tenant_id', 'acme');
});

it('cannot log in a user of the other brand (not found)', function () {
    pretendLocal();
    $nurulId = asBrand('orbit', fn () => User::where('email', 'nurul@orbit.test')->value('id'));

    $this->postJson('/api/demo/login', ['user_id' => $nurulId], ['X-Tenant' => 'acme'])->assertNotFound();
});

it('a demo token from ACME does not work on ORBIT', function () {
    pretendLocal();
    $ahmadId = asBrand('acme', fn () => User::where('email', 'ahmad@acme.test')->value('id'));
    $token = $this->postJson('/api/demo/login', ['user_id' => $ahmadId], ['X-Tenant' => 'acme'])->json('token');

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/me', ['X-Tenant' => 'orbit'])->assertUnauthorized();
});

it('rejects bad input', function (mixed $userId) {
    pretendLocal();

    $this->postJson('/api/demo/login', ['user_id' => $userId], ['X-Tenant' => 'acme'])->assertUnprocessable();
})->with([
    'missing' => [null],
    'text' => ['abc'],
    'negative' => [-1],
    'sql-looking' => ['1 OR 1=1'],
]);

describe('which web pages may call the API (CORS)', function () {
    it('allows our own brand pages', function (string $origin) {
        $this->call('OPTIONS', '/api/brand', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-tenant, authorization',
        ])->assertHeader('Access-Control-Allow-Origin', $origin);
    })->with(['http://acme.localhost:3000', 'http://orbit.localhost:3000']);

    it('gives no permission to other websites', function (string $origin) {
        $response = $this->call('OPTIONS', '/api/brand', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        expect($response->headers->get('Access-Control-Allow-Origin'))->toBeNull();
    })->with([
        'other site' => ['http://evil.example'],
        'look-alike' => ['http://acme.localhost.evil.example:3000'],
        'wrong port' => ['http://acme.localhost:4000'],
        'https variant' => ['https://evil.localhost.example'],
    ]);
});
