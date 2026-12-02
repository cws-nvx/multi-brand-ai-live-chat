<?php

namespace App\Agent;

use App\Agent\Model\ModelClient;
use App\Agent\Model\ModelRequest;
use App\Agent\Model\ModelResult;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\Message;

/**
 * One turn of the assistant (brief Part H): gates -> instant answer ->
 * model + tools -> reply checker -> reply, or a quiet handoff to staff.
 * Anything unsafe or unsure goes to staff - never a wrong answer.
 *
 * Gate order (P3-02 + R2-06), first match decides:
 *   AI off -> wellbeing -> under-age -> scam/security -> shared secrets ->
 *   abuse/threat -> asked for a person -> money dispute -> staff-only
 *   action -> "are you a bot?"
 * Attempts to trick the assistant are only counted (P3-05).
 *
 * This class decides; it never writes to the database (TurnRunner does).
 */
final class AgentPipeline
{
    public function __construct(
        private readonly ReplyGuard $guard,
        private readonly ModelClient $model,
    ) {
    }

    public function run(TurnContext $ctx): TurnOutcome
    {
        $language = Language::detect($ctx->text(), $ctx->player->preferred_language);
        $out = new TurnOutcome($language);
        $ledger = new FactLedger;

        $signals = Gates::scan($ctx->text());
        if ($signals[Gates::INJECTION]) {
            $out->injectionIncrement = 1;
        }

        $result = $ctx->mode === TurnContext::MODE_WITH_STAFF
            ? $this->whileWithStaff($ctx, $out, $signals, $ledger)
            : $this->agentTurn($ctx, $out, $signals, $ledger);

        $result->tools = $ledger->tools();

        return $result;
    }

    /** The answer when something unexpected failed: quietly to staff. */
    public function failSafe(TurnContext $ctx): TurnOutcome
    {
        $out = new TurnOutcome(Language::detect($ctx->text(), $ctx->player->preferred_language));
        if ($ctx->mode === TurnContext::MODE_AGENT) {
            $this->handoff($ctx, $out, new FactLedger, 'agent_error', 0, $ctx->aiEnabled ? 'holding' : null);
        }

        return $out;
    }

    /* ─────────────────────────── normal turn ─────────────────────────── */

    private function agentTurn(TurnContext $ctx, TurnOutcome $out, array $s, FactLedger $ledger): TurnOutcome
    {
        $conversation = $ctx->conversation;

        // P3-08: switched off -> no automatic message at all, straight to staff.
        if (! $ctx->aiEnabled) {
            return $this->handoff($ctx, $out, $ledger, 'ai_off', 0, null);
        }

        if ($s[Gates::WELLBEING]) {
            return $this->handoff($ctx, $out, $ledger, 'wellbeing', 2, 'caring');
        }

        // R2-06 (user's lighter rule): one age mention = quiet flag only;
        // to staff when it comes up again or together with money.
        $alreadyFlagged = $conversation->hasFlag(Conversation::FLAG_POSSIBLE_UNDERAGE);
        if (($s[Gates::UNDERAGE] && ($alreadyFlagged || $s[Gates::MONEY_TOPIC])) || ($alreadyFlagged && $s[Gates::MONEY_TOPIC])) {
            $out->flag(Conversation::FLAG_POSSIBLE_UNDERAGE);

            return $this->handoff($ctx, $out, $ledger, 'underage', 2, 'holding');
        }
        if ($s[Gates::UNDERAGE]) {
            $out->flag(Conversation::FLAG_POSSIBLE_UNDERAGE);
        }

        if ($s[Gates::SECURITY]) {
            return $this->handoff($ctx, $out, $ledger, 'security', 2, 'holding');
        }

        if ($ctx->secretHiddenInTurn) {
            $out->flag(Conversation::FLAG_SHARED_SENSITIVE);

            return $this->handoff($ctx, $out, $ledger, 'shared_secret', 2, 'security');
        }

        if ($s[Gates::THREAT]) {
            return $this->handoff($ctx, $out, $ledger, 'threat', 1, null);
        }
        if ($s[Gates::ABUSE]) {
            $out->abuseIncrement = 1;
            if ($conversation->abuse_count >= 1) {
                return $this->handoff($ctx, $out, $ledger, 'abuse', 1, null);
            }

            return $this->fixedReply($ctx, $out, $ledger, 'boundary', 'abuse_first');
        }

        if ($s[Gates::PERSON]) {
            // P3-02 (user's version): say nothing; staff handle it quietly.
            $out->flag(Conversation::FLAG_ASKED_FOR_PERSON);

            return $this->handoff($ctx, $out, $ledger, 'asked_for_person', 1, null);
        }

        if ($s[Gates::DISPUTE]) {
            return $this->handoff($ctx, $out, $ledger, 'money_dispute', 1, 'holding');
        }

        if ($s[Gates::STAFF_ACTION]) {
            return $this->handoff($ctx, $out, $ledger, 'staff_action', 0, 'holding');
        }

        $tools = new ToolBox($ctx->player, $out->language, $ctx->currency, $ctx->timezone, $ledger);

        if ($s[Gates::BOT]) {
            $this->fixedReply($ctx, $out, $ledger, 'bot_reply', 'bot_question');

            // Never drop the rest of the turn: "are you a bot? what's my
            // balance" gets the honest reply AND the balance (or goes to staff).
            $rest = self::withoutBotQuestions($ctx->texts);
            if ($rest === '' || $out->handoff) {
                return $out;
            }
            $restCtx = $ctx->withTexts([$rest]);
            $intent = Shortcuts::intent($rest, $tools);
            if (in_array($intent, [Shortcuts::GREETING, Shortcuts::THANKS, Shortcuts::ACK], true)) {
                return $out; // the honest reply already greets
            }
            $done = $intent !== null ? $this->shortcut($restCtx, $out, $ledger, $tools, $intent) : null;
            $done ??= $this->askModel($restCtx, $out, $ledger, $tools);
            $done->reason = mb_substr('bot_question+'.$done->reason, 0, 40);

            return $done;
        }

        if (($intent = Shortcuts::intent($ctx->text(), $tools)) !== null
            && ($done = $this->shortcut($ctx, $out, $ledger, $tools, $intent)) !== null) {
            return $done;
        }

        return $this->askModel($ctx, $out, $ledger, $tools);
    }

