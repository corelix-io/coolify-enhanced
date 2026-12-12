<?php

namespace CorelixIo\Platform\Services;

use App\Enums\AccessLevel;
use App\Enums\AccessScope;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use CorelixIo\Platform\Support\AccessAudit;
use CorelixIo\Platform\Support\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-way conversion of `project_user` / `environment_user` rows to upstream access grants on
 * `team_user.access` (ADR-0003 Area 1, binding rules). Fail closed: no member ever ends up with
 * more access than the old resolver gave.
 *
 * - Flags map view→read, deploy→deploy, manage→write, delete→delete. A row without `view` gives
 *   nothing (every upstream level includes read). `manage` without `deploy` is dropped (write
 *   includes deploy). Unreadable JSON gives nothing.
 * - No environment overrides in a project → one project grant.
 * - Overrides in a project → per-environment grants only (override levels for overridden
 *   environments, project levels for the others that exist now), no project grant.
 * - `cascade_permissions` off → only override rows convert (project rows never reached resources).
 * - Owners and admins are skipped (upstream gives them unrestricted access).
 * - Members with no rows get `[]` (see nothing), never upstream's team-wide read default.
 * - Members whose `team_user.access` is already set are skipped (idempotent).
 * - When the old resolver was not enforced, nothing is written: upstream's default (team-wide read)
 *   is narrower than what members had then. Not enforced = feature or CORELIX_PLATFORM off, or the
 *   project_user table was created after upstream's grants (Corelix installed on a v4.6 base: the
 *   old rows never decided anything there).
 */
class AccessGrantMigrator
{
    public const STATUS_MIGRATE = 'migrate';

    public const STATUS_LOCKOUT = 'lockout';

    public const STATUS_SKIP_ADMIN = 'skip_admin';

    public const STATUS_SKIP_EXISTING = 'skip_existing';

    public const STATUS_SKIP_NOT_ENFORCED = 'skip_not_enforced';

    /** Upstream migration that adds team_user.access. */
    public const UPSTREAM_GRANTS_MIGRATION = '2026_10_25_100000_add_access_grants_to_team_members_and_tokens';

    /** Our migration that created project_user. */
    public const PROJECT_USER_MIGRATION = '2024_01_01_000002_create_project_user_table';

    /** Our migration that runs this conversion. */
    public const CONVERSION_MIGRATION = '2026_11_12_000001_migrate_project_user_to_access_grants';

    /**
     * Whether the old Granular Permissions resolver was enforcing access on this instance.
     */
    public static function wasEnforced(): bool
    {
        return PermissionService::isEnabled()
            && Feature::enabled('GRANULAR_PERMISSIONS')
            && self::oldTablesPredateGrants();
    }

    /**
     * Whether project_user existed before upstream's grants, i.e. this is an upgrade from a Corelix
     * release that enforced it. Compares migration batches; when the record is missing either way,
     * answers true so the conversion runs (the conversion never widens access).
     */
    public static function oldTablesPredateGrants(): bool
    {
        $table = self::migrationsTable();
        if (! Schema::hasTable($table)) {
            return true;
        }

        $batches = DB::table($table)
            ->whereIn('migration', [self::PROJECT_USER_MIGRATION, self::UPSTREAM_GRANTS_MIGRATION])
            ->pluck('batch', 'migration');
        $projectUserBatch = $batches[self::PROJECT_USER_MIGRATION] ?? null;
        $grantsBatch = $batches[self::UPSTREAM_GRANTS_MIGRATION] ?? null;

        return $projectUserBatch === null || $grantsBatch === null || (int) $projectUserBatch < (int) $grantsBatch;
    }

    /**
     * Whether members may still be waiting for the conversion (COR-226): the old resolver was
     * enforcing and CONVERSION_MIGRATION is not recorded. True between upstream adding
     * `team_user.access` and the conversion committing, and for as long as a failed conversion is
     * not re-run. A failed migration is never recorded, and the deploy keeps serving whatever the
     * exit code (execline `foreground` returns 0, addon-migration exits 0 by design).
     */
    public static function conversionPending(): bool
    {
        $table = self::migrationsTable();
        if (Schema::hasTable($table) && DB::table($table)->where('migration', self::CONVERSION_MIGRATION)->exists()) {
            return false;
        }

        return self::wasEnforced();
    }

