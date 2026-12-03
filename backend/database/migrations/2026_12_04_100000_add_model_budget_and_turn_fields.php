<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phase 4 (P4-07, P4-04, P4-08).
|
| ai_budget: ONE row for the whole installation - the user's single spend cap
|   covers both brands, the eval and the smoke test, so this table is
|   deliberately NOT per brand (no tenant_id, no player data: just two
|   numbers). Before every model call, the worst-case cost of that call is
|   "reserved"; after the call the real cost is "spent". A call is refused if
|   spent + reserved + worst case would pass the cap - so the cap is never
|   exceeded, even with calls running at the same time.
|
| ai_turns (new columns): which instruction version answered, whether the
|   backup model was used, and quality fixes (emoji removed, wrong language).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_budget', function (Blueprint $table) {
            $table->smallInteger('id')->primary();
            $table->decimal('spent_usd', 12, 6)->default(0);
            $table->decimal('reserved_usd', 12, 6)->default(0);
            $table->timestamp('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE ai_budget ADD CONSTRAINT ai_budget_single_row CHECK (id = 1)');
        DB::statement('ALTER TABLE ai_budget ADD CONSTRAINT ai_budget_not_negative CHECK (spent_usd >= 0 AND reserved_usd >= 0)');
        DB::table('ai_budget')->insert(['id' => 1, 'spent_usd' => 0, 'reserved_usd' => 0]);

        Schema::table('ai_turns', function (Blueprint $table) {
            $table->string('prompt_version', 40)->nullable();
            $table->boolean('fallback_used')->default(false);
            $table->jsonb('quality')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('ai_turns', function (Blueprint $table) {
            $table->dropColumn(['prompt_version', 'fallback_used', 'quality']);
        });
        Schema::dropIfExists('ai_budget');
    }
};
