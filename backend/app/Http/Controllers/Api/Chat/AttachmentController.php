<?php

namespace App\Http\Controllers\Api\Chat;

use App\Chat\ChatPresenter;
use App\Chat\ChatService;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Receipts\ImageCleaner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 6: receipt photos.
 *
 *   POST /api/chat/attachments          player uploads a photo (P6-04 checks + clean copy)
 *   GET  /api/chat/attachments/{id}     player views THEIR OWN photo
 *   GET  /api/staff/attachments/{id}    staff of the SAME brand view it
 *
 * Images are never under a public URL: every view goes through here, behind
 * login, brand check (another brand's id is simply 404 - the brand filter and
 * Row-Level Security both hide it) and, for players, an ownership check.
 */
final class AttachmentController extends Controller
{
    public function __construct(
        private readonly ChatService $chat,
        private readonly ChatPresenter $presenter,
    ) {
    }

    public function upload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // 5 MB in kilobytes; the real type is checked from the bytes below.
            'image' => ['required', 'file', 'max:5120'],
            'client_message_id' => ['nullable', 'uuid'],
        ]);

        try {
            $clean = ImageCleaner::clean((string) file_get_contents($validated['image']->getRealPath()));
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }

        $player = $request->user();
        $result = $this->chat->playerSendImage($player, $clean, $validated['client_message_id'] ?? null);

        return new JsonResponse(
            ['message' => $this->presenter->forPlayer($result['message'], $player)],
            $result['created'] ? 201 : 200,
        );
    }

    public function showForPlayer(Request $request, Attachment $attachment): Response
    {
        $ownsIt = Conversation::query()->whereKey($attachment->conversation_id)->where('user_id', $request->user()->id)->exists();
        abort_unless($ownsIt, 404);

        return $this->file($attachment);
    }

    public function showForStaff(Attachment $attachment): Response
    {
        return $this->file($attachment);
    }

    private function file(Attachment $attachment): Response
    {
        $bytes = Storage::disk((string) config('receipts.disk'))->get($attachment->path);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="receipt-'.$attachment->id.'.jpg"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
