<?php

namespace CorelixIo\Platform\Services;

use App\Helpers\SshMultiplexingHelper;
use App\Helpers\SshRetryHandler;
use App\Models\S3Storage;
use App\Models\Server;
use App\Services\RcloneTransfer;
use CorelixIo\Platform\Support\S3EndpointPin;
use RuntimeException;

/**
 * Copies encrypted backups between a server and an S3 storage with rclone's crypt backend, in a container on the
 * server (ADR-0004 Area 1). It follows upstream's RcloneTransfer: the pinned rclone image, the `coolify.type=rclone`
 * label (CleanupHelperContainersJob removes leftovers), and a config file written through the stdin of the SSH
 * process, so no key, secret or encryption password is in the arguments of any process.
 *
 * Before any `docker run`, start() runs upstream's endpoint check (`S3Storage::testConnection()`, SafeWebhookUrl) and
 * pins the endpoint host to the validated IP with `--add-host`, so a DNS answer that changes after the check cannot
 * send the credentials elsewhere (COR-123). Upstream's RcloneTransfer has neither; ours carries S3 credentials and
 * the crypt password, so it keeps both.
 *
 * Config: `[corelix_base]` is the S3 remote, `[storage]` the crypt remote over `corelix_base:<bucket>`. The path
 * prefix of the storage stays below the crypt root, as with the retired RcloneService env file: with directory name
 * encryption the prefix directory is encrypted too, and moving it into the crypt root would make existing backups
 * unreadable (tests/Fixtures/encrypted-backup-golden).
 */
class EncryptedRcloneTransfer
{
    public const CONFIG_PATH = '/tmp/rclone.conf';

    public const BASE_REMOTE = 'corelix_base';

    public const REMOTE = 'storage';

    /**
     * rclone crypt appends this to every object name when filename encryption is off. The config never sets
     * `suffix`, so existing backups keep their names.
     */
    public const CRYPT_SUFFIX = '.bin';

    /**
     * S3Storage attributes copied into the rclone config. Upstream validates key, secret and region only as
     * string|max:255, so they can hold a line break (COR-158).
     */
    public const CONFIG_FIELDS = ['key', 'secret', 'endpoint', 'region', 'bucket'];

    private const DEFAULT_LIFETIME_SECONDS = 86400;

    private const LIFETIME_MARGIN_SECONDS = 300;

    public function __construct(
        private S3Storage $storage,
        private Server $server,
        private string $container,
    ) {}

    /**
     * Starts the rclone container and writes the config to it.
     *
     * @param  array<string, string>  $files  Host files to mount read-only, host path => container path.
     * @param  ?int  $timeout  Timeout of the job. The container stops itself shortly after it.
     */
    public function start(array $files = [], ?string $network = null, ?int $timeout = null): void
    {
        // Build (and so validate) the config first: a control character in a storage value throws here, before the
        // endpoint probe, the pin lookup or any `docker run` on the server (COR-158).
        $config = self::config($this->storage);

        // Validate and pin the endpoint before any container exists or any credential leaves this host (COR-123).
        $this->storage->testConnection(shouldSave: true);
        $hostPin = self::endpointHostPin($this->storage, $this->server, $network);

        instant_remote_process($this->startCommands($files, $network, $timeout, $hostPin), $this->server, true, false, $timeout, disableMultiplexing: true);

        $this->writeConfig($config);
    }

    /**
     * @param  array<string, string>  $files
     * @param  string  $hostPin  From endpointHostPin(); start() always computes it.
     * @return list<string>
     */
    public function startCommands(array $files = [], ?string $network = null, ?int $timeout = null, string $hostPin = ''): array
    {
        $options = collect($files)
            ->map(fn (string $target, string $source): string => ' '.dockerReadOnlyFileMountOption($source, $target))
            ->implode('');
        if ($network !== null) {
            $options .= ' --network '.escapeshellarg($network);
        }
        $options .= $hostPin;

        $lifetime = $timeout === null ? self::DEFAULT_LIFETIME_SECONDS : $timeout + self::LIFETIME_MARGIN_SECONDS;

        // Remove a leftover container in the same batch, so a replayed batch does not fail with a name conflict.
        return [
            $this->removeCommand(),
            'docker run -d --rm --name '.escapeshellarg($this->container).' --label '.RcloneTransfer::LABEL.$options
                .' --entrypoint sleep '.escapeshellarg(self::image()).' '.$lifetime.' >/dev/null',
        ];
    }

