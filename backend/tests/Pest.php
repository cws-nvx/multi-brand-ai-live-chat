<?php

use App\Models\Account;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test setup shared by every Feature test
|--------------------------------------------------------------------------
|
| - RefreshDatabase: the test database (chat_testing) is rebuilt once, and
|   every test runs inside a transaction that is rolled back afterwards.
| - Every outgoing HTTP request that a test has not explicitly faked is
|   blocked, so a test can never reach the real DeepSeek or Pusher APIs.
| - The spend-record file (AiBudget) points at a throwaway file per test,
|   never at the real one in storage/app.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        Http::preventStrayRequests();
        $this->spendLedger = sys_get_temp_dir().'/ai-spend-test-'.bin2hex(random_bytes(6)).'.jsonl';
        config(['agent.spend_ledger_path' => $this->spendLedger]);
    })
    ->afterEach(function () {
        if (isset($this->spendLedger) && is_file($this->spendLedger)) {
            unlink($this->spendLedger);
        }
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/** Create the two brands (public brand facts only). */
function createBrands(): void
{
    Tenant::create(['id' => 'acme', 'name' => 'ACME', 'currency' => 'MYR', 'primary_color' => '#E4572E']);
    Tenant::create(['id' => 'orbit', 'name' => 'ORBIT', 'currency' => 'SGD', 'primary_color' => '#2E86AB']);
}

/** Run code as one brand (restores the previous brand afterwards). */
function asBrand(string $tenantId, callable $callback): mixed
{
    return app(TenantContext::class)->run($tenantId, $callback);
}

/** A seeded user (from DatabaseSeeder) by email, e.g. "ahmad@acme.test". */
function seededUser(string $email): User
{
    $brand = str_contains($email, '@orbit.') ? 'orbit' : 'acme';

    return asBrand($brand, fn () => User::where('email', $email)->firstOrFail());
}

/** Log in as a user for the next request(s) and return the brand header. */
function loginAs(User $user): array
{
    test()->actingAs($user, 'sanctum');

    return ['X-Tenant' => $user->tenant_id, 'Accept' => 'application/json'];
}

/**
 * Realtime events captured by Event::fake([ChatBroadcast::class]).
 *
 * @return \Illuminate\Support\Collection<int, \App\Chat\ChatBroadcast>
 */
function broadcasts(): \Illuminate\Support\Collection
{
    return \Illuminate\Support\Facades\Event::dispatched(\App\Chat\ChatBroadcast::class)->map(fn ($call) => $call[0])->values();
}

/** A player with a wallet and one deposit, inside the given brand. */
function playerWithWallet(string $tenantId, string $email, int $balanceMinor): User
{
    return asBrand($tenantId, function () use ($email, $balanceMinor, $tenantId) {
        $currency = $tenantId === 'acme' ? 'MYR' : 'SGD';
        $user = User::factory()->create(['email' => $email]);
        Account::create(['user_id' => $user->id, 'balance_minor' => $balanceMinor, 'currency' => $currency, 'status' => 'active']);
        Transaction::create([
            'user_id' => $user->id, 'type' => 'deposit', 'amount_minor' => 10000, 'currency' => $currency,
            'status' => 'completed', 'method' => 'bank', 'reference' => strtoupper($tenantId).'-'.$user->id,
        ]);

        return $user;
    });
}
