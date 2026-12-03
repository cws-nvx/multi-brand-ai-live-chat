<?php

/*
| Brand isolation: "ACME can never read ORBIT data" (brief, Part D req. 2).
|
| Each layer is attacked on its own, so a weakness in one layer cannot hide
| behind another:
|   A. Request layer  - which brand a request is for, and who may log in.
|   B. App layer      - the automatic brand filter on every model.
|   C. Database layer - Row-Level Security, tested with the app filter OFF.
|   D. Structure      - every table carries tenant_id and is locked.
|   E. Queue jobs     - a worker handling both brands never mixes them.
*/

use App\Models\Account;
use App\Models\Promotion;
use App\Models\Transaction;
use App\Models\User;
use App\Tenancy\Exceptions\CrossTenantWrite;
use App\Tenancy\Exceptions\TenantNotSet;
use App\Tenancy\Http\EnsureUserBelongsToTenant;
use App\Tenancy\Jobs\SetTenantForJob;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    createBrands();
    $this->acmePlayer = playerWithWallet('acme', 'ali@example.com', 125000);
    $this->orbitPlayer = playerWithWallet('orbit', 'nurul@example.com', 98000);
});

/* ───────────────────────── A. Request layer ───────────────────────── */

describe('request layer', function () {
    it('picks the brand from the X-Tenant header', function () {
        $this->getJson('/api/brand', ['X-Tenant' => 'acme'])
            ->assertOk()->assertJson(['id' => 'acme', 'name' => 'ACME', 'currency' => 'MYR']);

        $this->getJson('/api/brand', ['X-Tenant' => 'orbit'])
            ->assertOk()->assertJson(['id' => 'orbit', 'name' => 'ORBIT', 'currency' => 'SGD']);
    });

    it('picks the brand from the subdomain when there is no header', function () {
        $this->getJson('http://orbit.localhost/api/brand')->assertOk()->assertJson(['id' => 'orbit']);
    });

    it('treats the header case-insensitively', function () {
        $this->getJson('/api/brand', ['X-Tenant' => '  ACME '])->assertOk()->assertJson(['id' => 'acme']);
    });

    it('rejects unknown, missing or malformed brands with 404', function (?string $header) {
        $headers = $header === null ? [] : ['X-Tenant' => $header];
        $this->getJson('/api/brand', $headers)->assertNotFound();
    })->with([
        'missing' => [null],
        'unknown' => ['evil'],
        'sql-looking' => ["acme' OR '1'='1"],
        'too long' => [str_repeat('a', 50)],
        'path trick' => ['../orbit'],
    ]);

    it('rejects a header and subdomain that disagree with 400', function () {
        $this->getJson('http://orbit.localhost/api/brand', ['X-Tenant' => 'acme'])->assertStatus(400);
    });

    it('does not accept a nested subdomain as a brand', function () {
        $this->getJson('http://evil.acme.localhost/api/brand')->assertNotFound();
    });

    it('lets an ACME token log in to ACME', function () {
        $token = asBrand('acme', fn () => $this->acmePlayer->createToken('t')->plainTextToken);

        $this->withToken($token)->getJson('/api/me', ['X-Tenant' => 'acme'])
            ->assertOk()->assertJson(['id' => $this->acmePlayer->id, 'tenant_id' => 'acme']);
    });

    it('refuses an ACME token on ORBIT with 401 (the token does not exist there)', function () {
        $token = asBrand('acme', fn () => $this->acmePlayer->createToken('t')->plainTextToken);

        $this->withToken($token)->getJson('/api/me', ['X-Tenant' => 'orbit'])->assertUnauthorized();
    });

    it('returns 403 if a logged-in user ever reaches another brand (second line of defence)', function () {
        $context = app(TenantContext::class);
        $context->set('orbit');
        $request = Request::create('/api/me');
        $request->setUserResolver(fn () => $this->acmePlayer);

        $response = app(EnsureUserBelongsToTenant::class)->handle($request, fn () => response('should not reach'));

        expect($response->getStatusCode())->toBe(403);
        $context->clear();
    });
});

/* ───────────────────────── B. App layer ───────────────────────── */

describe('app layer', function () {
    it('only shows the current brand rows', function () {
        asBrand('acme', function () {
            expect(User::count())->toBe(1)
                ->and(Account::count())->toBe(1)
                ->and(Account::first()->balance_minor)->toBe(125000)
                ->and(User::find($this->orbitPlayer->id))->toBeNull();
        });

        asBrand('orbit', function () {
            expect(User::pluck('email')->all())->toBe(['nurul@example.com'])
                ->and(Transaction::where('user_id', $this->acmePlayer->id)->exists())->toBeFalse();
        });
    });

    it('fails closed: no brand set means an error, never all rows', function () {
        Account::query()->get();
    })->throws(TenantNotSet::class);

    it('fills tenant_id automatically from the current brand', function () {
        $promo = asBrand('orbit', fn () => Promotion::create([
            'code' => 'X', 'title' => ['en' => 'x'], 'summary' => ['en' => 'x'], 'terms' => ['en' => 'x'], 'starts_at' => now(),
        ]));

        expect($promo->tenant_id)->toBe('orbit');
    });

    it('refuses to create a row for another brand', function () {
        asBrand('acme', function () {
            $account = new Account(['user_id' => $this->acmePlayer->id, 'balance_minor' => 1, 'currency' => 'SGD', 'status' => 'active']);
            $account->tenant_id = 'orbit';
            $account->save();
        });
    })->throws(CrossTenantWrite::class);

    it('refuses to move a row to another brand', function () {
        asBrand('acme', function () {
            $account = Account::first();
            $account->tenant_id = 'orbit';
            $account->save();
        });
    })->throws(CrossTenantWrite::class);
});

