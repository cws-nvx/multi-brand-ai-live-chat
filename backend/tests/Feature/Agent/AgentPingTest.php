<?php

/*
| The first-live-call command (P4-09), tested with a FAKE DeepSeek answer.
*/

use App\Agent\AiBudget;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('sends nothing without a key or without a cap', function () {
    Http::fake();
    config(['agent.deepseek.api_key' => '', 'agent.spend_cap_usd' => 2.0]);
    $this->artisan('agent:ping')->assertFailed();

    config(['agent.deepseek.api_key' => 'test-key-not-real', 'agent.spend_cap_usd' => null]);
    $this->artisan('agent:ping')->assertFailed();

    Http::assertNothingSent();
});

it('makes exactly one tiny call, inside the cap, and never prints the key', function () {
    config(['agent.deepseek.api_key' => 'test-key-not-real', 'agent.spend_cap_usd' => 2.0]);
    Http::fake(['https://api.deepseek.com/chat/completions' => Http::response([
        'model' => 'deepseek-flash',
        'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]],
        'usage' => ['prompt_tokens' => 14, 'completion_tokens' => 1, 'prompt_cache_hit_tokens' => 0, 'prompt_cache_miss_tokens' => 14],
    ])]);

    $this->artisan('agent:ping')
        ->expectsOutputToContain('Live call OK.')
        ->doesntExpectOutputToContain('test-key-not-real')
        ->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['max_tokens'] === 5 && $r['thinking'] === ['type' => 'disabled'] && $r['model'] === 'deepseek-flash');
    expect(app(AiBudget::class)->spentUsd())->toEqualWithDelta(14 * 0.30 / 1e6 + 1 * 1.20 / 1e6, 0.000001)
        ->and(app(AiBudget::class)->reservedUsd())->toBe(0.0);
});

it('shows the status without ever printing the key, and without calling the model', function () {
    Http::fake();
    $this->seed(\Database\Seeders\DatabaseSeeder::class);
    config(['agent.deepseek.api_key' => 'test-key-not-real', 'agent.spend_cap_usd' => 1.0]);

    $this->artisan('agent:status')
        ->expectsOutputToContain('yes (value never shown)')
        ->expectsOutputToContain('US$1.00')
        ->expectsOutputToContain('Ready for live calls')
        ->doesntExpectOutputToContain('test-key-not-real')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('refuses when the call could pass the cap', function () {
    Http::fake();
    config(['agent.deepseek.api_key' => 'test-key-not-real', 'agent.spend_cap_usd' => 0.000001]);

    $this->artisan('agent:ping')->assertFailed();

    Http::assertNothingSent();
});
