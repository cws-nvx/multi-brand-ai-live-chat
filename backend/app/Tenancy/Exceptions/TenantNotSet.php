<?php

namespace App\Tenancy\Exceptions;

use RuntimeException;

/**
 * Thrown when brand-owned data is touched without a current brand.
 * This is a programming error and is never turned into "show everything".
 */
final class TenantNotSet extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No brand is set for this operation (fail-closed).');
    }
}
