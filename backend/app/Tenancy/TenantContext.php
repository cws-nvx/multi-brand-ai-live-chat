<?php

namespace App\Tenancy;

use App\Tenancy\Exceptions\TenantNotSet;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Throwable;

/**
 * "Which brand are we working for right now?" - one place, for the whole app.
 *
 * Every time the brand changes, the same value is copied into the database
 * session setting "app.tenant_id", which Row-Level Security reads. So the app
 * filter (layer 1) and the database lock (layer 2) always agree.
 *
 * Fail-closed: when no brand is set, require() throws, and the database sees
 * an empty setting, which matches no rows.
 */
final class TenantContext
{
    public const ID_PATTERN = '/^[a-z][a-z0-9-]{1,19}$/';

    private ?string $tenantId = null;

    public function __construct(private readonly DatabaseManager $db)
    {
    }

    public function id(): ?string
    {
        return $this->tenantId;
    }

    /** The current brand, or an exception. Never "all brands". */
    public function require(): string
    {
        if ($this->tenantId === null) {
            throw new TenantNotSet;
        }

        return $this->tenantId;
    }

    public function set(string $tenantId): void
    {
        if (preg_match(self::ID_PATTERN, $tenantId) !== 1) {
            throw new InvalidArgumentException('Invalid brand id format.');
        }

        $this->tenantId = $tenantId;
        $this->applyToDatabase();
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->applyToDatabase();
    }

    /**
     * Run code as one brand, then restore whatever was set before
     * (also when the code throws). Used by seeders, jobs and the eval runner.
     */
    public function run(string $tenantId, callable $callback): mixed
    {
        $previous = $this->tenantId;
        $this->set($tenantId);

        try {
            $result = $callback();
        } catch (Throwable $original) {
            // Restore the previous brand, but never let a failure WHILE
            // restoring (e.g. the database transaction is already aborted)
            // hide the original error. The in-memory brand is always restored;
            // the database setting is reverted by the transaction rollback.
            $this->tenantId = $previous;
            try {
                $this->applyToDatabase();
            } catch (Throwable) {
                // intentionally ignored - $original is the error that matters
            }

            throw $original;
        }

        $previous === null ? $this->clear() : $this->set($previous);

        return $result;
    }

    /** Copy the current brand into the database session ('' = none). */
    public function applyToDatabase(?Connection $connection = null): void
    {
        ($connection ?? $this->db->connection())->statement(
            "select set_config('app.tenant_id', ?, false)",
            [$this->tenantId ?? '']
        );
    }
}
