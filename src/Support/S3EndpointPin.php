<?php

namespace CorelixIo\Platform\Support;

use App\Models\S3Storage;
use App\Models\Server;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pins an S3 endpoint host to the IP that upstream validated, so a DNS answer that changes after the endpoint check
 * cannot send a backup (or the keys) to another address. The IP comes from upstream's
 * S3Storage::minioClientResolveOptions() (SafeWebhookUrl resolution; it probes from the server when the name has
 * several addresses). TLS still checks the certificate against the host name.
 *
 * Both backup transports use it: the MinIO client gets `--resolve host:port=ip` (as in upstream's DatabaseBackupJob),
 * the rclone container gets `--add-host host:ip` (COR-123, COR-191). No pin is needed for an IP literal endpoint or
 * the bundled coolify-minio; a pin that does not parse fails closed.
 */
final class S3EndpointPin
{
    public const ERROR = 'Could not pin the S3 endpoint host to a validated IP address.';

    /**
     * @return array{host: string, port: int, ip: string}|null null when no pin is needed
     *
     * @throws RuntimeException when upstream returned a pin that does not parse
     */
    public static function resolve(S3Storage $storage, Server $server, string $image, ?string $network = null): ?array
    {
        $resolve = (string) $storage->minioClientResolveOptions($server, $image, $network);
        if (trim($resolve) === '') {
            return null;
        }

        // Upstream returns exactly ' --resolve '.escapeshellarg('host:port=ip').
        if (preg_match("/^ --resolve '([^']+)'$/", $resolve, $matches) === 1) {
            [$hostPort, $ip] = array_pad(explode('=', $matches[1], 2), 2, '');
            $host = Str::beforeLast($hostPort, ':');
            $port = Str::afterLast($hostPort, ':');
            if (str_contains($hostPort, ':')
                && preg_match('/^[A-Za-z0-9.-]+$/', $host) === 1
                && preg_match('/^[0-9]{1,5}$/', $port) === 1 && (int) $port >= 1 && (int) $port <= 65535
                && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return ['host' => $host, 'port' => (int) $port, 'ip' => $ip];
            }
        }

        throw new RuntimeException(self::ERROR);
    }

    /**
     * ` --resolve 'host:port=ip'` for `mc alias set` and `mc cp`, or '' when no pin is needed.
     */
    public static function minioClientOption(S3Storage $storage, Server $server, string $image, ?string $network = null): string
    {
        $pin = self::resolve($storage, $server, $image, $network);

        return $pin === null ? '' : ' --resolve '.escapeshellarg("{$pin['host']}:{$pin['port']}={$pin['ip']}");
    }

    /**
     * ` --add-host 'host:ip'` for `docker run`, or '' when no pin is needed.
     */
    public static function dockerAddHostOption(S3Storage $storage, Server $server, string $image, ?string $network = null): string
    {
        $pin = self::resolve($storage, $server, $image, $network);

        return $pin === null ? '' : ' --add-host '.escapeshellarg("{$pin['host']}:{$pin['ip']}");
    }
}
