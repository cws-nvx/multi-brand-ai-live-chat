<?php

namespace App\Chat\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Staff tried to write in a chat that is already closed -> 409. */
final class ConversationClosed extends RuntimeException
{
    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => 'This conversation is closed.'], 409);
    }
}
