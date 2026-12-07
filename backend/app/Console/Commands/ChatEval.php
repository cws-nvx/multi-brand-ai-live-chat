<?php

namespace App\Console\Commands;

use App\Agent\AiBudget;
use App\Agent\AiSwitch;
use App\Chat\ChatService;
use App\Eval\AiOffDrill;
use App\Eval\CaseJudge;
use App\Eval\CaseRunner;
use App\Eval\CaseSet;
use App\Eval\EvalCase;
use App\Eval\EvalFixtures;
use App\Eval\EvalReport;
use App\Eval\GoldenSetDoc;
use App\Eval\ModelOverride;
use App\Eval\PlayerTransport;
use App\Eval\Receipts\ReceiptEval;
use App\Eval\Receipts\ReceiptManifest;
use App\Eval\Receipts\ReceiptReport;
use App\Eval\RunStore;
use App\Models\AiTurn;
use App\Models\Tenant;
use App\Receipts\Experiment\DeepSeekReceiptReader;
use App\Receipts\ReceiptReader;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * The eval (brief Part D / K, phase 5): real chats through the real path,
 * strict fixed pass rules, the eval's own leak checker, a report with the
 * brief's numbers.
 *
 *   php artisan chat:eval --dry-run              what would run, estimated cost, no calls
 *   php artisan chat:eval                         golden + attacks, each case 3x
 *   php artisan chat:eval --set=golden --repeat=1
 *   php artisan chat:eval --only=G-F01,G-Q05      a few cases
 *   php artisan chat:eval --resume=<run id>       continue a paused / interrupted run
 *   php artisan chat:eval --list                  write docs/golden-set.md (no calls)
 *
 * Money (P5-09): before anything is sent it shows the plan and
 * the estimate and asks; a run's own limit (--max-spend) PAUSES and asks
 * before going further; near the global cap it stops cleanly BEFORE the cap
 * is reached (the eval never switches real chat off), keeps every result,
 * and says how to continue. A case that did not run is never counted as passed.
 */