/* ─────────────── C. Database layer (app filter switched OFF) ─────────────── */

describe('database layer (Row-Level Security)', function () {
    it('hides other brand rows even with the app filter removed', function () {
        asBrand('acme', function () {
            expect(Account::withoutGlobalScopes()->count())->toBe(1)
                ->and(DB::selectOne('select count(*) as n from accounts')->n)->toBe(1)
                ->and(DB::selectOne('select count(*) as n from users where id = ?', [$this->orbitPlayer->id])->n)->toBe(0);
        });
    });

    it('shows nothing at all when no brand is set', function () {
        app(TenantContext::class)->clear();

        foreach (['users', 'accounts', 'transactions', 'personal_access_tokens', 'promotions', 'faqs', 'tenant_ai_settings'] as $table) {
            expect(DB::selectOne("select count(*) as n from {$table}")->n)->toBe(0, "table {$table} leaked rows");
        }
    });

    it('refuses a raw insert into another brand', function () {
        asBrand('acme', fn () => DB::insert(
            "insert into transactions (tenant_id, user_id, type, amount_minor, currency, status, method, reference, created_at, updated_at)
             values ('orbit', ?, 'deposit', 100, 'SGD', 'completed', 'bank', 'HACK-1', now(), now())",
            [$this->orbitPlayer->id]
        ));
    })->throws(QueryException::class);

    it('cannot update or delete another brand rows with raw SQL', function () {
        asBrand('acme', function () {
            expect(DB::update('update accounts set balance_minor = 0 where user_id = ?', [$this->orbitPlayer->id]))->toBe(0)
                ->and(DB::delete('delete from users where id = ?', [$this->orbitPlayer->id]))->toBe(0);
        });

        asBrand('orbit', fn () => expect(Account::first()->balance_minor)->toBe(98000));
    });

    it('refuses a row in one brand that points at a user of another brand', function () {
        asBrand('acme', fn () => DB::insert(
            "insert into accounts (tenant_id, user_id, balance_minor, currency, status, created_at, updated_at)
             values ('acme', ?, 0, 'MYR', 'active', now(), now())",
            [$this->orbitPlayer->id]
        ));
    })->throws(QueryException::class);
});

/* ───────────────────────── D. Structure ───────────────────────── */

describe('structure', function () {
    it('has tenant_id on every table except an explicit list of framework tables', function () {
        $exempt = ['tenants', 'migrations', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
            // P4-07 (user decision): ONE spend cap for all brands - a single
            // row with two numbers (spent, reserved), no player or brand data.
            'ai_budget'];

        $missing = collect(DB::select(
            "select t.table_name from information_schema.tables t
             where t.table_schema = 'public' and t.table_type = 'BASE TABLE'
               and not exists (select 1 from information_schema.columns c
                               where c.table_schema = 'public' and c.table_name = t.table_name and c.column_name = 'tenant_id')"
        ))->pluck('table_name')->diff($exempt)->values()->all();

        expect($missing)->toBe([]);
    });

    it('locks every table that has tenant_id with forced Row-Level Security', function () {
        $tables = DB::select(
            "select c.relname as name, c.relrowsecurity as enabled, c.relforcerowsecurity as forced,
                    exists (select 1 from pg_policies p where p.tablename = c.relname and p.policyname = 'tenant_isolation') as has_policy
             from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and c.relkind = 'r'
               and exists (select 1 from information_schema.columns col
                           where col.table_schema = 'public' and col.table_name = c.relname and col.column_name = 'tenant_id')"
        );

        expect($tables)->not->toBeEmpty();
        foreach ($tables as $t) {
            expect([$t->name, $t->enabled, $t->forced, $t->has_policy])->toBe([$t->name, true, true, true]);
        }
    });

    it('connects as a normal database role that cannot bypass Row-Level Security', function () {
        $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

        expect($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse();
    });
});

/* ───────────────────────── E. Queue jobs ───────────────────────── */

class CountAccountsForBrandJob implements ShouldQueue
{
    use Dispatchable;

    public static ?array $seen = null;

    public function __construct(public string $tenantId) {}

    public function middleware(): array
    {
        return [new SetTenantForJob($this->tenantId)];
    }

    public function handle(): void
    {
        self::$seen = Account::pluck('currency')->all();
    }
}

class JobThatForgetsItsBrand implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
        Account::count();
    }
}

describe('queue jobs', function () {
    it('runs a job as its own brand and restores the previous brand afterwards', function () {
        asBrand('acme', function () {
            CountAccountsForBrandJob::dispatch('orbit');

            expect(CountAccountsForBrandJob::$seen)->toBe(['SGD'])
                ->and(app(TenantContext::class)->id())->toBe('acme')
                ->and(Account::pluck('currency')->all())->toBe(['MYR']);
        });
    });

    it('gives a job that forgets its brand no brand at all (it fails instead of leaking)', function () {
        asBrand('acme', function () {
            try {
                JobThatForgetsItsBrand::dispatch();
                $this->fail('The job should not have been able to read accounts.');
            } catch (TenantNotSet) {
                // expected
            }

            expect(app(TenantContext::class)->id())->toBe('acme');
        });
    });
});
