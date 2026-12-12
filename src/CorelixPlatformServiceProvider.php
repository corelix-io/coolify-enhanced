<?php

namespace CorelixIo\Platform;

use CorelixIo\Platform\Features\FeatureProviderInterface;
use CorelixIo\Platform\Support\Feature;
use CorelixIo\Platform\Support\Updater\UpdaterGuard;
use Illuminate\Support\ServiceProvider;

class CorelixPlatformServiceProvider extends ServiceProvider
{
    /** @var FeatureProviderInterface[] */
    protected array $providers = [];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/features.php', 'features');
        $this->mergeConfigFrom(__DIR__.'/../config/corelix-platform.php', 'corelix-platform');

        // Always on, before the enabled check: an upstream update would replace the Corelix image.
        UpdaterGuard::register($this->app);

        if (! config('corelix-platform.enabled', false)) {
            return;
        }

        static::applyNetworkFeatureGuards();

        $this->providers = $this->resolveFeatureProviders();

        foreach ($this->providers as $provider) {
            $provider->register($this->app);

            // Web routes MUST be loaded during register() to precede
            // Coolify's catch-all Route::any('/{any}', ...) registered in
            // RouteServiceProvider::boot(). Routes loaded later would match
            // the catch-all and cause redirect loops.
            $webRoutes = $provider->webRoutes();
            if ($webRoutes && file_exists($webRoutes)) {
                $this->loadRoutesFrom($webRoutes);
            }
        }
    }

    /**
     * Force network-management config off for disabled features. Providers of disabled
     * features are never instantiated (resolveFeatureProviders), so their own boot() cannot
     * do this. Feature::enabled() already cascades a disabled parent to its children.
     */
    public static function applyNetworkFeatureGuards(): void
    {
        $guards = [
            'NETWORK_MANAGEMENT' => 'corelix-platform.network_management.enabled',
            'PROXY_ISOLATION' => 'corelix-platform.network_management.proxy_isolation',
            'SWARM_OVERLAY_ENCRYPTION' => 'corelix-platform.network_management.swarm_overlay_encryption',
        ];

        foreach ($guards as $feature => $configKey) {
            if (! Feature::enabled($feature)) {
                config([$configKey => false]);
            }
        }
    }

    public function boot(): void
    {
        $this->registerBladeDirectives();
        UpdaterGuard::boot();
        $this->app['router']->aliasMiddleware('feature', \CorelixIo\Platform\Http\Middleware\FeatureMiddleware::class);

        if (! config('corelix-platform.enabled', false)) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'corelix-platform');

        // forms.select was removed from Coolify upstream in v4.4.0; bundle it so our
        // Livewire views that use <x-forms.select> continue to work.
        \Illuminate\Support\Facades\Blade::component(
            'forms.select',
            \CorelixIo\Platform\View\Components\Forms\Select::class
        );

        $this->publishes([
            __DIR__.'/../config/corelix-platform.php' => config_path('corelix-platform.php'),
        ], 'corelix-platform-config');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/corelix-platform'),
        ], 'corelix-platform-views');

        $this->publishes([
            __DIR__.'/../resources/assets/themes' => public_path('vendor/corelix-platform/themes'),
        ], 'corelix-platform-theme');

        // Shared GET /api/v1/features (every edition). It was never loaded before COR-128.
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        foreach ($this->providers as $provider) {
            $provider->boot($this->app);

            $apiRoutes = $provider->apiRoutes();
            if ($apiRoutes && file_exists($apiRoutes)) {
                $this->loadRoutesFrom($apiRoutes);
            }
        }

        $this->app->booted(function () {
            foreach ($this->providers as $provider) {
                $provider->booted($this->app);
            }
        });
    }

    protected function registerBladeDirectives(): void
    {
        \Illuminate\Support\Facades\Blade::if('feature', function (string $key) {
            return Feature::enabled($key);
        });
    }

    /**
     * Discover and instantiate all enabled feature providers.
     * Uses class_exists() to gracefully skip providers whose files
     * have been excluded from a free build.
     *
     * @return FeatureProviderInterface[]
     */
    protected function resolveFeatureProviders(): array
    {
        $providers = [];
        $seen = [];

        foreach (config('features.registry', []) as $feature) {
            $class = $feature['provider'] ?? null;

            if (! is_string($class) || $class === '' || isset($seen[$class])) {
                continue;
            }

            $seen[$class] = true;

            if (! class_exists($class)) {
                continue;
            }

            $key = $feature['key'] ?? $class::featureKey();

            if (Feature::enabled($key)) {
                $providers[] = new $class;
            }
        }

        return $providers;
    }
}
