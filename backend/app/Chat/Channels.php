<?php

namespace App\Chat;

/**
 * Realtime channel names (fixed by the brief, Part G).
 *
 *   private-tenant-{tenantId}-user-{userId}   one player
 *   private-tenant-{tenantId}-staff           all staff of one brand
 *
 * Laravel adds the "private-" prefix itself (PrivateChannel), so the names
 * built here are without it. parse() reads the FULL name sent by the browser.
 */
final class Channels
{
    /** Full channel name as the browser sends it, e.g. "private-tenant-acme-user-5". */
    private const FULL_PATTERN = '/^private-tenant-([a-z][a-z0-9-]{1,19})-(?:user-([1-9][0-9]{0,18})|(staff))$/';

    public static function user(string $tenantId, int $userId): string
    {
        return "tenant-{$tenantId}-user-{$userId}";
    }

    public static function staff(string $tenantId): string
    {
        return "tenant-{$tenantId}-staff";
    }

    /**
     * @return array{tenant: string, kind: 'user'|'staff', user_id: ?int}|null
     *         null when the name is not one of our two channel shapes
     */
    public static function parse(string $fullName): ?array
    {
        if (preg_match(self::FULL_PATTERN, $fullName, $m) !== 1) {
            return null;
        }

        // Tenant ids may contain "-", so "acme-user-5" could be ambiguous only
        // if a brand id itself ended in "-user-<n>" or "-staff"; the id format
        // (and the database check) rule that out.
        return isset($m[3]) && $m[3] === 'staff'
            ? ['tenant' => $m[1], 'kind' => 'staff', 'user_id' => null]
            : ['tenant' => $m[1], 'kind' => 'user', 'user_id' => (int) $m[2]];
    }
}
