<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Layer 1 of brand separation: every query on a brand-owned model gets
 * "WHERE tenant_id = <current brand>" added automatically.
 * With no current brand, TenantContext::require() throws (fail-closed).
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('tenant_id'), app(TenantContext::class)->require());
    }
}