    /**
     * Starts the container, uploads one host file and removes the container again.
     */
    public function uploadFile(string $hostPath, string $containerPath, string $remoteFile, ?string $network, ?int $timeout = null): void
    {
        try {
            $this->start([$hostPath => $containerPath], $network, $timeout);
            instant_remote_process([$this->uploadCommand($containerPath, $remoteFile)], $this->server, true, false, $timeout, disableMultiplexing: true);
        } finally {
            instant_remote_process([$this->removeCommand()], $this->server, false, false, null, disableMultiplexing: true);
        }
    }

    /**
     * Deletes backup files through the crypt remote, which resolves encrypted names. A file that is gone already
     * counts as deleted (deleteFileCommand() tolerates rclone's "not found" exits).
     *
     * Any other failure throws (COR-156): a failed start (endpoint check, pin, config) as it is, a failed delete as a
     * RuntimeException. Every caller marks the copy deleted right after this returns, and retention never selects a
     * deleted copy again, so a swallowed failure left the encrypted object in the bucket for good. The container is
     * removed in every case, in a call of its own.
     *
     * @param  list<string>  $remoteFiles  Paths below the path prefix, as the backup was uploaded.
     */
    public function deleteFiles(array $remoteFiles, ?string $network = null): void
    {
        try {
            $this->start(network: $network);
            try {
                instant_remote_process(
                    array_map(fn (string $file): string => $this->deleteFileCommand($file), array_values($remoteFiles)),
                    $this->server, true, false, null, disableMultiplexing: true,
                );
            } catch (\Throwable $e) {
                throw new RuntimeException('Filename-encrypted S3 backup files could not be deleted through rclone: '.$e->getMessage(), previous: $e);
            }
        } finally {
            instant_remote_process([$this->removeCommand()], $this->server, false, false, null, disableMultiplexing: true);
        }
    }

    public function uploadCommand(string $localPath, string $remoteFile): string
    {
        return $this->rcloneCommand('copyto', $localPath, self::remotePath($this->storage, $remoteFile));
    }

    public function downloadCommand(string $remoteFile, string $localPath): string
    {
        return $this->rcloneCommand('copyto', self::remotePath($this->storage, $remoteFile), $localPath);
    }

    /**
     * `rclone deletefile` that treats a missing file as deleted: rclone exits 4 (file not found) or 3 (directory not
     * found), measured on rclone 1.76. Any other exit fails the line, and so the `bash -se` batch (COR-156). The test
     * runs in the container's shell (`sh -c … sh <remote>`), so no shell logic reaches the server batch, where
     * non-root servers prefix every line with sudo.
     */
    public function deleteFileCommand(string $remoteFile): string
    {
        $flags = $this->storage->skip_tls_verification ? ' --no-check-certificate' : '';
        $script = 'rclone --config '.self::CONFIG_PATH.' --contimeout 15s'.$flags
            .' deletefile "$1" || { rc=$?; [ "$rc" -eq 3 ] || [ "$rc" -eq 4 ]; }';

        return 'docker exec '.escapeshellarg($this->container).' sh -c '.escapeshellarg($script)
            .' sh '.escapeshellarg(self::remotePath($this->storage, $remoteFile));
    }

    public function removeCommand(): string
    {
        return 'docker rm -f '.escapeshellarg($this->container).' >/dev/null 2>&1 || true';
    }

    /**
     * The remote command that reads the config from stdin. Public for the round-trip and golden-file scripts.
     */
    public function configWriteCommand(): string
    {
        return ($this->server->isNonRoot() ? 'sudo ' : '').'docker exec -i '.escapeshellarg($this->container)
            .' sh -c '.escapeshellarg('umask 077 && cat > '.self::CONFIG_PATH);
    }

    /**
     * `--add-host <host>:<ip>` for the S3 endpoint, from the IP upstream's S3Storage::minioClientResolveOptions() validated
     * (it probes from the server when the name has several addresses). TLS still checks the certificate against the host
     * name. Empty when no pin is needed (IP literal endpoint, bundled coolify-minio). A pin that does not parse fails
     * closed (Support\S3EndpointPin, shared with the plain mc upload of ResourceBackupJob, COR-191). Moved from the
     * retired RcloneService (COR-123).
     */
    public static function endpointHostPin(S3Storage $storage, Server $server, ?string $network = null): string
    {
        return S3EndpointPin::dockerAddHostOption($storage, $server, coolifyHelperImage().':'.getHelperVersion(), $network);
    }

