<?php

namespace CorelixIo\Platform\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only, computed `has_encryption` flag for upstream S3Storage (COR-118).
 *
 * Upstream's model cannot take an accessor method at runtime, but Eloquent resolves an appended
 * key through its class cast, so this cast is how the API gets a boolean instead of the
 * encryption password and salt (which EncryptedS3BackupsProvider hides). It reads the raw
 * ciphertext, so serialization never decrypts a secret. Same rule as StorageEncryptionForm:
 * enabled AND a stored password.
 */
class S3HasEncryption implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): bool
    {
        return (bool) ($attributes['encryption_enabled'] ?? false)
            && filled($attributes['encryption_password'] ?? null);
    }

    /**
     * There is no has_encryption column. Returning an empty array writes nothing.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return [];
    }
}
