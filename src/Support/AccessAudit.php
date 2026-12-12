<?php

namespace CorelixIo\Platform\Support;

use Illuminate\Support\Facades\Log;

/**
 * Audit events for access-grant changes made by Corelix (ADR-0003 Areas 1 and 7).
 *
 * Writes through upstream's `auditLog()` (bootstrap/helpers/audit.php, v4.5+), so the events
 * land in `audit_events` and on Settings > Audit log. Event names:
 *   access.grant.changed  one member's grants changed through the Permissions API or the Access Matrix
 *   access.migrated       one member's project_user/environment_user rows were converted to grants
 *
 * `via` in the context says where the change came from: api, ui, migration or cli.
 */
class AccessAudit
{
    public static function record(string $action, array $context = []): void
    {
        try {
            if (! function_exists('auditLog')) {
                return;
            }

            auditLog('access.'.$action, $context);
        } catch (\Throwable $e) {
            // An audit failure must never break the change being audited.
            Log::warning('AccessAudit: auditLog failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
