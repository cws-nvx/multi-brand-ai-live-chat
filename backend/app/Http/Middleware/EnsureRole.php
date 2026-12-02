<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only players may use the player chat API, only staff the staff API.
 * Usage in routes: ->middleware('role:staff')
 */
final class EnsureRole
{
    public function handle(Request $request, Closure $next, string $role): Response
    {
        if ($request->user()?->role !== $role) {
            return new JsonResponse(['message' => 'Not allowed for this account type.'], 403);
        }

        return $next($request);
    }
}
