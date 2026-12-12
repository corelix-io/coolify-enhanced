<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Records per database backup replica whether its copy was uploaded through rclone crypt (ADR-0003 Area 6,
 * ADR-0004 Area 1, COR-119). Dated after upstream's 2026_10_07_150000_create_backup_s3_destination_tables so the
 * table exists on a fresh install. Free feature: not in .free-edition-ignore.
 *
 * Nullable on purpose: existing rows stay null ("unknown"). Retention then deletes both the plain and the encrypted
 * object, and restore follows the storage's current setting, which is what Corelix did before this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('database_backup_s3_replicas') && ! Schema::hasColumn('database_backup_s3_replicas', 'corelix_is_encrypted')) {
            Schema::table('database_backup_s3_replicas', function (Blueprint $table) {
                $table->boolean('corelix_is_encrypted')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('database_backup_s3_replicas') && Schema::hasColumn('database_backup_s3_replicas', 'corelix_is_encrypted')) {
            Schema::table('database_backup_s3_replicas', function (Blueprint $table) {
                $table->dropColumn('corelix_is_encrypted');
            });
        }
    }
};
