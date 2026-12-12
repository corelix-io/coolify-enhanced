<?php

namespace CorelixIo\Platform\Policies;

use App\Models\User;
use CorelixIo\Platform\Models\Domain;
use CorelixIo\Platform\Services\PermissionService;

/**
 * Team-scoped authorization for managed domains: every team member may VIEW status (the per-resource
 * Domains panel shows it to project-scoped members too); only owner/admin may mutate or reconcile.
 */
class DomainPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Domain $domain): bool
    {
        return PermissionService::belongsToResourceTeam($user, $domain);
    }

    public function create(User $user): bool
    {
        return PermissionService::isTeamAdmin($user);
    }

    public function update(User $user, Domain $domain): bool
    {
        return PermissionService::isAdminOn($user, $domain);
    }

    public function delete(User $user, Domain $domain): bool
    {
        return PermissionService::isAdminOn($user, $domain);
    }

    public function sync(User $user, Domain $domain): bool
    {
        return PermissionService::isAdminOn($user, $domain);
    }
}
