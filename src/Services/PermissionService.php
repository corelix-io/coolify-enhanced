<?php

namespace CorelixIo\Platform\Services;

use App\Models\User;

/**
 * Team and role helpers for Corelix's own resources (clusters, networks, registries, DNS).
 *
 * Project, environment and resource access is decided by upstream's AccessResolver
 * (ADR-0003 Area 1). The project_user / environment_user checks that lived here are retired.
 */
class PermissionService
{
    /**
     * Whether the old Granular Permissions resolver was switched on (CORELIX_PLATFORM).
     * Read by AccessGrantMigrator to decide whether project_user rows were ever enforced.
     */
    public static function isEnabled(): bool
    {
        return config('corelix-platform.enabled', false);
    }

    /**
     * The user's role on a specific team (not the active team), or null when not a member.
     */
    public static function roleInTeam(mixed $user, int $teamId): ?string
    {
        if (! is_object($user)) {
            return null;
        }

        if (method_exists($user, 'roleInTeam')) {
            return $user->roleInTeam($teamId);
        }

        return $user->teams()->where('teams.id', $teamId)->first()?->pivot?->role;
    }

    /**
     * Owner or admin of the RESOURCE's team, not of the caller's active team.
     *
     * An owner/admin of team A must not pass on a team B resource (COR-62 CORE-02).
     * Fails closed when the resource's team cannot be resolved. Team 0 (root) is valid.
     */
    public static function isAdminOn(mixed $user, mixed $resource): bool
    {
        $teamId = static::teamIdOf($resource);

        return $teamId !== null && static::isTeamAdmin($user, $teamId);
    }

    /**
     * Whether the user is a member of the team that owns the resource.
     */
    public static function belongsToResourceTeam(mixed $user, mixed $resource): bool
    {
        $teamId = static::teamIdOf($resource);
        if ($teamId === null || ! is_object($user) || ! isset($user->teams)) {
            return false;
        }

        return $user->teams->contains('id', $teamId);
    }

    /**
     * Resolve the owning team id of a resource (strict null: team 0 is the root team).
     */
    public static function teamIdOf(mixed $resource): ?int
    {
        if (! is_object($resource)) {
            return null;
        }

        if (isset($resource->team_id)) {
            return (int) $resource->team_id;
        }

        if (method_exists($resource, 'team') && ($team = $resource->team()) && isset($team->id)) {
            return (int) $team->id;
        }

        foreach (['environment', 'project'] as $parent) {
            $related = $resource->{$parent} ?? null;
            if (is_object($related) && ($teamId = static::teamIdOf($related)) !== null) {
                return $teamId;
            }
        }

        return null;
    }

    /**
     * Resolve the active team ID for the current request (API token or session).
     */
    public static function resolveActiveTeamId(): ?int
    {
        $teamId = function_exists('getTeamIdFromToken') ? getTeamIdFromToken() : null;

        return $teamId ?? currentTeam()?->id;
    }

    /**
     * Resolve the authenticated user's role on the current team.
     *
     * Uses roleInTeam() when available — never currentTeam()->pivot, which is
     * not populated by Coolify's cached currentTeam() helper.
     */
    public static function roleOnCurrentTeam(User $user): ?string
    {
        $teamId = static::resolveActiveTeamId();

        // NOTE: strict null check — Coolify's root team has id 0, and the instance
        // owner sits on it. `! $teamId` would treat team 0 as "no team resolved"
        // and wrongly deny every root-team admin/owner.
        if ($teamId === null) {
            return null;
        }

        if (method_exists($user, 'roleInTeam')) {
            return $user->roleInTeam($teamId);
        }

        return $user->teams()->where('teams.id', $teamId)->first()?->pivot?->role;
    }

    /**
     * Whether the user is owner or admin on the current (or token) team.
     */
    public static function isTeamAdmin(mixed $user, ?int $teamId = null): bool
    {
        $teamId ??= static::resolveActiveTeamId();

        // NOTE: strict null check — Coolify's root team has id 0, and the instance
        // owner sits on it. `! $teamId` would treat team 0 as "no team resolved"
        // and 403 every root-team admin/owner (the exact custom-templates bug).
        if ($teamId === null) {
            return false;
        }

        if (method_exists($user, 'isAdminOfTeam')) {
            return $user->isAdminOfTeam($teamId);
        }

        $role = method_exists($user, 'roleInTeam')
            ? $user->roleInTeam($teamId)
            : $user->teams()->where('teams.id', $teamId)->first()?->pivot?->role;

        return in_array($role, config('corelix-platform.bypass_roles', ['owner', 'admin']), true);
    }

    /**
     * Whether the user is owner/admin of the instance's root team (id 0) and the
     * active team context (token or session) IS the root team.
     *
     * Instance-global resources (e.g. custom template sources, which have no team_id)
     * must be gated on this, not on admin of an arbitrary team (COR-62 W-05/T-06).
     */
    public static function isInstanceAdminOnTeam(mixed $user, ?int $teamId = null): bool
    {
        $teamId ??= static::resolveActiveTeamId();

        return $teamId === 0 && static::isTeamAdmin($user, 0);
    }

    /**
     * Abort with 403 unless the user is owner or admin on the current team.
     */
    public static function requireTeamAdmin(mixed $user): void
    {
        if (! is_object($user) || ! static::isTeamAdmin($user)) {
            abort(403, 'Unauthorized. Admin or owner role required.');
        }
    }

    /**
     * Abort with 403 unless the user is an instance admin acting on the root team (id 0).
     *
     * Guards coolify_instance backups, which archive /data/coolify (APP_KEY, SSH keys).
     * Both conditions are required: an instance admin whose active team is not the root
     * team must not be able to create a schedule the job would refuse anyway.
     */
    public static function requireInstanceAdmin(mixed $user, ?int $teamId): void
    {
        if (
            $teamId !== 0
            || ! is_object($user)
            || ! method_exists($user, 'isInstanceAdmin')
            || ! $user->isInstanceAdmin()
        ) {
            abort(403, 'Unauthorized. Instance admin on the root team required.');
        }
    }
}