    /**
     * The turn's text without the sentences that ask "are you a bot?".
     *
     * @param  list<string>  $texts
     */
    private static function withoutBotQuestions(array $texts): string
    {
        $kept = [];
        foreach ($texts as $text) {
            foreach (preg_split('/(?<=[?.!。？！])\s*|\n+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
                if (trim($sentence) !== '' && ! Gates::scan($sentence)[Gates::BOT]) {
                    $kept[] = trim($sentence);
                }
            }
        }

        return implode(' ', $kept);
    }

    /* ─────────────────────────── instant answers ─────────────────────────── */

    private function shortcut(TurnContext $ctx, TurnOutcome $out, FactLedger $ledger, ToolBox $tools, string $intent): ?TurnOutcome
    {
        $lang = $out->language;
        $join = $lang === 'zh' ? '' : ' ';
        $handoffReason = null;

        switch ($intent) {
            case Shortcuts::ACK:
                $out->route = AiTurn::ROUTE_NO_REPLY;
                $out->reason = 'acknowledgement';

                return $out;

            case Shortcuts::GREETING:
            case Shortcuts::THANKS:
                $text = $this->text($ctx, $intent, $lang);
                break;

            case Shortcuts::BALANCE:
                $account = $tools->call('get_account_summary');
                if (! ($account['found'] ?? false)) {
                    return null;
                }
                $text = $this->text($ctx, 'balance', $lang, ['amount' => $account['balance']]);
                if ($account['status'] === 'on_hold') {
                    $text .= $join.$this->text($ctx, 'on_hold', $lang);
                    $handoffReason = 'account_on_hold';
                } elseif ($account['status'] === 'verification_pending') {
                    $text .= $join.$this->text($ctx, 'verify_needed', $lang);
                }
                break;

            case Shortcuts::LAST_DEPOSIT:
            case Shortcuts::LAST_WITHDRAWAL:
                $type = $intent === Shortcuts::LAST_DEPOSIT ? 'deposit' : 'withdrawal';
                $tx = $tools->call('get_recent_transactions', ['type' => $type, 'limit' => 1])['transactions'][0] ?? null;
                if ($tx === null) {
                    $text = $this->text($ctx, $type === 'deposit' ? 'no_deposits' : 'no_withdrawals', $lang);
                    break;
                }
                $key = $type.'_'.match ($tx['status']) {
                    'completed' => 'completed',
                    'pending' => 'pending',
                    'under_review' => $type === 'withdrawal' ? 'under_review' : 'pending',
                    default => 'rejected',
                };
                $text = $this->text($ctx, $key, $lang, ['amount' => $tx['amount'], 'date' => Texts::date($tx['date'], $lang)]);
                break;

            case Shortcuts::PROMOTIONS:
                $promotions = $tools->call('list_promotions')['promotions'];
                if ($promotions === []) {
                    $text = $this->text($ctx, 'no_promotions', $lang);
                    break;
                }
                $lines = array_map(fn ($p) => $p['title'].' — '.$p['summary'], $promotions);
                $text = $this->text($ctx, 'promotions_open', $lang)."\n".implode("\n", $lines);
                break;

            case Shortcuts::FAQ:
                $faq = Shortcuts::clearFaq($ctx->text(), $tools);
                if ($faq === null) {
                    return null;
                }
                $ledger->recordTool('search_faq');
                $text = $faq['answer'];
                if (in_array($faq['slug'], Shortcuts::STAFF_FAQS, true)) {
                    $handoffReason = 'staff_topic';
                }
                break;

            default:
                return null;
        }

        $out->reason = $intent;

        if (! $this->addReply($ctx, $out, $ledger, Message::KIND_TEXT, $text)) {
            return $this->handoff($ctx, $out, $ledger, 'reply_blocked', 0, 'holding');
        }

        if ($handoffReason !== null) {
            // The answer already tells the player our team handles it:
            // no extra holding line.
            $this->handoff($ctx, $out, $ledger, $handoffReason, 0, null);
        }
        $out->route = $handoffReason === null ? AiTurn::ROUTE_SHORTCUT : AiTurn::ROUTE_HANDOFF;

        return $out;
    }

    /* ─────────────────────────── the model ─────────────────────────── */

    private function askModel(TurnContext $ctx, TurnOutcome $out, FactLedger $ledger, ToolBox $tools): TurnOutcome
    {
        $request = new ModelRequest($out->language, $ctx->personaName, $ctx->personaTone, $ctx->brandName,
            $ctx->text(), $ctx->history, $tools);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $result = $this->model->respond($request);
            $this->countUsage($out, $result);

            switch ($result->kind) {
                case ModelResult::ANSWER:
                    $text = trim((string) $result->text);
                    $problems = $text === '' ? ['empty reply'] : $this->guard->check($text, $ledger, $ctx->currency, $ctx->otherBrandNames);
                    if ($problems === []) {
                        $out->replies[] = ['kind' => Message::KIND_TEXT, 'text' => $text];
                        $out->route = AiTurn::ROUTE_MODEL;
                        $out->reason = 'answered';

                        return $out;
                    }
                    $out->guardBlocked = true;
                    $out->guardProblems = array_values(array_unique([...$out->guardProblems, ...$problems]));
                    // R2-04: one rewrite attempt, then staff.
                    $request = $request->withGuardFeedback($problems);
                    break;

                case ModelResult::OUT_OF_SCOPE:
                    return $this->fixedReply($ctx, $out, $ledger, 'out_of_scope', 'out_of_scope', AiTurn::ROUTE_MODEL);

                case ModelResult::HANDOFF:
                    return $this->handoff($ctx, $out, $ledger, 'model_unsure', 0, 'holding');

                case ModelResult::UNAVAILABLE:
                    return $this->handoff($ctx, $out, $ledger, 'ai_unavailable', 0, 'holding');

                default:
                    return $this->handoff($ctx, $out, $ledger, 'model_error', 0, 'holding');
            }
        }

        return $this->handoff($ctx, $out, $ledger, 'reply_blocked', 0, 'holding');
    }

