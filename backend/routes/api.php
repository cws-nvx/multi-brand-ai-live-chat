<?php

use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\Chat\AttachmentController;
use App\Http\Controllers\Api\Chat\PlayerChatController;
use App\Http\Controllers\Api\Chat\PusherAuthController;
use App\Http\Controllers\Api\DemoLoginController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\Staff\AiSettingController;
use App\Http\Controllers\Api\Staff\StaffConversationController;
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

Route::middleware(['auth:sanctum', 'tenant.user'])->group(function () {
    // The logged-in player or staff member.
    Route::get('/me', MeController::class);

    // Realtime channel permission (players: own channel; staff: staff channel).
    Route::post('/chat/pusher-auth', PusherAuthController::class)->middleware('throttle:60,1');

    // Player chat (brief, Part G).
    Route::middleware('role:player')->prefix('chat')->group(function () {
        Route::get('/conversation', [PlayerChatController::class, 'conversation']);
        Route::post('/messages', [PlayerChatController::class, 'send'])->middleware('throttle:chat-send');
        Route::post('/read', [PlayerChatController::class, 'read']);
        Route::post('/typing', [PlayerChatController::class, 'typing'])->middleware('throttle:chat-typing');
        // Phase 6: receipt photos (P6-04: checked, cleaned, private, rate-limited).
        Route::post('/attachments', [AttachmentController::class, 'upload'])->middleware('throttle:chat-upload');
        Route::get('/attachments/{attachment}', [AttachmentController::class, 'showForPlayer'])->whereNumber('attachment');
    });

    // Phase 6: staff view the photo (same brand only).
    Route::middleware('role:staff')->get('/staff/attachments/{attachment}', [AttachmentController::class, 'showForStaff'])->whereNumber('attachment');

    // Staff (brief, Part G + close from P2-03).
    Route::middleware('role:staff')->prefix('staff/conversations')->group(function () {
        Route::get('/', [StaffConversationController::class, 'index']);
        Route::get('/{conversation}', [StaffConversationController::class, 'show'])->whereNumber('conversation');
        Route::post('/{conversation}/messages', [StaffConversationController::class, 'reply'])->whereNumber('conversation');
        Route::post('/{conversation}/read', [StaffConversationController::class, 'read'])->whereNumber('conversation');
        Route::post('/{conversation}/typing', [StaffConversationController::class, 'typing'])->whereNumber('conversation')->middleware('throttle:chat-typing');
        Route::post('/{conversation}/close', [StaffConversationController::class, 'close'])->whereNumber('conversation');
    });

    // P3-08: the brand's automatic answers on/off (staff only, every change logged).
    Route::middleware('role:staff')->prefix('staff/ai-setting')->group(function () {
        Route::get('/', [AiSettingController::class, 'show']);
        Route::post('/', [AiSettingController::class, 'update'])->middleware('throttle:20,1');
    });
});
