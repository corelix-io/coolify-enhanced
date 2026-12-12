<?php

namespace CorelixIo\Platform\Services;

use App\Models\S3Storage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Where a backup file lives in an S3 storage, so that retention deletes the object that the upload wrote
 * (ADR-0004 security findings S3 and S4).
 *
 * - Plain database backups (upstream `mc` upload, also upstream volume backups): the key is the local path without
 *   the leading slash. The Corelix path prefix is NOT applied.
 * - Plain resource backups (ResourceBackupJob): the path prefix is applied.
 * - Encrypted backups (EncryptedRcloneTransfer): the crypt path is prefix + local path. With filename encryption off,
 *   rclone stores it under that name plus `.bin`, which the S3 API can delete. With filename encryption on, only the
 *   crypt remote knows the object name, so rclone deletes it.
 */
final class EncryptedBackupObjects
{
    public const REPLICA_TABLE = 'database_backup_s3_replicas';

    public const REPLICA_COLUMN = 'corelix_is_encrypted';

    private static ?bool $replicaColumnExists = null;

    /**
     * The S3 object keys and crypt paths to delete for backup files.
     *
     * @param  list<string>  $filenames  Local backup paths, as the executions store them.
     * @param  ?bool  $encrypted  How the copy was uploaded. Null when unknown (legacy rows, upstream callers): then
     *                            both the plain and the encrypted object are deleted. A missing object counts as
     *                            deleted on S3, so the extra key costs one request and nothing else.
     * @param  bool  $prefixPlain  Whether a plain upload applied the path prefix (resource backups do).
     * @return array{keys: list<string>, crypt: list<string>}
     */
    public static function forDelete(array $filenames, S3Storage $s3, ?bool $encrypted, bool $prefixPlain = false): array
    {
        $files = array_values(array_unique(array_map(fn (string $file): string => ltrim($file, '/'), $filenames)));
        $keys = [];
        $crypt = [];

        if ($encrypted !== true) {
            $keys = $prefixPlain ? self::withPrefix($files, $s3) : $files;
        }

        if ($encrypted !== false) {
            if (self::hasFilenameEncryption($s3)) {
                $crypt = $files;
            } else {
                $keys = [...$keys, ...array_map(
                    fn (string $key): string => $key.EncryptedRcloneTransfer::CRYPT_SUFFIX,
                    self::withPrefix($files, $s3),
                )];
            }
        }

        return ['keys' => array_values(array_unique($keys)), 'crypt' => $crypt];
    }

    /**
     * Deletes the copies of executions in one storage, one deleteBackupsS3() call per corelix_is_encrypted value, so
     * each copy is deleted where its upload wrote it. Retention stays computed per storage by the caller.
     *
     * @param  Collection<int, Model>  $replicas  The replicas to delete, all in $s3.
     * @param  Collection<int, Model>  $executions  Their executions (with `filename`).
     */
    public static function deleteReplicaCopies(Collection $replicas, Collection $executions, S3Storage $s3): void
    {
        $byFlag = $replicas->groupBy(fn (Model $replica): string => var_export(self::replicaEncrypted($replica), true));

        foreach ($byFlag as $group) {
            $files = $executions
                ->whereIn('id', $group->pluck('execution_id'))
                ->filter(fn (Model $execution): bool => ! empty($execution->filename))
                ->pluck('filename')
                ->all();

            if ($files !== []) {
                deleteBackupsS3($files, $s3, self::replicaEncrypted($group->first()));
            }
        }
    }

    /**
     * Deletes the S3 copies of resource backup executions. ResourceBackupJob applies the path prefix to plain uploads
     * too, and records per execution whether the copy was encrypted (`is_encrypted`).
     *
     * @param  Collection<int, Model>  $executions  With `filename` (one path or a JSON array) and `is_encrypted`.
     * @param  callable(mixed): list<string>  $expand  Turns a `filename` value into paths.
     */
    public static function deleteResourceCopies(Collection $executions, S3Storage $s3, callable $expand): void
    {
        foreach ($executions->groupBy(fn (Model $execution): int => (int) (bool) $execution->is_encrypted) as $flag => $group) {
            $files = $group->flatMap(fn (Model $execution): array => $expand($execution->filename))->unique()->values()->all();
            if ($files !== []) {
                self::deleteObjects(self::forDelete($files, $s3, (bool) $flag, prefixPlain: true), $s3);
            }
        }
    }

    /**
     * Deletes resolved objects: crypt paths through rclone on Coolify's own server, keys through the S3 API.
     *
     * @param  array{keys: list<string>, crypt: list<string>}  $objects
     */
    public static function deleteObjects(array $objects, S3Storage $s3): void
    {
        // A failed rclone delete is rethrown after the S3-API keys are deleted (COR-156), so a lasting rclone
        // failure (image pull, endpoint pin) does not also keep the plain copies.
        $rcloneFailure = null;
        if ($objects['crypt'] !== []) {
            try {
                self::deleteCryptFiles($objects['crypt'], $s3);
            } catch (\Throwable $e) {
                $rcloneFailure = $e;
            }
        }

        if ($objects['keys'] === []) {
            if ($rcloneFailure !== null) {
                throw $rcloneFailure;
            }

            return;
        }

        $disk = \Illuminate\Support\Facades\Storage::build([
            'driver' => 's3',
            'key' => $s3->key,
            'secret' => $s3->secret,
            'region' => $s3->region,
            'bucket' => $s3->bucket,
            'endpoint' => $s3->endpoint,
            'use_path_style_endpoint' => $s3->usesPathStyleEndpoint(),
            'aws_url' => $s3->awsUrl(),
            'http' => ['verify' => ! $s3->skip_tls_verification],
            'throw' => true,
        ]);

        if (! $disk->delete($objects['keys'])) {
            throw new \RuntimeException('One or more S3 backup files could not be deleted.', previous: $rcloneFailure);
        }

        if ($rcloneFailure !== null) {
            throw $rcloneFailure;
        }
    }

