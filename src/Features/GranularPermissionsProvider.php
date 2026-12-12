<?php

namespace CorelixIo\Platform\Features;

use Illuminate\Foundation\Application;

/**
 * Granular Permissions on Coolify v4.6+: a facade over upstream access grants (ADR-0003 Area 1).
 *
 * Upstream's AccessResolver, its policies and VisibleThroughAccessGrants decide every access.
 * This feature no longer registers policies, global scopes or a canPerform macro: re-registering
 * upstream's models would put a second resolver back. It keeps the Access Matrix, the
 * Permissions REST API (routes/features/permissions-api.php) and `corelix:access:migrate`.
 *
 * One exception (COR-226): while the old-permissions conversion is pending, members without stored
 * grants resolve to nothing instead of upstream's team-wide read (GuardedAccessResolver).
 */
class GranularPermissionsProvider implements FeatureProviderInterface
{
    public static function featureKey(): string
    {
        return 'GRANULAR_PERMISSIONS';
    }

    public function register(Application $app): void
    {
        static::bindAccessGrantMigrationGuard($app);
    }

    /**
     * COR-226: resolve upstream's AccessResolver as GuardedAccessResolver. extend(), not bind():
     * upstream's AppServiceProvider registers `scoped(AccessResolver::class)` after package
     * providers, and a later bind keeps extenders but replaces bindings. class_exists keeps
     * pre-4.6 bases safe.
     */
    public static function bindAccessGrantMigrationGuard(Application $app): void
    {
        if (! class_exists(\App\Services\Access\AccessResolver::class)) {
            return;
        }

        $app->extend(\App\Services\Access\AccessResolver::class, function ($resolver) {
            return $resolver instanceof \CorelixIo\Platform\Services\Access\GuardedAccessResolver
                ? $resolver
                : new \CorelixIo\Platform\Services\Access\GuardedAccessResolver;
        });
    }

    public function boot(Application $app): void
    {
        \Livewire\Livewire::component('enhanced::access-matrix', \CorelixIo\Platform\Livewire\AccessMatrix::class);

        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan) {
                $artisan->resolve(\CorelixIo\Platform\Console\Commands\MigrateAccessGrants::class);
            });
        }
    }

    public function booted(Application $app): void {}

    public function apiRoutes(): ?string
    {
        return __DIR__ . '/../../routes/features/permissions-api.php';
    }

    public function webRoutes(): ?string
    {
        return null;
    }
}
