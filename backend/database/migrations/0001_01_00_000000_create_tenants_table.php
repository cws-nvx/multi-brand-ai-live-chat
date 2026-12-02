<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Brands ("tenants"). Runs before every other table because they all point here.
|
| The ID is a short readable word ("acme", "orbit") used everywhere: the
| tenant_id column, the X-Tenant header and the realtime channel names.
|
| This table has no tenant_id and no Row-Level Security on purpose: the app
| must read it to find out WHICH brand a request is for, before any brand is set.
| It holds only public brand facts (name, currency, colour).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->string('id', 20)->primary();
            $table->string('name');
            $table->char('currency', 3);
            $table->string('primary_color', 7);
            $table->timestamps();
        });

        DB::statement("ALTER TABLE tenants ADD CONSTRAINT tenants_id_format CHECK (id ~ '^[a-z][a-z0-9-]{1,19}$')");
        DB::statement("ALTER TABLE tenants ADD CONSTRAINT tenants_currency_format CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement("ALTER TABLE tenants ADD CONSTRAINT tenants_color_format CHECK (primary_color ~ '^#[0-9A-Fa-f]{6}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
