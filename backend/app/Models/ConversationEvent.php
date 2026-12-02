<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Timeline entry for a conversation (P2-01 accountability): created,
 * taken_over, closed, auto_closed, handoff ... with who did it and when.
 * Append-only, like messages.
 */
#[Fillable(['conversation_id', 'type', 'actor_type', 'actor_user_id', 'data'])]
class ConversationEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const CREATED = 'created';

    public const TAKEN_OVER = 'taken_over';

    public const CLOSED = 'closed';

    public const AUTO_CLOSED = 'auto_closed';

    /** Phase 3: the chat went to staff (data: reason, priority). */
    public const HANDOFF = 'handoff';

    /** Phase 3: priority raised while waiting for staff (data: reason, priority). */
    public const PRIORITY_RAISED = 'priority_raised';

    /** Phase 3: a password / one-time code / card number was hidden before saving (data: message_id, kinds). */
    public const SECRET_HIDDEN = 'secret_hidden';

    /** Phase 3: an automatic answer was dropped because staff replied first (P3-01). */
    public const AI_REPLY_DROPPED = 'ai_reply_dropped';

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Timeline entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Timeline entries are append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
