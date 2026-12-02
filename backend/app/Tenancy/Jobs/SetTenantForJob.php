<?php

namespace App\Tenancy\Jobs;

use App\Tenancy\TenantContext;
use Closure;

/**
 * Queue-job middleware: run the job as one brand.
 *
 * A queue worker is a long-running process that handles jobs for BOTH brands
 * one after another. Every brand-owned job must say which brand it is for;
 * this middleware sets it for the job and restores the previous state after.
 * (AppServiceProvider also clears the brand before and after EVERY job, so a
 * job that forgets this middleware sees no data rather than the wrong data.)
 */
final class SetTenantForJob
{
    public function __construct(private readonly string $tenantId)
    {
    }

    public function handle(object $job, Closure $next): mixed
    {
        return app(TenantContext::class)->run($this->tenantId, fn () => $next($job));
    }
}
