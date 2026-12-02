<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A deposit or withdrawal, with its status (completed, pending, ...). */
#[Fillable(['user_id', 'type', 'amount_minor', 'currency', 'status', 'method', 'reference', 'created_at'])]
class Transaction extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
