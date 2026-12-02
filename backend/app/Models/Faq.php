<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A brand FAQ entry. question/answer are per language; keywords help search. */
#[Fillable(['slug', 'category', 'question', 'answer', 'keywords'])]
class Faq extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'question' => 'array',
            'answer' => 'array',
            'keywords' => 'array',
        ];
    }
}