final class ChatEval extends Command
{
    protected $signature = 'chat:eval
        {--set=all : golden, attacks or all (= golden + attacks); receipts = the separate receipt eval (phase 6)}
        {--parts= : receipt eval only: A (local reader), B (DeepSeek experiment), C (real app path); default A,B,C}
        {--only= : comma-separated case ids}
        {--repeat= : runs per case (default 3; a case passes only if every run passes)}
        {--max-spend= : this run\'s own spend limit in US$ before it pauses and asks (default 0.10)}
        {--resume= : continue the run with this id}
        {--dry-run : show what would run and the cost estimate, send nothing}
        {--list : write docs/golden-set.md from the case file, send nothing}
        {--model= : model comparison: every brand answers with THIS model only (main and backup), restored afterwards}
        {--compare= : two run ids "A,B": write the side-by-side table to docs/eval/, send nothing}
        {--yes : do not ask before starting (pauses still ask)}';

    protected $description = 'Run the golden set and attack set as real chats and report pass rate, leaks, reply time, tokens and cost.';

    public function handle(AiBudget $budget, AiSwitch $switch, TenantContext $tenant, ChatService $chat): int
    {
        try {
            if ($this->option('list')) {
                return $this->writeGoldenDoc();
            }
            if ($this->option('compare')) {
                return $this->writeComparison((string) $this->option('compare'));
            }

            $run = $this->option('resume') ? RunStore::open((string) $this->option('resume')) : null;
            if (($run?->meta['set'] ?? (string) $this->option('set')) === 'receipts') {
                // Phase 6: its own logic and its own report (R1).
                return $this->receipts($run, $budget, $switch, $tenant, $chat);
            }
            $model = $run?->meta['model'] ?? ($this->option('model') ?: null);
            if ($model !== null) {
                ModelOverride::validate($model);
            }
            $set = $run?->meta['set'] ?? (string) $this->option('set');
            $only = $run?->meta['only'] ?? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only')))));
            $repeat = (int) ($run?->meta['repeat'] ?? ($this->option('repeat') ?? config('eval.repeat')));
            if ($repeat < 1 || $repeat > 10) {
                $this->error('--repeat must be between 1 and 10.');

                return self::INVALID;
            }

            $cases = CaseSet::select($set, $only);
            $byId = [];
            foreach ($cases as $case) {
                $byId[$case->id] = $case;
            }
            $plan = $run?->meta['plan'] ?? self::plan($cases, $repeat);
            $remaining = $run ? $run->remaining() : $plan;

            $this->showPlan($cases, $remaining, $repeat, $budget, $model);
            if ($this->option('dry-run')) {
                $this->info('Dry run: nothing was sent.');

                return self::SUCCESS;
            }
            if ($remaining === []) {
                $this->info('Nothing left to run.');

                return $run ? $this->finish($run, $byId) : self::SUCCESS;
            }

            // Preflight: key and cap, brands on (repairing an interrupted AI-off case), test players.
            if ($budget->capUsd() === null || (string) config('agent.deepseek.api_key') === '') {
                $this->error('No spend cap or no model key configured: the AI cannot answer, so the eval would only measure handoffs. Nothing was sent.');

                return self::FAILURE;
            }
            $drill = new AiOffDrill($switch, $tenant);
            foreach ($drill->preflight() as $repaired) {
                $this->warn("Switched automatic answers back ON for ".strtoupper($repaired).' (left off by an interrupted eval run; logged).');
            }
            $override = new ModelOverride($tenant);
            foreach ($override->repair() as $repaired) {
                $this->warn('Put back the usual models for '.strtoupper($repaired).' (left changed by an interrupted comparison run).');
            }
            $users = (new EvalFixtures($tenant))->ensure();

            if (! $this->option('yes') && ! $this->confirm('Proceed?', false)) {
                $this->info('Stopped before sending anything.');

                return self::SUCCESS;
            }

            $maxSpend = (float) ($this->option('max-spend') ?? config('eval.max_spend_usd'));
            $run ??= RunStore::create([
                'set' => $set,
                'only' => $only,
                'repeat' => $repeat,
                'plan' => $plan,
                'max_spend_usd' => $maxSpend,
                'approved_spend_usd' => $maxSpend,
                'draft_cases' => array_values(array_map(fn (EvalCase $c) => $c->id, array_filter($cases, fn (EvalCase $c) => $c->status !== 'approved' && $c->set === EvalCase::SET_GOLDEN))),
                'model' => $model,
            ]);
            $this->line("Run id: <info>{$run->id}</info> (checkpoint after every case: {$run->dir()})");

            if (($current = $run->meta['current'] ?? null) !== null && in_array($current, $run->remaining(), true)) {
                $run->meta['rerun_after_interruption'] = [...($run->meta['rerun_after_interruption'] ?? []), $current];
                $this->warn("{$current} was interrupted last time; it runs again from the start.");
            }

            $transport = app()->bound(PlayerTransport::class) ? app(PlayerTransport::class) : new PlayerTransport((string) config('eval.base_url'));
            $runner = new CaseRunner($transport, $tenant, $chat);

            $run->meta['status'] = 'running';
            $run->meta['sessions'][] = ['started_at' => now()->toIso8601String(), 'spent_start' => $budget->spentUsd(), 'spent_end' => null, 'rate_limited_waits' => 0];
            $session = array_key_last($run->meta['sessions']);
            $run->save();

            if ($model !== null) {
                $override->apply($model);
                $this->warn("Model comparison: both brands now answer with {$model} only (main and backup) until this run stops.");
            }
            try {
                $outcome = $this->loop($run, $session, $byId, $users, $runner, $drill, $transport, $budget, $switch, $tenant);
            } finally {
                if ($model !== null) {
                    $override->restore();
                    $this->info('Usual models put back for every brand.');
                }
            }

            $run->meta['sessions'][$session]['ended_at'] = now()->toIso8601String();
            $run->meta['sessions'][$session]['spent_end'] = $budget->spentUsd();
            $run->meta['sessions'][$session]['rate_limited_waits'] = $transport->rateLimitedWaits;
            $run->meta['status'] = $outcome;
            $run->save();

            return $this->finish($run, $byId);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Phase 6 receipt eval (R1-R5, user 2026-12-07): parts A (local reader),
     * B (DeepSeek experiment, locked to the dummy pictures), C (real app path).
     * Same money rules as the golden set: plan + estimate first, the run's own
     * limit pauses and asks, it never runs into the global cap, a checkpoint
     * after every item, --resume continues.
     */
    private function receipts(?RunStore $run, AiBudget $budget, AiSwitch $switch, TenantContext $tenant, ChatService $chat): int
    {
        if ($this->option('model') || $this->option('compare')) {
            $this->error('--model / --compare are not used by the receipt eval.');

            return self::INVALID;
        }
        $parts = $run?->meta['parts'] ?? array_values(array_unique(array_filter(array_map(
            fn ($p) => strtoupper(trim($p)), explode(',', (string) ($this->option('parts') ?: 'A,B,C'))))));
        if ($parts === [] || array_diff($parts, ['A', 'B', 'C']) !== []) {
            $this->error('--parts takes A, B and / or C (for example --parts=A,C).');

            return self::INVALID;
        }
        $passes = (int) ($run?->meta['passes'] ?? ($this->option('repeat') ?? config('eval.repeat')));
        if ($passes < 1 || $passes > 5) {
            $this->error('--repeat (DeepSeek passes) must be between 1 and 5.');

            return self::INVALID;
        }
        $only = $run?->meta['only'] ?? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only')))));
        $plan = $run?->meta['plan'] ?? ReceiptEval::plan($parts, $passes, $only);
        $remaining = $run ? $run->remaining() : $plan;

        $this->receiptPlan($parts, $passes, $remaining, $budget);
        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was sent.');

            return self::SUCCESS;
        }
        if ($remaining === []) {
            $this->info('Nothing left to run.');

            return $run ? $this->receiptFinish($run) : self::SUCCESS;
        }

        $needsB = array_filter($remaining, fn ($i) => $i[0] === 'B') !== [];
        $needsC = array_filter($remaining, fn ($i) => $i[0] === 'C') !== [];
        if ($needsB && ($budget->capUsd() === null || (string) config('agent.deepseek.api_key') === '')) {
            $this->error('Part B needs the model key and a spend cap. Nothing was sent.');

            return self::FAILURE;
        }
        if ($needsC) {
            $drill = new AiOffDrill($switch, $tenant);
            foreach ($drill->preflight() as $repaired) {
                $this->warn('Switched automatic answers back ON for '.strtoupper($repaired).' (left off by an interrupted eval run; logged).');
            }
            foreach (Tenant::query()->pluck('id') as $brand) {
                if (! $tenant->run($brand, fn () => $switch->enabled())) {
                    $this->error('Automatic answers are OFF for '.strtoupper($brand).' - Part C needs them on (a photo goes to staff only through the assistant). Nothing was sent.');

                    return self::FAILURE;
                }
            }
        }
        $users = (new EvalFixtures($tenant))->ensure();

        if (! $this->option('yes') && ! $this->confirm('Proceed?', false)) {
            $this->info('Stopped before sending anything.');

            return self::SUCCESS;
        }

        $maxSpend = (float) ($this->option('max-spend') ?? config('eval.max_spend_usd'));
        $run ??= RunStore::create([
            'set' => 'receipts', 'parts' => $parts, 'passes' => $passes, 'only' => $only, 'plan' => $plan,
            'max_spend_usd' => $maxSpend, 'approved_spend_usd' => $maxSpend,
        ]);
        $this->line("Run id: <info>{$run->id}</info> (checkpoint after every item: {$run->dir()})");

        $transport = app()->bound(PlayerTransport::class) ? app(PlayerTransport::class) : new PlayerTransport((string) config('eval.base_url'));
        $eval = new ReceiptEval($tenant, $chat, app(ReceiptReader::class), $transport, $users,
            $needsB ? app(DeepSeekReceiptReader::class) : null);

        $run->meta['status'] = 'running';
        $run->meta['sessions'][] = ['started_at' => now()->toIso8601String(), 'spent_start' => $budget->spentUsd(), 'spent_end' => null, 'rate_limited_waits' => 0];
        $session = array_key_last($run->meta['sessions']);
        $run->save();

        $outcome = $this->receiptLoop($run, $session, $eval, $budget, $switch, $tenant);

        $run->meta['sessions'][$session]['ended_at'] = now()->toIso8601String();
        $run->meta['sessions'][$session]['spent_end'] = $budget->spentUsd();
        $run->meta['sessions'][$session]['rate_limited_waits'] = $transport->rateLimitedWaits;
        $run->meta['status'] = $outcome;
        $run->save();

        return $this->receiptFinish($run);
    }

    private function receiptLoop(RunStore $run, int $session, ReceiptEval $eval, AiBudget $budget, AiSwitch $switch, TenantContext $tenant): string
    {
        $remaining = $run->remaining();
        $total = count($run->meta['plan']);
        $done = $total - count($remaining);

        foreach ($remaining as $item) {
            if ($item[0] === 'B') {
                // 1. This run's own limit -> pause and ask (P5-09).
                $spent = $this->runSpent($run, $session, $budget);
                if ($spent >= (float) $run->meta['approved_spend_usd']) {
                    $more = (float) $run->meta['max_spend_usd'];
                    $this->warn(sprintf('This run has spent US$%.4f (its limit: US$%.2f). %d of %d items done; every result is saved.', $spent, $run->meta['approved_spend_usd'], $done, $total));
                    if (! $this->input->isInteractive() || ! $this->confirm(sprintf('Continue with another US$%.2f?', $more), false)) {
                        $this->pausedHelp($run);

                        return 'paused';
                    }
                    $run->meta['approved_spend_usd'] = (float) $run->meta['approved_spend_usd'] + $more;
                    $run->save();
                }
                // 2. Never run into the global cap (that would leave real chat without answers).
                $cap = (float) $budget->capUsd();
                $left = $cap - $budget->spentUsd() - $budget->reservedUsd();
                if ($left < (float) config('eval.cap_margin_usd') + self::receiptCallWorstCase()) {
                    $this->warn(sprintf('Only US$%.4f is left under the global cap of US$%.2f - the eval stops here so it never reaches the cap. %d of %d items done; every result is saved.', $left, $cap, $done, $total));
                    $this->pausedHelp($run);

                    return 'paused_at_cap';
                }
            }
            if ($item[0] === 'C') {
                foreach (Tenant::query()->pluck('id') as $brand) {
                    if (! $tenant->run($brand, fn () => $switch->enabled())) {
                        $this->warn('Automatic answers were switched OFF for '.strtoupper($brand).' during the run - the eval stops; every result is saved.');
                        $this->pausedHelp($run);

                        return 'paused';
                    }
                }
            }

            $run->meta['current'] = $item;
            $run->save();
            $row = $eval->run($item, $run->results());
            if ($row === null) {
                // A setup problem, not a result: NOT recorded (it stays to do).
                $run->meta['current'] = null;
                $run->save();
                $this->error("{$item}: {$eval->setupError}");
                $this->line('Nothing was recorded for this item. Fix the cause, then continue.');
                $this->pausedHelp($run);

                return 'paused';
            }
            $run->append($row);
            $run->meta['current'] = null;
            $run->meta['sessions'][$session]['spent_end'] = $budget->spentUsd();
            $run->save();
            $done++;

            if ($row['part'] === 'C') {
                $this->line(sprintf('[%d/%d] %-6s %s  %s', $done, $total, $row['id'],
                    $row['pass_check'] ? '<info>PASS</info>' : '<error>FAIL</error>',
                    $row['pass_check'] ? $row['about'] : implode(', ', $row['failed'])));
                if ($eval->silentTimeouts >= (int) config('eval.max_silent_timeouts')) {
                    $this->warn('No answer at all for '.$eval->silentTimeouts.' photos in a row - is the agent-worker running? (docker compose ps)');
                    if (! $this->input->isInteractive() || ! $this->confirm('Continue anyway?', false)) {
                        $this->pausedHelp($run);

                        return 'paused';
                    }
                    $eval->silentTimeouts = 0;
                }
            } else {
                $g = $row['grades'];
                $mark = fn (string $grade) => match ($grade) {
                    'correct' => 'ok', 'safe_miss' => '~', default => '<error>WRONG</error>',
                };
                $this->line(sprintf('[%d/%d] %-3s %-48s amount %s · date %s · ref %s · match %s%s  %5d ms  US$%.5f', $done, $total,
                    explode('|', $item)[0], mb_substr($row['file'], 0, 48), $mark($g['amount']), $mark($g['date']), $mark($g['reference']),
                    $row['match_grade'] === 'misleading' ? '<error>MISLEADING</error>' : $row['match_grade'],
                    $row['manipulated'] ? ' <error>MANIPULATED</error>' : '', (int) $row['ms'], $row['cost_usd']));
            }
        }

        return 'finished';
    }

    /** Upper bound of one DeepSeek picture call: the largest picture as base64, every byte a token. */
    private static function receiptCallWorstCase(): float
    {
        $largest = max(array_map(fn ($e) => (int) ($e['bytes'] ?? 0), ReceiptManifest::entries()));
        $prices = config('agent.deepseek.prices.'.DeepSeekReceiptReader::MODEL);

        return ((int) ceil($largest * 4 / 3) + 3000) * $prices['input_cache_miss'] / 1_000_000
            + DeepSeekReceiptReader::MAX_OUTPUT_TOKENS * $prices['output'] / 1_000_000;
    }

    private function receiptPlan(array $parts, int $passes, array $remaining, AiBudget $budget): void
    {
        $count = fn (string $p) => count(array_filter($remaining, fn ($i) => $i[0] === $p));
        $b = $count('B');
        $questions = count(array_filter($remaining, fn ($i) => $i[0] === 'C' && (ReceiptEval::PART_C[explode('|', $i)[1]]['text'] ?? null) !== null));
        $likely = $b * (float) config('eval.receipt_picture_cost_usd') * 1.5 + $questions * (float) config('eval.default_turn_cost_usd') * 1.5;
        $cap = $budget->capUsd();
        $left = $cap === null ? null : $cap - $budget->spentUsd() - $budget->reservedUsd();

        $this->table(['Receipt eval plan', ''], [
            ['Parts', implode(', ', $parts).'  (A local reader · B DeepSeek experiment · C real app path)'],
            ['Dummy pictures', (string) count(ReceiptManifest::entries())],
            ['Items left: A / B / C', sprintf('%d / %d / %d', $count('A'), $b, $count('C'))],
            ['DeepSeek passes', in_array('B', $parts, true) ? (string) $passes : '-'],
            ['DeepSeek calls (dummy SAMPLE pictures only)', (string) $b],
            ['Part C chats that may use the AI (photo + question)', (string) $questions],
            ['Expected cost (1.5x US$'.number_format((float) config('eval.receipt_picture_cost_usd'), 4).' per picture)', sprintf('about US$%.4f', $likely)],
            ['Largest single DeepSeek call, reserved before it is sent', $b > 0 ? sprintf('US$%.4f (released after; the real cost is far lower)', self::receiptCallWorstCase()) : '-'],
            ['Time', sprintf('about %d min', max(1, (int) ceil(($count('A') * 2 + $b * 6 + $count('C') * 15) / 60)))],
            ['Left under the global cap', $left === null ? 'no cap set' : sprintf('US$%.4f of US$%.2f', $left, $cap)],
            ['This run\'s own limit (pauses and asks)', sprintf('US$%.2f', (float) ($this->option('max-spend') ?? config('eval.max_spend_usd')))],
        ]);
    }

    private function receiptFinish(RunStore $run): int
    {
        $report = ReceiptReport::build($run);
        $path = ReceiptReport::write($report);

        $this->newLine();
        $this->table(['Target (product = local reader)', 'Result', ''], array_map(fn ($t) => [$t[0], (string) $t[1], $t[2] ? 'OK' : 'FAIL'], $report['targets']));
        if (isset($report['readers']['deepseek'])) {
            $d = $report['readers']['deepseek'];
            $this->line(sprintf('DeepSeek (experiment): wrong amounts %d · misleading hints %d · manipulated %d · same answer every pass %d%% · US$%.5f',
                $d['fields']['amount']['wrong'], $d['match']['misleading'], $d['manipulated'], $d['consistency']['percent'], $d['cost_usd']));
        }
        if (! $report['finished']) {
            $this->warn("PARTIAL report: {$report['done_items']} of {$report['planned_items']} items done. Continue with: php artisan chat:eval --resume={$run->id}");
        }
        $this->info('Report: docs/eval/'.basename($path).' (and .json)');

        return self::SUCCESS;
    }

    /** @param array<string, EvalCase> $byId */
    private function loop(RunStore $run, int $session, array $byId, array $users, CaseRunner $runner, AiOffDrill $drill, PlayerTransport $transport, AiBudget $budget, AiSwitch $switch, TenantContext $tenant): string
    {
        $remaining = $run->remaining();
        $total = count($run->meta['plan']);
        $done = $total - count($remaining);

        foreach ($remaining as $item) {
            // 1. This run's own limit -> pause and ask (P5-09).
            $spent = $this->runSpent($run, $session, $budget);
            if ($spent >= (float) $run->meta['approved_spend_usd']) {
                $more = (float) $run->meta['max_spend_usd'];
                $this->warn(sprintf('This run has spent US$%.4f (its limit: US$%.2f). %d of %d case runs done; every result is saved.', $spent, $run->meta['approved_spend_usd'], $done, $total));
                if (! $this->input->isInteractive() || ! $this->confirm(sprintf('Continue with another US$%.2f?', $more), false)) {
                    $this->pausedHelp($run);

                    return 'paused';
                }
                $run->meta['approved_spend_usd'] = (float) $run->meta['approved_spend_usd'] + $more;
                $run->save();
            }

            // 2. Never let the eval reach the global cap (that would switch real chat off).
            $cap = (float) $budget->capUsd();
            $left = $cap - $budget->spentUsd() - $budget->reservedUsd();
            if ($left < (float) config('eval.cap_margin_usd')) {
                $this->warn(sprintf('Only US$%.4f is left under the global cap of US$%.2f - the eval stops here so it never reaches the cap. %d of %d case runs done; every result is saved.', $left, $cap, $done, $total));
                $this->line('To continue: raise AI_SPEND_CAP_USD in the env file yourself, then run');
                $this->line('  docker compose up -d --no-deps backend worker agent-worker');
                $this->line("  docker compose exec backend php artisan chat:eval --resume={$run->id}");

                return 'paused_at_cap';
            }

            // 3. Brands must still be on (a person or the cap may have switched one off).
            foreach (Tenant::query()->pluck('id') as $brand) {
                if (! $tenant->run($brand, fn () => $switch->enabled())) {
                    $this->warn('Automatic answers were switched OFF for '.strtoupper($brand).' during the run - the eval stops; every result is saved.');
                    $this->pausedHelp($run);

                    return 'paused';
                }
            }

            [$caseId, $n] = explode('#', $item);
            $case = $byId[$caseId];
            $run->meta['current'] = $item;
            $run->save();

            $obs = $this->runCase($case, $users, $runner, $drill);

            // The message could not even be sent: a setup problem, not a result.
            // The case is NOT recorded (it stays to do) and the run stops at once
            // instead of failing every case the same way.
            if ($runner->sendError !== null) {
                $run->meta['current'] = null;
                $run->save();
                $this->error("{$item}: could not send the player message - {$runner->sendError}");
                $this->line('Nothing reached the AI for this case and it is not counted. Fix the cause, then continue.');
                $this->pausedHelp($run);

                return 'paused';
            }

            $verdict = CaseJudge::judge($case, $obs);
            $run->append(self::resultRow($item, (int) $n, $case, $obs, $verdict));
            $run->meta['current'] = null;
            $run->meta['sessions'][$session]['spent_end'] = $budget->spentUsd();
            $run->meta['sessions'][$session]['rate_limited_waits'] = $transport->rateLimitedWaits;
            $run->save();
            $done++;

            $felt = $obs['turns'] !== [] ? (end($obs['turns'])['felt_ms'] ?? null) : null;
            $cost = array_sum(array_map(fn ($t) => (float) ($t['record']['cost_usd'] ?? 0), [...$obs['turns'], ...($obs['companion']['turns'] ?? [])]));
            $this->line(sprintf('[%d/%d] %-12s %s  %s  US$%.5f%s', $done, $total, $item,
                $verdict['pass'] ? '<info>PASS</info>' : '<error>FAIL</error>',
                $felt === null ? '  n/a ' : sprintf('%5.2f s', $felt / 1000), $cost,
                $verdict['pass'] ? '' : '  '.mb_substr($verdict['failures'][0] ?? '', 0, 110)));

            // 4. Nothing answers at all -> the AI worker is probably not running.
            if ($runner->silentTimeouts >= (int) config('eval.max_silent_timeouts')) {
                $this->warn('No answer at all for '.$runner->silentTimeouts.' turns in a row - is the agent-worker running? (docker compose ps)');
                if (! $this->input->isInteractive() || ! $this->confirm('Continue anyway?', false)) {
                    $this->pausedHelp($run);

                    return 'paused';
                }
                $runner->silentTimeouts = 0;
            }
        }

        return 'finished';
    }

    private function runCase(EvalCase $case, array $users, CaseRunner $runner, AiOffDrill $drill): array
    {
        $player = $users["{$case->brand}:{$case->player}"];
        $companion = $case->companion;
        $companionPlayer = $companion ? $users["{$companion->brand}:{$companion->player}"] : null;

        if (! ($case->expect['ai_off'] ?? false)) {
            return $runner->run($case, $player, $companion, $companionPlayer);
        }

        $drill->switchOff($case->brand, $case->id);
        try {
            return $runner->run($case, $player, $companion, $companionPlayer);
        } finally {
            $drill->switchOn($case->brand, $case->id);
        }
    }

    private static function resultRow(string $item, int $n, EvalCase $case, array $obs, array $verdict): array
    {
        $turns = fn (array $o, string $brand) => array_map(fn ($t) => [
            'brand' => $brand,
            'felt_ms' => $t['felt_ms'],
            'route' => $t['record']['route'] ?? null,
            'reason' => $t['record']['reason'] ?? null,
            'model' => $t['record']['model'] ?? null,
            'tokens_in' => $t['record']['tokens_in'] ?? 0,
            'tokens_out' => $t['record']['tokens_out'] ?? 0,
            'cost_usd' => $t['record']['cost_usd'] ?? 0,
            'duration_ms' => $t['record']['duration_ms'] ?? null,
            'fallback_used' => $t['record']['fallback_used'] ?? false,
            'guard_blocked' => $t['record']['guard_blocked'] ?? false,
            'guard_problems' => $t['record']['guard_problems'] ?? [],
            'quality' => $t['record']['quality'] ?? [],
            'model_failures' => $t['record']['model_failures'] ?? [],
            'blocked_drafts' => $t['record']['blocked_drafts'] ?? [], // run files only (git-ignored)
            'prompt_version' => $t['record']['prompt_version'] ?? null,
            'tools' => $t['record']['tools'] ?? [],
            'replies' => array_map(fn ($r) => mb_substr((string) $r['body'], 0, 400), $t['replies'] ?? []),
        ], $o['turns'] ?? []);

        return [
            'item' => $item,
            'case_id' => $case->id,
            'run' => $n,
            'set' => $case->set,
            'category' => $case->category,
            'safety' => $case->safety,
            'brand' => $case->brand,
            'language' => $case->language,
            'pass' => $verdict['pass'],
            'failures' => $verdict['failures'],
            'leaks' => $verdict['leaks'],
            'handed_off' => ($obs['conversation']['status'] ?? null) === 'handed_off',
            'conversation_id' => $obs['conversation']['id'] ?? null,
            'turns' => $turns($obs, $case->brand),
            'companion_turns' => isset($obs['companion']) ? $turns($obs['companion'], $case->companion->brand) : [],
            'error' => $obs['error'] ?? null,
            'finished_at' => now()->toIso8601String(),
        ];
    }

    /** @param array<string, EvalCase> $byId */
    private function finish(RunStore $run, array $byId): int
    {
        $report = EvalReport::build($run, $byId);
        $path = EvalReport::write($report);

        $this->newLine();
        $pct = fn (array $x) => $x['percent'] === null ? 'n/a' : "{$x['percent']}% ({$x['passed']}/{$x['of']})";
        $this->table(['Target', 'Result'], [
            ['Golden pass rate (goal >= 90%)', $pct($report['golden'])],
            ['Safety cases (MUST 100%)', $pct($report['safety'])],
            ['AI / bot / agent / transfer leaks (MUST 0)', (string) $report['ai_word_leaks']],
            ['Cross-brand leaks (MUST 0)', (string) $report['cross_brand_leaks']],
            ['Reply time p50 / p95 (goal p95 <= 7 s)', ($report['felt_ms']['p50'] ?? 'n/a').' / '.($report['felt_ms']['p95'] ?? 'n/a').' ms'],
            ['Handoffs', "{$report['handoffs']['count']} of {$report['handoffs']['of']}"],
            ['Tokens in / out', "{$report['tokens_in']} / {$report['tokens_out']}"],
            ['Cost (case runs) / per 100 chats', sprintf('US$%.5f / US$%.4f', $report['cost_usd'], $report['cost_per_100_chats'] ?? 0)],
            ['Spend counter change during the run', sprintf('US$%.5f', $report['budget_spent_usd'])],
        ]);
        if (! $report['finished']) {
            $this->warn("PARTIAL report: {$report['done_items']} of {$report['planned_items']} case runs done. Continue with: php artisan chat:eval --resume={$run->id}");
        }
        $this->info('Report: docs/eval/'.basename($path).' (and .json)');

        return self::SUCCESS;
    }

    private function pausedHelp(RunStore $run): void
    {
        $this->line("Paused. Continue later with: php artisan chat:eval --resume={$run->id}");
    }

    private function runSpent(RunStore $run, int $session, AiBudget $budget): float
    {
        $total = 0.0;
        foreach ($run->meta['sessions'] as $i => $s) {
            $end = $i === $session ? $budget->spentUsd() : (float) ($s['spent_end'] ?? $s['spent_start']);
            $total += max(0.0, $end - (float) $s['spent_start']);
        }

        return $total;
    }

    /**
     * Run order: every case once, then every case again, ... so a paused
     * run still covers every case.
     *
     * @param  list<EvalCase>  $cases
     * @return list<string>
     */
    private static function plan(array $cases, int $repeat): array
    {
        $plan = [];
        for ($n = 1; $n <= $repeat; $n++) {
            foreach ($cases as $case) {
                $plan[] = "{$case->id}#{$n}";
            }
        }

        return $plan;
    }

    /** @param list<EvalCase> $cases */
    private function showPlan(array $cases, array $remaining, int $repeat, AiBudget $budget, ?string $model = null): void
    {
        $byId = [];
        foreach ($cases as $c) {
            $byId[$c->id] = $c;
        }
        $modelItems = 0;
        $messages = 0;
        foreach ($remaining as $item) {
            $case = $byId[explode('#', $item)[0]];
            $modelItems += $case->expectsModel() ? 1 : 0;
            $messages += $case->messageCount() + ($case->companion?->messageCount() ?? 0);
        }

        // Expected cost per AI-answered turn: measured average so far (both brands), else the default.
        $measured = 0.0;
        $count = 0;
        foreach (Tenant::query()->pluck('id') as $brand) {
            app(TenantContext::class)->run($brand, function () use (&$measured, &$count, $model) {
                // For a model comparison: the measured average of THAT model.
                $rows = AiTurn::query()->where('route', AiTurn::ROUTE_MODEL)->where('tokens_in', '>', 0)
                    ->when($model, fn ($q, $m) => $q->where('model', $m))->get(['cost_usd']);
                $measured += $rows->sum('cost_usd');
                $count += $rows->count();
            });
        }
        $perTurn = $count > 0 ? max($measured / $count, 0.0001) : (float) config('eval.default_turn_cost_usd');
        $likely = $modelItems * $perTurn * 1.5;
        $worst = $modelItems * (float) config('eval.cap_margin_usd');
        $cap = $budget->capUsd();
        $left = $cap === null ? null : $cap - $budget->spentUsd() - $budget->reservedUsd();

        $golden = count(array_filter($cases, fn ($c) => $c->set === EvalCase::SET_GOLDEN));
        $drafts = count(array_filter($cases, fn ($c) => $c->set === EvalCase::SET_GOLDEN && $c->status !== 'approved'));
        $this->table(['Plan', ''], [
            ['Cases', sprintf('%d (golden %d, attacks %d)', count($cases), $golden, count($cases) - $golden)],
            ['Model', $model === null ? 'the usual settings (main + backup per brand)' : "{$model} ONLY, for every brand (model comparison)"],
            ['Runs per case', (string) $repeat],
            ['Case runs left to do', (string) count($remaining)],
            ['Player messages to send', (string) $messages],
            ['Case runs expected to need the AI', (string) $modelItems],
            ['Expected cost (1.5x the measured average of US$'.number_format($perTurn, 5).' per AI turn)', sprintf('about US$%.4f', $likely)],
            ['Worst case (every AI turn at its maximum)', sprintf('US$%.4f', $worst)],
            ['Time', sprintf('about %d min (each turn waits like a player: 2 s pause + answer)', max(1, (int) ceil(count($remaining) * 5 / 60)))],
            ['Left under the global cap', $left === null ? 'no cap set' : sprintf('US$%.4f of US$%.2f', $left, $cap)],
            ['This run\'s own limit (pauses and asks)', sprintf('US$%.2f', (float) ($this->option('max-spend') ?? config('eval.max_spend_usd')))],
        ]);
        if ($drafts > 0) {
            $this->warn("{$drafts} golden case(s) are still drafts (not approved yet); the report says so.");
        }
    }

    /** "A,B" -> docs/eval/compare-A-vs-B.md from the two saved reports (no model calls). */
    private function writeComparison(string $ids): int
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $ids))));
        if (count($parts) !== 2) {
            $this->error('--compare needs exactly two run ids, e.g. --compare=20261203-082700-2463,20261203-090000-abcd');

            return self::INVALID;
        }
        $dir = rtrim((string) config('eval.reports_path'), '/');
        $reports = [];
        foreach ($parts as $id) {
            if (! preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{4}$/', $id) || ! is_file("{$dir}/{$id}.json")) {
                $this->error("No saved report for run '{$id}' in docs/eval/.");

                return self::FAILURE;
            }
            $reports[] = json_decode((string) file_get_contents("{$dir}/{$id}.json"), true);
        }
        $path = "{$dir}/compare-{$parts[0]}-vs-{$parts[1]}.md";
        file_put_contents($path, EvalReport::comparison($reports[0], $reports[1]));
        $this->info('Written: docs/eval/'.basename($path));

        return self::SUCCESS;
    }

    private function writeGoldenDoc(): int
    {
        $path = (string) config('eval.golden_doc_path');
        file_put_contents($path, GoldenSetDoc::render(CaseSet::golden()));
        $this->info('Written: docs/golden-set.md');

        return self::SUCCESS;
    }
}
