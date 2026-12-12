<?php

namespace CorelixIo\Platform\Livewire;

use App\Enums\AccessScope;
use App\Services\Access\Grant;
use CorelixIo\Platform\Services\AccessGrantService;
use CorelixIo\Platform\Services\PermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Members × projects/environments grid over upstream access grants (team_user.access).
 *
 * A project cell is the member's project grant; an environment cell is an extra environment
 * grant ("inherited" = none). Grants add up and cannot deny, so an environment cannot be set
 * below its project (ADR-0003 Area 1). Team-wide grants are kept as they are on save.
 */
class AccessMatrix extends Component
{
    #[Locked]
    public array $users = [];
    #[Locked]
    public array $projects = [];
    public array $permissions = [];
    #[Locked]
    public array $originalPermissions = [];
    public bool $hasPendingChanges = false;
    public string $search = '';
    public string $bulkLevel = 'full_access';
    public string $saveMessage = '';
    public string $saveStatus = ''; // 'success' or 'error'

    protected $listeners = ['refreshAccessMatrix' => 'loadMatrix'];

    public function mount(): void
    {
        $this->authorizeAdmin();
        $this->loadMatrix();
    }

    public function loadMatrix(): void
    {
        $this->authorizeAdmin();

        $team = auth()->user()->currentTeam();
        if (! $team) {
            return;
        }

        // Load team members via relationship (includes pivot with role and access)
        $members = $team->members;
        $this->users = $members->map(function ($user) {
            $role = $user->pivot->role ?? 'member';

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $role,
                'bypass' => in_array($role, AccessGrantService::ADMIN_ROLES, true),
            ];
        })->sortBy('name')->values()->toArray();

        // Load projects with environments (admin bypasses global scopes)
        $this->projects = $team->projects()->with('environments')->get()->map(function ($project) {
            return [
                'id' => $project->id,
                'uuid' => $project->uuid,
                'name' => $project->name,
                'environments' => $project->environments->map(function ($env) {
                    return [
                        'id' => $env->id,
                        'uuid' => $env->uuid,
                        'name' => $env->name,
                    ];
                })->sortBy('name')->values()->toArray(),
            ];
        })->sortBy('name')->values()->toArray();

        // Build permissions matrix from each member's grants
        $this->permissions = [];
        foreach ($members as $member) {
            $grants = AccessGrantService::storedGrants((object) ['access' => $member->pivot->access ?? null]);
            $this->permissions[$member->id] = [];

            foreach ($this->projects as $project) {
                $this->permissions[$member->id]["p_{$project['id']}"] = $this->levelOf($grants, AccessScope::Project, $project['uuid']) ?? 'none';

                foreach ($project['environments'] as $env) {
                    $this->permissions[$member->id]["e_{$env['id']}"] = $this->levelOf($grants, AccessScope::Environment, $env['uuid']) ?? 'inherited';
                }
            }
        }

