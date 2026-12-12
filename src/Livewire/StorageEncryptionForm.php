<?php

namespace CorelixIo\Platform\Livewire;

use App\Models\S3Storage;
use CorelixIo\Platform\Services\EncryptedRcloneTransfer;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Livewire component for managing S3 backup encryption settings.
 *
 * Rendered via view overlay on the storage show page. Uses Coolify's
 * native form components (<x-forms.checkbox>, <x-forms.input>, etc.)
 * to ensure proper styling and Livewire hydration.
 *
 * Note: We do NOT call $this->authorize() in mount() because the
 * storage page itself already authorizes access via StorageShow::mount().
 *
 * Security: existing encryption passwords are never hydrated into public
 * Livewire properties — only empty placeholder fields are shown.
 * hasExistingPassword/hasExistingSalt are #[Locked] and re-derived from the
 * stored row in save(), so the client cannot claim a password exists (COR-160).
 */
class StorageEncryptionForm extends Component
{
    use AuthorizesRequests;

    /** COR-160: minimum length of a new crypt password and of a new salt. */
    public const MIN_SECRET_LENGTH = 12;

    #[Locked]
    public ?int $storageId = null;

    // S3 path prefix (PR #7776)
    public ?string $path = null;

    public bool $encryptionEnabled = false;

    public string $encryptionPassword = '';

    public string $encryptionSalt = '';

    #[Locked]
    public bool $hasExistingPassword = false;

    #[Locked]
    public bool $hasExistingSalt = false;

    /** COR-160: a salt save() generated, shown once so the user can store it next to the password. */
    #[Locked]
    public string $generatedSalt = '';

    public string $filenameEncryption = 'off';

    public bool $directoryNameEncryption = false;

    public string $saveMessage = '';

    public string $saveStatus = '';

    // Path prefix and encryption apply to S3 storages only. Since Coolify v4.7 a storage can be
    // SFTP, FTPS or WebDAV; those upload through upstream's RcloneTransfer and take their
    // base path from the endpoint.
    public bool $supported = true;

    protected function rules(): array
    {
        return [
            'path' => ['nullable', 'max:255', 'regex:/^[a-zA-Z0-9\/\-\_\.]*$/', 'not_regex:/\.\./'],
            'encryptionEnabled' => ['boolean'],
            'encryptionPassword' => [
                Rule::requiredIf(fn () => $this->encryptionEnabled && ! $this->hasExistingPassword),
                'nullable',
                'string',
                Rule::when($this->encryptionEnabled, ['min:'.self::MIN_SECRET_LENGTH]),
                'max:255',
            ],
            // Blank with a new password: save() generates one (COR-160).
            'encryptionSalt' => [
                'nullable',
                'string',
                Rule::when($this->encryptionEnabled, ['min:'.self::MIN_SECRET_LENGTH]),
                'max:255',
            ],
            'filenameEncryption' => ['in:off,standard,obfuscate'],
            'directoryNameEncryption' => ['boolean'],
        ];
    }

    public function mount(int $storageId): void
    {
        $storage = S3Storage::ownedByCurrentTeam()->find($storageId);
        if (! $storage) {
            return;
        }

        $this->storageId = $storage->id;
        $this->supported = ! method_exists($storage, 'isS3') || $storage->isS3();

        // Gracefully handle case where columns don't exist yet
        // (migration may not have run)
        try {
            $this->path = $storage->path ?? null;
            $this->encryptionEnabled = (bool) ($storage->encryption_enabled ?? false);
            $this->hasExistingPassword = $this->encryptionEnabled
                && filled($storage->getRawOriginal('encryption_password'));
            $this->hasExistingSalt = $this->encryptionEnabled
                && filled($storage->getRawOriginal('encryption_salt'));
            $this->filenameEncryption = $storage->filename_encryption ?? 'off';
            $this->directoryNameEncryption = (bool) ($storage->directory_name_encryption ?? false);
        } catch (\Throwable $e) {
            // Columns might not exist yet - use defaults
            $this->path = null;
            $this->encryptionEnabled = false;
            $this->hasExistingPassword = false;
            $this->hasExistingSalt = false;
            $this->filenameEncryption = 'off';
            $this->directoryNameEncryption = false;
        }
    }

