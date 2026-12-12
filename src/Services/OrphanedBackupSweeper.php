<?php

namespace CorelixIo\Platform\Services;

use App\Models\S3Storage;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use League\Flysystem\StorageAttributes;
use Throwable;

/**
 * Finds and deletes unencrypted database backups that retention left behind in S3 storages with a path prefix
 * (COR-156, one-off cleanup for the bug fixed in COR-117).
 *
 * The unencrypted upload stores a backup at its local path, without the storage's path prefix. Until COR-117,
 * retention deleted the prefixed key instead. S3 answers 204 for a key that does not exist, so the replica was marked
 * `s3_storage_deleted` and no later run selected it again, while the dump stayed in the bucket.
 *
 * An object is deleted only when all of these hold:
 *  - its key is exactly the filename of an execution whose replica in this storage is uploaded and marked deleted;
 *  - no live replica (uploaded, not deleted) of an execution with that filename exists in any storage that uses the
 *    same bucket name, whatever its endpoint (upstream download and restore read exactly that key). The endpoint is
 *    not compared: upstream only trims it, so `https://h` and `https://h/` would count as different buckets and a live
 *    copy would be deleted. A false "same bucket" match only skips a delete.
 * An object without such an execution row is never deleted, only counted, unless the operator opts in to row-less
 * mode (below).
 *
 * Row-less mode (`$rowlessOlderThanDays`, COR-170 finding). When local retention is not longer than S3 retention,
 * upstream's removeOldBackups() marks both copies deleted and then deletes the execution row, so the orphan has no row
 * left. With the opt-in, an object with no execution row anywhere is deleted only when all of these hold:
 *  - its key is in the backup directory of a schedule linked to this storage (see scheduleDirectories());
 *  - it is older than both the operator's threshold and that schedule's `database_backup_retention_days_s3`;
 *  - it is older than the oldest execution row left in its directory (COR-180 A: upstream also deletes rows and keeps
 *    the S3 file; retention deletes oldest first, so real orphans predate every surviving row). No row left: kept;
 *  - no live replica in any storage on the same bucket points at it (no row at all, so this holds by construction).
 * A file kept on purpose that predates every surviving row still looks like an orphan, so the owner reviews
 * `rowless_keys` in the dry run before --apply. Never run row-less mode from a clone (restored from a production dump)
 * whose storages point at production buckets: it has the same uuids and schedules but not production's newer rows.
 */
class OrphanedBackupSweeper
{
    /** Upstream's backup directory, as an S3 key: the local path without the leading slash. */
    public const BACKUP_ROOT = 'data/coolify/backups/databases';

    private const DELETE_CHUNK = 500;

    private Closure $diskResolver;

    /**
     * @param  (Closure(S3Storage): Filesystem)|null  $diskResolver  The disk of a storage, keys from the bucket root.
     *                                                               Defaults to upstream's S3Storage::filesystem().
     */
    public function __construct(?Closure $diskResolver = null)
    {
        $this->diskResolver = $diskResolver ?? fn (S3Storage $storage): Filesystem => $storage->filesystem();
    }

    /**
     * The S3 storages that have a path prefix, optionally limited to the given ids or uuids.
     *
     * @param  array<int, string|int>  $only
     * @return list<S3Storage>
     */
    public function storages(array $only = []): array
    {
        return S3Storage::query()
            ->whereNotNull('path')
            ->where('path', '!=', '')
            ->orderBy('id')
            ->get()
            ->filter(fn (S3Storage $storage): bool => $storage->isS3() && trim((string) $storage->path, '/') !== '')
            ->filter(fn (S3Storage $storage): bool => $only === []
                || in_array((string) $storage->id, array_map('strval', $only), true)
                || in_array((string) $storage->uuid, array_map('strval', $only), true))
            ->values()
            ->all();
    }

    /**
     * Sweeps every storage. A storage that cannot be listed or deleted from is reported with its error; the others
     * still run.
     *
     * @param  array<int, string|int>  $only
     * @return list<array<string, mixed>>
     */
    public function sweep(bool $apply, array $only = [], ?int $rowlessOlderThanDays = null): array
    {
        return array_map(fn (S3Storage $storage): array => $this->sweepStorage($storage, $apply, $rowlessOlderThanDays), $this->storages($only));
    }