    private static function migrationsTable(): string
    {
        $table = config('database.migrations.table') ?? config('database.migrations');

        return is_string($table) ? $table : 'migrations';
    }

    /**
     * Compute the before/after of every team membership. Reads only; works without the
     * `team_user.access` column so it can run against a copy of production before the upgrade.
     *
     * @return array{enforced: bool, cascade: bool, has_access_column: bool, rows: list<array>}
     */
    public function plan(?bool $enforced = null): array
    {
        $enforced ??= self::wasEnforced();
        $cascade = (bool) config('corelix-platform.cascade_permissions', true);
        $hasAccessColumn = Schema::hasColumn('team_user', 'access');

        $memberColumns = ['team_user.id', 'team_user.team_id', 'team_user.user_id', 'team_user.role', 'users.email'];
        if ($hasAccessColumn) {
            $memberColumns[] = 'team_user.access';
        }
        $members = DB::table('team_user')
            ->leftJoin('users', 'users.id', '=', 'team_user.user_id')
            ->orderBy('team_user.team_id')
            ->orderBy('team_user.id')
            ->get($memberColumns);

        $projects = DB::table('projects')->orderBy('id')->get(['id', 'uuid', 'name', 'team_id'])->groupBy('team_id');
        $environments = DB::table('environments')->orderBy('id')->get(['id', 'uuid', 'name', 'project_id'])->groupBy('project_id');
        $projectRows = Schema::hasTable('project_user')
            ? DB::table('project_user')->get(['id', 'project_id', 'user_id', 'permissions'])->groupBy('user_id')
            : collect();
        $environmentRows = Schema::hasTable('environment_user')
            ? DB::table('environment_user')->get(['id', 'environment_id', 'user_id', 'permissions'])->groupBy('user_id')
            : collect();

        $rows = [];
        foreach ($members as $member) {
            $teamId = (int) $member->team_id;
            $row = [
                'team_id' => $teamId,
                'team_user_id' => (int) $member->id,
                'user_id' => (int) $member->user_id,
                'email' => $member->email,
                'role' => $member->role,
                'status' => self::STATUS_MIGRATE,
                'before' => [],
                'grants' => [],
                'notes' => [],
            ];

            $userProjectRows = collect($projectRows->get($member->user_id, []))->keyBy('project_id');
            $userEnvironmentRows = collect($environmentRows->get($member->user_id, []))->keyBy('environment_id');

            $grants = [];
            foreach ($projects->get($teamId, []) as $project) {
                $projectEnvironments = collect($environments->get($project->id, []));
                $projectRow = $userProjectRows->get($project->id);
                $overrides = $projectEnvironments
                    ->filter(fn ($environment) => $userEnvironmentRows->has($environment->id))
                    ->mapWithKeys(fn ($environment) => [$environment->id => $userEnvironmentRows->get($environment->id)]);

                if ($projectRow !== null) {
                    $row['before'][] = "{$project->name}: ".self::flagSummary($projectRow->permissions);
                }
                foreach ($overrides as $environmentId => $override) {
                    $environment = $projectEnvironments->firstWhere('id', $environmentId);
                    $row['before'][] = "{$project->name}/{$environment->name}: ".self::flagSummary($override->permissions);
                }

                $projectLevels = $projectRow !== null
                    ? self::levelsFromPermissions($projectRow->permissions, $row['notes'], $project->name)
                    : [];

                if ($overrides->isEmpty()) {
                    if ($projectLevels === []) {
                        continue;
                    }
                    if (! $cascade) {
                        $row['notes'][] = "{$project->name}: cascade_permissions is off, the project row gave no environment access and is not converted";

                        continue;
                    }
                    $grants[] = new Grant(AccessScope::Project, $project->uuid, AccessLevel::parseMany($projectLevels));

                    continue;
                }

                $row['notes'][] = "{$project->name}: environment overrides became per-environment grants; environments created later need their own grant";
                foreach ($projectEnvironments as $environment) {
                    $label = "{$project->name}/{$environment->name}";
                    if ($overrides->has($environment->id)) {
                        $levels = self::levelsFromPermissions($overrides->get($environment->id)->permissions, $row['notes'], $label);
                    } else {
                        $levels = $cascade ? $projectLevels : [];
                    }
                    if ($levels !== []) {
                        $grants[] = new Grant(AccessScope::Environment, $environment->uuid, AccessLevel::parseMany($levels));
                    }
                }
            }
            $row['grants'] = Grant::listToArray($grants);

            $row['status'] = match (true) {
                in_array($member->role, AccessGrantService::ADMIN_ROLES, true) => self::STATUS_SKIP_ADMIN,
                $hasAccessColumn && $member->access !== null => self::STATUS_SKIP_EXISTING,
                ! $enforced => self::STATUS_SKIP_NOT_ENFORCED,
                $grants === [] => self::STATUS_LOCKOUT,
                default => self::STATUS_MIGRATE,
            };
            if ($row['status'] === self::STATUS_SKIP_ADMIN || $row['status'] === self::STATUS_SKIP_EXISTING) {
                $row['grants'] = [];
            }

            $rows[] = $row;
        }

        return [
            'enforced' => $enforced,
            'cascade' => $cascade,
            'has_access_column' => $hasAccessColumn,
            'rows' => $rows,
        ];
    }

