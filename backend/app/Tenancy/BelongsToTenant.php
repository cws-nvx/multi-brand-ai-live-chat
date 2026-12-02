<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Tenancy\Exceptions\CrossTenantWrite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Add to every model that has a tenant_id column.
 *
 * - Reading: only the current brand's rows (TenantScope).
 * - Creating: tenant_id is filled with the current brand; trying to create a
 *   row for a different brand throws CrossTenantWrite.
 * - Updating: changing tenant_id (moving a row to another brand) throws.
 *
 * The database's Row-Level Security enforces the same rules again underneath.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $current = app(TenantContext::class)->require();

            if ($model->getAttribute('tenant_id') === null) {
                $model->setAttribute('tenant_id', $current);
            } elseif ($model->getAttribute('tenant_id') !== $current) {
                throw CrossTenantWrite::forModel($model, $current);
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('tenant_id')) {
                throw CrossTenantWrite::forModel($model, app(TenantContext::class)->require());
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
