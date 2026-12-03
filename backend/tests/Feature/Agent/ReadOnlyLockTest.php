<?php

/*
| P4-05 layer L3 - the physical lock: inside the tools' database role, the
| DATABASE itself refuses everything except reading four tables, and the
| brand lock (Row-Level Security) still applies.
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Agent\FactLedger;
use App\Agent\ReadOnlyDatabase;
use App\Agent\ToolBox;
use App\Models\Account;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/** Run inside the lock, inside a savepoint (a refused query aborts it, not the test). */
function insideLock(callable $callback): mixed
{
    return DB::transaction(fn () => ReadOnlyDatabase::run($callback));
}

it('lets the tools read the four tables they need', function () {
    $ahmad = seededUser('ahmad@acme.test');
    $result = asBrand('acme', fn () => (new ToolBox($ahmad, 'en', 'MYR', 'Asia/Kuala_Lumpur', new FactLedger))->call('get_account_summary'));

    expect($result['balance'])->toBe('RM1,250.00')
        ->and(DB::selectOne('select current_user as u')->u)->toBe('chat'); // back to the app role afterwards
});

it('refuses to read anything else, whatever the code tries', function (string $sql) {
    asBrand('acme', fn () => insideLock(fn () => DB::select($sql)));
})->with([
    'users (e-mails, logins)' => 'select email from users',
    'messages' => 'select body from messages',
    'login tokens' => 'select token from personal_access_tokens',
    'conversations' => 'select * from conversations',
    'turn records' => 'select * from ai_turns',
    'the spend budget' => 'select * from ai_budget',
])->throws(QueryException::class, 'permission denied');

it('refuses every write', function (string $sql) {
    asBrand('acme', fn () => insideLock(fn () => DB::statement($sql)));
})->with([
    'change a balance' => "update accounts set balance_minor = 999999 where tenant_id = 'acme'",
    'delete a transaction' => "delete from transactions where tenant_id = 'acme'",
    'add a promotion' => "insert into promotions (tenant_id, code, title, summary, terms, starts_at) values ('acme', 'X', '{}', '{}', '{}', now())",
    'switch to the admin' => 'set role postgres',
    // Honest limit: code that DELIBERATELY
    // runs "set role chat" can leave the lock, because the connection logged in
    // as chat. Only our own tool code runs inside it; the model cannot send SQL.
    // Upgrade option: a separate database login for the tools.
])->throws(QueryException::class);

it('still applies the brand lock inside the read-only role', function () {
    $rows = asBrand('acme', fn () => insideLock(fn () => DB::select('select distinct tenant_id from accounts')));

    expect(collect($rows)->pluck('tenant_id')->all())->toBe(['acme']);
});

it('is fail-closed: a missing role means the tool call fails, never full rights', function () {
    config(['agent.readonly_role' => 'role_that_does_not_exist']);
    $ahmad = seededUser('ahmad@acme.test');

    expect(fn () => asBrand('acme', fn () => DB::transaction(fn () => (new ToolBox($ahmad, 'en', 'MYR', 'Asia/Kuala_Lumpur', new FactLedger))->call('get_account_summary'))))
        ->toThrow(QueryException::class);
});

it('returns to the app role even when the code inside fails', function () {
    try {
        ReadOnlyDatabase::run(fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect(DB::selectOne('select current_user as u')->u)->toBe('chat')
        ->and(asBrand('acme', fn () => Account::count()))->toBe(5);
});
