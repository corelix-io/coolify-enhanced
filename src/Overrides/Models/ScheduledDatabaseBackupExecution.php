<?php

// =============================================================================
// OVERLAY: Modified version of Coolify's ScheduledDatabaseBackupExecution model
// =============================================================================
// This file replaces app/Models/ScheduledDatabaseBackupExecution.php in the Coolify
// container. Changes from the original are marked with [CORELIX ENHANCED: ...].
//
// Modifications (COR-157):
//   1. isDownloadable() and s3Download() override the HasS3Replicas trait methods so an
//      S3 copy on a storage with Corelix encryption on (RcloneService::isEncryptionEnabled)
//      is never presigned or streamed raw. Upstream presigns `$this->filename` with the
//      S3 SDK: an rclone crypt object lives under the storage path prefix and, with
//      filename encryption, under an encrypted name, so that URL is a 404 or ciphertext.
//      The local copy (plaintext) and unencrypted S3 copies still download. When only
//      encrypted copies are left, the download route answers 409 with a note to restore
//      through Import, which decrypts through rclone (ImportForm overlay).
// =============================================================================

namespace App\Models;

use App\Services\FileDownloadStorageService; // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
use App\Traits\HasS3Replicas;
use App\Traits\RecordsWorkerHost;
use CorelixIo\Platform\Services\RcloneService; // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
use Illuminate\Database\Eloquent\Builder; // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Symfony\Component\HttpFoundation\Response; // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]

class ScheduledDatabaseBackupExecution extends BaseModel
{
    use HasS3Replicas, RecordsWorkerHost;

    protected static function booted(): void
    {
        static::created(function (ScheduledDatabaseBackupExecution $execution): void {
            $execution->scheduledDatabaseBackup()->update(['last_execution_at' => $execution->created_at ?? now()]);
        });
    }

    protected $fillable = [
        'uuid',
        'scheduled_database_backup_id',
        'status',
        'message',
        'size',
        'filename',
        'database_name',
        'finished_at',
        'local_storage_deleted',
        's3_storage_deleted',
        's3_uploaded',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'finished_at' => 'datetime',
            's3_uploaded' => 'boolean',
            'local_storage_deleted' => 'boolean',
            's3_storage_deleted' => 'boolean',
        ];
    }

    public function scheduledDatabaseBackup(): BelongsTo
    {
        return $this->belongsTo(ScheduledDatabaseBackup::class);
    }

    public function s3Replicas(): HasMany
    {
        return $this->hasMany(DatabaseBackupS3Replica::class, 'execution_id');
    }

    // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
    // Message of the 409 the download route returns when only encrypted S3 copies are left.
    public const ENCRYPTED_DOWNLOAD_MESSAGE = 'This backup is only left on an encrypted S3 storage, which cannot be downloaded directly. Restore it from the database\'s Import page (Restore from S3), which decrypts it.';

    // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
    // Upstream's trait method, except that an S3 copy on an encrypted storage does not count. The
    // execution history hides the download button when this is false.
    public function isDownloadable(): bool
    {
        return ! $this->local_storage_deleted
            || $this->s3Replicas->contains(fn ($replica): bool => $replica->s3_uploaded === true
                && $replica->s3_storage_deleted === false
                && ! self::isEncryptedStorage($replica->s3));
    }

    // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
    // Upstream's trait method (HasS3Replicas, v4.7.10), except that copies on encrypted storages are
    // skipped. When no other copy serves the file and an encrypted one exists, a 409 tells the user to
    // restore through Import instead of upstream's 404 or a presigned ciphertext URL.
    public function s3Download(int $teamId, ?int $primaryStorageId): ?Response
    {
        if (blank($this->filename)) {
            return null;
        }

        $replicas = $this->s3Replicas()
            ->with('s3')
            ->where('s3_uploaded', true)
            ->where('s3_storage_deleted', false)
            ->whereHas('s3', fn (Builder $query) => $query->where('team_id', $teamId)->where('is_usable', true))
            ->orderBy('id')
            ->get()
            ->sortByDesc(fn ($replica): bool => $replica->s3_storage_id === $primaryStorageId);

        [$encrypted, $replicas] = $replicas->partition(fn ($replica): bool => self::isEncryptedStorage($replica->s3));

        foreach ($replicas as $replica) {
            if (! $replica->s3->isS3()) {
                $download = $this->streamedDownload($replica->s3);
                if ($download) {
                    return $download;
                }

                continue;
            }

            // The upload copies the file to "<bucket><backup directory>/", so the object key is the local file path.
            return redirect()->away($replica->s3->filesystem()->temporaryUrl(
                $this->filename,
                now()->addMinutes(FileDownloadStorageService::LINK_TTL_MINUTES),
                ['ResponseContentDisposition' => FileDownloadStorageService::contentDisposition(basename($this->filename))],
            ));
        }

        if ($encrypted->isNotEmpty()) {
            return response()->json(['message' => self::ENCRYPTED_DOWNLOAD_MESSAGE], 409);
        }

        return null;
    }

    // [CORELIX ENHANCED: encrypted S3 copies are not downloadable]
    // The check DatabaseBackupJob::upload_to_s3() uses to route an upload through rclone crypt.
    private static function isEncryptedStorage(?S3Storage $storage): bool
    {
        return class_exists(RcloneService::class) && RcloneService::isEncryptionEnabled($storage);
    }
}
