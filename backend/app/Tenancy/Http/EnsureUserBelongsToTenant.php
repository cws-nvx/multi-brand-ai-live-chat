<?php

namespace App\Tenancy\Http;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second line of defence after login: the logged-in user must belong to the
 * brand of this request. (Normally impossible to fail, because tokens are
 * already brand-scoped - this catches any future mistake.) -> 403.
 */
final class EnsureUserBelongsToTenant
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->getAttribute('tenant_id') !== $this->context->id()) {
            return new JsonResponse(['message' => 'This account does not belong to this brand.'], 403);
        }

        return $next($request);
    }
}
