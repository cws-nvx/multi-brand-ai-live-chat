<?php

namespace App\Http\Controllers\Api\Staff;

use App\Chat\ChatPresenter;
use App\Chat\ChatService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SendChatMessageRequest;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Message;
use App\Models\TenantAiSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff API (brief, Part G + P2-03 close). Returns the FULL truth: who wrote
 * each message (player, AI, which staff member), status, timeline.
 * Route model binding uses the brand filter, so another brand's
 * conversation id simply gives 404.
 */
final class StaffConversationController extends Controller
{
    public function __construct(
        private readonly ChatService $chat,
        private readonly ChatPresenter $presenter,
    ) {
    }

    /**
     * GET /api/staff/conversations - the queue: all chats that are not closed,
     * highest priority first, then the player who has waited longest, then
     * the most recent activity.
     */
    public function index(): JsonResponse
    {
        $conversations = Conversation::query()
            ->with('player')
            ->where('status', '!=', Conversation::CLOSED)
            // P5-03: chats of the eval's test players are not shown in the queue.
            ->whereHas('player', fn ($q) => $q->where('is_eval', false))
            ->orderByDesc('priority')
            ->orderByRaw('waiting_since IS NULL, waiting_since ASC')
            ->orderByDesc('last_message_at')
            ->limit(200)
            ->get();

        $ids = $conversations->pluck('id');
        $lastMessages = Message::query()
            ->whereIn('id', Message::query()->whereIn('conversation_id', $ids)->groupBy('conversation_id')->select(DB::raw('max(id)')))
            ->get()->keyBy('conversation_id');

        $data = $conversations->map(function (Conversation $c) use ($lastMessages) {
            $unread = Message::query()
                ->where('conversation_id', $c->id)
                ->where('sender_type', Message::FROM_USER)
                ->when($c->staff_last_read_message_id, fn ($q, $id) => $q->where('id', '>', $id))
                ->count();

            return $this->presenter->conversationForStaff($c, $lastMessages->get($c->id), $unread);
        });

        return new JsonResponse(['data' => $data->values()]);
    }

    /**
     * GET /api/staff/conversations/{id} - one chat with its messages,
     * timeline, the player's earlier chats and the persona tone hint.
     */
    public function show(Conversation $conversation): JsonResponse
    {
        $conversation->load('player');

        $messages = Message::query()->where('conversation_id', $conversation->id)->orderByDesc('id')->limit(200)->get()->reverse()->values();
        $events = ConversationEvent::query()->where('conversation_id', $conversation->id)->orderBy('id')->get();
        $earlier = Conversation::query()
            ->where('user_id', $conversation->user_id)
            ->where('id', '!=', $conversation->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'status', 'created_at', 'closed_at']);
        $settings = TenantAiSetting::query()->first();
        $turns = AiTurn::query()->where('conversation_id', $conversation->id)->orderByDesc('id')->limit(50)->get()->reverse()->values();

        return new JsonResponse([
            'turns' => $turns->map(fn (AiTurn $t) => $this->presenter->turnForStaff($t))->all(),
            'conversation' => $this->presenter->conversationForStaff($conversation, $messages->last()),
            'messages' => $messages->map(fn (Message $m) => $this->presenter->forStaff($m))->all(),
            'timeline' => $events->map(fn (ConversationEvent $e) => [
                'id' => $e->id,
                'type' => $e->type,
                'actor_type' => $e->actor_type,
                'actor_name' => $e->actor_user_id ? $e->actor?->name : null,
                'data' => $e->data,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->all(),
            'earlier_conversations' => $earlier->map(fn (Conversation $c) => [
                'id' => $c->id,
                'status' => $c->status,
                'created_at' => $c->created_at?->toIso8601String(),
                'closed_at' => $c->closed_at?->toIso8601String(),
            ])->all(),
            'persona' => [
                'name' => $settings?->persona_name,
                'tone' => $settings?->persona_tone,
            ],
            'ai_enabled' => (bool) $settings?->ai_enabled,
        ]);
    }

    /** POST /api/staff/conversations/{id}/messages - reply (takes the chat over). */
    public function reply(SendChatMessageRequest $request, Conversation $conversation): JsonResponse
    {
        $result = $this->chat->staffReply($request->user(), $conversation, $request->body(), $request->clientMessageId());

        return new JsonResponse(
            ['message' => $this->presenter->forStaff($result['message'])],
            $result['created'] ? 201 : 200,
        );
    }

    /** POST /api/staff/conversations/{id}/read {message_id} */
    public function read(Request $request, Conversation $conversation): JsonResponse
    {
        $validated = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        $this->chat->staffRead($conversation, (int) $validated['message_id']);

        return new JsonResponse(['ok' => true]);
    }

    /** POST /api/staff/conversations/{id}/typing */
    public function typing(Conversation $conversation): JsonResponse
    {
        $this->chat->staffTyping($conversation);

        return new JsonResponse(['ok' => true]);
    }

    /** POST /api/staff/conversations/{id}/close */
    public function close(Request $request, Conversation $conversation): JsonResponse
    {
        $conversation = $this->chat->close($conversation, $request->user());

        return new JsonResponse(['conversation' => $this->presenter->conversationForStaff($conversation)]);
    }
}