    /**
     * @return array<string, mixed>
     */
    public function sweepStorage(S3Storage $storage, bool $apply, ?int $rowlessOlderThanDays = null): array
    {
        if ($rowlessOlderThanDays !== null && $rowlessOlderThanDays < 1) {
            throw new \InvalidArgumentException('The row-less age threshold must be at least 1 day.');
        }

        $report = [
            'storage_id' => $storage->id,
            'storage_uuid' => $storage->uuid,
            'storage_name' => $storage->name,
            'team_id' => $storage->team_id,
            'bucket' => $storage->bucket,
            'path' => $storage->path,
            'listed' => 0,
            'orphaned' => 0,
            'orphaned_bytes' => 0,
            'skipped_live' => 0,
            'unmatched' => 0,
            'unmatched_bytes' => 0,
            'unmatched_by_directory' => [],
            'rowless_mode' => $rowlessOlderThanDays !== null,
            'rowless' => 0,
            'rowless_bytes' => 0,
            'rowless_keys' => [],
            'deleted' => 0,
            'deleted_bytes' => 0,
            'failed' => 0,
            'error' => null,
        ];

        try {
            $orphanKeys = $this->deletedReplicaKeys($storage);
            $liveKeys = $this->liveKeysInSameBucket($storage);
            $rowKeys = $rowlessOlderThanDays !== null ? $this->allExecutionKeys() : [];
            $scheduleDirectories = $rowlessOlderThanDays !== null ? $this->scheduleDirectories($storage) : [];
            $now = time();
            $disk = ($this->diskResolver)($storage);

            /** @var array<string, int> $toDelete key => size */
            $toDelete = [];
            foreach ($this->listFiles($disk) as $key => [$size, $lastModified]) {
                $report['listed']++;
                if (isset($liveKeys[$key])) {
                    $report['skipped_live']++;
                } elseif (isset($orphanKeys[$key])) {
                    $report['orphaned']++;
                    $report['orphaned_bytes'] += $size;
                    $toDelete[$key] = $size;
                } elseif ($rowlessOlderThanDays !== null && ! isset($rowKeys[$key])
                    && $this->isExpiredRowless($key, $lastModified, $now, $rowlessOlderThanDays, $scheduleDirectories)) {
                    $report['rowless']++;
                    $report['rowless_bytes'] += $size;
                    $report['rowless_keys'][] = $key;
                    $toDelete[$key] = $size;
                } else {
                    $report['unmatched']++;
                    $report['unmatched_bytes'] += $size;
                    $directory = self::teamDirectory($key);
                    $report['unmatched_by_directory'][$directory] ??= ['objects' => 0, 'bytes' => 0];
                    $report['unmatched_by_directory'][$directory]['objects']++;
                    $report['unmatched_by_directory'][$directory]['bytes'] += $size;
                }
            }
            ksort($report['unmatched_by_directory']);

            if ($apply && $toDelete !== []) {
                $this->delete($disk, $toDelete, $report);
                Log::info('Corelix: deleted orphaned unencrypted S3 database backups (COR-156)', [
                    'storage_id' => $storage->id,
                    'deleted' => $report['deleted'],
                    'deleted_bytes' => $report['deleted_bytes'],
                    'failed' => $report['failed'],
                ]);
            }
        } catch (Throwable $e) {
            $report['error'] = $e->getMessage();
        }

        return $report;
    }

    /**
     * Keys of the executions whose copy in this storage is marked deleted.
     *
     * @return array<string, true>
     */
    private function deletedReplicaKeys(S3Storage $storage): array
    {
        $keys = [];
        DB::table('database_backup_s3_replicas as replica')
            ->join('scheduled_database_backup_executions as execution', 'execution.id', '=', 'replica.execution_id')
            ->where('replica.s3_storage_id', $storage->id)
            ->where('replica.s3_uploaded', true)
            ->where('replica.s3_storage_deleted', true)
            ->whereNotNull('execution.filename')
            ->where('execution.filename', '!=', '')
            ->orderBy('execution.id')
            ->select('execution.filename')
            ->cursor()
            ->each(function ($row) use (&$keys): void {
                $keys[ltrim((string) $row->filename, '/')] = true;
            });

        return $keys;
    }

    /**
     * Keys of the executions that still have a live copy in a storage that uses the same bucket name (any endpoint).
     *
     * @return array<string, true>
     */
    private function liveKeysInSameBucket(S3Storage $storage): array
    {
        $storageIds = S3Storage::query()
            ->where('bucket', $storage->bucket)
            ->pluck('id')
            ->push($storage->id)
            ->unique()
            ->all();

        $keys = [];
        DB::table('database_backup_s3_replicas as replica')
            ->join('scheduled_database_backup_executions as execution', 'execution.id', '=', 'replica.execution_id')
            ->whereIn('replica.s3_storage_id', $storageIds)
            ->where('replica.s3_uploaded', true)
            ->where('replica.s3_storage_deleted', false)
            ->whereNotNull('execution.filename')
            ->orderBy('execution.id')
            ->select('execution.filename')
            ->cursor()
            ->each(function ($row) use (&$keys): void {
                $keys[ltrim((string) $row->filename, '/')] = true;
            });

        return $keys;
    }

