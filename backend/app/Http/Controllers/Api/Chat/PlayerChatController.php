<?php

namespace App\Http\Controllers\Api\Chat;

use App\Chat\ChatPresenter;
use App\Chat\ChatService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SendChatMessageRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Player chat API (brief, Part G). Everything returned here is the PLAYER
 * view: messages are from "user" or "brand", never "ai" or "staff".
 */
final class PlayerChatController extends Controller
{
    public function __construct(
        private readonly ChatService $chat,
        private readonly ChatPresenter $presenter,
    ) {
    }

    /** GET /api/chat/conversation[?after_id=][&before_id=] */
    public function conversation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'after_id' => ['nullable', 'integer', 'min:0'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return new JsonResponse($this->chat->playerThread(
            $request->user(),
            isset($validated['after_id']) ? (int) $validated['after_id'] : null,
            isset($validated['before_id']) ? (int) $validated['before_id'] : null,
        ));
    }

    /** POST /api/chat/messages -> 201 with the message (200 if it was a resend). */
    public function send(SendChatMessageRequest $request): JsonResponse
    {
        $player = $request->user();
        $result = $this->chat->playerSend($player, $request->body(), $request->clientMessageId());

        return new JsonResponse(
            ['message' => $this->presenter->forPlayer($result['message'], $player)],
            $result['created'] ? 201 : 200,
        );
    }

    /** POST /api/chat/read {message_id} */
    public function read(Request $request): JsonResponse
    {
        $validated = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        $this->chat->playerRead($request->user(), (int) $validated['message_id']);

        return new JsonResponse(['ok' => true]);
    }

    /** POST /api/chat/typing */
    public function typing(Request $request): JsonResponse
    {
        $this->chat->playerTyping($request->user());

        return new JsonResponse(['ok' => true]);
    }
}
