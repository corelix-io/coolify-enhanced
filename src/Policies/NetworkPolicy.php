<?php

namespace CorelixIo\Platform\Policies;

use App\Enums\AccessLevel;
use App\Models\User;
use App\Services\Access\AccessResolver;
use CorelixIo\Platform\Models\ManagedNetwork;
use CorelixIo\Platform\Services\PermissionService;

/**
 * Environment networks follow the environment's access grants (upstream AccessResolver).
 * Shared, proxy and system networks are server-level: owner/admin of the network's team only,
 * like upstream's ServerPolicy.
 */
class NetworkPolicy
{
    /**
     * All authenticated team members can see the network list.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ManagedNetwork $network): bool
    {
        return $this->allowsOnNetwork($user, $network, AccessLevel::Read);
    }

    /**
     * Shared networks: owner/admin of the active team.
     */
    public function create(User $user): bool
    {
        return PermissionService::isTeamAdmin($user);
    }

    public function update(User $user, ManagedNetwork $network): bool
    {
        return PermissionService::isAdminOn($user, $network);
    }

    public function delete(User $user, ManagedNetwork $network): bool
    {
        return PermissionService::isAdminOn($user, $network);
    }

    /**
     * Joining a network. Callers authorize `update` on the resource first and pass it as
     * $resource: Gate::authorize('connect', [$network, $resource]).
     *
     * Environment networks need write on the network's environment, project networks on its
     * project, and shared/proxy/system networks owner/admin plus write on the whole team.
     * Authorizing only the resource let a token limited to environment A bridge its own
     * container into environment B's network (COR-126).
     */
    public function connect(User $user, ManagedNetwork $network, mixed $resource = null): bool
    {
        return $this->isOwnEnvironmentNetwork($user, $network, $resource)
            || $this->allowsOnNetwork($user, $network, AccessLevel::Write);
    }

    public function disconnect(User $user, ManagedNetwork $network, mixed $resource = null): bool
    {
        return $this->connect($user, $network, $resource);
    }

    /**
     * The network of the environment the resource lives in gives it no reach beyond that
     * environment, so `update` on the resource (checked by the caller) is enough. This keeps
     * users and tokens granted on a single resource able to (re)connect it.
     */
    private function isOwnEnvironmentNetwork(User $user, ManagedNetwork $network, mixed $resource): bool
    {
        return is_object($resource)
            && $network->environment_id !== null
            && isset($resource->environment_id)
            && (int) $resource->environment_id === (int) $network->environment_id
            && PermissionService::belongsToResourceTeam($user, $network);
    }

    private function allowsOnNetwork(User $user, ManagedNetwork $network, AccessLevel $level): bool
    {
        if (! PermissionService::belongsToResourceTeam($user, $network)) {
            return false;
        }

        $scope = match (true) {
            $network->environment_id !== null && $network->environment !== null => $network->environment,
            $network->project_id !== null && $network->project !== null => $network->project,
            default => null,
        };
        if ($scope !== null) {
            return app(AccessResolver::class)->allows($user, $level, $scope);
        }

        if (! PermissionService::isAdminOn($user, $network)) {
            return false;
        }

        // Shared, proxy and system networks span environments. The owner/admin role check
        // ignores token scopes, so changes also need the level on the whole team (COR-126).
        return $level === AccessLevel::Read
            || app(AccessResolver::class)->allowsTeamWide($user, $level, (int) $network->team_id);
    }
}
