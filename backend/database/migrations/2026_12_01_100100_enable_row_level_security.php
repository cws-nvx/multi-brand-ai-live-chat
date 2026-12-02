<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| Layer 2 of brand separation: PostgreSQL Row-Level Security (RLS).
|
| For every brand-owned table, the DATABASE only shows / accepts rows whose
| tenant_id equals the session setting "app.tenant_id". The app sets that
| setting at the start of every request and every queue job.
|
| - ENABLE turns the rule on; FORCE makes it apply to the table owner too
|   (our app role owns the tables; without FORCE it would be exempt).
| - current_setting('app.tenant_id', true) returns NULL when nothing is set,
|   and "tenant_id = NULL" is never true -> no brand set means NO rows
|   (fail-closed), never all rows.
| - WITH CHECK stops inserting or moving a row into another brand.
|
| Superusers ignore RLS, which is why the app connects as a normal role
| (see docker/postgres/init). A test checks that.
*/
return new class extends Migration
{
    /** Brand-owned tables. A test checks this list matches every table with tenant_id. */
    public const TABLES = [
        'tenant_ai_settings',
        'users',
        'personal_access_tokens',
        'accounts',
        'transactions',
        'promotions',
        'faqs',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement(
                "CREATE POLICY tenant_isolation ON {$table} "
                ."USING (tenant_id = current_setting('app.tenant_id', true)) "
                ."WITH CHECK (tenant_id = current_setting('app.tenant_id', true))"
            );
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }
};
