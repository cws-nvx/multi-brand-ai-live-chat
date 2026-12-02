<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A player's wallet: balance (in cents) and account status. */
#[Fillable(['user_id', 'balance_minor', 'currency', 'status'])]
class Account extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'balance_minor' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
