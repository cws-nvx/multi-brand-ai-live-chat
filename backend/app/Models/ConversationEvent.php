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