    /**
     * The pinned image of upstream's RcloneTransfer (RCLONE_IMAGE, follows the registry setting).
     */
    public static function image(): string
    {
        return RcloneTransfer::image();
    }

    /**
     * The crypt path of a backup file: the path prefix of the storage, then the file with its full local path, as
     * the S3 object key of a plain backup.
     */
    public static function remotePath(S3Storage $storage, string $file): string
    {
        $prefix = trim((string) $storage->path, '/');
        $file = ltrim($file, '/');

        return self::REMOTE.':'.($prefix === '' ? $file : $prefix.'/'.$file);
    }

    /**
     * The rclone config. Same crypt parameters as the retired RcloneService env file (password, optional salt as
     * password2, filename and directory name encryption, default suffix), so existing backups stay readable.
     */
    public static function config(S3Storage $storage): string
    {
        $base = [
            'type' => 's3',
            'provider' => 'Other',
            'access_key_id' => (string) $storage->key,
            'secret_access_key' => (string) $storage->secret,
            'endpoint' => (string) $storage->endpoint,
            'region' => (string) $storage->region,
            'force_path_style' => $storage->usesPathStyleEndpoint() ? 'true' : 'false',
        ];

        $filenameEncryption = (string) (data_get($storage, 'filename_encryption') ?: 'off');
        if (! in_array($filenameEncryption, ['off', 'standard', 'obfuscate'], true)) {
            throw new RuntimeException("Unknown filename encryption mode {$filenameEncryption}.");
        }

        $crypt = [
            'type' => 'crypt',
            'remote' => self::BASE_REMOTE.':'.$storage->bucket,
            'password' => S3Storage::rcloneObscure((string) $storage->encryption_password),
        ];
        if (filled($storage->encryption_salt)) {
            $crypt['password2'] = S3Storage::rcloneObscure((string) $storage->encryption_salt);
        }
        $crypt['filename_encryption'] = $filenameEncryption;
        $crypt['directory_name_encryption'] = data_get($storage, 'directory_name_encryption') ? 'true' : 'false';

        return self::section(self::BASE_REMOTE, $base).self::section(self::REMOTE, $crypt);
    }

    /**
     * True when the value has an ASCII control character (0x00-0x1F or 0x7F). No S3 key, secret, endpoint,
     * region or bucket legitimately contains one.
     */
    public static function hasControlCharacter(?string $value): bool
    {
        return $value !== null && preg_match('/[\x00-\x1f\x7f]/', $value) === 1;
    }

    /**
     * The CONFIG_FIELDS of the storage that hold a control character. Used by the save guard and the encryption
     * form; config() is the runtime control.
     *
     * @return list<string>
     */
    public static function fieldsWithControlCharacters(S3Storage $storage): array
    {
        return array_values(array_filter(
            self::CONFIG_FIELDS,
            fn (string $field): bool => self::hasControlCharacter((string) data_get($storage, $field, '')),
        ));
    }

    /**
     * @param  array<string, string>  $options
     */
    private static function section(string $name, array $options): string
    {
        $lines = ["[{$name}]"];
        foreach ($options as $option => $value) {
            // One `key = value` per line: a line break would add options or sections of its own (COR-158).
            if (self::hasControlCharacter($value)) {
                throw new RuntimeException("The storage {$option} must not contain control characters.");
            }
            $lines[] = "{$option} = {$value}";
        }

        return implode("\n", $lines)."\n";
    }

    private function rcloneCommand(string ...$arguments): string
    {
        $flags = $this->storage->skip_tls_verification ? ' --no-check-certificate' : '';

        return 'docker exec '.escapeshellarg($this->container).' rclone --config '.self::CONFIG_PATH.' --contimeout 15s'.$flags
            .collect($arguments)->map(fn (string $argument): string => ' '.escapeshellarg($argument))->implode('');
    }

    private function writeConfig(string $config): void
    {
        $remoteCommand = $this->configWriteCommand();
        $timeout = (int) config('constants.ssh.command_timeout');

        SshRetryHandler::retry(
            function () use ($remoteCommand, $timeout, $config) {
                $sshCommand = SshMultiplexingHelper::generateSshStdinCommand($this->server, $remoteCommand, disableMultiplexing: true, commandTimeout: $timeout);
                $process = runSshProcess($sshCommand, $timeout, $config);

                if ($process->exitCode() !== 0) {
                    excludeCertainErrors($process->errorOutput(), $process->exitCode());
                }
            },
            ['server' => $this->server->ip, 'function' => 'writeEncryptedRcloneConfig'],
        );
    }
}