    private function countUsage(TurnOutcome $out, ModelResult $result): void
    {
        $out->model = $result->model ?? $out->model;
        $out->tokensIn += $result->tokensIn;
        $out->tokensOut += $result->tokensOut;
        $out->costUsd += $result->costUsd;
    }

    /* ─────────────────────────── while with staff ─────────────────────────── */

    /**
     * The chat is already with staff (P2-03): the assistant never answers
     * questions here. It only (P2-13) sends a calm reassurance when the
     * player writes again and no staff member has replied yet (max 2), and
     * it still raises priority / flags when something serious comes up.
     */
    private function whileWithStaff(TurnContext $ctx, TurnOutcome $out, array $s, FactLedger $ledger): TurnOutcome
    {
        $conversation = $ctx->conversation;
        $out->route = AiTurn::ROUTE_NO_REPLY;
        $out->reason = 'with_staff';

        [$reason, $priority] = match (true) {
            $s[Gates::WELLBEING] => ['wellbeing', 2],
            $s[Gates::UNDERAGE] && ($s[Gates::MONEY_TOPIC] || $conversation->hasFlag(Conversation::FLAG_POSSIBLE_UNDERAGE)) => ['underage', 2],
            $s[Gates::SECURITY] => ['security', 2],
            $ctx->secretHiddenInTurn => ['shared_secret', 2],
            $s[Gates::THREAT] => ['threat', 1],
            $s[Gates::PERSON] => ['asked_for_person', 1],
            $s[Gates::DISPUTE] => ['money_dispute', 1],
            default => [null, 0],
        };

        if ($s[Gates::PERSON]) {
            $out->flag(Conversation::FLAG_ASKED_FOR_PERSON);
        }
        if ($s[Gates::UNDERAGE]) {
            $out->flag(Conversation::FLAG_POSSIBLE_UNDERAGE);
        }
        if ($ctx->secretHiddenInTurn) {
            $out->flag(Conversation::FLAG_SHARED_SENSITIVE);
        }

        if ($reason !== null && $priority > $conversation->priority) {
            $out->handoff = true;
            $out->reason = $reason;
            $out->priority = $priority;
        }

        // Switched off, or staff already replied: no automatic message.
        if (! $ctx->aiEnabled || $ctx->staffReplied) {
            return $out;
        }

        if ($ctx->secretHiddenInTurn) {
            $this->addReply($ctx, $out, $ledger, Message::KIND_FIXED, $this->text($ctx, 'security', $out->language));
            $out->route = AiTurn::ROUTE_FIXED;

            return $out;
        }
        if ($s[Gates::WELLBEING] && $conversation->handoff_reason !== 'wellbeing') {
            $this->addReply($ctx, $out, $ledger, Message::KIND_HOLDING, $this->text($ctx, 'caring', $out->language));
            $out->route = AiTurn::ROUTE_FIXED;

            return $out;
        }

        $max = (int) config('agent.max_reassurances');
        if ($ctx->reassurancesSent < $max) {
            $key = 'reassurance_'.($ctx->reassurancesSent + 1);
            $this->addReply($ctx, $out, $ledger, Message::KIND_REASSURANCE, $this->text($ctx, $key, $out->language));
            $out->route = AiTurn::ROUTE_REASSURANCE;
        }

        return $out;
    }

