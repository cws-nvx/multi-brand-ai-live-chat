<?php

namespace App\Agent;

use App\Chat\ChatService;
use App\Models\AiTurn;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\TenantAiSetting;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs ONE turn for a chat (P3-01):
 *
 *  1. claim  - only the job of the LATEST player message proceeds (messages
 *              sent close together become one turn); only one turn per chat
 *              at a time; the turn takes every unanswered player message;
 *  2. decide - AgentPipeline (no database writes, no locks held);
 *  3. commit - if a staff member replied in the meantime, the automatic
 *              answer is DROPPED (staff win); otherwise store the replies,
 *              status, priority, summary, flags and the turn record (R2-09);
 *  4. announce - realtime events after the commit; handoff alert to staff
 *              only (silent for the player).
 *
 * Any unexpected error -> quietly to staff with the holding line, never a
 * stuck chat.
 */
final class TurnRunner
{
    public const DONE = 'done';

    public const BUSY = 'busy';

    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly ChatService $chat,
        private readonly AgentPipeline $pipeline,
        private readonly AiSwitch $switch,
        private readonly TenantContext $tenant,
    ) {
    }

    public function run(int $conversationId, int $triggerMessageId): string
    {
        $started = hrtime(true);

        $claim = $this->claim($conversationId, $triggerMessageId);
        if (is_string($claim)) {
            return $claim;
        }
        if (isset($claim['recover'])) {
            $this->emergencyHandoff($claim['recover'], new \RuntimeException('Turn interrupted (worker stopped mid-turn); recovered on re-delivery.'), withHoldingLine: true);

            return self::DONE;
        }

        try {
            $ctx = $this->context($claim['conversation'], $claim['messages'], $claim['mode']);
        } catch (Throwable $e) {
            $this->emergencyHandoff($claim['conversation'], $e);

            return self::DONE;
        }

        try {
            $outcome = $this->pipeline->run($ctx);
        } catch (Throwable $e) {
            Log::error('Agent turn failed; handed to staff safely.', [
                'conversation_id' => $conversationId,
                'error' => $e::class.': '.$e->getMessage(),
            ]);
            $outcome = $this->pipeline->failSafe($ctx);
        }

        $this->commit($ctx, $claim['messages'], $outcome, $started);

        if ($outcome->costUsd > 0) {
            $this->switch->enforceSpendCap();
        }

        return self::DONE;
    }

    /**
     * @return string|array{conversation: Conversation, messages: \Illuminate\Support\Collection<int, Message>, mode: string}
     */
    private function claim(int $conversationId, int $triggerMessageId): string|array
    {
        return DB::transaction(function () use ($conversationId, $triggerMessageId) {
            $conversation = Conversation::query()->whereKey($conversationId)->lockForUpdate()->first();
            if ($conversation === null || $conversation->isClosed()) {
                return self::SKIPPED;
            }

            $latest = (int) Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('sender_type', Message::FROM_USER)
                ->max('id');

            // A newer message arrived: its own job will answer all of them.
            if ($latest !== $triggerMessageId) {
                return self::SKIPPED;
            }
            if ($conversation->turn_cursor_message_id !== null && $conversation->turn_cursor_message_id >= $triggerMessageId) {
                // The queue re-delivered the job of a turn that crashed mid-way
                // (e.g. the worker restarted): the player is still waiting ->
                // hand over to staff instead of leaving them unanswered.
                if ($conversation->status === Conversation::AI_ANSWERING && $this->isStale($conversation)) {
                    return ['recover' => $conversation];
                }

                return self::SKIPPED;
            }

            // One turn at a time; a turn older than the stale limit is treated as crashed.
            if ($conversation->status === Conversation::AI_ANSWERING && ! $this->isStale($conversation)) {
                return self::BUSY;
            }

            $messages = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('sender_type', Message::FROM_USER)
                ->when($conversation->turn_cursor_message_id, fn ($q, $cursor) => $q->where('id', '>', $cursor))
                ->where('id', '<=', $triggerMessageId)
                ->orderBy('id')
                ->get();

            $mode = $conversation->status === Conversation::HANDED_OFF
                ? TurnContext::MODE_WITH_STAFF
                : TurnContext::MODE_AGENT;

            $conversation->turn_cursor_message_id = $triggerMessageId;
            if ($mode === TurnContext::MODE_AGENT) {
                $conversation->status = Conversation::AI_ANSWERING;
                $conversation->turn_started_at = now();
            }
            $conversation->save();

            return ['conversation' => $conversation, 'messages' => $messages, 'mode' => $mode];
        });
    }

    /** @param \Illuminate\Support\Collection<int, Message> $messages */
    private function context(Conversation $conversation, $messages, string $mode): TurnContext
    {
        $player = User::query()->findOrFail($conversation->user_id);
        $settings = TenantAiSetting::query()->first();
        $tenantId = $this->tenant->require();
        $tenant = Tenant::query()->findOrFail($tenantId);
        $brandConfig = config("agent.brands.{$tenantId}", []);

        $hiddenIds = ConversationEvent::query()
            ->where('conversation_id', $conversation->id)
            ->where('type', ConversationEvent::SECRET_HIDDEN)
            ->get()
            ->map(fn (ConversationEvent $e) => (int) ($e->data['message_id'] ?? 0))
            ->all();

        $history = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '<', $messages->first()->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reverse()
            ->map(fn (Message $m) => [
                'role' => $m->sender_type === Message::FROM_USER ? 'user' : 'assistant',
                'content' => $m->body,
            ])
            ->values()
            ->all();

        return new TurnContext(
            mode: $mode,
            conversation: $conversation,
            player: $player,
            // Phase 6: photo messages are not words - the assistant never sees them.
            texts: $messages->where('kind', '!=', Message::KIND_IMAGE)->pluck('body')->values()->all(),
            secretHiddenInTurn: $messages->contains(fn (Message $m) => in_array($m->id, $hiddenIds, true)),
            history: $history,
            aiEnabled: (bool) ($settings?->ai_enabled),
            personaName: (string) ($settings?->persona_name ?? $tenant->name),
            personaTone: (string) ($settings?->persona_tone ?? ''),
            brandName: (string) $tenant->name,
            otherBrandNames: Tenant::query()->where('id', '!=', $tenantId)->pluck('name')->all(),
            style: (string) ($brandConfig['style'] ?? 'calm'),
            timezone: (string) ($brandConfig['timezone'] ?? 'UTC'),
            currency: (string) $tenant->currency,
            reassurancesSent: Message::query()->where('conversation_id', $conversation->id)->where('kind', Message::KIND_REASSURANCE)->count(),
            staffReplied: $conversation->assigned_staff_id !== null,
            modelMain: (string) ($settings?->model_main ?? 'deepseek-flash'),
            modelFallback: (string) ($settings?->model_fallback ?? 'deepseek-v4-pro'),
            // Only touch the attachments table when the turn really has a photo
            // (text chats never depend on it - safe even before its migration).
            images: ($imageIds = $messages->where('kind', Message::KIND_IMAGE)->pluck('id'))->isEmpty()
                ? []
                : Attachment::query()->whereIn('message_id', $imageIds)->orderBy('id')->get()->all(),
        );
    }

    /** @param \Illuminate\Support\Collection<int, Message> $messages */
    private function commit(TurnContext $ctx, $messages, TurnOutcome $outcome, int $started): void
    {
        $result = DB::transaction(function () use ($ctx, $messages, $outcome, $started) {
            $conversation = Conversation::query()->whereKey($ctx->conversation->id)->lockForUpdate()->firstOrFail();

            // Counters and staff flags are kept even if the answer is dropped.
            $conversation->abuse_count += $outcome->abuseIncrement;
            $conversation->injection_count += $outcome->injectionIncrement;
            foreach ($outcome->flags as $flag) {
                $conversation->addFlag($flag);
            }
            if ($conversation->injection_count >= (int) config('agent.injection_flag_threshold')) {
                $conversation->addFlag(Conversation::FLAG_SUSPICIOUS);
            }

            // Phase 6: keep each receipt reading with its photo (staff only) -
            // also when staff replied first below: the reading is for staff.
            $readPhotos = [];
            foreach ($outcome->receiptReadings as $reading) {
                $attachment = Attachment::query()->find($reading['attachment_id']);
                if ($attachment !== null) {
                    $attachment->reading_status = $reading['status'];
                    $attachment->reading = ['fields' => $reading['fields'], 'match' => $reading['match'], 'summary' => $reading['summary']];
                    $attachment->read_at = now();
                    $attachment->save();
                    $readPhotos[] = $attachment->message_id;
                }
            }

            // P3-01: a staff reply (or close) during the turn wins.
            $dropped = $ctx->mode === TurnContext::MODE_AGENT && $conversation->status !== Conversation::AI_ANSWERING;
            if ($dropped) {
                $outcome->route = AiTurn::ROUTE_DROPPED;
                $outcome->replies = [];
                $outcome->handoff = false;
                $conversation->turn_started_at = null;
                $conversation->save();
                $this->chat->recordEvent($conversation, ConversationEvent::AI_REPLY_DROPPED, 'ai', null, ['reason' => 'staff_replied_first']);
                $this->recordTurn($conversation, $messages, $outcome, [], $started);

                return ['conversation' => $conversation, 'messages' => [], 'handoffAlert' => false, 'readPhotos' => $readPhotos];
            }

            $stored = [];
            foreach ($outcome->replies as $reply) {
                $stored[] = $this->chat->storeAutomatic($conversation, $reply['kind'], $reply['text']);
            }
            if ($stored !== []) {
                $conversation->last_message_at = end($stored)->created_at;
            }

            $handoffAlert = false;
            $lastText = $outcome->summaryQuote ?? (string) $messages->last()->body;

            if ($ctx->mode === TurnContext::MODE_AGENT) {
                $conversation->turn_started_at = null;
                if ($outcome->handoff) {
                    $conversation->status = Conversation::HANDED_OFF;
                    $conversation->priority = max($conversation->priority, $outcome->priority);
                    $conversation->handoff_reason = $outcome->reason;
                    $conversation->handoff_summary = HandoffSummary::build($outcome->reason ?? 'agent_error', $outcome->language, $ctx->brandName, $lastText, $ctx->player, $outcome->summaryLine2);
                    $conversation->waiting_since ??= $messages->first()->created_at;
                    $this->chat->recordEvent($conversation, ConversationEvent::HANDOFF, 'ai', null, [
                        'reason' => $outcome->reason,
                        'priority' => $conversation->priority,
                    ]);
                    $handoffAlert = true;
                } else {
                    // Answered (or nothing to answer): the player is not waiting.
                    $conversation->status = Conversation::OPEN;
                    $conversation->waiting_since = null;
                }
            } elseif ($outcome->handoff && $outcome->priority > $conversation->priority) {
                // Still with staff, but something more serious came up.
                $conversation->priority = $outcome->priority;
                $conversation->handoff_reason = $outcome->reason;
                $conversation->handoff_summary = HandoffSummary::build($outcome->reason ?? 'agent_error', $outcome->language, $ctx->brandName, $lastText, $ctx->player, $outcome->summaryLine2);
                $this->chat->recordEvent($conversation, ConversationEvent::PRIORITY_RAISED, 'ai', null, [
                    'reason' => $outcome->reason,
                    'priority' => $conversation->priority,
                ]);
                $handoffAlert = true;
            }

            $conversation->save();
            $this->recordTurn($conversation, $messages, $outcome, $stored, $started);

            return ['conversation' => $conversation, 'messages' => $stored, 'handoffAlert' => $handoffAlert, 'readPhotos' => $readPhotos];
        });

        // The photo reached staff before it was read: send it again with
        // the reading, so an open staff page does not stay on "Reading...".
        foreach ($result['readPhotos'] as $messageId) {
            $this->chat->announcePhotoReading($messageId, $result['conversation']);
        }
        $this->announce($ctx, $result['conversation'], $result['messages'], $result['handoffAlert']);
    }

    /**
     * R2-09: one record per turn - also for dropped turns, so the eval's
     * numbers (and cost) include every model call that was made.
     *
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     * @param  list<Message>  $stored
     */
    private function recordTurn(Conversation $conversation, $messages, TurnOutcome $outcome, array $stored, int $started): void
    {
        AiTurn::create([
            'conversation_id' => $conversation->id,
            'first_message_id' => $messages->first()->id,
            'last_message_id' => $messages->last()->id,
            'language' => $outcome->language,
            'route' => $outcome->route,
            'reason' => $outcome->reason,
            'tools' => $outcome->tools,
            'guard_blocked' => $outcome->guardBlocked,
            'guard_problems' => $outcome->guardProblems,
            'reply_message_ids' => array_map(fn (Message $m) => $m->id, $stored),
            'handed_off' => $outcome->handoff,
            'priority' => $outcome->handoff ? $conversation->priority : null,
            'model' => $outcome->model,
            'tokens_in' => $outcome->tokensIn,
            'tokens_out' => $outcome->tokensOut,
            'cost_usd' => $outcome->costUsd,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'prompt_version' => $outcome->promptVersion,
            'fallback_used' => $outcome->fallbackUsed,
            'quality' => $outcome->quality,
            'model_failures' => $outcome->modelFailures,
            'blocked_drafts' => $outcome->blockedDrafts,
        ]);
    }

    private function isStale(Conversation $conversation): bool
    {
        return $conversation->turn_started_at === null
            || $conversation->turn_started_at->lte(now()->subSeconds((int) config('agent.stale_turn_seconds')));
    }

    /**
     * The turn could not be prepared, or it was interrupted: straight to staff,
     * never stuck. With $withHoldingLine the waiting player gets the usual
     * "Let me look into this for you." (in their language).
     */
    private function emergencyHandoff(Conversation $claimed, Throwable $e, bool $withHoldingLine = false): void
    {
        Log::error('Agent turn could not finish; handed to staff safely.', [
            'conversation_id' => $claimed->id,
            'error' => $e::class.': '.$e->getMessage(),
        ]);

        [$conversation, $stored] = DB::transaction(function () use ($claimed, $withHoldingLine) {
            $conversation = Conversation::query()->whereKey($claimed->id)->lockForUpdate()->firstOrFail();
            $stored = null;
            if ($conversation->status === Conversation::AI_ANSWERING) {
                $conversation->status = Conversation::HANDED_OFF;
                $conversation->handoff_reason = 'agent_error';
                $conversation->turn_started_at = null;
                if ($withHoldingLine) {
                    $player = User::query()->findOrFail($conversation->user_id);
                    $style = (string) config('agent.brands.'.$conversation->tenant_id.'.style', 'calm');
                    $language = in_array($player->preferred_language, Texts::LANGUAGES, true) ? $player->preferred_language : 'en';
                    $stored = $this->chat->storeAutomatic($conversation, Message::KIND_HOLDING, Texts::get('holding', $language, $style));
                    $conversation->last_message_at = $stored->created_at;
                }
                $conversation->save();
                $this->chat->recordEvent($conversation, ConversationEvent::HANDOFF, 'ai', null, ['reason' => 'agent_error', 'priority' => $conversation->priority]);
            }

            return [$conversation, $stored];
        });

        if ($stored !== null) {
            $this->chat->announceAutomatic($stored, $conversation);
        }
        $this->chat->announceConversation($conversation);
        $this->chat->announceHandoff($conversation);
    }

    /** @param list<Message> $stored */
    private function announce(TurnContext $ctx, Conversation $conversation, array $stored, bool $handoffAlert): void
    {
        foreach ($stored as $message) {
            $this->chat->announceAutomatic($message, $conversation);
        }
        $this->chat->announceConversation($conversation);
        if ($handoffAlert) {
            $this->chat->announceHandoff($conversation);
        }

        // P2-03: an answered chat (not with staff) closes itself after a
        // quiet period, so the next message starts fresh.
        if ($stored !== [] && $conversation->status === Conversation::OPEN) {
            $this->chat->scheduleAutoCloseAfter($conversation, end($stored));
        }
    }
}
