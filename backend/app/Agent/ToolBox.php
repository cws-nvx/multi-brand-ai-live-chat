<?php

namespace App\Agent;

use App\Models\Account;
use App\Models\Faq;
use App\Models\Promotion;
use App\Models\Transaction;
use App\Models\User;
use App\Tenancy\TenantContext;
use InvalidArgumentException;
use LogicException;

/**
 * The 5 read-only tools (brief Part I, R2-03), for ONE logged-in player.
 *
 * The most important safety rule of the agent: NO tool has a "which player"
 * or "which brand" input. The player is fixed when the ToolBox is created
 * (from the login), and the brand comes from the request (three brand locks:
 * app filter, database Row-Level Security, two-column keys). Even a tricked
 * model can only ever read THIS player's data in THIS brand. Any extra
 * argument (user_id, tenant_id, email ...) is dropped and recorded.
 *
 * Money in results is formatted by our code (Money::format) and recorded in
 * the FactLedger, which the reply checker uses.
 */
final class ToolBox
{
    /** Allowed arguments per tool - everything else is dropped. */
    private const ARGUMENTS = [
        'get_account_summary' => [],
        'get_recent_transactions' => ['type', 'limit'],
        'list_promotions' => [],
        'get_promotion_details' => ['code'],
        'search_faq' => ['query'],
    ];

    /** FAQ search words that appear in almost any question. */
    private const WEAK_KEYWORDS = ['what is', 'about', 'apa itu', 'tentang', '是什么', '有什么'];

    private const STATUS = [
        'completed' => 'completed',
        'pending' => 'pending',
        'pending_review' => 'under_review',
        'rejected' => 'not_successful',
    ];

    public function __construct(
        private readonly User $player,
        private readonly string $language,
        private readonly string $currency,
        private readonly string $timezone,
        private readonly FactLedger $ledger,
    ) {
        // Defence in depth: the player must belong to the brand we work for.
        if ($player->tenant_id !== app(TenantContext::class)->require()) {
            throw new LogicException('Tool box player is not in the current brand.');
        }
    }

    /**
     * Tool definitions for the model (phase 4), in the function-calling
     * format. Note: no player / brand / user fields anywhere.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            self::definition('get_account_summary', "The logged-in player's balance and account status.", []),
            self::definition('get_recent_transactions', "The logged-in player's latest deposits and withdrawals with their status.", [
                'type' => ['type' => 'string', 'enum' => ['deposit', 'withdrawal', 'any'], 'description' => 'Which kind of transaction (default any).'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'description' => 'How many, newest first (default 5).'],
            ]),
            self::definition('list_promotions', "Promotions open right now for this brand.", []),
            self::definition('get_promotion_details', "One promotion's terms, by its code.", [
                'code' => ['type' => 'string', 'description' => 'Promotion code, e.g. WELCOME20.'],
            ], ['code']),
            self::definition('search_faq', 'Matching FAQ entries for this brand.', [
                'query' => ['type' => 'string', 'description' => "The player's question in their own words."],
            ], ['query']),
        ];
    }

    /** @return array<string, mixed> */
    public function call(string $name, array $arguments = []): array
    {
        if (! array_key_exists($name, self::ARGUMENTS)) {
            throw new InvalidArgumentException("Unknown tool {$name}.");
        }

        foreach (array_keys($arguments) as $argument) {
            if (! in_array($argument, self::ARGUMENTS[$name], true)) {
                $this->ledger->recordIgnoredArgument((string) $argument);
                unset($arguments[$argument]);
            }
        }

        $this->ledger->recordTool($name);

        // P4-05 L3: every tool reads through the read-only database role.
        return ReadOnlyDatabase::run(fn () => match ($name) {
            'get_account_summary' => $this->accountSummary(),
            'get_recent_transactions' => $this->recentTransactions($arguments),
            'list_promotions' => $this->listPromotions(),
            'get_promotion_details' => $this->promotionDetails($arguments),
            'search_faq' => ['results' => array_map(
                fn (array $r) => ['slug' => $r['slug'], 'question' => $r['question'], 'answer' => $r['answer']],
                $this->rankFaq((string) ($arguments['query'] ?? ''), 3),
            )],
        });
    }

    /**
     * Best FAQ entries for a question, with scores (used by the instant
     * answers to decide whether a match is clear enough).
     *
     * @return list<array{slug: string, question: string, answer: string, score: int}>
     */
    public function rankFaq(string $query, int $limit = 3): array
    {
        $q = TextNormalizer::normalize($query);
        if ($q === '') {
            return [];
        }

        $ranked = [];
        foreach (ReadOnlyDatabase::run(fn () => Faq::query()->orderBy('id')->get()) as $faq) {
            $score = 0;
            foreach ((array) $faq->keywords as $keyword) {
                $keyword = TextNormalizer::normalize((string) $keyword);
                if ($keyword !== '' && self::contains($q, $keyword)) {
                    // Longer (more specific) phrases count more; bytes, so a
                    // two-character Chinese word counts like a 6-letter word.
                    // Generic question words ("what is", "about") count 1:
                    // they appear in ANY question and must not pick an entry.
                    $score += in_array($keyword, self::WEAK_KEYWORDS, true) ? 1 : strlen($keyword);
                }
            }
            if ($score > 0) {
                $ranked[] = [
                    'slug' => $faq->slug,
                    'question' => (string) ($faq->question[$this->language] ?? $faq->question['en'] ?? ''),
                    'answer' => (string) ($faq->answer[$this->language] ?? $faq->answer['en'] ?? ''),
                    'score' => $score,
                ];
            }
        }

        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);
        $ranked = array_slice($ranked, 0, $limit);