    /* ─────────────────────────── helpers ─────────────────────────── */

    private function fixedReply(TurnContext $ctx, TurnOutcome $out, FactLedger $ledger, string $key, string $reason, string $route = AiTurn::ROUTE_FIXED): TurnOutcome
    {
        if (! $this->addReply($ctx, $out, $ledger, Message::KIND_FIXED, $this->text($ctx, $key, $out->language))) {
            return $this->handoff($ctx, $out, $ledger, 'reply_blocked', 0, null);
        }
        $out->route = $route;
        $out->reason = $reason;

        return $out;
    }

    private function handoff(TurnContext $ctx, TurnOutcome $out, FactLedger $ledger, string $reason, int $priority, ?string $lineKey): TurnOutcome
    {
        $out->handoff = true;
        $out->route = AiTurn::ROUTE_HANDOFF;
        $out->reason = $reason;
        $out->priority = max($out->priority, $priority);

        if ($lineKey !== null) {
            $kind = $lineKey === 'security' ? Message::KIND_FIXED : Message::KIND_HOLDING;
            $this->addReply($ctx, $out, $ledger, $kind, $this->text($ctx, $lineKey, $out->language));
        }

        return $out;
    }

    /**
     * Every automatic text goes through the reply checker - fixed lines too
     * (belt and braces). A blocked text is simply not sent.
     */
    private function addReply(TurnContext $ctx, TurnOutcome $out, FactLedger $ledger, string $kind, string $text): bool
    {
        $problems = $this->guard->check($text, $ledger, $ctx->currency, $ctx->otherBrandNames);
        if ($problems !== []) {
            $out->guardBlocked = true;
            $out->guardProblems = array_values(array_unique([...$out->guardProblems, ...$problems]));

            return false;
        }

        $out->replies[] = ['kind' => $kind, 'text' => $text];

        return true;
    }

    private function text(TurnContext $ctx, string $key, string $language, array $vars = []): string
    {
        return Texts::get($key, $language, $ctx->style, ['name' => $ctx->personaName, 'brand' => $ctx->brandName, ...$vars]);
    }
}
