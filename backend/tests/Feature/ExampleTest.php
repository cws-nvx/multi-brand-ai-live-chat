<?php

/*
| Phase 0 smoke tests: prove the app boots and that the test safety nets work.
*/

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('boots and answers the health check', function () {
    $this->get('/up')->assertOk();
});

it('runs tests against the separate PostgreSQL test database, never the dev one', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('chat_testing')
        ->and(DB::selectOne('select current_database() as name')->name)->toBe('chat_testing');
});

it('has no real API keys available inside tests', function () {
    expect(env('DEEPSEEK_API_KEY'))->toBeEmpty()
        ->and(env('PUSHER_APP_SECRET'))->toBeEmpty()
        // Phase 4 (production key on this PC): also at the level the code reads.
        ->and(config('agent.deepseek.api_key'))->toBeEmpty()
        ->and(config('agent.spend_cap_usd'))->toBeNull()
        ->and(config('broadcasting.connections.pusher.secret'))->toBeEmpty();
});

it('keeps function arguments (which could hold a secret) out of error traces', function () {
    $trace = (function (string $secret) {
        try {
            throw new RuntimeException('x');
        } catch (RuntimeException $e) {
            return $e->getTraceAsString();
        }
    })('sk-pretend-secret');

    expect(ini_get('zend.exception_ignore_args'))->toBe('1')
        ->and($trace)->not->toContain('sk-pretend');
});

it('blocks real outgoing HTTP calls from tests', function () {
    Http::get('https://api.deepseek.com/models');
})->throws(StrayRequestException::class);
