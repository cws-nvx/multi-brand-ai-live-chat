<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Log of every on/off switch of a brand's automatic answers (P3-08):
 * who (a staff member, or the system when the spend cap is reached), when
 * and why. Append-only.
 */
#[Fillable(['enabled', 'actor_type', 'actor_user_id', 'reason'])]
class AiSettingChange extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Switch log entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Switch log entries are append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
