<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One chat between a player and the brand.
 * Status: open -> ai_answering -> handed_off -> closed (brief, Part G).
 */
#[Fillable(['user_id', 'status', 'assigned_staff_id', 'priority', 'handoff_reason', 'handoff_summary', 'waiting_since', 'user_last_read_message_id', 'staff_last_read_message_id', 'last_message_at', 'closed_at', 'flags', 'abuse_count', 'injection_count', 'turn_cursor_message_id', 'turn_started_at'])]
class Conversation extends Model
{
    use BelongsToTenant;

    public const OPEN = 'open';

    public const AI_ANSWERING = 'ai_answering';

    public const HANDED_OFF = 'handed_off';

    public const CLOSED = 'closed';

    /** Staff-only labels on a chat (R2-07, R2-06, P3-05). */
    public const FLAG_ASKED_FOR_PERSON = 'asked_for_person';

    public const FLAG_SUSPICIOUS = 'suspicious';

    public const FLAG_SHARED_SENSITIVE = 'shared_sensitive';

    public const FLAG_POSSIBLE_UNDERAGE = 'possible_underage';

    protected $attributes = [
        'flags' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'user_last_read_message_id' => 'integer',
            'staff_last_read_message_id' => 'integer',
            'waiting_since' => 'datetime',
            'last_message_at' => 'datetime',
            'closed_at' => 'datetime',
            'flags' => 'array',
            'abuse_count' => 'integer',
            'injection_count' => 'integer',
            'turn_cursor_message_id' => 'integer',
            'turn_started_at' => 'datetime',
        ];
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }

    public function hasFlag(string $flag): bool
    {
        return (bool) (($this->flags ?? [])[$flag] ?? false);
    }

    public function addFlag(string $flag): void
    {
        $flags = $this->flags ?? [];
        $flags[$flag] = true;
        $this->flags = $flags;
    }

    /** @return list<string> */
    public function flagList(): array
    {
        return array_keys(array_filter($this->flags ?? []));
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ConversationEvent::class);
    }
}
