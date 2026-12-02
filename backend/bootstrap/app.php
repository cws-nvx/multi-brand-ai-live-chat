<?php

use App\Chat\Exceptions\ConversationClosed;
use App\Http\Middleware\EnsureRole;
use App\Tenancy\Http\EnsureUserBelongsToTenant;
use App\Tenancy\Http\ResolveTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Every /api request must name a known brand (header or subdomain).
        $middleware->api(prepend: [ResolveTenant::class]);

        // The brand must be decided BEFORE login tokens are checked, so tokens
        // are only ever looked up inside the right brand.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: ResolveTenant::class,
        );

        $middleware->alias([
            'tenant.user' => EnsureUserBelongsToTenant::class,
            'role' => EnsureRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Expected situations answered with a clear status code - not errors.
        $exceptions->dontReport([ConversationClosed::class]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
