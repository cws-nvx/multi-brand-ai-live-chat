<?php

namespace App\Agent;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * P4-05 layer L3 - the physical lock for the assistant's tools.
 *
 * Runs code as the database role "chat_agent", which can only READ accounts,
 * transactions, promotions and faqs (and Row-Level Security still limits it
 * to the current brand). Anything else - e-mails, messages, logins, tokens,
 * any write - is refused BY THE DATABASE, even if our code had a bug.
 *
 * Fail-closed: if the role is missing, switching to it fails and the tool
 * call fails (the turn goes quietly to staff); it never silently runs with
 * the app's full rights.
 */
final class ReadOnlyDatabase
{
    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        if (self::$depth > 0) {
            // Already inside the lock (a tool calling FAQ search): stay in it.
            return $callback();
        }

        DB::statement('SET ROLE '.self::role());
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
            try {
                DB::statement('RESET ROLE');
            } catch (Throwable) {
                // The surrounding transaction failed; its rollback resets the
                // role. The original error is the one that matters.
            }
        }
    }

    public static function role(): string
    {
        $role = (string) config('agent.readonly_role', 'chat_agent');

        // A database identifier we control - checked, never from input.
        return preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) === 1 ? $role : 'chat_agent';
    }
}
