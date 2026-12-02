<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Faq;
use App\Models\Promotion;
use App\Models\Tenant;
use App\Models\TenantAiSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\Catalog\BrandCatalog;
use Database\Seeders\Catalog\FaqCatalog;
use Database\Seeders\Catalog\PromotionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Loads the dummy demo data for both brands.
 *
 * Safety:
 * - Refuses to run if brands already exist (never duplicates or overwrites).
 *   For a clean demo database: php artisan migrate:fresh --seed
 * - Everything is written inside one database transaction: all or nothing.
 * - Each brand's data is written while working AS that brand, so the same
 *   three locks that protect reads also check every write.
 */
class BrandSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        if (Tenant::query()->exists()) {
            $this->command?->warn('Brands already exist - nothing seeded. For a clean demo database run: php artisan migrate:fresh --seed');

            return;
        }

        DB::transaction(function () use ($context) {
            foreach (BrandCatalog::brands() as $brand) {
                Tenant::create([
                    'id' => $brand['id'],
                    'name' => $brand['name'],
                    'currency' => $brand['currency'],
                    'primary_color' => $brand['primary_color'],
                ]);

                $context->run($brand['id'], fn () => $this->seedBrand($brand));
            }
        });

        $this->command?->info('Seeded brands: '.implode(', ', array_column(BrandCatalog::brands(), 'id')));
    }

    private function seedBrand(array $brand): void
    {
        TenantAiSetting::create($brand['ai']);

        foreach ($brand['staff'] as $staff) {
            User::create([
                'role' => User::ROLE_STAFF,
                'name' => $staff['name'],
                'email' => $staff['email'],
                'preferred_language' => 'en',
            ]);
        }

        foreach ($brand['players'] as $index => $player) {
            $user = User::create([
                'role' => User::ROLE_PLAYER,
                'name' => $player['name'],
                'email' => $player['email'],
                'preferred_language' => $player['language'],
            ]);

            Account::create([
                'user_id' => $user->id,
                'balance_minor' => $player['balance'],
                'currency' => $brand['currency'],
                'status' => $player['status'],
            ]);

            foreach ($player['transactions'] as $n => $tx) {
                $when = isset($tx['hours_ago']) ? now()->subHours($tx['hours_ago']) : now()->subDays($tx['days_ago']);

                Transaction::create([
                    'user_id' => $user->id,
                    'type' => $tx['type'],
                    'amount_minor' => $tx['amount'],
                    'currency' => $brand['currency'],
                    'status' => $tx['status'],
                    'method' => $tx['method'],
                    'reference' => sprintf('%s-%s-%02d%02d', strtoupper($brand['id']), $tx['type'] === 'deposit' ? 'D' : 'W', $index + 1, $n + 1),
                    'created_at' => $when,
                ]);
            }
        }

        foreach (PromotionCatalog::forBrand($brand['id']) as $promo) {
            Promotion::create([
                'code' => $promo['code'],
                'title' => $promo['title'],
                'summary' => $promo['summary'],
                'terms' => $promo['terms'],
                'bonus_percent' => $promo['bonus_percent'],
                'min_deposit_minor' => $promo['min_deposit_minor'],
                'max_bonus_minor' => $promo['max_bonus_minor'],
                'starts_at' => now()->addDays($promo['starts_days']),
                'ends_at' => now()->addDays($promo['ends_days']),
            ]);
        }

        foreach (FaqCatalog::forBrand($brand['id']) as $faq) {
            Faq::create($faq);
        }
    }
}
