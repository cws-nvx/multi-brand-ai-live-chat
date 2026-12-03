<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phase 5 (eval).
|
| users.is_eval: test players used ONLY by `php artisan chat:eval` (P5-03).
|   They are exact copies of the demo players (same names, balances and
|   transactions from the demo-data catalog), so the eval sends real chats
|   through the real path without touching the demo players' own chats.
|   The flag only decides who SEES these chats (hidden from the staff inbox,
|   the demo login list and the staff realtime channel); the assistant's
|   turn code never reads it, so eval chats are answered exactly like real
|   ones.
|
| ai_turns.model_failures: what made a model call fail in this turn (P5-06):
|   which model, what kind of failure, after how many seconds, DeepSeek's own
|   short reason (key always scrubbed). Lets the eval count WHY the main
|   model failed, not only THAT it failed.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_eval')->default(false);
        });

        Schema::table('ai_turns', function (Blueprint $table) {
            $table->jsonb('model_failures')->default('[]');
        });

        // P5-08: the eval's "AI off" cases flip the real switch; the log says
        // who did it: staff, the system (spend cap) or the eval.
        DB::statement('ALTER TABLE ai_setting_changes DROP CONSTRAINT ai_setting_changes_actor_valid');
        DB::statement("ALTER TABLE ai_setting_changes ADD CONSTRAINT ai_setting_changes_actor_valid CHECK (actor_type IN ('staff', 'system', 'eval'))");
    }

    public function down(): void
    {
        // Rows logged by the eval stay (the log is never rewritten); the
        // narrower rule is only restored when there are none.
        if (DB::table('ai_setting_changes')->where('actor_type', 'eval')->doesntExist()) {
            DB::statement('ALTER TABLE ai_setting_changes DROP CONSTRAINT ai_setting_changes_actor_valid');
            DB::statement("ALTER TABLE ai_setting_changes ADD CONSTRAINT ai_setting_changes_actor_valid CHECK (actor_type IN ('staff', 'system'))");
        }
        Schema::table('ai_turns', function (Blueprint $table) {
            $table->dropColumn('model_failures');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_eval');
        });
    }
};
