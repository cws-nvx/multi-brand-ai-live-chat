<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One-click demo login (local development only - see DemoOnly middleware).
 *
 * Both endpoints run inside the current brand, so they can only list and log
 * in users of THAT brand. A user id from the other brand is simply not found.
 */
final class DemoLoginController extends Controller
{
    /** GET /api/demo/users - who can be picked on this brand's page. */
    public function users(): JsonResponse
    {
        $users = User::query()
            ->where('is_eval', false) // the eval's test players are not offered here (P5-03)
            ->orderBy('role')
            ->orderBy('id')
            ->get(['id', 'role', 'name', 'preferred_language']);

        return new JsonResponse(['data' => $users]);
    }

    /** POST /api/demo/login {user_id} - returns a 24-hour login token. */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
        ]);

        $user = User::query()->find($validated['user_id']);

        if ($user === null) {
            return new JsonResponse(['message' => 'User not found.'], 404);
        }

        $token = $user->createToken('demo-login', ['*'], now()->addDay());

        return new JsonResponse([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'user' => [
                'id' => $user->id,
                'role' => $user->role,
                'name' => $user->name,
                'preferred_language' => $user->preferred_language,
            ],
        ]);
    }
}
