<?php

namespace App\Tenancy\Http;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Layer 3 of brand separation: decide the brand for this request.
 *
 * 1. Read the X-Tenant header, then the subdomain (acme.localhost -> acme).
 * 2. If both are present and disagree -> 400 (someone is mixing brands).
 * 3. If no brand, a badly formed one, or one that does not exist -> 404.
 * 4. Otherwise set it as the current brand (app filter + database setting),
 *    and clear it again when the request is finished.
 *
 * This runs BEFORE login checks, so login tokens are looked up inside the
 * right brand only.
 */
final class ResolveTenant
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $fromHeader = $this->normalise($request->header(config('tenancy.header')));
        $fromHost = $this->fromHost($request->getHost());

        if ($fromHeader !== null && $fromHost !== null && $fromHeader !== $fromHost) {
            return $this->error(400, 'The brand in the header and the address do not match.');
        }

        $tenantId = $fromHeader ?? $fromHost;

        if ($tenantId === null
            || preg_match(TenantContext::ID_PATTERN, $tenantId) !== 1
            || ! Tenant::query()->whereKey($tenantId)->exists()) {
            return $this->error(404, 'Unknown brand.');
        }

        $this->context->set($tenantId);

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }

    private function normalise(?string $value): ?string
    {
        $value = $value === null ? '' : strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    private function fromHost(string $host): ?string
    {
        $host = strtolower($host);

        foreach (config('tenancy.base_domains', []) as $base) {
            $suffix = '.'.strtolower($base);

            if (str_ends_with($host, $suffix)) {
                $label = substr($host, 0, -strlen($suffix));

                // Exactly one label: "acme.localhost" yes, "x.acme.localhost" no.
                return ($label !== '' && ! str_contains($label, '.')) ? $label : null;
            }
        }

        return null;
    }

    private function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
