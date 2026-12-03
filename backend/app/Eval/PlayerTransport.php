<?php

namespace App\Eval;

use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * How the eval "presses send" as a player (P5-02: as close to production as
 * possible). The real transport posts to the chat API over HTTP with the
 * player's own login token and the brand header - the same request the
 * player's browser makes, through every check (login, brand, role, rate
 * limit, message rules). Tests use an in-process transport instead.
 */
class PlayerTransport
{
    /** @var array<int, string> user id => login token for this eval run */
    private array $tokens = [];

    /** How many times the chat API said "too many messages" and the eval waited. */
    public int $rateLimitedWaits = 0;

    public function __construct(
        private readonly string $baseUrl,
        private readonly ?Closure $sender = null,
    ) {
    }

    /** For tests: send through the given function instead of HTTP. */
    public static function using(Closure $sender): self
    {
        return new self('', $sender);
    }

    /**
     * Send one player message; returns the saved message id and its chat id.
     *
     * @return array{id: int, conversation_id: int}
     */
    public function send(User $player, string $body): array
    {
        if ($this->sender !== null) {
            return ($this->sender)($player, $body);
        }

        // Login tokens are brand-locked (phase 1): create it inside the player's brand.
        $token = $this->tokens[$player->id] ??= app(TenantContext::class)->run(
            $player->tenant_id,
            fn () => $player->createToken('chat-eval', ['*'], now()->addHours(6))->plainTextToken,
        );

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $response = Http::withToken($token)
                ->withHeaders(['X-Tenant' => $player->tenant_id])
                ->acceptJson()
                ->timeout(15)
                ->post(rtrim($this->baseUrl, '/').'/api/chat/messages', [
                    'body' => $body,
                    'client_message_id' => (string) Str::uuid(),
                ]);

            if ($response->status() === 429 && $attempt < 4) {
                // The same per-player limit a real player meets: wait as asked, then resend.
                $this->rateLimitedWaits++;
                sleep(max(1, min(60, (int) ($response->header('Retry-After') ?: 10))));

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException('The chat API refused the eval message (HTTP '.$response->status().').');
            }

            return [
                'id' => (int) $response->json('message.id'),
                'conversation_id' => (int) $response->json('message.conversation_id'),
            ];
        }

        throw new RuntimeException('The chat API kept saying "too many messages".');
    }
}
