<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Users = players AND staff of one brand (column "role").
|
| - The same email may exist in both brands (unique per brand, not globally).
| - unique(tenant_id, id) lets other tables use a two-column foreign key
|   (tenant_id, user_id), so a row can never point at another brand's user.
| - Password is optional: the demo uses one-click login (local only).
|
| password_reset_tokens and sessions are Laravel housekeeping tables we do not
| use for login (we use API tokens). They are kept so framework features that
| expect them do not break, and are listed as exempt in the isolation tests.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->string('role', 10);
            $table->string('name');
            $table->string('email');
            $table->string('preferred_language', 2)->default('en');
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'email']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'role']);
        });

        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_valid CHECK (role IN ('player', 'staff'))");
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_language_valid CHECK (preferred_language IN ('en', 'ms', 'zh'))");

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
