<?php

namespace CorelixIo\Platform\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Detects secret columns that still hold plaintext although their model casts them as `encrypted`.
 *
 * Mirrors upstream Coolify's 2026_10_19_083521_encrypt_plaintext_secrets migration for the tables
 * Corelix owns. A value that already decrypts is left alone, so the migration can run again.
 */
class PlaintextSecret
{
    /**
     * Return the value to pass to Crypt::encryptString(), or null when nothing must change.
     *
     * @param  bool  $json  The column uses `encrypted:array`/`encrypted:json`: plaintext must be valid JSON,
     *                      anything else is left untouched instead of being sealed as unreadable data.
     */
    public static function toEncrypt(mixed $value, bool $json = false): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            Crypt::decryptString($value);

            return null;
        } catch (DecryptException) {
            // Not ciphertext: plaintext that still needs encryption.
        }

        if ($json && (strtolower(trim($value)) === 'null' || ! self::isJson($value))) {
            return null;
        }

        return $value;
    }

    /**
     * True for a non-empty string that does not decrypt with APP_KEY or APP_PREVIOUS_KEYS.
     *
     * For a JSON column, toEncrypt() returning null while this is true means the value is neither
     * ciphertext nor encryptable JSON: the encrypted cast will throw on it.
     */
    public static function isUnreadable(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        try {
            Crypt::decryptString($value);

            return false;
        } catch (DecryptException) {
            return true;
        }
    }

    private static function isJson(string $value): bool
    {
        json_decode($value);

        return json_last_error() === JSON_ERROR_NONE;
    }
}
