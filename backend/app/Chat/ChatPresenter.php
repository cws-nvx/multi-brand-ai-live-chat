<?php

namespace App\Chat;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\TenantAiSetting;
use App\Models\User;

/**
 * Turns chat records into what each side is allowed to see.
 *
 * PLAYER view (decision P2-02): a message is either from "user" (the player)
 * or from "brand", always shown with the persona name. It never reveals
 * whether the AI or which staff member wrote it, never carries the words
 * "ai" or "staff", and never shows conversation status or handoff details.
 *
 * STAFF view: the full truth - sender_type (user / staff / ai), the real
 * staff member, message kind, status, handoff reason.
 *
 * Keeping both in ONE class makes the difference easy to review and test.
 */
final class ChatPresenter
{
    /** @var array<int, string> user id => name, cached per request */
    private array $names = [];

    private ?string $personaName = null;

    public function personaName(): string
    {
        return $this->personaName ??= (string) (TenantAiSetting::query()->value('persona_name') ?? 'Support');
    }

    /** What the player's browser receives for one message. */
    public function forPlayer(Message $m, User $player): array
    {
        $fromPlayer = $m->sender_type === Message::FROM_USER;

        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'sender' => $fromPlayer ? 'user' : 'brand',
            'sender_name' => $fromPlayer ? $player->name : $this->personaName(),
            'body' => $m->body,
            'created_at' => $m->created_at?->toIso8601String(),
            'client_message_id' => $fromPlayer ? $m->client_message_id : null,
        ];
    }

    /** What the staff page receives for one message. */
    public function forStaff(Message $m): array
    {
        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'sender_type' => $m->sender_type,
            'sender_user_id' => $m->sender_user_id,
            'sender_name' => $m->sender_type === Message::FROM_AI
                ? 'AI · '.$this->personaName()
                : $this->nameOf($m->sender_user_id),
            'kind' => $m->kind,
            'body' => $m->body,
            'created_at' => $m->created_at?->toIso8601String(),
            'client_message_id' => $m->client_message_id,
        ];
    }

    /** One row in the staff queue / header of the staff conversation view. */
    public function conversationForStaff(Conversation $c, ?Message $last = null, int $unread = 0): array
    {
        return [
            'id' => $c->id,
            'status' => $c->status,
            'priority' => $c->priority,
            'player' => [
                'id' => $c->user_id,
                'name' => $this->nameOf($c->user_id),
                'preferred_language' => $c->player?->preferred_language,
            ],
            'assigned_staff' => $c->assigned_staff_id
                ? ['id' => $c->assigned_staff_id, 'name' => $this->nameOf($c->assigned_staff_id)]
                : null,
            'handoff_reason' => $c->handoff_reason,
            'handoff_summary' => $c->handoff_summary,
            'waiting_since' => $c->waiting_since?->toIso8601String(),
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'last_message' => $last ? [
                'id' => $last->id,
                'sender_type' => $last->sender_type,
                'preview' => mb_strimwidth($last->body, 0, 120, '…'),
            ] : null,
            'unread_count' => $unread,
            'staff_last_read_message_id' => $c->staff_last_read_message_id,
            'user_last_read_message_id' => $c->user_last_read_message_id,
            'closed_at' => $c->closed_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    private function nameOf(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        return $this->names[$userId] ??= (string) User::query()->whereKey($userId)->value('name');
    }
}
