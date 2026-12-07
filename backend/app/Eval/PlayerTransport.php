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
        private readonly ?Closure $photoSender = null,
        private readonly ?Closure $getter = null,
    ) {}

    /** For tests: send (and, for the receipt eval, send photos / read pages) through the given functions instead of HTTP. */
    public static function using(Closure $sender, ?Closure $photoSender = null, ?Closure $getter = null, ?Closure $burstEnd = null): self
    {
        $transport = new self('', $sender, $photoSender, $getter);
        $transport->burstEnd = $burstEnd;

        return $transport;
    }

    private ?Closure $burstEnd = null;

    /**
     * The player has stopped sending (a photo + a question are one burst).
     * In the real app nothing needs doing: the worker waits ~2 s to collect a
     * burst into one turn. Tests run turns at once, so they hold the turn
     * back and run it here - the same "one turn per burst" as production.
     */
    public function endOfBurst(User $player): void
    {
        if ($this->burstEnd !== null) {
            ($this->burstEnd)($player);
        }
    }

    /** Login tokens are brand-locked (phase 1): created inside the user's own brand. */
    private function token(User $user): string
    {
        return $this->tokens[$user->id] ??= app(TenantContext::class)->run(
            $user->tenant_id,
            fn () => $user->createToken('chat-eval', ['*'], now()->addHours(6))->plainTextToken,
        );
    }

    /**
     * Phase 6 receipt eval: send a photo the way the player's browser does
     * (the 📷 button -> POST /api/chat/attachments, same checks and limits).
     *
     * @return array{id: int, conversation_id: int}
     */
    public function sendPhoto(User $player, string $bytes, string $fileName): array
    {
        if ($this->photoSender !== null) {
            return ($this->photoSender)($player, $bytes, $fileName);
        }

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            // The player's clock starts when the photo really goes out - not
            // while the eval waits out the 5-photos-per-minute limit.
            $sentNs = hrtime(true);
            $response = Http::withToken($this->token($player))
                ->withHeaders(['X-Tenant' => $player->tenant_id])
                ->acceptJson()
                ->timeout(30)
                ->attach('image', $bytes, $fileName, ['Content-Type' => 'image/jpeg'])
                ->post(rtrim($this->baseUrl, '/').'/api/chat/attachments', ['client_message_id' => (string) Str::uuid()]);

            if ($response->status() === 429 && $attempt < 4) {
                // The same 5-photos-per-minute limit a real player meets: wait as asked.
                $this->rateLimitedWaits++;
                sleep(max(1, min(60, (int) ($response->header('Retry-After') ?: 15))));

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException('The chat API refused the eval photo (HTTP '.$response->status().').');
            }

            return [
                'id' => (int) $response->json('message.id'),
                'conversation_id' => (int) $response->json('message.conversation_id'),
                'sent_ns' => $sentNs,
            ];
        }

        throw new RuntimeException('The chat API kept saying "too many photos".');
    }

    /** Read a page of the chat API as this user (player or staff) - what their browser receives. */
    public function get(User $user, string $path): array
    {
        if ($this->getter !== null) {
            return ($this->getter)($user, $path);
        }
        $response = Http::withToken($this->token($user))
            ->withHeaders(['X-Tenant' => $user->tenant_id])
            ->acceptJson()
            ->timeout(15)
            ->get(rtrim($this->baseUrl, '/').$path);
        if (! $response->successful()) {
            throw new RuntimeException("The chat API refused {$path} (HTTP {$response->status()}).");
        }

        return (array) $response->json();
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

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $response = Http::withToken($this->token($player))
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
