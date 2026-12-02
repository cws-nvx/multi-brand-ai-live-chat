<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A brand promotion. Text fields are {"en": ..., "ms": ..., "zh": ...}. */
#[Fillable(['code', 'title', 'summary', 'terms', 'bonus_percent', 'min_deposit_minor', 'max_bonus_minor', 'starts_at', 'ends_at'])]
class Promotion extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'summary' => 'array',
            'terms' => 'array',
            'bonus_percent' => 'integer',
            'min_deposit_minor' => 'integer',
            'max_bonus_minor' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** Promotions open right now: started, and not yet ended. */
    public function scopeOpenNow(Builder $query): void
    {
        $now = now();
        $query->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }
}
