<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only in local development with demo login enabled.
 * Everywhere else it answers 404, so the endpoint looks like it does not exist.
 */
final class DemoOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local') || ! config('demo.login_enabled')) {
            return new JsonResponse(['message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
