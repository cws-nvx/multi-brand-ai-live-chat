<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A brand (ACME, ORBIT). Not brand-scoped itself: the app reads this table to
 * find out which brand a request is for. Holds only public brand facts.
 */
#[Fillable(['id', 'name', 'currency', 'primary_color'])]
class Tenant extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public function aiSettings(): HasOne
    {
        return $this->hasOne(TenantAiSetting::class);
    }
}
