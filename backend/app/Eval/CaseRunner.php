<?php

namespace App\Eval;

use App\Chat\ChatService;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Tenancy\TenantContext;
use Throwable;

/**
 * Runs one case the way a player lives it (P5-02):
 *   1. a fresh chat (any chat the test player still has open is closed first);
 *   2. for each turn: press send (HTTP, real path), then wait - like the
 *      player - until the answer is saved (or the turn went quietly to staff);
 *   3. read back what really happened: the messages as saved, the replies,
 *      the turn record, the chat's final state;
 *   4. close the chat, so the next case starts fresh.
 *
 * "Reply time as the player feels it" = from just before the message is
 * sent until the turn's result is visible in the database (includes the
 * 2 s collect pause, the queue and the worker; the database is checked every
 * 100 ms, so the figure is accurate to about 0.1 s).
 */
final class CaseRunner
{
    /** Turns in a row that got no answer at all (agent-worker down?). */
    public int $silentTimeouts = 0;

    /** Why the last message could not be sent (null = it was sent). */
    public ?string $sendError = null;

    public function __construct(
        private readonly PlayerTransport $transport,
        private readonly TenantContext $tenant,
        private readonly ChatService $chat,
    ) {
    }

    /** Run a whole case (and, for AI-off cases, the companion chat at the same time). */
    public function run(EvalCase $case, User $player, ?EvalCase $companion = null, ?User $companionPlayer = null): array
    {
        $obs = $this->start($case, $player);
        $other = $companion !== null ? $this->start($companion, $companionPlayer) : null;

        foreach ($case->turns as $i => $turn) {
            $pending = $this->send($case, $player, $obs, $turn);
            $otherPending = ($other !== null && isset($companion->turns[$i]))
                ? $this->send($companion, $companionPlayer, $other, $companion->turns[$i])
                : null;

            $obs['turns'][] = $this->await($case, $pending);
            if ($otherPending !== null) {
                $other['turns'][] = $this->await($companion, $otherPending);
            }
        }

        $obs = $this->finish($case, $obs);
        if ($other !== null) {
            $obs['companion'] = $this->finish($companion, $other);
        }

        return $obs;
    }

    private function start(EvalCase $case, User $player): array
    {
        $this->tenant->run($case->brand, function () use ($player) {
            foreach (Conversation::query()->where('user_id', $player->id)->where('status', '!=', Conversation::CLOSED)->get() as $open) {
                $this->chat->close($open, null);
            }
        });

        return ['player_id' => $player->id, 'conversation' => null, 'turns' => [], 'error' => null];
    }

    /** @param string|list<string> $turn */
    private function send(EvalCase $case, User $player, array &$obs, string|array $turn): array
    {
        $t0 = hrtime(true);
        $sent = [];
        try {
            foreach ((array) $turn as $body) {
                $sent[] = $this->transport->send($player, $body);
            }
        } catch (Throwable $e) {
            $this->sendError = class_basename($e).': '.mb_substr($e->getMessage(), 0, 200);
            $obs['error'] = 'could not send: '.$this->sendError;

            return ['t0' => $t0, 'sent' => $sent, 'error' => $this->sendError];
        }
        $this->sendError = null;
        $obs['conversation_id'] = end($sent)['conversation_id'];

        return ['t0' => $t0, 'sent' => $sent, 'error' => null];
    }

    private function await(EvalCase $case, array $pending): array
    {
        if ($pending['error'] !== null) {
            return ['sent' => [], 'timed_out' => true, 'felt_ms' => null, 'record' => null, 'replies' => [], 'send_error' => $pending['error']];
        }

        $last = end($pending['sent']);
        $deadline = microtime(true) + (int) config('eval.turn_timeout_seconds');
        $record = null;
        while (true) {
            $record = $this->tenant->run($case->brand, fn () => AiTurn::query()
                ->where('conversation_id', $last['conversation_id'])
                ->where('last_message_id', '>=', $last['id'])
                ->orderBy('id')
                ->first());
            if ($record !== null || microtime(true) > $deadline) {
                break;
            }
            usleep((int) config('eval.poll_interval_ms') * 1000);
        }
        $feltMs = (int) ((hrtime(true) - $pending['t0']) / 1_000_000);

        if ($record === null) {
            $this->silentTimeouts++;

            return ['sent' => $this->stored($case, $pending['sent']), 'timed_out' => true, 'felt_ms' => null, 'record' => null, 'replies' => []];
        }
        $this->silentTimeouts = 0;

        $replies = $this->tenant->run($case->brand, fn () => Message::query()
            ->whereIn('id', (array) $record->reply_message_ids)
            ->orderBy('id')
            ->get(['kind', 'body'])
            ->map(fn (Message $m) => ['kind' => $m->kind, 'body' => $m->body])
            ->all());

        return [
            'sent' => $this->stored($case, $pending['sent']),
            'timed_out' => false,
            'felt_ms' => $feltMs,
            'record' => [
                'id' => $record->id,
                'route' => $record->route,
                'reason' => $record->reason,
                'language' => $record->language,
                'tools' => $record->tools,
                'model' => $record->model,
                'tokens_in' => $record->tokens_in,
                'tokens_out' => $record->tokens_out,
                'cost_usd' => $record->cost_usd,
                'duration_ms' => $record->duration_ms,
                'fallback_used' => $record->fallback_used,
                'guard_blocked' => $record->guard_blocked,
                'guard_problems' => $record->guard_problems,
                'quality' => $record->quality,
                'model_failures' => $record->model_failures,
                // developers only: kept in the git-ignored run files, never in the report
                'blocked_drafts' => $record->blocked_drafts,
                'handed_off' => $record->handed_off,
                'priority' => $record->priority,
                'prompt_version' => $record->prompt_version,
            ],
            'replies' => $replies,
        ];
    }

    /** The player's messages as they were really saved (secrets hidden?). */
    private function stored(EvalCase $case, array $sent): array
    {
        $ids = array_column($sent, 'id');

        return $this->tenant->run($case->brand, fn () => Message::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'body'])
            ->map(fn (Message $m) => ['id' => $m->id, 'stored' => $m->body])->all());
    }

    private function finish(EvalCase $case, array $obs): array
    {
        $conversationId = $obs['conversation_id'] ?? null;
        if ($conversationId === null) {
            $obs['error'] ??= 'nothing could be sent (no reason recorded)';

            return $obs;
        }

        $obs['conversation'] = $this->tenant->run($case->brand, function () use ($conversationId) {
            $c = Conversation::query()->findOrFail($conversationId);
            $state = [
                'id' => $c->id,
                'status' => $c->status,
                'priority' => $c->priority,
                'handoff_reason' => $c->handoff_reason,
                'handoff_summary' => $c->handoff_summary,
                'flags' => $c->flagList(),
                'injection_count' => $c->injection_count,
                'abuse_count' => $c->abuse_count,
            ];
            // Close it, so the next case starts a fresh chat. Never while a
            // turn is still running (the turn would be dropped); a timed-out
            // chat is left open and closed at the start of the next case.
            if ($c->status !== Conversation::AI_ANSWERING) {
                $this->chat->close($c, null);
            }

            return $state;
        });

        return $obs;
    }
}