    /**
     * The files under the backup root, keyed by path, with their size and last-modified time (Unix seconds, null when
     * the storage does not report it). Only the unprefixed root is listed: prefixed objects (encrypted uploads, resource
     * backups) are never candidates.
     *
     * @return iterable<string, array{0: int, 1: ?int}>
     */
    private function listFiles(Filesystem $disk): iterable
    {
        $driver = method_exists($disk, 'getDriver') ? $disk->getDriver() : null;
        if ($driver !== null && method_exists($driver, 'listContents')) {
            foreach ($driver->listContents(self::BACKUP_ROOT, true) as $item) {
                /** @var StorageAttributes $item */
                if ($item->isFile()) {
                    yield ltrim($item->path(), '/') => [(int) ($item->fileSize() ?? 0), $item->lastModified()];
                }
            }

            return;
        }

        foreach ($disk->allFiles(self::BACKUP_ROOT) as $path) {
            yield ltrim($path, '/') => [(int) $disk->size($path), (int) $disk->lastModified($path)];
        }
    }

    /**
     * Keys of every execution row, in any state and any storage. A key with a row is never row-less.
     *
     * @return array<string, true>
     */
    private function allExecutionKeys(): array
    {
        $keys = [];
        DB::table('scheduled_database_backup_executions')
            ->whereNotNull('filename')
            ->where('filename', '!=', '')
            ->orderBy('id')
            ->select('filename')
            ->cursor()
            ->each(function ($row) use (&$keys): void {
                $keys[ltrim((string) $row->filename, '/')] = true;
            });

        return $keys;
    }

    /**
     * The backup directories that a schedule linked to this storage writes to, each with the schedule's S3 retention
     * in days (0 = by amount or size only).
     *
     * Upstream names the directory `<database name slug>-<database uuid>` for a standalone database and
     * `<service name slug>-<database name>-<service uuid>` for a database inside a service (DatabaseBackupJob). A
     * standalone database matches on the `-<uuid>` suffix, which only that database has. A service database matches
     * the exact directory name: every database of the service ends in the same service uuid, and a suffix such as
     * `-db-<uuid>` would also match a sibling called `analytics-db` (COR-180 B). A renamed service or database then
     * stops matching, which only keeps files.
     *
     * A schedule is linked to the storage the way upstream's DatabaseBackupJob picks its destinations
     * (HasS3Destinations::selectedS3Storages() at v4.7.10): a row in the `scheduled_database_backup_s3_storage` pivot,
     * or, for a schedule with no pivot row at all, the legacy `scheduled_database_backups.s3_storage_id` column (a
     * row written outside upstream's UI/API/backfill, or by an older image that ran before the pivot backfill,
     * COR-257). This is narrower than upstream's scopeUsingS3Storage(), which also counts the column when the pivot
     * lists other storages: the job never uploads there, so such a schedule does not claim this storage's files and
     * they stay unmatched. overlays.lock pins this file against upstream's trait.
     *
     * @return list<array{team: string, exact: ?string, suffix: ?string, days: int}>
     */
    private function scheduleDirectories(S3Storage $storage): array
    {
        $directories = [];
        $pivot = fn ($query) => $query->selectRaw('1')
            ->from('scheduled_database_backup_s3_storage as link')
            ->whereColumn('link.scheduled_database_backup_id', 'schedule.id');
        $schedules = DB::table('scheduled_database_backups as schedule')
            ->where(fn ($query) => $query
                ->whereExists(fn ($link) => $pivot($link)->where('link.s3_storage_id', $storage->id))
                ->orWhere(fn ($legacy) => $legacy
                    ->where('schedule.s3_storage_id', $storage->id)
                    ->whereNotExists($pivot)))
            ->select('schedule.team_id', 'schedule.database_type', 'schedule.database_id', 'schedule.database_backup_retention_days_s3')
            ->get();

        foreach ($schedules as $schedule) {
            $matcher = $this->directoryMatcher((string) $schedule->database_type, $schedule->database_id);
            if ($matcher === null || $schedule->team_id === null) {
                continue;
            }
            $directories[] = $matcher + [
                'team' => (string) (int) $schedule->team_id,
                'days' => (int) $schedule->database_backup_retention_days_s3,
            ];
        }

        return $directories;
    }

