<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * Sanctum's login token, made brand-scoped: a token only exists inside its
 * own brand, so it cannot authenticate a request for another brand.
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    use BelongsToTenant;
}