    /**
     * Write the planned grants in one transaction. A row is written only while its
     * `team_user.access` is still NULL, so a second run (or a concurrent edit) never overwrites.
     *
     * @param  array{rows: list<array>}  $plan
     * @return array<string, int> written rows per status, plus `raced` for rows set meanwhile
     */
    public function apply(array $plan, string $via): array
    {
        if (! Schema::hasColumn('team_user', 'access')) {
            throw new \RuntimeException('team_user.access does not exist: run the Coolify v4.6 migrations first.');
        }

        $counts = [self::STATUS_MIGRATE => 0, self::STATUS_LOCKOUT => 0, 'raced' => 0];

        DB::transaction(function () use ($plan, $via, &$counts) {
            foreach ($plan['rows'] as $row) {
                if (! in_array($row['status'], [self::STATUS_MIGRATE, self::STATUS_LOCKOUT], true)) {
                    continue;
                }

                $written = DB::table('team_user')
                    ->where('id', $row['team_user_id'])
                    ->whereNull('access')
                    ->update(['access' => json_encode($row['grants'])]);

                if ($written === 0) {
                    $counts['raced']++;

                    continue;
                }
                $counts[$row['status']]++;

                AccessAudit::record('migrated', [
                    'team_id' => $row['team_id'],
                    'via' => $via,
                    'resource' => 'team_member',
                    'member_id' => $row['user_id'],
                    'member_email' => $row['email'],
                    'before' => $row['before'],
                    'after' => $row['grants'],
                    'notes' => $row['notes'],
                ]);
            }
        });

        if (class_exists(AccessResolver::class)) {
            app(AccessResolver::class)->flush();
        }

        return $counts;
    }

    /**
     * Upstream levels for an old permissions JSON, minimized. Empty = no access.
     *
     * @param  list<string>  $notes  receives a line when flags are dropped
     * @return list<string>
     */
    public static function levelsFromPermissions(mixed $raw, array &$notes, string $label): array
    {
        $flags = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($flags)) {
            $notes[] = "{$label}: unreadable permissions, no access granted";

            return [];
        }

        $on = fn (string $flag) => in_array($flags[$flag] ?? false, [true, 1, '1', 'true'], true);

        if (! $on('view')) {
            if ($on('deploy') || $on('manage') || $on('delete')) {
                $notes[] = "{$label}: flags without view dropped (every upstream level includes read)";
            }

            return [];
        }

        $levels = ['read'];
        if ($on('deploy')) {
            $levels[] = 'deploy';
        }
        if ($on('manage')) {
            if ($on('deploy')) {
                $levels[] = 'write';
            } else {
                $notes[] = "{$label}: manage without deploy dropped (upstream write includes deploy)";
            }
        }
        if ($on('delete')) {
            $levels[] = 'delete';
        }

        return AccessGrantService::minimize($levels);
    }

    /**
     * Short text of the old flags for the dry-run table, e.g. "view,deploy".
     */
    public static function flagSummary(mixed $raw): string
    {
        $flags = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($flags)) {
            return 'unreadable';
        }

        $on = array_keys(array_filter(
            array_intersect_key($flags, AccessGrantService::PERMISSION_LEVELS),
            fn ($value) => in_array($value, [true, 1, '1', 'true'], true),
        ));

        return $on === [] ? 'none' : implode(',', $on);
    }
}
