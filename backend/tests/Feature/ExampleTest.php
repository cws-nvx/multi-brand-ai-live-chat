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
        ->and(env('PUSHER_APP_SECRET'))->toBeEmpty();
});

it('blocks real outgoing HTTP calls from tests', function () {
    Http::get('https://api.deepseek.com/models');
})->throws(StrayRequestException::class);