    /**
     * @return array{exact: ?string, suffix: ?string}|null
     */
    private function directoryMatcher(string $databaseType, mixed $databaseId): ?array
    {
        if ($databaseType === '' || $databaseId === null || ! class_exists($databaseType)
            || ! is_subclass_of($databaseType, \Illuminate\Database\Eloquent\Model::class)) {
            return null;
        }

        // Eloquent, not DB::table(): upstream's VisibleThroughAccessGrants scope stays applied (it lets console
        // commands see every row), as tests/Unit/AccessGrantScopingContractTest requires.
        $database = $databaseType::query()->find($databaseId);
        if ($database === null) {
            return null;
        }

        if (class_basename($databaseType) === 'ServiceDatabase') {
            $service = $database->service;
            if ($service === null || blank($service->uuid) || blank($service->name) || blank($database->name)) {
                return null;
            }

            return ['exact' => Str::slug((string) $service->name).'-'.$database->name.'-'.$service->uuid, 'suffix' => null];
        }

        return filled($database->uuid) ? ['exact' => null, 'suffix' => '-'.$database->uuid] : null;
    }

    /**
     * @param  list<array{team: string, exact: ?string, suffix: ?string, days: int}>  $scheduleDirectories
     */
    private function isExpiredRowless(string $key, ?int $lastModified, int $now, int $olderThanDays, array $scheduleDirectories): bool
    {
        // <root>/<team slug>-<team id>/<directory>/<file>: exactly three segments below the root.
        $segments = explode('/', substr($key, strlen(self::BACKUP_ROOT) + 1));
        if (count($segments) !== 3 || in_array('', $segments, true) || $lastModified === null) {
            return false;
        }
        [$teamSegment, $directorySegment] = $segments;
        if (preg_match('/-(\d+)$/', $teamSegment, $team) !== 1) {
            return false;
        }

        $retentionDays = null;
        foreach ($scheduleDirectories as $directory) {
            $matches = $directory['exact'] !== null
                ? $directorySegment === $directory['exact']
                : str_ends_with($directorySegment, (string) $directory['suffix']);
            if ($directory['team'] === $team[1] && $matches) {
                $retentionDays = max($retentionDays ?? 0, $directory['days']);
            }
        }
        if ($retentionDays === null) {
            return false;
        }

        if (($now - $lastModified) / 86400 <= max($olderThanDays, $retentionDays)) {
            return false;
        }

        // COR-180 A: upstream also deletes an execution row and keeps its S3 file (UI "Delete from S3" off by default,
        // API/MCP delete_s3=false). Such a file is restorable and looks like an orphan. Every upstream retention mode
        // deletes the oldest backups first, and a row goes only once both copies are deleted, so a real orphan is
        // older than every row left in its directory. Keep the key when no row is left to compare with.
        $anchor = $this->oldestRowTime(self::BACKUP_ROOT.'/'.$teamSegment.'/'.$directorySegment.'/');

        return $anchor !== null && $lastModified < $anchor;
    }

    /** @var array<string, ?int> directory => oldest execution created_at (Unix seconds) */
    private array $oldestRowTimes = [];

    /**
     * The creation time of the oldest execution row whose file is in the directory, or null when it has none.
     */
    private function oldestRowTime(string $directory): ?int
    {
        if (array_key_exists($directory, $this->oldestRowTimes)) {
            return $this->oldestRowTimes[$directory];
        }

        // Service database names are not slugged, so the directory can hold LIKE wildcards: escape them.
        $pattern = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $directory).'%';
        $oldest = DB::table('scheduled_database_backup_executions')
            ->where(fn ($query) => $query
                ->whereRaw("filename LIKE ? ESCAPE '\\'", [$pattern])
                ->orWhereRaw("filename LIKE ? ESCAPE '\\'", ['/'.$pattern]))
            ->min('created_at');

        return $this->oldestRowTimes[$directory] = $oldest === null
            ? null
            : Carbon::parse((string) $oldest, 'UTC')->getTimestamp();
    }

    /**
     * @param  array<string, int>  $toDelete
     * @param  array<string, mixed>  $report
     */
    private function delete(Filesystem $disk, array $toDelete, array &$report): void
    {
        foreach (array_chunk($toDelete, self::DELETE_CHUNK, true) as $chunk) {
            if ($this->deleteKeys($disk, array_keys($chunk))) {
                $report['deleted'] += count($chunk);
                $report['deleted_bytes'] += array_sum($chunk);

                continue;
            }

            // Find out which keys failed.
            foreach ($chunk as $key => $size) {
                if ($this->deleteKeys($disk, [$key])) {
                    $report['deleted']++;
                    $report['deleted_bytes'] += $size;
                } else {
                    $report['failed']++;
                }
            }
        }
    }

    /**
     * @param  list<string>  $keys
     */
    private function deleteKeys(Filesystem $disk, array $keys): bool
    {
        try {
            return $disk->delete($keys);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The first directory below the backup root: `<team slug>-<team id>` in upstream's layout.
     */
    public static function teamDirectory(string $key): string
    {
        $relative = substr($key, strlen(self::BACKUP_ROOT) + 1);
        $directory = strstr($relative, '/', true);

        return $directory === false || $directory === '' ? '(root)' : $directory;
    }
}