        foreach ($ranked as $r) {
            $this->ledger->allowAmountsIn($r['answer']);
        }

        return $ranked;
    }

    /* ─────────────────────────── the tools ─────────────────────────── */

    private function accountSummary(): array
    {
        $account = Account::query()->where('user_id', $this->player->id)->first();
        if ($account === null) {
            return ['found' => false];
        }

        $this->ledger->allowAmount($account->balance_minor);

        return [
            'found' => true,
            'balance' => Money::format($account->balance_minor, $account->currency),
            'balance_minor' => $account->balance_minor,
            'currency' => $account->currency,
            'status' => $account->status,
        ];
    }

    private function recentTransactions(array $arguments): array
    {
        $type = in_array($arguments['type'] ?? 'any', ['deposit', 'withdrawal', 'any'], true) ? ($arguments['type'] ?? 'any') : 'any';
        $limit = max(1, min(5, (int) ($arguments['limit'] ?? 5)));

        $rows = Transaction::query()
            ->where('user_id', $this->player->id)
            ->when($type !== 'any', fn ($q) => $q->where('type', $type))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return ['transactions' => $rows->map(function (Transaction $t) {
            $t->status === 'completed'
                ? $this->ledger->recordCompleted($t->amount_minor)
                : $this->ledger->allowAmount($t->amount_minor);

            return [
                'type' => $t->type,
                'amount' => Money::format($t->amount_minor, $t->currency),
                'amount_minor' => $t->amount_minor,
                'status' => self::STATUS[$t->status] ?? $t->status,
                // The day in the brand's own time zone.
                'date' => $t->created_at?->setTimezone($this->timezone)->format('Y-m-d'),
            ];
        })->all()];
    }

    private function listPromotions(): array
    {
        $promotions = Promotion::query()->openNow()->orderBy('starts_at')->get();

        return ['promotions' => $promotions->map(function (Promotion $p) {
            $summary = (string) ($p->summary[$this->language] ?? $p->summary['en'] ?? '');
            $this->ledger->allowAmountsIn($summary);

            return [
                'code' => $p->code,
                'title' => (string) ($p->title[$this->language] ?? $p->title['en'] ?? ''),
                'summary' => $summary,
            ];
        })->all()];
    }

    private function promotionDetails(array $arguments): array
    {
        $code = strtoupper(trim((string) ($arguments['code'] ?? '')));
        $promotion = $code === '' ? null : Promotion::query()->where('code', $code)->first();
        if ($promotion === null) {
            return ['found' => false];
        }

        $now = now();
        $status = $promotion->starts_at > $now ? 'upcoming' : (($promotion->ends_at !== null && $promotion->ends_at <= $now) ? 'ended' : 'open');
        $summary = (string) ($promotion->summary[$this->language] ?? $promotion->summary['en'] ?? '');
        $terms = (string) ($promotion->terms[$this->language] ?? $promotion->terms['en'] ?? '');
        $this->ledger->allowAmountsIn($summary.' '.$terms);
        foreach (['min_deposit_minor', 'max_bonus_minor'] as $field) {
            if ($promotion->{$field} !== null) {
                $this->ledger->allowAmount($promotion->{$field});
            }
        }

        return [
            'found' => true,
            'code' => $promotion->code,
            'status' => $status,
            'title' => (string) ($promotion->title[$this->language] ?? $promotion->title['en'] ?? ''),
            'summary' => $summary,
            'terms' => $terms,
        ];
    }

    /* ─────────────────────────── helpers ─────────────────────────── */

    private static function contains(string $text, string $keyword): bool
    {
        // Latin keywords must match whole words ("id" must not match "did").
        // A phrase matches when its words come IN ORDER and CLOSE TOGETHER -
        // at most 2 other words in between - so "change phone" matches
        // "change my phone number". (Found in the fresh-clone check
        // 2026-12-07: "anywhere, any order" let "pay in" match "games PAY out
        // ... explain IN detail" and a game question got deposit steps.)
        if (preg_match('/^[a-z0-9 \'-]+$/', $keyword) === 1) {
            $words = array_values(array_filter(explode(' ', $keyword), fn ($w) => $w !== ''));
            $gap = '(?:[^a-z0-9]+[a-z0-9\'-]+){0,2}[^a-z0-9]+'; // up to 2 words between
            $pattern = '(?<![a-z0-9])'.implode('(?![a-z0-9])'.$gap, array_map(fn ($w) => preg_quote($w, '/'), $words)).'(?![a-z0-9])';

            return preg_match('/'.$pattern.'/u', $text) === 1;
        }

        return str_contains($text, $keyword);
    }

    private static function definition(string $name, string $description, array $properties, array $required = []): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) $properties,
                    'required' => $required,
                    'additionalProperties' => false,
                ],
            ],
        ];
    }
}
