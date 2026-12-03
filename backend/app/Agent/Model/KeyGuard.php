<?php

namespace App\Agent\Model;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Precautions for the DeepSeek key (the user's key is a PRODUCTION key on a
 * shared account - decision 2026-12-03):
 *
 *  - Host lock: the key is only ever sent over HTTPS to exactly
 *    api.deepseek.com. A mistyped or tampered DEEPSEEK_BASE_URL (another
 *    host, http://, a user@host trick, an odd port) sends NOTHING.
 *  - Call-rate limit: at most N model calls per minute for the whole app,
 *    so a bug or a flood of messages cannot hammer the shared account.
 *
 * (The spend cap - AiBudget - is the money limit; this is about the key.)
 */
final class KeyGuard
{
    /** The chat-completions address, or null if the configured address is not allowed. */
    public static function endpoint(): ?string
    {
        $base = (string) config('agent.deepseek.base_url');
        $parts = parse_url($base);
        $allowed = (string) config('agent.deepseek.allowed_host', 'api.deepseek.com');

        if (! is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== $allowed
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        return 'https://'.$allowed.'/chat/completions';
    }

    /** Count one call; false if the per-minute limit is already reached. */
    public static function allowCall(): bool
    {
        $max = max(1, (int) config('agent.deepseek.max_calls_per_minute', 30));
        if (RateLimiter::tooManyAttempts('deepseek-calls', $max)) {
            return false;
        }
        RateLimiter::hit('deepseek-calls', 60);

        return true;
    }
}
