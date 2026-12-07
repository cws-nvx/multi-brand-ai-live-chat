<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phase 6 (P6-01…08): receipt images.
|
| attachments: one row per uploaded image. The file itself lives on the
|   PRIVATE disk (storage/app/private/receipts/<brand>/...), never under a
|   public URL; it is the re-saved clean copy (P6-04: only the pixels - no GPS
|   location, phone data or hidden content).
|   reading: what the LOCAL reader found (amount, date, reference - each with
|   "unclear" when unsure) and the match against the player's own
|   transactions. Only the structured fields are kept, never the raw text.
|
| Same three brand locks as every other table (phase 1): tenant_id + global
| scope in the app, Row-Level Security in the database, two-column foreign
| keys so a row can never point into another brand.
|
| messages: new kind 'image' (the player's photo message).
*/
return new class extends Migration
{
    public function up(): void
    {
        // Two-column foreign keys need (tenant_id, id) to be unique on messages.
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_tenant_id_id_unique UNIQUE (tenant_id, id)');

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('message_id');
            $table->unsignedBigInteger('uploader_user_id');
            $table->string('kind', 20)->default('receipt_image');
            $table->string('path', 200);
            $table->string('mime', 40);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('bytes');
            $table->char('sha256', 64);
            $table->string('reading_status', 20)->default('pending');
            $table->jsonb('reading')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('read_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'message_id'])->references(['tenant_id', 'id'])->on('messages')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'uploader_user_id'])->references(['tenant_id', 'id'])->on('users');
            $table->unique(['tenant_id', 'message_id']);
            $table->index(['tenant_id', 'conversation_id']);
        });

        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_kind_valid CHECK (kind IN ('receipt_image'))");
        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_mime_valid CHECK (mime IN ('image/jpeg'))");
        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_reading_status_valid CHECK (reading_status IN ('pending', 'read', 'not_receipt', 'unavailable'))");
        DB::statement("ALTER TABLE attachments ADD CONSTRAINT attachments_bytes_limit CHECK (bytes BETWEEN 1 AND 5242880)");

        DB::statement('ALTER TABLE attachments ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE attachments FORCE ROW LEVEL SECURITY');
        DB::statement(
            "CREATE POLICY tenant_isolation ON attachments "
            ."USING (tenant_id = current_setting('app.tenant_id', true)) "
            ."WITH CHECK (tenant_id = current_setting('app.tenant_id', true))"
        );

        DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_kind_valid');
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_kind_valid CHECK (kind IN ('text', 'holding', 'reassurance', 'fixed_reply', 'image'))");
    }

    public function down(): void
    {
        // Image messages are part of the chat history and are never rewritten;
        // the narrower kind rule is only restored when there are none.
        if (DB::table('messages')->where('kind', 'image')->doesntExist()) {
            DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_kind_valid');
            DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_kind_valid CHECK (kind IN ('text', 'holding', 'reassurance', 'fixed_reply'))");
        }
        DB::statement('DROP POLICY IF EXISTS tenant_isolation ON attachments');
        Schema::dropIfExists('attachments');
        DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_tenant_id_id_unique');
    }
};
