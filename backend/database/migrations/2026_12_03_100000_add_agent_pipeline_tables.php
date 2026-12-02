<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phase 3 - agent pipeline.
|
| conversations (new columns):
|   flags                   staff-only labels: asked_for_person, suspicious,
|                           shared_sensitive, possible_underage (R2-07)
|   abuse_count             insults so far (P3-04: first gets a boundary line)
|   injection_count         attempts to trick the assistant (P3-05)
|   turn_cursor_message_id  last player message already handled by a turn
|   turn_started_at         when the running turn started (stale-lock check)
|
| ai_turns (R2-09): one row per handled turn - how it was handled, by which
|   route, tools used, reply-checker result, time, tokens and cost. Staff-only;
|   the eval reads the same rows, so demo numbers and eval numbers agree.
|
| ai_setting_changes (P3-08): every switch of the brand's automatic answers
|   on/off, by whom (staff member or the system at the spend cap) and why.
|
| Same rules as before: tenant_id on every row, two-column foreign keys into
| the same brand, CHECK constraints, Row-Level Security, append-only logs.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->jsonb('flags')->default('{}');
            $table->smallInteger('abuse_count')->default(0);
            $table->smallInteger('injection_count')->default(0);
            $table->unsignedBigInteger('turn_cursor_message_id')->nullable();
            $table->timestamp('turn_started_at')->nullable();
        });

        Schema::create('ai_turns', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('first_message_id');
            $table->unsignedBigInteger('last_message_id');
            $table->string('language', 5);
            $table->string('route', 20);
            $table->string('reason', 40)->nullable();
            $table->jsonb('tools')->default('[]');
            $table->boolean('guard_blocked')->default(false);
            $table->jsonb('guard_problems')->default('[]');
            $table->jsonb('reply_message_ids')->default('[]');
            $table->boolean('handed_off')->default(false);
            $table->smallInteger('priority')->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->index(['tenant_id', 'conversation_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
        });

        DB::statement("ALTER TABLE ai_turns ADD CONSTRAINT ai_turns_route_valid CHECK (route IN ('shortcut', 'fixed_reply', 'model', 'handoff', 'no_reply', 'reassurance', 'dropped'))");
        DB::statement("ALTER TABLE ai_turns ADD CONSTRAINT ai_turns_language_valid CHECK (language IN ('en', 'ms', 'zh'))");
        DB::statement('ALTER TABLE ai_turns ADD CONSTRAINT ai_turns_cost_not_negative CHECK (cost_usd >= 0)');

        Schema::create('ai_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->boolean('enabled');
            $table->string('actor_type', 10);
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'])->references(['tenant_id', 'id'])->on('users');
            $table->index(['tenant_id', 'id']);
        });

        DB::statement("ALTER TABLE ai_setting_changes ADD CONSTRAINT ai_setting_changes_actor_valid CHECK (actor_type IN ('staff', 'system'))");
        DB::statement("ALTER TABLE ai_setting_changes ADD CONSTRAINT ai_setting_changes_actor_consistent CHECK ((actor_type = 'staff') = (actor_user_id IS NOT NULL))");

        foreach (['ai_turns', 'ai_setting_changes'] as $table) {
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
        Schema::dropIfExists('ai_setting_changes');
        Schema::dropIfExists('ai_turns');

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['flags', 'abuse_count', 'injection_count', 'turn_cursor_message_id', 'turn_started_at']);
        });
    }
};
