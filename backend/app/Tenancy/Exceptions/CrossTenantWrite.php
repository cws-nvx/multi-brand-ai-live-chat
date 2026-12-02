<?php

namespace App\Tenancy\Exceptions;

use RuntimeException;

/**
 * Thrown when code tries to save a row for a brand other than the current one,
 * or to move an existing row to another brand.
 */
final class CrossTenantWrite extends RuntimeException
{
    public static function forModel(object $model, string $current): self
    {
        return new self(sprintf(
            'Refused to write %s for another brand while working as "%s".',
            class_basename($model),
            $current
        ));
    }
}
