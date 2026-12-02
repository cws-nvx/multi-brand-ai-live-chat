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
#[Fillable(['user_id', 'status', 'assigned_staff_id', 'priority', 'handoff_reason', 'handoff_summary', 'waiting_since', 'user_last_read_message_id', 'staff_last_read_message_id', 'last_message_at', 'closed_at'])]
class Conversation extends Model
{
    use BelongsToTenant;

    public const OPEN = 'open';

    public const AI_ANSWERING = 'ai_answering';

    public const HANDED_OFF = 'handed_off';

    public const CLOSED = 'closed';

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'user_last_read_message_id' => 'integer',
            'staff_last_read_message_id' => 'integer',
            'waiting_since' => 'datetime',
            'last_message_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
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