        $this->originalPermissions = $this->permissions;
        $this->hasPendingChanges = false;
        $this->saveMessage = '';
        $this->saveStatus = '';
    }

    /**
     * Old level name of the grant on one scope, or null when there is none.
     *
     * @param  list<Grant>  $grants
     */
    protected function levelOf(array $grants, AccessScope $scope, string $uuid): ?string
    {
        foreach ($grants as $grant) {
            if ($grant->scope === $scope && $grant->uuid === $uuid) {
                return AccessGrantService::levelName(AccessGrantService::expand($grant->levels));
            }
        }

        return null;
    }

    /**
     * Update a project-level permission locally (no DB write until save).
     */
    public function updateProjectPermission(int $userId, int $projectId, string $level): void
    {
        $this->authorizeAdmin();
        $this->validatePermissionLevel($level);
        $this->permissions[$userId]["p_{$projectId}"] = $level;
        $this->checkForChanges();
    }

    /**
     * Update an environment-level permission locally (no DB write until save).
     *
     * "inherited" = no environment grant (the project grant applies).
     * There is no "none": grants add up, an environment cannot be closed below its project.
     */
    public function updateEnvironmentPermission(int $userId, int $envId, string $level): void
    {
        $this->authorizeAdmin();
        $this->validatePermissionLevel($level, ['inherited', 'view_only', 'deploy', 'full_access']);
        $this->permissions[$userId]["e_{$envId}"] = $level;
        $this->checkForChanges();
    }

    /**
     * Set all project+environment permissions for a single user (local only).
     */
    public function setAllForUser(int $userId, string $level): void
    {
        $this->authorizeAdmin();
        $this->validatePermissionLevel($level);

        foreach ($this->projects as $project) {
            $this->permissions[$userId]["p_{$project['id']}"] = $level;
            // Reset all environment overrides to inherited
            foreach ($project['environments'] as $env) {
                $this->permissions[$userId]["e_{$env['id']}"] = 'inherited';
            }
        }

        $this->checkForChanges();
    }

    /**
     * Set a permission level for all users on a specific project (local only).
     */
    public function setAllForProject(int $projectId, string $level): void
    {
        $this->authorizeAdmin();
        $this->validatePermissionLevel($level);

        foreach ($this->users as $user) {
            if ($user['bypass']) {
                continue;
            }
            $this->permissions[$user['id']]["p_{$projectId}"] = $level;
        }

        $this->checkForChanges();
    }

    /**
     * Set a permission level for all users on a specific environment (local only).
     */
    public function setAllForEnvironment(int $envId, string $level): void
    {
        $this->authorizeAdmin();
        $this->validatePermissionLevel($level, ['inherited', 'view_only', 'deploy', 'full_access']);

        foreach ($this->users as $user) {
            if ($user['bypass']) {
                continue;
            }
            $this->permissions[$user['id']]["e_{$envId}"] = $level;
        }

        $this->checkForChanges();
    }

    /**
     * Persist all pending permission changes to the database.
     */
    public function saveChanges(): void
    {
        $this->authorizeAdmin();
        $this->saveMessage = '';
        $this->saveStatus = '';

        $changeCount = 0;

        try {
            // Never trust the client snapshot: member, project and environment sets are
            // rebuilt from the current team on every save (COR-62 W-04).
            $team = auth()->user()->currentTeam();
            if (! $team) {
                throw new \RuntimeException('No active team.');
            }

            $members = $team->members->keyBy('id');
            $teamProjects = $team->projects()->with('environments')->get();

            DB::transaction(function () use ($team, $members, $teamProjects, &$changeCount) {
                foreach ($members as $userId => $userModel) {
                    if (in_array($userModel->pivot->role ?? 'member', AccessGrantService::ADMIN_ROLES, true)) {
                        continue;
                    }

                    $changes = [];
                    foreach ($teamProjects as $proj) {
                        $pKey = "p_{$proj->id}";
                        $newLevel = $this->permissions[$userId][$pKey] ?? 'none';
                        if ($newLevel !== ($this->originalPermissions[$userId][$pKey] ?? 'none')) {
                            $changes[] = [AccessScope::Project, $proj->uuid, AccessGrantService::LEVEL_GRANTS[$newLevel] ?? null];
                        }

                        foreach ($proj->environments as $environment) {
                            $eKey = "e_{$environment->id}";
                            $newEnvLevel = $this->permissions[$userId][$eKey] ?? 'inherited';
                            if ($newEnvLevel !== ($this->originalPermissions[$userId][$eKey] ?? 'inherited')) {
                                $changes[] = [AccessScope::Environment, $environment->uuid, AccessGrantService::LEVEL_GRANTS[$newEnvLevel] ?? null];
                            }
                        }
                    }

                    if ($changes !== [] && AccessGrantService::applyScopedChanges((int) $team->id, (int) $userId, $changes, 'ui')) {
                        $changeCount += count($changes);
                    }
                }
            });

            $this->originalPermissions = $this->permissions;
            $this->hasPendingChanges = false;
            $this->saveMessage = "Saved {$changeCount} permission change(s) successfully.";
            $this->saveStatus = 'success';
        } catch (\Throwable $e) {
            report($e);
            $this->saveMessage = 'Failed to save permissions: '.$e->getMessage();
            $this->saveStatus = 'error';
        }
    }

    /**
     * Discard all pending changes and revert to last saved state.
     */
    public function discardChanges(): void
    {
        $this->permissions = $this->originalPermissions;
        $this->hasPendingChanges = false;
        $this->saveMessage = '';
        $this->saveStatus = '';
    }

    /**
     * Compare current permissions with original to detect pending changes.
     */
    protected function checkForChanges(): void
    {
        $this->hasPendingChanges = $this->permissions !== $this->originalPermissions;
        // Clear any previous save message when user makes new changes
        if ($this->hasPendingChanges) {
            $this->saveMessage = '';
            $this->saveStatus = '';
        }
    }

    /**
     * Get filtered users based on search.
     */
    public function getFilteredUsersProperty(): array
    {
        if (empty($this->search)) {
            return $this->users;
        }

        $search = strtolower($this->search);

        return array_values(array_filter($this->users, function ($user) use ($search) {
            return str_contains(strtolower($user['name']), $search)
                || str_contains(strtolower($user['email']), $search)
                || str_contains(strtolower($user['role']), $search);
        }));
    }

    /**
     * Validate that a permission level is one of the allowed values.
     *
     * @param string $level The permission level to validate.
     * @param array $allowed Allowed values (defaults to project-level values).
     */
    protected function validatePermissionLevel(string $level, array $allowed = ['none', 'view_only', 'deploy', 'full_access']): void
    {
        if (! in_array($level, $allowed, true)) {
            throw ValidationException::withMessages([
                'level' => "Invalid permission level '{$level}'. Allowed: ".implode(', ', $allowed),
            ]);
        }
    }

    /**
     * Verify the current user can manage permissions.
     */
    protected function authorizeAdmin(): void
    {
        if (! PermissionService::isTeamAdmin(auth()->user())) {
            abort(403, 'Only team owners and admins can manage permissions.');
        }
    }

    public function render()
    {
        return view('corelix-platform::livewire.access-matrix', [
            'filteredUsers' => $this->filteredUsers,
        ]);
    }
}
