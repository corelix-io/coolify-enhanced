<?php

namespace CorelixIo\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * [CORELIX ENHANCED: ADR-0003 Area 7 / COR-53] One audit event per mutating Corelix API call.
 *
 * Uses Coolify's `auditLog()` (4.6+): redacted, carries ip/user/token/method/path. Since 4.7 it writes an
 * `audit_events` row at once (or when the open transaction commits), visible in Settings > Audit log and
 * `GET /api/v1/audit-events`; calls made through upstream's MCP REST bridge are renamed `mcp.corelix.*`.
 * Only identifiers and the outcome are recorded — never the request body (credentials live there).
 */
class AuditApiMutation
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        // `auditLog()` exists from Coolify 4.6; older bases simply skip the event.
        if (function_exists('auditLog')) {
            $status = $response->getStatusCode();

            auditLog(self::eventName($request->method(), $request->route()?->uri() ?? $request->path()), [
                'route_params' => array_map('strval', array_filter(
                    $request->route()?->parameters() ?? [],
                    fn ($v) => is_scalar($v),
                )),
                'status' => $status,
                'outcome' => $status < 400 ? 'success' : 'failed',
            ], $status < 400 ? 'info' : 'warning');
        }

        return $response;
    }

    /**
     * Deterministic from the route template (no guessing): static segments after `v1`, then the verb.
     * DELETE v1/registries/{uuid} => api.corelix.registries.delete
     * POST v1/registries/{uuid}/sync => api.corelix.registries.sync.post
     * DELETE v1/resources/{type}/{uuid}/networks/{network_uuid} => api.corelix.resources.networks.delete
     */
    public static function eventName(string $method, string $routeUri): string
    {
        $static = array_values(array_filter(
            explode('/', $routeUri),
            fn ($s) => $s !== '' && $s !== 'api' && $s !== 'v1' && ! str_starts_with($s, '{'),
        ));

        return 'api.corelix.'.implode('.', $static ?: ['unknown']).'.'.strtolower($method);
    }
}
