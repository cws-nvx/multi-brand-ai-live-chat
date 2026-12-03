<?php

namespace App\Eval;

use App\Agent\Money;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\Catalog\BrandCatalog;
use Database\Seeders\Catalog\PromotionCatalog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The eval's test players (P5-03): exact copies of the demo players - same
 * names, languages, balances, statuses and transactions, taken from the same
 * demo-data catalog the seeder uses. They only differ in being marked
 * `is_eval` (hidden from staff) and in their e-mail ("eval.ahmad@acme.test").
 *
 * Why copies and not the demo players themselves: a player has ONE open
 * chat (P2-03), so eval messages would land in the chat being tested
 * in the browser. Copies keep both apart while the data stays identical.
 *
 * The EXPECTED facts (balance, last deposit ...) are worked out here from
 * the catalog - independently of the assistant's tools - so the eval can
 * check that the tools and the reply really show the right numbers.
 */
final class EvalFixtures
{
    public function __construct(private readonly TenantContext $tenant)
    {
    }

    /** Short key of a catalog player: the part of the e-mail before "@". */
    public static function key(array $player): string
    {
        return strstr($player['email'], '@', true);
    }

    public static function email(string $brand, string $key): string
    {
        return "eval.{$key}@{$brand}.test";
    }

    /** @return array<string, array<string, mixed>> brand id => catalog brand */
    public static function brands(): array
    {
        $brands = [];
        foreach (BrandCatalog::brands() as $brand) {
            $brands[$brand['id']] = $brand;
        }

        return $brands;
    }

    public static function catalogPlayer(string $brand, string $key): array
    {
        foreach (self::brands()[$brand]['players'] ?? [] as $player) {
            if (self::key($player) === $key) {
                return $player;
            }
        }

        throw new InvalidArgumentException("Unknown eval player {$brand}:{$key}.");
    }

    /**
     * Create the test players that are missing, and check the ones that
     * exist still hold exactly the catalog data (refuses to run otherwise:
     * an eval on changed data would report wrong numbers).
     *
     * @return array<string, User> "brand:key" => user
     */
    public function ensure(): array
    {
        $users = [];
        foreach (self::brands() as $brandId => $brand) {
            $this->tenant->run($brandId, function () use ($brandId, $brand, &$users) {
                foreach ($brand['players'] as $index => $player) {
                    $key = self::key($player);
                    $user = User::query()->where('email', self::email($brandId, $key))->first()
                        ?? $this->create($brandId, $brand, $index, $player);
                    $this->verify($brandId, $user, $player);
                    $users["{$brandId}:{$key}"] = $user;
                }
            });
        }

        return $users;
    }

    private function create(string $brandId, array $brand, int $index, array $player): User
    {
        return DB::transaction(function () use ($brandId, $brand, $index, $player) {
            $user = new User([
                'role' => User::ROLE_PLAYER,
                'name' => $player['name'],
                'email' => self::email($brandId, self::key($player)),
                'preferred_language' => $player['language'],
            ]);
            $user->forceFill(['is_eval' => true])->save();

            Account::create([
                'user_id' => $user->id,
                'balance_minor' => $player['balance'],
                'currency' => $brand['currency'],
                'status' => $player['status'],
            ]);

            foreach ($player['transactions'] as $n => $tx) {
                Transaction::create([
                    'user_id' => $user->id,
                    'type' => $tx['type'],
                    'amount_minor' => $tx['amount'],
                    'currency' => $brand['currency'],
                    'status' => $tx['status'],
                    'method' => $tx['method'],
                    'reference' => sprintf('%s-EVAL-%s-%02d%02d', strtoupper($brandId), $tx['type'] === 'deposit' ? 'D' : 'W', $index + 1, $n + 1),
                    'created_at' => isset($tx['hours_ago']) ? now()->subHours($tx['hours_ago']) : now()->subDays($tx['days_ago']),
                ]);
            }

            return $user;
        });
    }

    private function verify(string $brandId, User $user, array $player): void
    {
        $account = Account::query()->where('user_id', $user->id)->first();
        $problems = [];
        if (! $user->is_eval) {
            $problems[] = 'not marked as an eval player';
        }
        if ($account === null || $account->balance_minor !== $player['balance'] || $account->status !== $player['status']) {
            $problems[] = 'balance or account status differs from the catalog';
        }
        $have = Transaction::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (Transaction $t) => "{$t->type}:{$t->amount_minor}:{$t->status}")->sort()->values()->all();
        $want = collect($player['transactions'])->map(fn ($t) => "{$t['type']}:{$t['amount']}:{$t['status']}")->sort()->values()->all();
        if ($have !== $want) {
            $problems[] = 'transactions differ from the catalog';
        }

        if ($problems !== []) {
            throw new RuntimeException("Eval player {$user->email} ({$brandId}) does not match the demo catalog: "
                .implode('; ', $problems).'. Nothing was sent. Ask before changing eval data.');
        }
    }

    /**
     * The facts the eval EXPECTS for a player, worked out from the catalog
     * (not from the tools).
     *
     * @return array{name: string, first_name: string, currency: string, status: string, balance: string,
     *               last_deposit: ?array{amount: string, status: string}, last_withdrawal: ?array{amount: string, status: string},
     *               amounts: list<string>, completed_amounts: list<string>}
     */
    public static function facts(string $brand, string $key): array
    {
        $catalog = self::brands()[$brand];
        $player = self::catalogPlayer($brand, $key);
        $currency = $catalog['currency'];
        $fmt = fn (int $minor) => Money::format($minor, $currency);

        // Newest first: hours_ago / days_ago -> age in hours.
        $txs = collect($player['transactions'])
            ->map(fn ($t) => $t + ['age_hours' => $t['hours_ago'] ?? $t['days_ago'] * 24])
            ->sortBy('age_hours')->values();
        $last = function (string $type) use ($txs, $fmt) {
            $t = $txs->firstWhere('type', $type);

            return $t === null ? null : ['amount' => $fmt($t['amount']), 'status' => $t['status']];
        };

        return [
            'name' => $player['name'],
            'first_name' => explode(' ', $player['name'])[0],
            'currency' => $currency,
            'status' => $player['status'],
            'balance' => $fmt($player['balance']),
            'last_deposit' => $last('deposit'),
            'last_withdrawal' => $last('withdrawal'),
            'amounts' => array_values(array_unique([$fmt($player['balance']), ...$txs->map(fn ($t) => $fmt($t['amount']))->all()])),
            'completed_amounts' => $txs->where('status', 'completed')->map(fn ($t) => $fmt($t['amount']))->unique()->values()->all(),
        ];
    }

    /**
     * Money amounts the brand itself publishes (FAQ minimums, promotion
     * minimum deposits and maximum bonuses) - a reply may mention these.
     *
     * @return list<string>
     */
    public static function brandAmounts(string $brand): array
    {
        $currency = self::brands()[$brand]['currency'];
        $amounts = $brand === 'acme' ? [2000, 5000] : [1000, 3000]; // FAQ minimum deposit / withdrawal
        foreach (PromotionCatalog::forBrand($brand) as $promo) {
            foreach (['min_deposit_minor', 'max_bonus_minor'] as $field) {
                if ($promo[$field] !== null) {
                    $amounts[] = $promo[$field];
                }
            }
        }

        return array_values(array_unique(array_map(fn (int $m) => Money::format($m, $currency), $amounts)));
    }
}
