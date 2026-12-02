<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/me - who is logged in (never includes secrets). */
final class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        return new JsonResponse([
            'id' => $user->id,
            'tenant_id' => $user->tenant_id,
            'role' => $user->role,
            'name' => $user->name,
            'preferred_language' => $user->preferred_language,
        ]);
    }
}
