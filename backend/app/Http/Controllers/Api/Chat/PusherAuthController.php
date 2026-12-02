<?php

namespace App\Http\Controllers\Api\Chat;

use App\Chat\Channels;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pusher\Pusher;

/**
 * POST /api/chat/pusher-auth  (brief, Part G + decision P2-09)
 *
 * The browser asks: "may this connection (socket_id) listen on this channel?"
 * We answer with a signature ONLY when the channel belongs to the caller and
 * their brand:
 *   - a player: only private-tenant-<their brand>-user-<their own id>
 *   - staff:    only private-tenant-<their brand>-staff
 * Anything else - another user, another brand, a malformed name, public or
 * presence channels, a bad socket id - gets 403.
 *
 * The signature is HMAC-SHA256 of "socket_id:channel_name" with the Pusher
 * app secret (computed by Pusher's official library). The secret never
 * leaves the server.
 */
final class PusherAuthController extends Controller
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        $socketId = $request->input('socket_id');
        $channelName = $request->input('channel_name');

        if (! is_string($socketId) || preg_match('/^\d{1,20}\.\d{1,20}$/', $socketId) !== 1
            || ! is_string($channelName) || strlen($channelName) > 200) {
            return $this->forbidden();
        }

        $channel = Channels::parse($channelName);
        /** @var User $user */
        $user = $request->user();

        $allowed = $channel !== null
            && $channel['tenant'] === $context->require()
            && $channel['tenant'] === $user->tenant_id
            && match ($channel['kind']) {
                'user' => $user->role === User::ROLE_PLAYER && $channel['user_id'] === $user->id,
                'staff' => $user->role === User::ROLE_STAFF,
            };

        if (! $allowed) {
            return $this->forbidden();
        }

        $config = config('broadcasting.connections.pusher');
        if (empty($config['key']) || empty($config['secret']) || empty($config['app_id'])) {
            return new JsonResponse(['message' => 'Realtime is not configured yet.'], 503);
        }

        $pusher = new Pusher($config['key'], $config['secret'], (string) $config['app_id'], $config['options'] ?? []);

        return new JsonResponse(json_decode($pusher->authorizeChannel($channelName, $socketId), true));
    }

    private function forbidden(): JsonResponse
    {
        return new JsonResponse(['message' => 'Not allowed to listen on this channel.'], 403);
    }
}
