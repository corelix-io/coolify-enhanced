<?php

namespace CorelixIo\Platform\Services;

use App\Enums\AccessLevel;
use App\Enums\AccessScope;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use CorelixIo\Platform\Support\AccessAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads and writes upstream access grants (`team_user.access`) for the Granular Permissions
 * facade: the Permissions REST API, the MCP tools and the Access Matrix (ADR-0003 Area 1).
 *
 * Upstream's AccessResolver is the only authorization decision point. This class translates
 * the old project-level vocabulary (view_only / deploy / full_access, view / deploy / manage /
 * delete) to grants and back. Every lookup is scoped to a team id (pitfall #60).
 */
class AccessGrantService
{
    /** Old API level => upstream levels. */
    public const LEVEL_GRANTS = [
        'view_only' => ['read'],
        'deploy' => ['deploy'],
        'full_access' => ['write', 'delete'],
    ];

    /** Old permission flag => upstream level. */
    public const PERMISSION_LEVELS = [
        'view' => 'read',
        'deploy' => 'deploy',
        'manage' => 'write',
        'delete' => 'delete',
    ];

    /** Roles AccessResolver::memberGrants() treats as unrestricted. */
    public const ADMIN_ROLES = ['owner', 'admin'];

    /** Tables of AccessResolver::RESOURCE_MODELS (resources that sit in an environment). */
    public const RESOURCE_TABLES = [
        'applications',
        'services',
        'standalone_postgresqls',
        'standalone_mysqls',
        'standalone_mariadbs',
        'standalone_mongodbs',
        'standalone_redis',
        'standalone_keydbs',
        'standalone_dragonflies',
        'standalone_clickhouses',
        'standalone_sqlites',
    ];

    /**
     * Project of the team by UUID, or null. Never resolves a project of another team.
     */
    public static function findProject(int $teamId, string $uuid): ?object
    {
        return DB::table('projects')
            ->where('team_id', $teamId)
            ->where('uuid', $uuid)
            ->first(['id', 'uuid', 'name', 'team_id']);
    }

    /**
     * The `team_user` row of the user in the team, or null when not a member.
     */
    public static function membership(int $teamId, int $userId): ?object
    {
        return DB::table('team_user')
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->first();
    }

    /**
     * Effective member grants, as AccessResolver::memberGrants() computes them.
     *
     * @return list<Grant>|null null for owners and admins (no limits in the team)
     */
    public static function memberGrants(object $membership): ?array
    {
        if (in_array($membership->role ?? null, self::ADMIN_ROLES, true)) {
            return null;
        }

        return self::storedGrants($membership);
    }

    /**
     * Grants to start a write from. A member without stored grants has upstream's default
     * (team-wide read, AccessResolver::defaultMemberGrants()); it is written out explicitly
     * so adding one grant never removes the implicit read.
     *
     * @return list<Grant>
     */
    public static function storedGrants(object $membership): array
    {
        $stored = $membership->access ?? null;

        return $stored === null ? [Grant::team([AccessLevel::Read])] : Grant::listFrom($stored);
    }

    /**
     * @param  list<AccessLevel|string>  $levels
     * @return array<string, true>
     */
    public static function expand(array $levels): array
    {
        $expanded = [];
        foreach ($levels as $level) {
            $level = $level instanceof AccessLevel ? $level : AccessLevel::tryFrom((string) $level);
            foreach ($level?->includes() ?? [] as $included) {
                $expanded[$included->value] = true;
            }
        }

        return $expanded;
    }

    /**
     * Drop levels another level in the set already includes: [read, deploy, write] => [write].
     *
     * @param  list<string>  $levels
     * @return list<string>
     */
    public static function minimize(array $levels): array
    {
        $levels = array_values(array_unique($levels));

        return array_values(array_filter($levels, function (string $level) use ($levels) {
            foreach ($levels as $other) {
                if ($other !== $level && isset(self::expand([$other])[$level])) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Levels the grants give on the project itself: team-wide grants plus project grants.
     * Environment and resource grants do not count, as in AccessGrants::allows() for a project.
     *
     * @param  list<Grant>|null  $grants  null = owner/admin
     * @return array<string, true>
     */
    public static function projectLevels(?array $grants, string $projectUuid): array
    {
        if ($grants === null) {
            return self::expand([AccessLevel::Root]);
        }

        $levels = [];
        foreach ($grants as $grant) {
            if ($grant->scope === AccessScope::Team
                || ($grant->scope === AccessScope::Project && $grant->uuid === $projectUuid)) {
                $levels += self::expand($grant->levels);
            }
        }

        return $levels;
    }

    /**
     * Old API level name for expanded levels.
     *
     * @param  array<string, true>  $levels
     */
    public static function levelName(array $levels): string
    {
        return match (true) {
            isset($levels['write'], $levels['delete']) => 'full_access',
            isset($levels['deploy']) => 'deploy',
            isset($levels['read']) => 'view_only',
            default => 'none',
        };
    }

    /**
     * Old `permissions` JSON shape for expanded levels.
     *
     * @param  array<string, true>  $levels
     * @return array{view: bool, deploy: bool, manage: bool, delete: bool}
     */
    public static function permissionsFor(array $levels): array
    {
        return array_map(fn (string $level) => isset($levels[$level]), self::PERMISSION_LEVELS);
    }

    /**
     * Grants scoped to the project, one of its environments or a resource inside it.
     *
     * @param  list<Grant>  $grants
     * @return list<Grant>
     */
    public static function grantsInProject(array $grants, object $project): array
    {
        $environmentUuids = null;
        $resourceUuids = null;

        $inProject = [];
        foreach ($grants as $grant) {
            $match = match ($grant->scope) {
                AccessScope::Team => false,
                AccessScope::Project => $grant->uuid === $project->uuid,
                AccessScope::Environment => in_array(
                    $grant->uuid,
                    $environmentUuids ??= self::environmentUuids($project),
                    true,
                ),
                AccessScope::Resource => in_array(
                    $grant->uuid,
                    $resourceUuids ??= self::resourceUuids($project, self::resourceGrantUuids($grants)),
                    true,
                ),
            };
            if ($match) {
                $inProject[] = $grant;
            }
        }

        return $inProject;
    }

    /**
     * @param  list<Grant>  $grants
     */
    public static function hasTeamGrant(array $grants): bool
    {
        foreach ($grants as $grant) {
            if ($grant->scope === AccessScope::Team && $grant->levels !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace (or remove, when $levels is null or empty) the grant on one scope.
     *
     * @param  list<Grant>  $grants
     * @param  list<string>|null  $levels
     * @return list<Grant>
     */
    public static function withScopedGrant(array $grants, AccessScope $scope, ?string $uuid, ?array $levels): array
    {
        $kept = array_values(array_filter(
            $grants,
            fn (Grant $grant) => ! ($grant->scope === $scope && $grant->uuid === $uuid),
        ));

        if ($levels !== null && $levels !== []) {
            $kept[] = new Grant($scope, $uuid, AccessLevel::parseMany($levels));
        }

        return $kept;
    }

    /**
     * Members of the team with access to the project, in the old list shape plus `grants`.
     * Owners and admins are not listed (they have no stored limits), as before.
     *
     * @return list<array{id: int, user_id: int, user_name: string|null, user_email: string|null, permissions: array<string, bool>, permission_level: string, grants: list<array>}>
     */
    public static function listProjectAccess(int $teamId, object $project): array
    {
        $members = DB::table('team_user')
            ->join('users', 'users.id', '=', 'team_user.user_id')
            ->where('team_user.team_id', $teamId)
            ->orderBy('team_user.id')
            ->get(['team_user.id', 'team_user.user_id', 'team_user.role', 'team_user.access', 'users.name', 'users.email']);

        $rows = [];
        foreach ($members as $member) {
            $grants = self::memberGrants($member);
            if ($grants === null) {
                continue;
            }

            $teamGrants = array_values(array_filter($grants, fn (Grant $grant) => $grant->scope === AccessScope::Team && $grant->levels !== []));
            $inProject = array_values(array_filter(self::grantsInProject($grants, $project), fn (Grant $grant) => $grant->levels !== []));
            if ($teamGrants === [] && $inProject === []) {
                continue;
            }

            $levels = self::projectLevels($grants, $project->uuid);
            $rows[] = [
                'id' => (int) $member->id,
                'user_id' => (int) $member->user_id,
                'user_name' => $member->name,
                'user_email' => $member->email,
                'permissions' => self::permissionsFor($levels),
                'permission_level' => self::levelName($levels),
                'grants' => Grant::listToArray([...$teamGrants, ...$inProject]),
            ];
        }

        return $rows;
    }

    /**
     * Add a project grant. Returns `not_member`, `exists`, or `created` with the membership id.
     *
     * @return array{status: string, id?: int}
     */
    public static function grantProjectAccess(int $teamId, object $project, int $userId, string $level, string $via): array
    {
        return self::mutate($teamId, $userId, $project, $via, function (array $grants) use ($project, $level) {
            if (self::projectGrant($grants, $project->uuid) !== null) {
                return 'exists';
            }

            return self::withScopedGrant($grants, AccessScope::Project, $project->uuid, self::LEVEL_GRANTS[$level]);
        }, 'created');
    }

    /**
     * Set the levels of the project grant. The member must already have a grant in the project
     * (on it, an environment or a resource), as the old API required a project_user row.
     *
     * @return array{status: string, id?: int}
     */
    public static function updateProjectAccess(int $teamId, object $project, int $userId, string $level, string $via): array
    {
        return self::mutate($teamId, $userId, $project, $via, function (array $grants) use ($project, $level) {
            if (self::grantsInProject($grants, $project) === []) {
                return 'not_found';
            }

            return self::withScopedGrant($grants, AccessScope::Project, $project->uuid, self::LEVEL_GRANTS[$level]);
        }, 'updated');
    }

    /**
     * Remove every grant inside the project: on it, its environments and its resources.
     * Team-wide grants are not touched (they are not project access).
     *
     * @return array{status: string, id?: int}
     */
    public static function revokeProjectAccess(int $teamId, object $project, int $userId, string $via): array
    {
        return self::mutate($teamId, $userId, $project, $via, function (array $grants) use ($project) {
            $inProject = self::grantsInProject($grants, $project);
            if ($inProject === []) {
                return 'not_found';
            }

            return array_values(array_filter($grants, fn (Grant $grant) => ! in_array($grant, $inProject, true)));
        }, 'revoked');
    }

    /**
     * Whether the member has the old permission (view/deploy/manage/delete) on the project.
     * Null when the user is not a member of the team.
     */
    public static function checkProjectPermission(int $teamId, object $project, int $userId, string $permission): ?bool
    {
        $membership = self::membership($teamId, $userId);
        if ($membership === null) {
            return null;
        }

        $levels = self::projectLevels(self::memberGrants($membership), $project->uuid);

        return isset($levels[self::PERMISSION_LEVELS[$permission]]);
    }

    /**
     * Apply scope changes to a member's current grants (Access Matrix save). The changes are
     * applied to the row read under the lock, so a concurrent edit elsewhere is not lost.
     *
     * @param  list<array{0: AccessScope, 1: string, 2: list<string>|null}>  $changes  scope, uuid, levels (null = remove)
     */
    public static function applyScopedChanges(int $teamId, int $userId, array $changes, string $via): bool
    {
        $result = self::mutate($teamId, $userId, null, $via, function (array $grants) use ($changes) {
            foreach ($changes as [$scope, $uuid, $levels]) {
                $grants = self::withScopedGrant($grants, $scope, $uuid, $levels);
            }

            return $grants;
        }, 'updated');

        return $result['status'] === 'updated';
    }

    /**
     * Read-modify-write of one member's grants under a row lock, then flush the resolver and audit.
     *
     * @param  callable(list<Grant>): (list<Grant>|string)  $change  new grants, or a status to stop
     * @return array{status: string, id?: int}
     */
    private static function mutate(int $teamId, int $userId, ?object $project, string $via, callable $change, string $doneStatus): array
    {
        $result = DB::transaction(function () use ($teamId, $userId, $project, $via, $change, $doneStatus) {
            $membership = DB::table('team_user')
                ->where('team_id', $teamId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();
            if ($membership === null) {
                return ['status' => 'not_member'];
            }

            $before = self::storedGrants($membership);
            $after = $change($before);
            if (is_string($after)) {
                return ['status' => $after];
            }
            if (Grant::listToArray($after) === Grant::listToArray($before) && ($membership->access ?? null) !== null) {
                return ['status' => 'unchanged', 'id' => (int) $membership->id];
            }

            DB::table('team_user')->where('id', $membership->id)->update([
                'access' => json_encode(Grant::listToArray($after)),
                'updated_at' => now(),
            ]);

            AccessAudit::record('grant.changed', array_filter([
                'team_id' => $teamId,
                'via' => $via,
                'resource' => $project !== null ? 'project' : 'team_member',
                'project_uuid' => $project?->uuid,
                'project_name' => $project?->name,
                'member_id' => $userId,
                'before' => ($membership->access ?? null) === null ? null : Grant::listToArray($before),
                'after' => Grant::listToArray($after),
            ], fn ($value) => $value !== null));

            return ['status' => $doneStatus, 'id' => (int) $membership->id];
        });

        self::flushResolver();

        return $result;
    }

    /**
     * @param  list<Grant>  $grants
     */
    private static function projectGrant(array $grants, string $projectUuid): ?Grant
    {
        foreach ($grants as $grant) {
            if ($grant->scope === AccessScope::Project && $grant->uuid === $projectUuid) {
                return $grant;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function environmentUuids(object $project): array
    {
        return DB::table('environments')->where('project_id', $project->id)->pluck('uuid')->map(fn ($uuid) => (string) $uuid)->all();
    }

    /**
     * @param  list<Grant>  $grants
     * @return list<string>
     */
    private static function resourceGrantUuids(array $grants): array
    {
        $uuids = [];
        foreach ($grants as $grant) {
            if ($grant->scope === AccessScope::Resource) {
                $uuids[] = (string) $grant->uuid;
            }
        }

        return $uuids;
    }

    /**
     * Which of the given resource UUIDs sit in an environment of the project.
     *
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private static function resourceUuids(object $project, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $environmentIds = DB::table('environments')->where('project_id', $project->id)->pluck('id')->all();
        if ($environmentIds === []) {
            return [];
        }

        $found = [];
        foreach (self::RESOURCE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('environment_id', $environmentIds)->whereIn('uuid', $candidates)->pluck('uuid') as $uuid) {
                $found[] = (string) $uuid;
            }
        }

        return $found;
    }

    private static function flushResolver(): void
    {
        if (class_exists(AccessResolver::class)) {
            app(AccessResolver::class)->flush();
        }
    }
}
