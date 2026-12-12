<?php

namespace CorelixIo\Platform\Features;

use Illuminate\Foundation\Application;

class EncryptedS3BackupsProvider implements FeatureProviderInterface
{
    public static function featureKey(): string
    {
        return 'ENCRYPTED_S3_BACKUPS';
    }

    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        \Livewire\Livewire::component('enhanced::storage-encryption-form', \CorelixIo\Platform\Livewire\StorageEncryptionForm::class);

        // COR-156: one-off sweep of unencrypted backups orphaned under a path-prefixed S3 storage.
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan) {
                $artisan->resolve(\CorelixIo\Platform\Console\Commands\SweepOrphanedS3Backups::class);
            });
        }
    }

    public function booted(Application $app): void
    {
        if (!class_exists(\App\Models\S3Storage::class)) {
            return;
        }

        // [COR-168] ADR-0004 S2/E2: upstream volume backups ignore our encryption flag and would upload
        // plaintext to an encrypted storage. Refuse those runs before handle() (fail closed, no overlay).
        \Illuminate\Support\Facades\Queue::before(
            fn (\Illuminate\Queue\Events\JobProcessing $event) => $app->make(\CorelixIo\Platform\Support\VolumeBackupEncryptionGuard::class)->handle($event)
        );

        $encryptionCasts = [
            'encryption_enabled' => 'boolean',
            'encryption_password' => 'encrypted',
            'encryption_salt' => 'encrypted',
            'directory_name_encryption' => 'boolean',
        ];
        // [COR-118] Upstream S3Storage::$hidden lists only key/secret, and its API serializes the
        // model with toArray() (S3StoragesController::removeSensitiveData). The encrypted casts
        // above would otherwise put both backup secrets in that response DECRYPTED, even for a
        // token without read:sensitive. Hide them on every instance; expose only has_encryption.
        $secrets = ['encryption_password', 'encryption_salt'];
        $protect = function (\App\Models\S3Storage $storage) use ($encryptionCasts, $secrets): void {
            $storage->mergeCasts($encryptionCasts + ['has_encryption' => \CorelixIo\Platform\Casts\S3HasEncryption::class]);
            $storage->makeHidden($secrets);
            $storage->append('has_encryption');
        };
        \App\Models\S3Storage::retrieved($protect);
        // [COR-158] Defence in depth for the line-based rclone config (EncryptedRcloneTransfer::config() is the
        // runtime control). Upstream validates key/secret/region only as string|max:255, so refuse a control
        // character on every Eloquent save path (upstream form, API, ours). Only CHANGED fields are checked: a
        // legacy row with a bad value must still save is_usable etc. SFTP/FTPS/WebDAV rows (v4.7) never reach our
        // config (upstream's RcloneTransfer owns them); a row switched TO S3 has every field checked.
        \App\Models\S3Storage::saving(function (\App\Models\S3Storage $storage): void {
            if (method_exists($storage, 'isS3') && ! $storage->isS3()) {
                return;
            }
            $switchedToS3 = $storage->exists && $storage->isDirty('type');
            $unsafe = array_values(array_filter(
                \CorelixIo\Platform\Services\EncryptedRcloneTransfer::CONFIG_FIELDS,
                fn (string $field): bool => ($switchedToS3 || $storage->isDirty($field))
                    && \CorelixIo\Platform\Services\EncryptedRcloneTransfer::hasControlCharacter((string) $storage->getAttribute($field)),
            ));
            if ($unsafe !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages(array_fill_keys(
                    $unsafe,
                    'This value must not contain control characters such as line breaks.',
                ));
            }
        });
        \App\Models\S3Storage::saving(function (\App\Models\S3Storage $storage) use ($protect, $secrets) {
            // A new (never retrieved) instance got its secrets before the casts were merged, so they
            // sit in plaintext. Re-assign them through the encrypted cast once it is in place.
            $plaintext = [];
            foreach ($secrets as $field) {
                $raw = $storage->getAttributes()[$field] ?? null;
                if ($raw !== null && ! $storage->hasCast($field)) {
                    $plaintext[$field] = $raw;
                }
            }
            $protect($storage);
            foreach ($plaintext as $field => $value) {
                $storage->{$field} = $value;
            }
            if ($storage->encryption_password !== null) {
                $storage->encryption_password = trim($storage->encryption_password);
            }
            if ($storage->encryption_salt !== null) {
                $storage->encryption_salt = trim($storage->encryption_salt);
            }
        });

        // Expose HasS3Encryption helpers on upstream S3Storage (trait cannot be mixed at runtime)
        if (! \App\Models\S3Storage::hasMacro('hasEncryption')) {
            \App\Models\S3Storage::macro('hasEncryption', function (): bool {
                /** @var \App\Models\S3Storage $this */
                return (bool) $this->encryption_enabled && filled($this->encryption_password);
            });
            \App\Models\S3Storage::macro('hasFilenameEncryption', function (): bool {
                /** @var \App\Models\S3Storage $this */
                return $this->hasEncryption() && $this->filename_encryption !== 'off';
            });
            \App\Models\S3Storage::macro('getEncryptionConfig', function (): array {
                /** @var \App\Models\S3Storage $this */
                return [
                    'enabled' => $this->hasEncryption(),
                    'filename_encryption' => $this->filename_encryption ?? 'off',
                    'directory_name_encryption' => (bool) ($this->directory_name_encryption ?? false),
                    'has_salt' => filled($this->encryption_salt),
                ];
            });
        }
    }

    public function apiRoutes(): ?string
    {
        return null;
    }

    public function webRoutes(): ?string
    {
        return null;
    }
}
