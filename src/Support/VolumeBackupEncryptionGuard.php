<?php

namespace CorelixIo\Platform\Support;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Fail-closed guard for upstream scheduled volume backups (ADR-0004 Area 2, finding S2, decision E2).
 *
 * Upstream's App\Jobs\VolumeBackupJob uploads through its own transport and knows nothing about our
 * per-storage encryption flag, so a volume backup to a storage with encryption enabled would land in
 * plaintext. Registered as a Queue::before listener (no overlay): when any selected destination has
 * encryption enabled, the run is refused before handle() starts. It records a failed execution with a
 * clear message and fails the job, so upstream's failed() fails the scheduled occurrence and sends the
 * team its BackupFailed notification. Encrypted volume backups go through Resource Backups (volume).
 *
 * It fails closed: if the storages cannot be checked, the run is refused too. It runs before upstream's
 * WithoutOverlapping middleware, so while another run of the same backup holds that lock it does what the
 * middleware would do (drop the job, skip the occurrence) and never calls failed(), which would otherwise
 * clean up the in-flight run's `running` execution.
 */
class VolumeBackupEncryptionGuard
{
    public const JOB = 'App\\Jobs\\VolumeBackupJob';

    public function handle(JobProcessing $event): void
    {
        $job = $event->job;
        $data = $job->payload()['data'] ?? [];
        if (($data['commandName'] ?? null) !== self::JOB) {
            return;
        }

        try {
            $command = $this->command($data);
        } catch (Throwable) {
            // A payload we cannot unpack is left to upstream, which cannot run it either and fails it.
            return;
        }
        $backup = $command->backup ?? null;
        if (! is_object($backup) || ! method_exists($backup, 'selectedS3Storages')) {
            // Upstream renamed the job's properties: the guard can no longer see the storages.
            Log::warning('VolumeBackupEncryptionGuard: a VolumeBackupJob payload has no readable `backup`; encrypted storages are NOT checked for this run.', [
                'job_uuid' => $job->uuid(),
                'command_class' => get_class($command),
            ]);

            return;
        }

        try {
            $encrypted = self::encryptedDestinations($backup);
            $message = $encrypted->isEmpty() ? null : self::message($encrypted);
            $storageId = $encrypted->first()?->id;
        } catch (Throwable $e) {
            // Fail closed: a storage we cannot check might be encrypted.
            $message = 'Volume backup refused: the encryption settings of its storages could not be checked ('
                .class_basename($e).'), so it was not run. Fix the storage or remove it from this schedule.';
            $storageId = null;
        }
        if ($message === null) {
            return;
        }

        $occurrence = $command->occurrenceUuid ?? null;
        if (self::overlapsRunningBackup($backup)) {
            // What upstream's WithoutOverlapping(...)->dontRelease() middleware does: drop, skip the occurrence.
            $job->delete();
            if ($occurrence && class_exists(\App\Services\ScheduledJobDeliveryService::class)
                && method_exists(\App\Services\ScheduledJobDeliveryService::class, 'skip')) {
                app(\App\Services\ScheduledJobDeliveryService::class)->skip($occurrence, 'the previous run of this schedule is still running');
            }

            return;
        }

        if ($occurrence && class_exists(\App\Services\ScheduledJobDeliveryService::class)
            && ! app(\App\Services\ScheduledJobDeliveryService::class)->claim($occurrence, $job->uuid() ?? $occurrence)) {
            // Another worker owns this occurrence; upstream's handle() would return without work too.
            $job->delete();

            return;
        }

        $refusal = new RuntimeException($message);

        $backup->executions()->create([
            's3_storage_id' => $storageId,
            'status' => 'failed',
            'message' => $refusal->getMessage(),
            'finished_at' => now(),
        ]);

        // Deletes the job (no retry) and calls upstream failed(): occurrence failed + team notified.
        $job->fail($refusal);

        // The worker skips a deleted job, but the sync driver fires it regardless: stop it here.
        if ($job instanceof SyncJob) {
            throw $refusal;
        }
    }

    /**
     * Selected destinations of a volume backup that have encryption enabled. Deliberately not limited
     * to S3 (unlike RcloneService::isEncryptionEnabled()): a storage that still carries the flag asked
     * for encryption, so it must never receive a plaintext copy.
     */
    public static function encryptedDestinations(object $backup): Collection
    {
        if (! $backup->save_s3) {
            return collect();
        }

        // Raw columns only: reading encryption_password through its `encrypted` cast can throw
        // DecryptException (rotated APP_KEY, corrupt value), and the flag must decide regardless.
        return $backup->selectedS3Storages()
            ->filter(fn ($s3) => (bool) $s3->getRawOriginal('encryption_enabled') && filled($s3->getRawOriginal('encryption_password')))
            ->values();
    }

    /**
     * Whether another run of this backup holds upstream's overlap lock (VolumeBackupJob::middleware():
     * WithoutOverlapping('volume-backup-<id>')->shared(), key VolumeBackupJob::lockKey()).
     */
    public static function overlapsRunningBackup(object $backup): bool
    {
        $key = method_exists(self::JOB, 'lockKey')
            ? \App\Jobs\VolumeBackupJob::lockKey((int) $backup->id)
            : 'laravel-queue-overlap:volume-backup-'.$backup->id;
        $probe = Cache::lock($key, 10);
        if (! $probe->get()) {
            return true;
        }
        $probe->release();

        return false;
    }

    public static function message(Collection $encrypted): string
    {
        $names = $encrypted->map(fn ($s3) => '"'.$s3->name.'"')->implode(', ');

        return 'Volume backup refused: storage '.$names.' has backup encryption enabled, and storage (volume) '
            .'backups do not encrypt, so this copy would be stored in plaintext. Use Resource Backups (type: volume) '
            .'for an encrypted volume backup, or select only unencrypted storages for this schedule.';
    }

    /** Same unpacking as Illuminate\Queue\CallQueuedHandler::getCommand(); VolumeBackupJob is ShouldBeEncrypted. */
    private function command(array $data): object
    {
        $serialized = $data['command'];
        if (! str_starts_with($serialized, 'O:')) {
            $serialized = app(Encrypter::class)->decrypt($serialized);
        }

        return unserialize($serialized);
    }
}
