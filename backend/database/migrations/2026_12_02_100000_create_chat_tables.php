<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Chat tables (phase 2): conversations, messages, and an append-only timeline.
|
| Same rules as phase 1: tenant_id everywhere, two-column foreign keys so no
| row can point into another brand, allowed values enforced by CHECK, and
| Row-Level Security (next migration).
|
| Accountability (P2-01): every message stores its real author
| (sender_type + sender_user_id). Messages and timeline rows are never edited
| or deleted by the app.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('user_id');
            $table->string('status', 20)->default('open');
            $table->unsignedBigInteger('assigned_staff_id')->nullable();
            $table->smallInteger('priority')->default(0);
            $table->string('handoff_reason', 40)->nullable();
            $table->text('handoff_summary')->nullable();
            $table->timestamp('waiting_since')->nullable();
            $table->unsignedBigInteger('user_last_read_message_id')->nullable();
            $table->unsignedBigInteger('staff_last_read_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'assigned_staff_id'])->references(['tenant_id', 'id'])->on('users');
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'status', 'priority', 'waiting_since']);
        });

        DB::statement("ALTER TABLE conversations ADD CONSTRAINT conversations_status_valid CHECK (status IN ('open', 'ai_answering', 'handed_off', 'closed'))");
        DB::statement('ALTER TABLE conversations ADD CONSTRAINT conversations_closed_consistent CHECK ((status = \'closed\') = (closed_at IS NOT NULL))');
        // One not-closed conversation per player, enforced by the database even
        // if two messages arrive at the same moment.
        DB::statement("CREATE UNIQUE INDEX conversations_one_open_per_player ON conversations (tenant_id, user_id) WHERE status <> 'closed'");

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('conversation_id');
            $table->string('sender_type', 10);
            $table->unsignedBigInteger('sender_user_id')->nullable();
            $table->string('kind', 20)->default('text');
            $table->text('body');
            $table->uuid('client_message_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'sender_user_id'])->references(['tenant_id', 'id'])->on('users');
            $table->unique(['tenant_id', 'conversation_id', 'client_message_id']);
            $table->index(['tenant_id', 'conversation_id', 'id']);
        });

        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_sender_valid CHECK (sender_type IN ('user', 'staff', 'ai'))");
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_kind_valid CHECK (kind IN ('text', 'holding', 'reassurance', 'fixed_reply'))");
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_body_length CHECK (char_length(body) BETWEEN 1 AND 2000)');
        // Users and staff always have an author id; automated (ai) messages never do.
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_author_consistent CHECK ((sender_type = 'ai') = (sender_user_id IS NULL))");

        Schema::create('conversation_events', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('conversation_id');
            $table->string('type', 30);
            $table->string('actor_type', 10);
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->jsonb('data')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'])->references(['tenant_id', 'id'])->on('users');
            $table->index(['tenant_id', 'conversation_id', 'id']);
        });

        DB::statement("ALTER TABLE conversation_events ADD CONSTRAINT conversation_events_actor_valid CHECK (actor_type IN ('user', 'staff', 'ai', 'system'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_events');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
