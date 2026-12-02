<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Per-brand AI settings: on/off, persona, languages, models. */
#[Fillable(['ai_enabled', 'persona_name', 'persona_tone', 'languages', 'model_main', 'model_fallback'])]
class TenantAiSetting extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'ai_enabled' => 'boolean',
            'languages' => 'array',
        ];
    }
}
