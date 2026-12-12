<?php

use CorelixIo\Platform\Services\AccessGrantMigrator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Granular Permissions → upstream access grants (ADR-0003 Area 1). Rules: AccessGrantMigrator.
 *
 * Runs after upstream's 2026_10_25_100000 migration, which adds `team_user.access` (NULL =
 * team-wide read). Converting here, in the same `migrate` run, closes the window in which members
 * would see the whole team. project_user and environment_user stay for one release (rollback).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('team_user') || ! Schema::hasTable('project_user')) {
            return;
        }

        if (! Schema::hasColumn('team_user', 'access')) {
            // Fail closed: with rows to convert and no column, the later upstream migration would
            // give every member team-wide read. Stop the deploy instead.
            if (DB::table('project_user')->exists()
                || (Schema::hasTable('environment_user') && DB::table('environment_user')->exists())) {
                throw new RuntimeException('team_user.access is missing: Coolify v4.6 migrations must run before the Corelix access-grant migration.');
            }

            return;
        }

        $migrator = new AccessGrantMigrator;
        $migrator->apply($migrator->plan(), 'migration');
    }

    public function down(): void
    {
        // Nothing to undo: project_user / environment_user were never changed, and the previous
        // release reads only those tables. Grants written here are upstream data and stay.
    }
};
