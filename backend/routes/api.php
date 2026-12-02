<?php

use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\DemoLoginController;
use App\Http\Controllers\Api\MeController;
use App\Http\Middleware\DemoOnly;
use Illuminate\Support\Facades\Route;

/*
| Every route here runs inside one brand (ResolveTenant, see bootstrap/app.php).
*/

// Public brand facts for the page header (name, currency, colour).
Route::get('/brand', BrandController::class);

// One-click demo login: local development only (404 everywhere else).
Route::middleware([DemoOnly::class, 'throttle:30,1'])->prefix('demo')->group(function () {
    Route::get('/users', [DemoLoginController::class, 'users']);
    Route::post('/login', [DemoLoginController::class, 'login']);
});

// The logged-in player or staff member.
Route::middleware(['auth:sanctum', 'tenant.user'])->group(function () {
    Route::get('/me', MeController::class);
});