    /** @var (\Closure(list<string>, S3Storage): void)|null */
    private static ?\Closure $cryptDeleter = null;

    /**
     * Replaces deleteCryptFiles() for tests (null restores it): the real one starts an rclone container on Coolify's
     * own server, which tests/Feature/EncryptedS3HardeningTest covers.
     *
     * @param  (\Closure(list<string>, S3Storage): void)|null  $deleter
     */
    public static function deleteCryptFilesUsing(?\Closure $deleter): void
    {
        self::$cryptDeleter = $deleter;
    }

    /**
     * Deletes crypt paths through rclone on Coolify's own server (id 0). Throws when that server is missing or the
     * delete fails; a file that is already gone counts as deleted (EncryptedRcloneTransfer::deleteFiles()).
     *
     * @param  list<string>  $files  Paths below the path prefix, as the backups were uploaded.
     */
    public static function deleteCryptFiles(array $files, S3Storage $s3): void
    {
        if (self::$cryptDeleter !== null) {
            (self::$cryptDeleter)($files, $s3);

            return;
        }

        $server = \App\Models\Server::find(0);
        if (! $server) {
            throw new \RuntimeException('Coolify\'s own server is unavailable, so filename-encrypted S3 backup files cannot be deleted.');
        }

        (new EncryptedRcloneTransfer($s3, $server, 'rclone-cleanup-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(12))))
            ->deleteFiles($files);
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function withPrefix(array $files, S3Storage $s3): array
    {
        $prefix = trim((string) data_get($s3, 'path'), '/');

        return array_map(
            fn (string $file): string => $prefix === '' ? ltrim($file, '/') : $prefix.'/'.ltrim($file, '/'),
            $files,
        );
    }

    /**
     * Filename encryption hides the object names; only a storage with a password can resolve them.
     */
    public static function hasFilenameEncryption(S3Storage $s3): bool
    {
        return filled(data_get($s3, 'encryption_password'))
            && (string) (data_get($s3, 'filename_encryption') ?: 'off') !== 'off';
    }

    /**
     * Records on a database backup replica whether its copy was encrypted. No-op before the migration ran; never throws.
     */
    public static function markReplica(Model $replica, bool $encrypted): void
    {
        if (! self::replicaColumnExists()) {
            return;
        }

        try {
            $replica->forceFill([self::REPLICA_COLUMN => $encrypted])->save();
        } catch (\Throwable $e) {
            // The copy is uploaded; without the flag retention deletes both candidates and restore follows the
            // storage setting, so a failed write must not mark the upload as failed.
            report($e);
        }
    }

    /**
     * Whether a replica's copy is encrypted, or null when it was recorded before the column existed.
     */
    public static function replicaEncrypted(?Model $replica): ?bool
    {
        $value = $replica?->getAttribute(self::REPLICA_COLUMN);

        return $value === null ? null : (bool) $value;
    }

    /**
     * Whether to restore a file from a storage through rclone crypt. A database backup that Corelix recorded in this
     * storage answers with its replica's corelix_is_encrypted flag, so a copy stays restorable after the storage's
     * encryption toggle changed. Any other file follows the storage's current setting.
     *
     * @param  string  $path  The path the user entered, as the local backup path (with or without leading slash).
     */
    public static function restoreThroughCrypt(S3Storage $s3, string $path): bool
    {
        return self::recordedReplicaFlag($s3, $path) ?? RcloneService::isEncryptionEnabled($s3);
    }

    private static function recordedReplicaFlag(S3Storage $s3, string $path): ?bool
    {
        if (! $s3->isS3() || ! self::replicaColumnExists() || ! class_exists(\App\Models\DatabaseBackupS3Replica::class)) {
            return null;
        }

        try {
            $value = \App\Models\DatabaseBackupS3Replica::query()
                ->where('s3_storage_id', $s3->getKey())
                ->where('s3_uploaded', true)
                ->whereNotNull(self::REPLICA_COLUMN)
                ->whereHas('execution', fn ($query) => $query->where('filename', '/'.ltrim($path, '/')))
                ->latest('id')
                ->value(self::REPLICA_COLUMN);
        } catch (\Throwable) {
            return null;
        }

        return $value === null ? null : (bool) $value;
    }

    public static function replicaColumnExists(): bool
    {
        if (self::$replicaColumnExists === null) {
            try {
                self::$replicaColumnExists = Schema::hasColumn(self::REPLICA_TABLE, self::REPLICA_COLUMN);
            } catch (\Throwable) {
                // A schema check must never break a backup run; the flag is then not recorded.
                return false;
            }
        }

        return self::$replicaColumnExists;
    }

    /**
     * For tests.
     */
    public static function flushSchemaCache(): void
    {
        self::$replicaColumnExists = null;
    }
}
