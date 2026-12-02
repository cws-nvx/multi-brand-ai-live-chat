<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Brand-owned data: AI settings, wallets, transactions, promotions, FAQ.
|
| Rules applied to every table here:
| - tenant_id on every row, pointing at tenants.id.
| - Money is stored in whole cents ("minor units") as integers - never decimals.
| - Rows that belong to a user use a two-column foreign key
|   (tenant_id, user_id) -> users(tenant_id, id), so the database refuses a row
|   whose user is in another brand.
| - Allowed values (status, type, ...) are enforced by CHECK constraints, so bad
|   data cannot be stored even by mistake.
| - Text shown to players (titles, terms, FAQ) is stored per language:
|   {"en": "...", "ms": "...", "zh": "..."}.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20)->unique();
            $table->boolean('ai_enabled')->default(true);
            $table->string('persona_name');
            $table->text('persona_tone');
            $table->jsonb('languages');
            $table->string('model_main');
            $table->string('model_fallback');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('user_id');
            $table->bigInteger('balance_minor');
            $table->char('currency', 3);
            $table->string('status', 30);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->unique(['tenant_id', 'user_id']);
        });

        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_status_valid CHECK (status IN ('active', 'on_hold', 'verification_pending'))");
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_balance_not_negative CHECK (balance_minor >= 0)');

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->unsignedBigInteger('user_id');
            $table->string('type', 20);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->string('method', 40);
            $table->string('reference', 40);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
        });

        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_type_valid CHECK (type IN ('deposit', 'withdrawal'))");
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_status_valid CHECK (status IN ('completed', 'pending', 'pending_review', 'rejected'))");
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_amount_positive CHECK (amount_minor > 0)');

        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->string('code', 40);
            $table->jsonb('title');
            $table->jsonb('summary');
            $table->jsonb('terms');
            $table->unsignedInteger('bonus_percent')->nullable();
            $table->bigInteger('min_deposit_minor')->nullable();
            $table->bigInteger('max_bonus_minor')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'starts_at', 'ends_at']);
        });

        DB::statement('ALTER TABLE promotions ADD CONSTRAINT promotions_dates_valid CHECK (ends_at IS NULL OR ends_at > starts_at)');

        Schema::create('faqs', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 20);
            $table->string('slug', 60);
            $table->string('category', 30);
            $table->jsonb('question');
            $table->jsonb('answer');
            $table->jsonb('keywords');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faqs');
        Schema::dropIfExists('promotions');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('tenant_ai_settings');
    }
};
