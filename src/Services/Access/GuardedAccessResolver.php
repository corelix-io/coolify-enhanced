<?php

namespace CorelixIo\Platform\Services\Access;

use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use CorelixIo\Platform\Services\AccessGrantMigrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * COR-226: upstream's AccessResolver, except that a member without stored grants gets nothing,
 * instead of upstream's team-wide read, while the Granular Permissions conversion is pending
 * (AccessGrantMigrator::conversionPending()).
 *
 * Without it, a 2026_11_12_000001 that throws rolls back and the container keeps serving: every
 * member who was restricted by Granular Permissions would read every project in the team until
 * someone noticed the log line. The deploy cannot be stopped from here (execline `foreground`
 * returns 0 and addon-migration exits 0 by design), so the access check fails closed instead.
 *
 * - Writes nothing: a later successful run still converts every member to their real grants.
 * - Owners and admins are unchanged (upstream returns null for them), so they can repair it.
 * - Switches itself off once 000001 is recorded in `migrations`; from then on this is upstream.
 * - Also covers the seconds between upstream's 2026_10_25_100000 committing `team_user.access`
 *   and 000001 committing, while the upstream migrations in between run.
 *
 * A narrow exception to ADR-0003 Area 1 ("no Corelix resolver"): every decision stays upstream's.
 * Bound by GranularPermissionsProvider::bindAccessGrantMigrationGuard(). memberGrants() copies
 * upstream's signature; overlays.lock pins app/Services/Access/AccessResolver.php, and a STALE row
 * means re-check it (a mismatch is a fatal on class load) and that every upstream access path still
 * goes through memberGrants().
 */
class GuardedAccessResolver extends AccessResolver
{
    private ?bool $conversionPending = null;

    private static bool $warned = false;

    /**
     * @return list<Grant>|null null for owners and admins, who have no limits in the team
     */
    public function memberGrants(User $user, int $teamId): ?array
    {
        $grants = parent::memberGrants($user, $teamId);
        if ($grants === null || ! self::isUpstreamDefault($grants) || ! $this->conversionPending()) {
            return $grants;
        }

        // Upstream reads the membership from a relation that may have been loaded earlier in the
        // request. The table decides whether access is really NULL.
        $stored = DB::table('team_user')
            ->where('team_id', $teamId)
            ->where('user_id', $user->getKey())
            ->value('access');
        if ($stored !== null) {
            return Grant::listFrom($stored);
        }

        if (! self::$warned) {
            self::$warned = true;
            Log::warning('[corelix] Access-grant conversion '.AccessGrantMigrator::CONVERSION_MIGRATION.' has not completed: members without stored grants see nothing until `php artisan migrate` succeeds. Owners and admins are not affected. Review with `php artisan corelix:access:migrate --dry-run`.');
        }

        return [];
    }

    public function flush(): void
    {
        parent::flush();
        $this->conversionPending = null;
    }

    private function conversionPending(): bool
    {
        return $this->conversionPending ??= AccessGrantMigrator::conversionPending();
    }

    /**
     * @param  list<Grant>  $grants
     */
    private static function isUpstreamDefault(array $grants): bool
    {
        return Grant::listToArray($grants) === Grant::listToArray(AccessResolver::defaultMemberGrants());
    }
}
