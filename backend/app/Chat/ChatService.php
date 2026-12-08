<?php

namespace App\Chat;

use App\Agent\HandoffReasons;
use App\Agent\Jobs\ProcessTurn;
use App\Agent\SecretMasker;
use App\Chat\Exceptions\ConversationClosed;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Message;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Everything that changes a chat: player messages, staff replies, closing,
 * read receipts, typing signals. Controllers stay thin and call this class.
 *
 * Rules implemented here:
 *   P2-01  every message stores its real author; timeline of takeovers/closes
 *   P2-02  player channel gets player-view data only (via ChatPresenter)
 *   P2-03  one open chat per player; staff reply takes the chat over and staff
 *          keep it until Close or a safe auto-close
 *   P2-05  read receipts = "last read message" per side
 *   P2-07  client_message_id makes resending safe (no duplicates)
 *   P2-10  realtime events go out after the database change is saved
 */
final class ChatService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ChatPresenter $presenter,
    ) {
    }

    /* ─────────────────────────── player side ─────────────────────────── */

    /**
     * @return array{message: Message, created: bool}
     */
    public function playerSend(User $player, string $body, ?string $clientMessageId): array
    {
        if ($clientMessageId !== null && ($existing = $this->findByClientId($player->id, $clientMessageId))) {
            return ['message' => $existing, 'created' => false];
        }

        try {
            [$message, $conversation] = $this->storePlayerMessage($player, $body, $clientMessageId);
        } catch (UniqueConstraintViolationException $e) {
            // The same client_message_id arrived twice at the same moment:
            // the database kept one; return that one instead of an error.
            $existing = $clientMessageId !== null ? $this->findByClientId($player->id, $clientMessageId) : null;

            return $existing ? ['message' => $existing, 'created' => false] : throw $e;
        }

        $this->announceMessage($message, $conversation, $player);

        // P3-01 turn collector: answer after a short pause, so messages sent
        // close together become one turn (ProcessTurn checks it is the latest).
        ProcessTurn::dispatch($conversation->tenant_id, $conversation->id, $message->id)
            ->onConnection(config('agent.queue_connection'))
            ->onQueue(config('agent.queue'))
            ->delay(now()->addSeconds((int) config('agent.turn_collect_seconds')));

        return ['message' => $message, 'created' => true];
    }

    /**
     * Phase 6 (P6-01…06): a receipt photo from the player. The CLEANED copy
     * (see ImageCleaner) is written to the private disk first; then the photo
     * message and its attachment row are saved together; then it is
     * announced and answered exactly like a text message (same turn rules).
     *
     * @param  array{bytes: string, width: int, height: int, sha256: string}  $clean
     * @return array{message: Message, attachment: Attachment, created: bool}
     */
    public function playerSendImage(User $player, array $clean, ?string $clientMessageId): array
    {
        if ($clientMessageId !== null && ($existing = $this->findByClientId($player->id, $clientMessageId))) {
            return ['message' => $existing, 'attachment' => Attachment::query()->where('message_id', $existing->id)->firstOrFail(), 'created' => false];
        }

        $disk = Storage::disk((string) config('receipts.disk'));
        $path = sprintf('%s/%s/%s/%s.jpg', config('receipts.directory'), $player->tenant_id, now()->format('Y/m'), Str::uuid());
        $disk->put($path, $clean['bytes']);

        try {
            [$message, $attachment, $conversation] = DB::transaction(function () use ($player, $clean, $clientMessageId, $path) {
                [$conversation] = $this->currentOrNewConversation($player);
                $conversation = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

                $message = Message::create([
                    'conversation_id' => $conversation->id,
                    'sender_type' => Message::FROM_USER,
                    'sender_user_id' => $player->id,
                    'kind' => Message::KIND_IMAGE,
                    'body' => self::IMAGE_LABEL,
                    'client_message_id' => $clientMessageId,
                ])->refresh();

                $attachment = Attachment::create([
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'uploader_user_id' => $player->id,
                    'path' => $path,
                    'mime' => 'image/jpeg',
                    'width' => $clean['width'],
                    'height' => $clean['height'],
                    'bytes' => strlen($clean['bytes']),
                    'sha256' => $clean['sha256'],
                ]);

                $conversation->last_message_at = $message->created_at;
                $conversation->waiting_since ??= $message->created_at;
                $conversation->save();

                return [$message, $attachment, $conversation];
            });
        } catch (\Throwable $e) {
            $disk->delete($path); // our own just-written copy: nothing points to it
            throw $e;
        }

        $this->announceMessage($message, $conversation, $player);

        ProcessTurn::dispatch($conversation->tenant_id, $conversation->id, $message->id)
            ->onConnection(config('agent.queue_connection'))
            ->onQueue(config('agent.queue'))
            ->delay(now()->addSeconds((int) config('agent.turn_collect_seconds')));

        return ['message' => $message, 'attachment' => $attachment, 'created' => true];
    }

    /** What a photo message says in text form (queue preview, history). */
    public const IMAGE_LABEL = '📷 Photo';

    /** @return array{0: Message, 1: Conversation} */
    private function storePlayerMessage(User $player, string $body, ?string $clientMessageId): array
    {
        // P3-06 / R2-06: hide passwords, one-time codes and card numbers
        // BEFORE saving - the secret is never stored anywhere.
        $masked = SecretMasker::mask($body);

        return DB::transaction(function () use ($player, $masked, $clientMessageId) {
            [$conversation] = $this->currentOrNewConversation($player);
            $conversation = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            $message = Message::create([
                'conversation_id' => $conversation->id,
                'sender_type' => Message::FROM_USER,
                'sender_user_id' => $player->id,
                'kind' => Message::KIND_TEXT,
                'body' => $masked['text'],
                'client_message_id' => $clientMessageId,
            ])->refresh();

            if ($masked['kinds'] !== []) {
                $conversation->addFlag(Conversation::FLAG_SHARED_SENSITIVE);
                $this->recordEvent($conversation, ConversationEvent::SECRET_HIDDEN, 'system', null, [
                    'message_id' => $message->id,
                    'kinds' => $masked['kinds'],
                ]);
            }

            $conversation->last_message_at = $message->created_at;
            $conversation->waiting_since ??= $message->created_at;
            $conversation->save();

            return [$message, $conversation];
        });
    }

    /* ─────────────────────────── automatic messages (agent) ─────────────────────────── */

    /** Store an automatic brand message. Call inside the caller's transaction. */
    public function storeAutomatic(Conversation $conversation, string $kind, string $body): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'sender_type' => Message::FROM_AI,
            'sender_user_id' => null,
            'kind' => $kind,
            'body' => $body,
        ])->refresh();
    }

    /** Send an automatic message to the player (persona name) and staff (full truth). */
    public function announceAutomatic(Message $message, Conversation $conversation): void
    {
        $player = User::query()->findOrFail($conversation->user_id);
        $this->broadcast(ChatBroadcast::MESSAGE_CREATED, Channels::user($conversation->tenant_id, $player->id),
            $this->presenter->forPlayer($message, $player));
        $this->broadcast(ChatBroadcast::MESSAGE_CREATED, $this->staffChannel($conversation),
            $this->presenter->forStaff($message));
    }

    /** A photo's reading is ready: the photo message again, with the reading - staff channel only. */
    public function announcePhotoReading(int $messageId, Conversation $conversation): void
    {
        $message = Message::query()->find($messageId);
        if ($message === null) {
            return;
        }
        $this->broadcast(ChatBroadcast::MESSAGE_UPDATED, $this->staffChannel($conversation),
            $this->presenter->forStaff($message));
    }

    /** Handoff alert with the two-line summary - staff channel only (silent for the player). */
    public function announceHandoff(Conversation $conversation): void
    {
        $this->broadcast(ChatBroadcast::AI_HANDOFF_TRIGGERED, $this->staffChannel($conversation), [
            'conversation_id' => $conversation->id,
            'reason' => $conversation->handoff_reason,
            'reason_label' => HandoffReasons::label($conversation->handoff_reason),
            'priority' => $conversation->priority,
            'summary' => $conversation->handoff_summary,
            'flags' => $conversation->flagList(),
        ]);
    }

    public function scheduleAutoCloseAfter(Conversation $conversation, Message $brandMessage): void
    {
        $this->scheduleAutoClose($conversation, $brandMessage);
    }

    /**
     * The player's chat history, across all their conversations (P2-03:
     * one continuous thread). Newest page by default; after_id for replay.
     *
     * @return array{conversation: ?array, messages: list<array>, has_more_before: bool}
     */
    public function playerThread(User $player, ?int $afterId = null, ?int $beforeId = null): array
    {
        $limit = (int) config('chat.thread_page_size');
        $conversationIds = Conversation::query()->where('user_id', $player->id)->pluck('id');

        $query = Message::query()->whereIn('conversation_id', $conversationIds);

        if ($afterId !== null) {
            $rows = $query->where('id', '>', $afterId)->orderBy('id')->limit($limit * 4)->get();
            $hasMoreBefore = false;
        } else {
            if ($beforeId !== null) {
                $query->where('id', '<', $beforeId);
            }
            $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
            $hasMoreBefore = $rows->count() > $limit;
            $rows = $rows->take($limit)->reverse()->values();
        }

        $latest = Conversation::query()->where('user_id', $player->id)->orderByDesc('id')->first();

        // Read receipts PER conversation for every conversation on this page:
        // a message is "read" only if the brand read it in ITS OWN chat.
        $pageConversationIds = $rows->pluck('conversation_id')->push($latest?->id)->filter()->unique()->values();
        $brandRead = Conversation::query()
            ->whereIn('id', $pageConversationIds)
            ->pluck('staff_last_read_message_id', 'id')
            ->map(fn ($v) => $v === null ? null : (int) $v);

        return [
            'conversation' => $latest ? [
                'id' => $latest->id,
                'closed' => $latest->isClosed(),
                'brand_last_read_message_id' => $latest->staff_last_read_message_id,
            ] : null,
            'brand_read' => (object) $brandRead->all(),
            'messages' => $rows->map(fn (Message $m) => $this->presenter->forPlayer($m, $player))->all(),
            'has_more_before' => $hasMoreBefore,
        ];
    }

    public function playerRead(User $player, int $messageId): void
    {
        $message = Message::query()
            ->whereKey($messageId)
            ->whereIn('conversation_id', Conversation::query()->where('user_id', $player->id)->select('id'))
            ->firstOrFail();

        $conversation = Conversation::query()->findOrFail($message->conversation_id);
        if ($conversation->user_last_read_message_id !== null && $conversation->user_last_read_message_id >= $message->id) {
            return;
        }

        $conversation->user_last_read_message_id = $message->id;
        $conversation->save();

        $this->broadcast(ChatBroadcast::MESSAGE_READ, $this->staffChannel($conversation), [
            'conversation_id' => $conversation->id,
            'reader' => 'user',
            'last_read_message_id' => $message->id,
        ]);
    }

    public function playerTyping(User $player): void
    {
        $conversation = $this->currentConversation($player);
        if ($conversation === null) {
            return;
        }

        $this->broadcast(ChatBroadcast::CHAT_TYPING, $this->staffChannel($conversation), [
            'conversation_id' => $conversation->id,
            'who' => 'user',
            'name' => $player->name,
        ]);
    }

    /* ─────────────────────────── staff side ─────────────────────────── */

    /**
     * Staff reply. The first staff reply takes the chat over (brief + P2-03):
     * status handed_off, the AI stays out until the chat is closed.
     *
     * @return array{message: Message, created: bool}
     */
    public function staffReply(User $staff, Conversation $conversation, string $body, ?string $clientMessageId): array
    {
        if ($clientMessageId !== null && ($existing = $this->findByClientId($staff->id, $clientMessageId, $conversation->id))) {
            return ['message' => $existing, 'created' => false];
        }

        [$message, $conversation] = DB::transaction(function () use ($staff, $conversation, $body, $clientMessageId) {
            $conversation = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if ($conversation->isClosed()) {
                throw new ConversationClosed;
            }

            $message = Message::create([
                'conversation_id' => $conversation->id,
                'sender_type' => Message::FROM_STAFF,
                'sender_user_id' => $staff->id,
                'kind' => 'text',
                'body' => $body,
                'client_message_id' => $clientMessageId,
            ])->refresh();

            if ($conversation->status !== Conversation::HANDED_OFF) {
                $conversation->status = Conversation::HANDED_OFF;
                $this->recordEvent($conversation, ConversationEvent::TAKEN_OVER, 'staff', $staff->id);
            }

            $conversation->assigned_staff_id ??= $staff->id;
            $conversation->waiting_since = null;
            $conversation->last_message_at = $message->created_at;
            // Replying means staff have seen everything before their reply.
            $conversation->staff_last_read_message_id = $message->id;
            $conversation->save();

            return [$message, $conversation];
        });

        $player = User::query()->findOrFail($conversation->user_id);
        $this->announceMessage($message, $conversation, $player);
        $this->broadcast(ChatBroadcast::MESSAGE_READ, Channels::user($conversation->tenant_id, $player->id), [
            'conversation_id' => $conversation->id,
            'reader' => 'brand',
            'last_read_message_id' => $message->id,
        ]);
        $this->scheduleAutoClose($conversation, $message);

        return ['message' => $message, 'created' => true];
    }

    public function staffRead(Conversation $conversation, int $messageId): void
    {
        $message = Message::query()->whereKey($messageId)->where('conversation_id', $conversation->id)->firstOrFail();

        $conversation = Conversation::query()->findOrFail($conversation->id);
        if ($conversation->staff_last_read_message_id !== null && $conversation->staff_last_read_message_id >= $message->id) {
            return;
        }

        $conversation->staff_last_read_message_id = $message->id;
        $conversation->save();

        $this->broadcast(ChatBroadcast::MESSAGE_READ, Channels::user($conversation->tenant_id, $conversation->user_id), [
            'conversation_id' => $conversation->id,
            'reader' => 'brand',
            'last_read_message_id' => $message->id,
        ]);
        $this->announceConversation($conversation);
    }

    public function staffTyping(Conversation $conversation): void
    {
        if ($conversation->isClosed()) {
            return;
        }

        // The player sees the persona typing - and only because a person
        // really is typing (never a fake signal).
        $this->broadcast(ChatBroadcast::CHAT_TYPING, Channels::user($conversation->tenant_id, $conversation->user_id), [
            'conversation_id' => $conversation->id,
            'who' => 'brand',
            'name' => $this->presenter->personaName(),
        ]);
    }

    public function close(Conversation $conversation, ?User $staff, string $eventType = ConversationEvent::CLOSED): Conversation
    {
        $conversation = DB::transaction(function () use ($conversation, $staff, $eventType) {
            $conversation = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            if ($conversation->isClosed()) {
                return $conversation;
            }

            $conversation->status = Conversation::CLOSED;
            $conversation->closed_at = now();
            $conversation->waiting_since = null;
            $conversation->save();

            $this->recordEvent($conversation, $eventType, $staff ? 'staff' : 'system', $staff?->id);

            return $conversation;
        });

        // Status changes go to staff only (silent for the player, P2-10).
        $this->announceConversation($conversation);

        return $conversation;
    }

    /**
     * Called by the delayed AutoCloseIfIdle job. Closes only if nothing has
     * happened since the brand's message AND the player is not waiting.
     */
    public function autoCloseIfIdle(int $conversationId, int $lastBrandMessageId): bool
    {
        $conversation = Conversation::query()->find($conversationId);
        if ($conversation === null || $conversation->isClosed() || $conversation->waiting_since !== null) {
            return false;
        }

        $latestId = Message::query()->where('conversation_id', $conversation->id)->max('id');
        if ((int) $latestId !== $lastBrandMessageId) {
            return false;
        }

        $this->close($conversation, null, ConversationEvent::AUTO_CLOSED);

        return true;
    }

    /* ─────────────────────────── helpers ─────────────────────────── */

    public function currentConversation(User $player): ?Conversation
    {
        return Conversation::query()
            ->where('user_id', $player->id)
            ->where('status', '!=', Conversation::CLOSED)
            ->first();
    }

    /** @return array{0: Conversation, 1: bool} */
    private function currentOrNewConversation(User $player): array
    {
        if ($existing = $this->currentConversation($player)) {
            return [$existing, false];
        }

        try {
            // Savepoint, so a lost race does not abort the outer transaction.
            $conversation = DB::transaction(fn () => Conversation::create([
                'user_id' => $player->id,
                'status' => Conversation::OPEN,
            ]));
            $this->recordEvent($conversation, ConversationEvent::CREATED, 'user', $player->id);

            return [$conversation, true];
        } catch (UniqueConstraintViolationException) {
            // Another request opened the chat at the same moment - use theirs.
            return [$this->currentConversation($player) ?? throw new \RuntimeException('Conversation race could not be resolved.'), false];
        }
    }

    private function findByClientId(int $authorId, string $clientMessageId, ?int $conversationId = null): ?Message
    {
        return Message::query()
            ->where('sender_user_id', $authorId)
            ->where('client_message_id', $clientMessageId)
            ->when($conversationId, fn ($q) => $q->where('conversation_id', $conversationId))
            ->first();
    }

    /** Append one entry to the chat's timeline (who did what, when). */
    public function recordEvent(Conversation $conversation, string $type, string $actorType, ?int $actorUserId, ?array $data = null): void
    {
        ConversationEvent::create([
            'conversation_id' => $conversation->id,
            'type' => $type,
            'actor_type' => $actorType,
            'actor_user_id' => $actorUserId,
            'data' => $data,
        ]);
    }

    /** A new message: player view to the player, full view to staff. */
    private function announceMessage(Message $message, Conversation $conversation, User $player): void
    {
        $this->broadcast(ChatBroadcast::MESSAGE_CREATED, Channels::user($conversation->tenant_id, $player->id),
            $this->presenter->forPlayer($message, $player));

        $this->broadcast(ChatBroadcast::MESSAGE_CREATED, $this->staffChannel($conversation),
            $this->presenter->forStaff($message));

        $this->announceConversation($conversation);
    }

    /** Queue row changed (status, waiting, last message...) - staff only. */
    public function announceConversation(Conversation $conversation): void
    {
        $conversation = Conversation::query()->with('player')->findOrFail($conversation->id);
        $last = Message::query()->where('conversation_id', $conversation->id)->orderByDesc('id')->first();
        $unread = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('sender_type', Message::FROM_USER)
            ->when($conversation->staff_last_read_message_id, fn ($q, $id) => $q->where('id', '>', $id))
            ->count();

        $this->broadcast(ChatBroadcast::CONVERSATION_UPDATED, $this->staffChannel($conversation),
            $this->presenter->conversationForStaff($conversation, $last, $unread));
    }

    private function scheduleAutoClose(Conversation $conversation, Message $brandMessage): void
    {
        AutoCloseIfIdle::dispatch($conversation->tenant_id, $conversation->id, $brandMessage->id)
            ->delay(now()->addMinutes((int) config('chat.auto_close_minutes')));
    }

    /**
     * The brand's staff channel - or null for an eval chat (P5-03): eval chats
     * are answered exactly like real ones, but staff are not shown them.
     */
    private function staffChannel(Conversation $conversation): ?string
    {
        $isEval = $this->evalChats[$conversation->id]
            ??= (bool) User::query()->whereKey($conversation->user_id)->value('is_eval');

        return $isEval ? null : Channels::staff($conversation->tenant_id);
    }

    /** @var array<int, bool> conversation id => belongs to an eval player */
    private array $evalChats = [];

    private function broadcast(string $type, ?string $channel, array $data): void
    {
        if ($channel === null) {
            return;
        }

        broadcast(new ChatBroadcast($type, $channel, $data));
    }
}
