<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| Row-Level Security for the chat tables - same policy as phase 1
| (see 2026_12_01_100100_enable_row_level_security.php for the explanation).
| The structure test fails if any table with tenant_id is left unlocked.
*/
return new class extends Migration
{
    private const TABLES = ['conversations', 'messages', 'conversation_events'];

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
