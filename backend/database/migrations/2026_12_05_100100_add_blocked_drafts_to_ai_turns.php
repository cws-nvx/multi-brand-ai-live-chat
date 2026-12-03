<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Phase 5 (2026-12-03): kept internal only, so debugging and fixing is easy
| without exposing it anywhere it is not needed.
|
| ai_turns.blocked_drafts: the AI's replies that our reply checker STOPPED
| (never shown to the player), with the checker's reason - so a wrong block
| (or a real catch) can be seen exactly and fixed on evidence.
|
| Who can see it: nobody through the app. The staff API sends a fixed list
| of turn fields that does not include it, and the model marks it hidden.
| Only a developer looking at the database (or the eval's git-ignored run
| files) sees it.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_turns', function (Blueprint $table) {
            $table->jsonb('blocked_drafts')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('ai_turns', function (Blueprint $table) {
            $table->dropColumn('blocked_drafts');
        });
    }
};
