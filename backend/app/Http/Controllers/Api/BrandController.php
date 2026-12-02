<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

/** GET /api/brand - the current brand's public facts. */
final class BrandController extends Controller
{
    public function __invoke(TenantContext $context): JsonResponse
    {
        $tenant = Tenant::query()->findOrFail($context->require());

        return new JsonResponse([
            'id' => $tenant->id,
            'name' => $tenant->name,
            'currency' => $tenant->currency,
            'primary_color' => $tenant->primary_color,
        ]);
    }
}
