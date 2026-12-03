<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| P4-05 layer L3: the assistant's tools read through the role chat_agent,
| which may only SELECT from these four tables (plus Row-Level Security,
| which applies to it like to the app). Nothing else: no users (e-mails,
| logins), no messages, no tokens, no writes.
|
| The role itself is created by the database administrator
| (docker/postgres/init/02-create-agent-readonly-role.sh for new volumes; a
| one-off command for existing ones). Without it this migration stops with a
| clear message instead of silently leaving the lock out (fail-closed).
*/
return new class extends Migration
{
    private const ROLE = 'chat_agent';

    private const READABLE = ['accounts', 'transactions', 'promotions', 'faqs'];

    public function up(): void
    {
        $exists = DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [self::ROLE]);
        if ($exists === null) {
            throw new RuntimeException(
                'Database role "chat_agent" is missing (P4-05 layer L3). Create it once as the database administrator: '
                .'docker compose exec -T postgres psql -U postgres -d postgres -c "CREATE ROLE chat_agent NOLOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE NOREPLICATION;" -c "GRANT chat_agent TO chat;"'
            );
        }

        DB::statement('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM '.self::ROLE);
        DB::statement('GRANT USAGE ON SCHEMA public TO '.self::ROLE);
        DB::statement('GRANT SELECT ON '.implode(', ', self::READABLE).' TO '.self::ROLE);
    }

    public function down(): void
    {
        if (DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [self::ROLE]) !== null) {
            DB::statement('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM '.self::ROLE);
        }
    }
};
