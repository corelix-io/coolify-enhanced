<?php

namespace CorelixIo\Platform\Policies;

use App\Enums\AccessLevel;
use App\Models\User;
use App\Services\Access\AccessResolver;
use CorelixIo\Platform\Models\DnsProvider;
use CorelixIo\Platform\Services\PermissionService;

/**
 * Team-level authorization for DNS providers (mirrors RegistryPolicy): members with team-wide
 * read may VIEW (credentials masked); only owner/admin may mutate or sync.
 */
class DnsProviderPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, DnsProvider $provider): bool
    {
        return PermissionService::belongsToResourceTeam($user, $provider)
            && app(AccessResolver::class)->allowsTeamWide($user, AccessLevel::Read, PermissionService::teamIdOf($provider));
    }

    public function create(User $user): bool
    {
        return PermissionService::isTeamAdmin($user);
    }

    public function update(User $user, DnsProvider $provider): bool
    {
        return PermissionService::isAdminOn($user, $provider);
    }

    public function delete(User $user, DnsProvider $provider): bool
    {
        return PermissionService::isAdminOn($user, $provider);
    }

    public function sync(User $user, DnsProvider $provider): bool
    {
        return PermissionService::isAdminOn($user, $provider);
    }
}
