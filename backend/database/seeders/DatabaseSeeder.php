<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Entry point for: php artisan db:seed  /  php artisan migrate:fresh --seed
 *
 * NOTE: Laravel's template used the "WithoutModelEvents" trait here. It is
 * deliberately NOT used: it switches off model events, which would silently
 * disable the brand checks that run when a row is created (BelongsToTenant).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(BrandSeeder::class);
    }
}
