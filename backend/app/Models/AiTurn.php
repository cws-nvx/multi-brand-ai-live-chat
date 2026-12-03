<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The record of one handled turn (R2-09): which route answered it, why,
 * which tools were used, what the reply checker said, time, tokens, cost.
 * Staff-only. Append-only, like messages.
 */
#[Fillable(['conversation_id', 'first_message_id', 'last_message_id', 'language', 'route', 'reason', 'tools', 'guard_blocked', 'guard_problems', 'reply_message_ids', 'handed_off', 'priority', 'model', 'tokens_in', 'tokens_out', 'cost_usd', 'duration_ms', 'prompt_version', 'fallback_used', 'quality', 'model_failures', 'blocked_drafts'])]
#[Hidden(['blocked_drafts'])] // for developers only - never sent to staff or players
class AiTurn extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const ROUTE_SHORTCUT = 'shortcut';

    public const ROUTE_FIXED = 'fixed_reply';

    public const ROUTE_MODEL = 'model';

    public const ROUTE_HANDOFF = 'handoff';

    public const ROUTE_NO_REPLY = 'no_reply';

    public const ROUTE_REASSURANCE = 'reassurance';

    public const ROUTE_DROPPED = 'dropped';

    protected function casts(): array
    {
        return [
            'tools' => 'array',
            'guard_blocked' => 'boolean',
            'guard_problems' => 'array',
            'reply_message_ids' => 'array',
            'handed_off' => 'boolean',
            'priority' => 'integer',
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
            'cost_usd' => 'float',
            'duration_ms' => 'integer',
            'fallback_used' => 'boolean',
            'quality' => 'array',
            'model_failures' => 'array',
            'blocked_drafts' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Turn records are append-only.'));
        static::deleting(fn () => throw new LogicException('Turn records are append-only.'));
    }
}
