<?php

namespace CorelixIo\Platform\Services;

use App\Models\S3Storage;

/**
 * Encryption checks for S3 storages. The transport (env-file builders that echoed a base64 config, secrets
 * included, in remote argv) was retired by COR-119 / ADR-0004 S5: see EncryptedRcloneTransfer.
 */
class RcloneService
{
    /**
     * Check if encryption is enabled on an S3 storage instance.
     *
     * Only S3 storages encrypt: since Coolify v4.7 a backup storage can also be SFTP, FTPS or
     * WebDAV, and those upload through upstream's RcloneTransfer. The crypt remote built here
     * is an S3 remote, so an encryption flag left on another type must not route to it.
     */
    public static function isEncryptionEnabled(?S3Storage $s3): bool
    {
        if (is_null($s3)) {
            return false;
        }

        if (method_exists($s3, 'isS3') && ! $s3->isS3()) {
            return false;
        }

        return (bool) data_get($s3, 'encryption_enabled', false)
            && filled(data_get($s3, 'encryption_password'));
    }

    /**
     * Obscure a password using rclone's obscure algorithm.
     *
     * rclone expects passwords in environment variables to be "obscured".
     * The algorithm is AES-256-CTR with a well-known fixed key, prepended
     * with a random 16-byte IV, then base64url-encoded (no padding).
     *
     * This is NOT encryption for security - it only prevents casual viewing.
     * The fixed key is publicly known from rclone's source code.
     */
    public static function obscurePassword(string $password): string
    {
        // rclone's fixed key (from fs/config/obscure/obscure.go)
        $key = hex2bin('9c935b48730a554d6bfd7c63c886a92bd390198eb8128afbf4de162b8b95f638');
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt($password, 'aes-256-ctr', $key, OPENSSL_RAW_DATA, $iv);

        // rclone uses base64 URL encoding without padding
        return rtrim(strtr(base64_encode($iv.$encrypted), '+/', '-_'), '=');
    }
}
