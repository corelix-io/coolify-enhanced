<?php

use CorelixIo\Platform\Support\Updater\UpdaterGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * COR-108: neutralise upstream Coolify's self-updater on existing instances (upgrade path).
 * Fresh installs are covered by UpdaterGuard's saving hook, because the upstream seeder that
 * creates the instance_settings row runs in parallel with this migration on first boot.
 * Query builder on purpose: no model events, no dependency on the upstream model.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }

        UpdaterGuard::flushColumnCache();
        $values = UpdaterGuard::neutralValues('instance_settings');
        if ($values !== []) {
            DB::table('instance_settings')->update($values);
        }
    }

    /** Irreversible by design: rolling back must never re-enable the upstream updater. */
    public function down(): void {}
};
