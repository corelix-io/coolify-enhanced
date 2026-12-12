<?php

namespace CorelixIo\Platform\Features;

use Illuminate\Foundation\Application;

class EnhancedDatabaseClassificationProvider implements FeatureProviderInterface
{
    public static function featureKey(): string
    {
        return 'ENHANCED_DATABASE_CLASSIFICATION';
    }

    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        // A `# type: database|application` compose header becomes coolify.database labels in
        // docker_compose_raw before parse() runs, so serviceParser() sees it (YAML parsing drops
        // comments). Every create/edit path saves the raw compose before parsing.
        if (class_exists(\App\Models\Service::class)) {
            \App\Models\Service::saving(function (\App\Models\Service $service) {
                \CorelixIo\Platform\Support\DatabaseClassification::applyToService($service);
            });
        }
    }

    public function booted(Application $app): void {}

    public function apiRoutes(): ?string
    {
        return null;
    }

    public function webRoutes(): ?string
    {
        return null;
    }
}
