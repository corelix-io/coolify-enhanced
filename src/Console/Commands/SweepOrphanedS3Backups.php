<?php

namespace CorelixIo\Platform\Console\Commands;

use CorelixIo\Platform\Services\OrphanedBackupSweeper;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

/**
 * One-off cleanup for COR-156: deletes the unencrypted database backups that retention left behind in S3 storages with
 * a path prefix before the COR-117 fix. Dry run unless --apply. Run it once per instance (see the ops runbook in
 * docs/features/encrypted-s3-backups/README.md). The selection rules are on OrphanedBackupSweeper.
 */
class SweepOrphanedS3Backups extends Command
{
    use ConfirmableTrait;

    protected $signature = 'corelix:backups:sweep-orphans
        {--apply : Delete the orphaned objects (default: dry run, deletes nothing)}
        {--storage=* : Only these S3 storages (id or uuid); repeatable}
        {--include-rowless : Also delete objects with no execution row left (needs --older-than; review rowless_keys first)}
        {--older-than= : With --include-rowless: minimum age in days (the S3 retention days of the schedule also apply)}
        {--json : Print the report as JSON}
        {--force : Delete in production without asking (with --apply)}';

    protected $description = 'Find (and with --apply delete) unencrypted DB backups orphaned under path-prefixed S3 storages (COR-156)';

    public function handle(OrphanedBackupSweeper $sweeper): int
    {
        $apply = (bool) $this->option('apply');
        $only = array_values(array_filter((array) $this->option('storage'), fn ($value) => filled($value)));

        $rowlessOlderThan = null;
        if ($this->option('include-rowless')) {
            $olderThan = $this->option('older-than');
            if (! is_string($olderThan) || preg_match('/^[1-9]\d*$/', $olderThan) !== 1) {
                $this->error('--include-rowless needs --older-than=<days> (a whole number, at least 1).');

                return self::INVALID;
            }
            $rowlessOlderThan = (int) $olderThan;
        } elseif ($this->option('older-than') !== null) {
            $this->error('--older-than only applies with --include-rowless.');

            return self::INVALID;
        }

        if ($apply && ! $this->confirmToProceed('This deletes customer backup files from S3.')) {
            return self::FAILURE;
        }

        $reports = $sweeper->sweep($apply, $only, $rowlessOlderThan);

        if ($this->option('json')) {
            $this->line(json_encode([
                'mode' => $apply ? 'apply' : 'dry-run',
                'rowless_older_than_days' => $rowlessOlderThan,
                'storages' => $reports,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->printReport($reports, $apply);
        }

        $failed = collect($reports)->contains(fn (array $report): bool => $report['error'] !== null || $report['failed'] > 0);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $reports
     */
    private function printReport(array $reports, bool $apply): void
    {
        if ($reports === []) {
            $this->info('No S3 storage with a path prefix: nothing to sweep.');

            return;
        }

        $this->table(
            ['Storage', 'Team', 'Bucket / prefix', 'Listed', 'Orphaned', 'Row-less', 'Live (kept)', 'Unmatched (kept)', $apply ? 'Deleted' : 'Would delete', 'Error'],
            array_map(fn (array $r): array => [
                "{$r['storage_id']} {$r['storage_name']}",
                $r['team_id'],
                "{$r['bucket']} {$r['path']}",
                $r['listed'],
                $r['orphaned'].' ('.self::bytes($r['orphaned_bytes']).')',
                $r['rowless_mode'] ? $r['rowless'].' ('.self::bytes($r['rowless_bytes']).')' : 'off',
                $r['skipped_live'],
                $r['unmatched'].' ('.self::bytes($r['unmatched_bytes']).')',
                $apply ? $r['deleted'].' ('.self::bytes($r['deleted_bytes']).')'.($r['failed'] > 0 ? ", {$r['failed']} failed" : '') : $r['orphaned'] + $r['rowless'],
                $r['error'] ?? '',
            ], $reports),
        );

        foreach ($reports as $r) {
            if ($r['unmatched_by_directory'] === []) {
                continue;
            }
            $this->line("Storage {$r['storage_id']}: objects kept because no execution row matches them (by directory):");
            foreach ($r['unmatched_by_directory'] as $directory => $counts) {
                $this->line("  {$directory}: {$counts['objects']} objects, ".self::bytes($counts['bytes']));
            }
        }

        foreach ($reports as $r) {
            foreach ($r['rowless_keys'] as $key) {
                $this->line("Storage {$r['storage_id']}: row-less, ".($apply ? 'deleted' : 'would delete').": {$key}");
            }
        }

        $this->info($apply ? 'Applied.' : 'Dry run: nothing deleted. Re-run with --apply to delete the orphaned objects.');
    }

    private static function bytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return $i === 0 ? "{$bytes} B" : sprintf('%.1f %s', $value, $units[$i]);
    }
}