    /**
     * Called by the checkbox's instantSave to toggle encryption and re-render.
     * The wire:model binding already flips $encryptionEnabled before this runs.
     */
    public function toggleEncryption(): void
    {
        $this->generatedSalt = '';
        $this->saveMessage = '';
        $this->saveStatus = '';
    }

    public function save(): void
    {
        $this->generatedSalt = '';

        try {
            $storage = S3Storage::ownedByCurrentTeam()->findOrFail($this->storageId);
            Gate::authorize('update', $storage);

            // COR-160: derive from the stored row, not from component state (a stale tab, or a forged payload).
            $this->deriveExistingSecrets($storage);

            $this->validate();

            if (method_exists($storage, 'isS3') && ! $storage->isS3()) {
                $this->dispatch('error', 'Path prefix and encryption are available for S3 storages only.');

                return;
            }

            if ($this->encryptionEnabled && empty($this->encryptionPassword) && ! $this->hasExistingPassword) {
                $this->dispatch('error', 'Encryption password is required when encryption is enabled.');

                return;
            }

            // [COR-158] Encrypted transfers copy the S3 credentials into a line-based rclone config. A row saved
            // before the model guard existed can still hold a line break; refuse to turn encryption on (or keep it
            // on) until the storage settings are fixed. Never echo the value.
            if ($this->encryptionEnabled) {
                $unsafe = EncryptedRcloneTransfer::fieldsWithControlCharacters($storage);
                if ($unsafe !== []) {
                    $message = 'The S3 '.implode(', ', $unsafe).' contains a control character (such as a line break). Fix it in the storage settings before enabling encryption.';
                    $this->saveMessage = $message;
                    $this->saveStatus = 'error';
                    $this->dispatch('error', $message);

                    return;
                }
            }

            // If filename encryption is off, force directory name encryption off
            if ($this->filenameEncryption === 'off') {
                $this->directoryNameEncryption = false;
            }

            // Save S3 path prefix
            $storage->path = filled($this->path) ? $this->path : null;

            // Save encryption settings
            $storage->encryption_enabled = $this->encryptionEnabled;

            if ($this->encryptionEnabled) {
                if (filled($this->encryptionPassword)) {
                    $storage->encryption_password = $this->encryptionPassword;
                }
                if (filled($this->encryptionSalt)) {
                    $storage->encryption_salt = $this->encryptionSalt;
                } elseif (filled($this->encryptionPassword) && ! $this->hasExistingSalt) {
                    // COR-160: never let a new password go out with rclone's fixed default salt. Legacy storages
                    // whose password is unchanged keep no salt, so their existing backups stay readable.
                    $generatedSalt = bin2hex(random_bytes(24));
                    $storage->encryption_salt = $generatedSalt;
                } elseif (! $this->hasExistingSalt) {
                    $storage->encryption_salt = null;
                }
                $storage->filename_encryption = $this->filenameEncryption;
                $storage->directory_name_encryption = $this->directoryNameEncryption;
            } else {
                $storage->encryption_password = null;
                $storage->encryption_salt = null;
                $storage->filename_encryption = 'off';
                $storage->directory_name_encryption = false;
            }

            $storage->save();

            $this->deriveExistingSecrets($storage);
            $this->generatedSalt = $generatedSalt ?? '';
            $this->encryptionPassword = '';
            $this->encryptionSalt = '';

            $this->saveMessage = 'Settings saved.';
            $this->saveStatus = 'success';
            $this->dispatch('success', 'Storage settings saved successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (AuthorizationException $e) {
            $this->saveMessage = 'You are not allowed to change this storage.';
            $this->saveStatus = 'error';
            $this->dispatch('error', 'You are not allowed to change this storage.');
        } catch (\Throwable $e) {
            $this->saveMessage = 'Failed to save: '.$e->getMessage();
            $this->saveStatus = 'error';
            $this->dispatch('error', 'Failed to save encryption settings.', $e->getMessage());
        }
    }

    /**
     * Whether the stored row already holds a crypt password / salt that a blank field would keep.
     */
    private function deriveExistingSecrets(S3Storage $storage): void
    {
        $enabled = (bool) ($storage->encryption_enabled ?? false);
        $this->hasExistingPassword = $enabled && filled($storage->getRawOriginal('encryption_password'));
        $this->hasExistingSalt = $enabled && filled($storage->getRawOriginal('encryption_salt'));
    }

    public function render()
    {
        return view('corelix-platform::livewire.storage-encryption-form');
    }
}
