<?php

namespace CorelixIo\Platform\Support\Updater;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps upstream Coolify's self-updater from replacing the Corelix image (COR-57, COR-108).
 *
 * Upstream's updater runs coollabs' upgrade.sh on the host. It swaps in upstream's compose,
 * .env.production and helper for an untested release and restarts the stack; without the
 * docker-compose.custom.yml image pin it also pulls vanilla Coolify and drops every overlay. Coolify 4.7 also auto-updates by
 * default (is_auto_update_enabled defaults to true). Corelix images move only by rebuilding
 * on a new Dockerfile pin, so the updater is closed at three layers:
 *
 *  1. Image ENV (docker/Dockerfile): AUTOUPDATE=false, UPGRADE_SCRIPT_URL fail-closed.
 *  2. Settings: every instance_settings save is forced to channel `custom`, no custom tag,
 *     auto-update off (enforce()); the package migration applies the same to existing rows.
 *  3. Code: App\Actions\Server\UpdateCoolify resolves to BlockedUpdateCoolify, so neither the
 *     Upgrade button nor UpdateCoolifyJob can run upgrade.sh, whatever the settings say.
 *
 * Always on, independent of CORELIX_PLATFORM and of every feature flag: it ships in free builds.
 */
class UpdaterGuard
{
    public const MESSAGE = 'Updates for this instance are managed by Corelix. Upstream Coolify updates are disabled because they would replace the Corelix image.';

    private const UPSTREAM_ACTION = 'App\\Actions\\Server\\UpdateCoolify';

    private const SETTINGS_MODEL = 'App\\Models\\InstanceSettings';

    /** Neutralised values; applied only to columns that exist (older bases lack the 4.7 ones). */
    public const NEUTRAL_VALUES = [
        'update_channel' => 'custom',
        'update_custom_tag' => null,
        'previous_update_channel' => null,
        'is_auto_update_enabled' => false,
        'new_version_available' => false,
        'auto_update_target_version' => null,
        'auto_update_started_at' => null,
    ];

    /** @var array<string, bool>|null */
    private static ?array $columns = null;

    /** Container binding: must run in register() so it precedes any resolution. */
    public static function register(Application $app): void
    {
        if (! class_exists(self::UPSTREAM_ACTION)) {
            return;
        }

        $app->bind(self::UPSTREAM_ACTION, BlockedUpdateCoolify::class);
    }

    /** Model hook: must run in boot(), once Eloquent has its event dispatcher. */
    public static function boot(): void
    {
        if (! class_exists(self::SETTINGS_MODEL)) {
            return;
        }

        (self::SETTINGS_MODEL)::saving(static function (Model $settings): void {
            self::enforce($settings);
        });
    }

    public static function enforce(Model $settings): void
    {
        $forced = [];
        foreach (self::neutralValues($settings->getTable()) as $column => $value) {
            if ($settings->getAttribute($column) !== $value) {
                $forced[] = $column;
            }
            $settings->setAttribute($column, $value);
        }

        // Fresh installs set every column here; only warn when an existing row is pushed back.
        if ($forced !== [] && $settings->exists) {
            Log::warning('Corelix: upstream updater settings reset to neutralised values.', ['columns' => $forced]);
        }
    }

    /** @return array<string, mixed> */
    public static function neutralValues(string $table = 'instance_settings'): array
    {
        $existing = self::$columns ??= array_fill_keys(Schema::getColumnListing($table), true);

        return array_intersect_key(self::NEUTRAL_VALUES, $existing);
    }

    public static function flushColumnCache(): void
    {
        self::$columns = null;
    }
}
