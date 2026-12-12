<?php

// =============================================================================
// OVERLAY: Modified version of Coolify's StartDatabaseProxy
// =============================================================================
// This file replaces app/Actions/Database/StartDatabaseProxy.php in the
// Coolify container.
// Changes from the original are marked with [DATABASE CLASSIFICATION OVERLAY]
// and [MULTI-PORT PROXY OVERLAY].
//
// Modifications:
//   1. Replaced the hardcoded internal port match with an expanded mapping
//      covering ~50 additional database types (graph, vector, time-series, etc.)
//   2. Added fallback logic to extract port from compose config for unknown types
//   3. Multi-port proxy support: when ServiceDatabase has proxy_ports JSON,
//      generates multiple nginx server blocks and exposes all enabled ports,
//      with the same config-version label, resolver/dynamic upstream, IPv6
//      listen and pull-before-remove sequence as the single-port path (COR-121)
// =============================================================================

namespace App\Actions\Database;

use App\Models\Server;
use App\Models\ServiceDatabase;
use App\Models\StandaloneClickhouse;
use App\Models\StandaloneDragonfly;
use App\Models\StandaloneKeydb;
use App\Models\StandaloneMariadb;
use App\Models\StandaloneMongodb;
use App\Models\StandaloneMysql;
use App\Models\StandalonePostgresql;
use App\Models\StandaloneRedis;
use App\Notifications\Container\ContainerRestarted;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsAction;
use Lorisleiva\Actions\Decorators\JobDecorator;
use Symfony\Component\Yaml\Yaml;

class StartDatabaseProxy
{
    use AsAction;

    /**
     * Version of the generated proxy configuration. Raise it when the configuration changes, so the
     * status checks recreate proxies that an older Coolify version started with the old configuration.
     */
    public const CONFIG_VERSION = '2';

    public const CONFIG_VERSION_LABEL = 'coolify.databaseProxyConfigVersion';

    /**
     * True when a running proxy has an older configuration and no recreation was claimed in the last
     * ten minutes. The claim stops a busy queue from recreating the proxy again before the first run.
     */
    public static function claimOutdatedRefresh(string $databaseUuid, mixed $labels): bool
    {
        if ((string) collect($labels)->get(self::CONFIG_VERSION_LABEL) === self::CONFIG_VERSION) {
            return false;
        }

        return Cache::add("database-proxy-refresh:{$databaseUuid}", true, now()->addMinutes(10));
    }

    public function configureJob(JobDecorator $job): void
    {
        $job->onQueue(deployment_queue());
    }

    // [DATABASE CLASSIFICATION OVERLAY] — Expanded port mapping for database images
    // Maps base image names (after last '/') to their default internal ports.
    // Used as a fallback when the databaseType doesn't match Coolify's built-in types.
    private const DATABASE_PORT_MAP = [
        // --- Standard (Coolify built-in) ---
        'postgres' => 5432,
        'postgresql' => 5432,
        'postgis' => 5432,
        'mysql' => 3306,
        'mysql-server' => 3306,
        'mariadb' => 3306,
        'mongo' => 27017,
        'mongodb' => 27017,
        'redis' => 6379,
        'keydb' => 6379,
        'dragonfly' => 6379,
        'clickhouse-server' => 9000,
        'clickhouse' => 9000,

        // --- Graph databases ---
        'memgraph' => 7687,
        'memgraph-mage' => 7687,
        'memgraph-platform' => 7687,
        'neo4j' => 7687,
        'arangodb' => 8529,
        'orientdb' => 2424,
        'dgraph' => 8080,
        'janusgraph' => 8182,
        'age' => 5432, // PostgreSQL extension

        // --- Vector databases ---
        'milvus' => 19530,
        'qdrant' => 6333,
        'weaviate' => 8080,
        'chroma' => 8000,

        // --- Time-series databases ---
        'questdb' => 8812,
        'tdengine' => 6030,
        'victoria-metrics' => 8428,
        'influxdb' => 8086,

        // --- Document databases ---
        'couchbase' => 11210,
        'couchdb' => 5984,
        'ferretdb' => 27017,
        'surrealdb' => 8000,
        'ravendb' => 38888,
        'rethinkdb' => 28015,

        // --- Search engines ---
        'elasticsearch' => 9200,
        'opensearch' => 9200,
        'meilisearch' => 7700,
        'typesense' => 8108,
        'manticore' => 9306,
        'solr' => 8983,

        // --- Key-value / cache ---
        'valkey' => 6379,
        'memcached' => 11211,

        // --- Column-family databases ---
        'cassandra' => 9042,
        'scylla' => 9042,

        // --- NewSQL / distributed SQL ---
        'cockroach' => 26257,
        'yugabyte' => 5433,
        'tidb' => 4000,
        'lite' => 3306, // vitess/lite

        // --- OLAP / analytical ---
        'druid' => 8888,
        'pinot' => 8099,

        // --- Other databases ---
        'edgedb' => 5656,
        'eventstore' => 2113,
        'immudb' => 3322,
        'percona' => 3306,
        'foundationdb' => 4500,
        'ignite' => 10800,
        'hazelcast' => 5701,
    ];
    // [END DATABASE CLASSIFICATION OVERLAY]

    public function handle(StandaloneRedis|StandalonePostgresql|StandaloneMongodb|StandaloneMysql|StandaloneMariadb|StandaloneKeydb|StandaloneDragonfly|StandaloneClickhouse|ServiceDatabase $database)
    {
        $databaseType = $database->database_type;
        $network = data_get($database, 'destination.network');
        $server = data_get($database, 'destination.server');
        $containerName = data_get($database, 'uuid');
        $proxyContainerName = "{$database->uuid}-proxy";
        $isSSLEnabled = $database->enable_ssl ?? false;

        if ($database->getMorphClass() === ServiceDatabase::class) {
            $databaseType = $database->databaseType();
            $network = $database->service->uuid;
            $server = data_get($database, 'service.destination.server');
            $containerName = "{$database->name}-{$database->service->uuid}";
        }

        // [MULTI-PORT PROXY OVERLAY] — Check for multi-port proxy configuration
        if ($database instanceof ServiceDatabase && ! empty($database->proxy_ports)) {
            $this->handleMultiPort($database, $containerName, $proxyContainerName, $network, $server);

            return;
        }
        // [END MULTI-PORT PROXY OVERLAY]

        // [DATABASE CLASSIFICATION OVERLAY] — Image-specific ports win over wire-compat databaseType()
        // (e.g. YugabyteDB → postgresql type but listens on 5433, TiDB → mysql type but 4000)
        if ($database instanceof ServiceDatabase) {
            $internalPort = $this->resolveServiceDatabaseInternalPort($database, $databaseType);
        } else {
            $internalPort = match ($databaseType) {
                'standalone-mariadb', 'standalone-mysql' => 3306,
                'standalone-postgresql', 'standalone-supabase/postgres' => 5432,
                'standalone-redis', 'standalone-keydb', 'standalone-dragonfly' => 6379,
                'standalone-clickhouse' => 9000,
                'standalone-mongodb' => 27017,
                default => $this->resolveInternalPort($databaseType, $database),
            };
        }
        // [END DATABASE CLASSIFICATION OVERLAY]

        if ($isSSLEnabled) {
            $internalPort = match ($databaseType) {
                'standalone-redis', 'standalone-keydb', 'standalone-dragonfly' => 6380,
                default => $internalPort,
            };
        }

        $configuration_dir = database_proxy_dir($database->uuid);
        $host_configuration_dir = devHostDockerPath($server, $configuration_dir);
        $timeoutConfig = $this->buildProxyTimeoutConfig($database->public_port_timeout);
        $listenConfig = $this->buildListenConfig($database->public_port, $this->isNetworkIpv6Enabled($network, $server));
        $upstreamConfig = $this->buildUpstreamConfig($containerName, $internalPort);
        $nginxconf = <<<EOF
    user  nginx;
    worker_processes  auto;

    error_log  /var/log/nginx/error.log;

    events {
        worker_connections  1024;
    }
    stream {
       resolver 127.0.0.11 valid=10s;
       server {
            $listenConfig
            $upstreamConfig
            $timeoutConfig
       }
    }
    EOF;
        $docker_compose = [
            'services' => [
                $proxyContainerName => [
                    'image' => 'nginx:stable-alpine',
                    'container_name' => $proxyContainerName,
                    'restart' => RESTART_MODE,
                    'labels' => [
                        self::CONFIG_VERSION_LABEL => self::CONFIG_VERSION,
                    ],
                    'ports' => [
                        "$database->public_port:$database->public_port",
                    ],
                    'networks' => [
                        $network,
                    ],
                    'volumes' => [
                        [
                            'type' => 'bind',
                            'source' => "$host_configuration_dir/nginx.conf",
                            'target' => '/etc/nginx/nginx.conf',
                        ],
                    ],
                    'healthcheck' => [
                        'test' => ['CMD', 'stat', '/etc/nginx/nginx.conf'],
                        'interval' => '5s',
                        'timeout' => '5s',
                        'retries' => 3,
                        'start_period' => '1s',
                    ],
                ],
            ],
            'networks' => [
                $network => [
                    'external' => true,
                    'name' => $network,
                    'attachable' => true,
                ],
            ],
        ];
        $dockercompose_base64 = base64_encode(Yaml::dump($docker_compose, 4, 2));
        $nginxconf_base64 = base64_encode($nginxconf);

        try {
            instant_remote_process([
                "mkdir -p $configuration_dir",
                "echo '{$nginxconf_base64}' | base64 -d | tee $configuration_dir/nginx.conf > /dev/null",
                "echo '{$dockercompose_base64}' | base64 -d | tee $configuration_dir/docker-compose.yaml > /dev/null",
                // Pass -f so Compose uses only the file that Coolify wrote.
                "docker compose --project-directory {$configuration_dir} -f {$configuration_dir}/docker-compose.yaml pull",
                // Remove the old proxy only after the pull, so a failed pull keeps it running.
                dockerRemoveCommand($proxyContainerName),
                "docker compose --project-directory {$configuration_dir} -f {$configuration_dir}/docker-compose.yaml up -d",
            ], $server);
        } catch (\RuntimeException $e) {
            if ($this->isNonTransientError($e->getMessage())) {
                $database->update(['is_public' => false]);

                $team = data_get($database, 'environment.project.team')
                    ?? data_get($database, 'service.environment.project.team');

                $team?->notify(
                    new ContainerRestarted(
                        "TCP Proxy for {$database->name} database has been disabled due to error: {$e->getMessage()}",
                        $server,
                    )
                );

                // [CORELIX ENHANCED: ray() call intentionally omitted — ray is a Coolify dev tool not present in production]

                return;
            }

            throw $e;
        }
    }

    private function isNonTransientError(string $message): bool
    {
        $nonTransientPatterns = [
            'port is already allocated',
            'address already in use',
            'Bind for',
        ];

        foreach ($nonTransientPatterns as $pattern) {
            if (str_contains($message, $pattern)) {
                return true;
            }
        }

        return false;
    }

    // [MULTI-PORT PROXY OVERLAY] — Handle multi-port proxy for ServiceDatabase with proxy_ports
    // [CORELIX ENHANCED: COR-121 — same config-version label, resolver/dynamic upstream, IPv6 listen,
    // `-f` compose file, pull-before-remove and non-transient error handling as the single-port path.
    // Without the label, upstream's claimOutdatedRefresh() recreated the proxy every ~10 minutes.]
    private function handleMultiPort(ServiceDatabase $database, string $containerName, string $proxyContainerName, string $network, $server): void
    {
        $enabledPorts = $this->enabledProxyPorts($database->proxy_ports);

        if (empty($enabledPorts)) {
            // No enabled ports: stop the proxy if it exists.
            instant_remote_process([dockerRemoveCommand($proxyContainerName)], $server, false);

            return;
        }

        $configuration_dir = database_proxy_dir($database->uuid);
        $plan = $this->buildMultiPortPlan(
            $enabledPorts,
            $containerName,
            $proxyContainerName,
            $network,
            $configuration_dir,
            devHostDockerPath($server, $configuration_dir),
            $database->public_port_timeout,
            $this->isNetworkIpv6Enabled($network, $server),
        );

        try {
            instant_remote_process($plan['commands'], $server);
        } catch (\RuntimeException $e) {
            if ($this->isNonTransientError($e->getMessage())) {
                $database->update(['is_public' => false]);

                data_get($database, 'service.environment.project.team')?->notify(
                    new ContainerRestarted(
                        "TCP Proxy for {$database->name} database has been disabled due to error: {$e->getMessage()}",
                        $server,
                    )
                );

                return;
            }

            throw $e;
        }
    }

    /**
     * Enabled proxy ports as internal port => public port. Accepts the decoded array or the raw JSON.
     *
     * @return array<int, int>
     */
    private function enabledProxyPorts(mixed $proxyPorts): array
    {
        // [CORELIX ENHANCED: COR-124 — strict parse: only all-digit ports in 1-65535 reach the nginx
        // config. A (int) cast would turn a stored "7687; evil" into 7687 and accept 70000.]
        return \CorelixIo\Platform\Support\ProxyPorts::enabledEntries($proxyPorts);
        // [END CORELIX ENHANCED: COR-124]
    }

    /**
     * Pure builder for the multi-port proxy: nginx config, compose definition and the remote command list.
     *
     * @param  array<int, int>  $enabledPorts  internal port => public port
     * @return array{nginx: string, compose: array, commands: list<string>}
     */
    private function buildMultiPortPlan(array $enabledPorts, string $containerName, string $proxyContainerName, string $network, string $configurationDir, string $hostConfigurationDir, ?int $timeout, bool $ipv6Enabled): array
    {
        $timeoutConfig = $this->buildProxyTimeoutConfig($timeout);
        $serverBlocks = '';
        $dockerPorts = [];
        foreach ($enabledPorts as $internalPort => $publicPort) {
            $listenConfig = $this->buildListenConfig($publicPort, $ipv6Enabled);
            $upstreamConfig = $this->buildUpstreamConfig($containerName, $internalPort);
            $serverBlocks .= "   server {\n        {$listenConfig}\n        {$upstreamConfig}\n        {$timeoutConfig}\n   }\n";
            $dockerPorts[] = "{$publicPort}:{$publicPort}";
        }

        $nginxconf = "user  nginx;\nworker_processes  auto;\n\nerror_log  /var/log/nginx/error.log;\n\nevents {\n    worker_connections  1024;\n}\nstream {\n   resolver 127.0.0.11 valid=10s;\n{$serverBlocks}}\n";

        $docker_compose = [
            'services' => [
                $proxyContainerName => [
                    'image' => 'nginx:stable-alpine',
                    'container_name' => $proxyContainerName,
                    'restart' => RESTART_MODE,
                    'labels' => [
                        self::CONFIG_VERSION_LABEL => self::CONFIG_VERSION,
                    ],
                    'ports' => $dockerPorts,
                    'networks' => [
                        $network,
                    ],
                    'volumes' => [
                        [
                            'type' => 'bind',
                            'source' => "$hostConfigurationDir/nginx.conf",
                            'target' => '/etc/nginx/nginx.conf',
                        ],
                    ],
                    'healthcheck' => [
                        'test' => ['CMD', 'stat', '/etc/nginx/nginx.conf'],
                        'interval' => '5s',
                        'timeout' => '5s',
                        'retries' => 3,
                        'start_period' => '1s',
                    ],
                ],
            ],
            'networks' => [
                $network => [
                    'external' => true,
                    'name' => $network,
                    'attachable' => true,
                ],
            ],
        ];

        $dockercompose_base64 = base64_encode(Yaml::dump($docker_compose, 4, 2));
        $nginxconf_base64 = base64_encode($nginxconf);

        return [
            'nginx' => $nginxconf,
            'compose' => $docker_compose,
            'commands' => [
                "mkdir -p $configurationDir",
                "echo '{$nginxconf_base64}' | base64 -d | tee $configurationDir/nginx.conf > /dev/null",
                "echo '{$dockercompose_base64}' | base64 -d | tee $configurationDir/docker-compose.yaml > /dev/null",
                "docker compose --project-directory {$configurationDir} -f {$configurationDir}/docker-compose.yaml pull",
                // Remove the old proxy only after the pull, so a failed pull keeps it running.
                dockerRemoveCommand($proxyContainerName),
                "docker compose --project-directory {$configurationDir} -f {$configurationDir}/docker-compose.yaml up -d",
            ],
        ];
    }
    // [END MULTI-PORT PROXY OVERLAY]

    // [DATABASE CLASSIFICATION OVERLAY] — Resolve ServiceDatabase port from image before wire-compat type
    private function resolveServiceDatabaseInternalPort(ServiceDatabase $database, string $databaseType): int
    {
        $imagePort = $this->resolvePortFromImageString($database->image ?? '');
        if ($imagePort !== null) {
            return $imagePort;
        }

        return match ($databaseType) {
            'standalone-mariadb', 'standalone-mysql' => 3306,
            'standalone-postgresql', 'standalone-supabase/postgres' => 5432,
            'standalone-redis', 'standalone-keydb', 'standalone-dragonfly' => 6379,
            'standalone-clickhouse' => 9000,
            'standalone-mongodb' => 27017,
            default => $this->resolveInternalPort($databaseType, $database),
        };
    }

    private function resolvePortFromImageString(?string $image): ?int
    {
        if (blank($image)) {
            return null;
        }

        $baseImage = str($image)->before(':')->afterLast('/')->lower()->value();

        if (isset(self::DATABASE_PORT_MAP[$baseImage])) {
            return self::DATABASE_PORT_MAP[$baseImage];
        }

        foreach (self::DATABASE_PORT_MAP as $knownImage => $port) {
            if (str($baseImage)->contains($knownImage)) {
                return $port;
            }
        }

        return null;
    }

    // [DATABASE CLASSIFICATION OVERLAY] — Resolve internal port for unknown database types
    private function resolveInternalPort(string $databaseType, $database): int
    {
        // Extract the image-based identifier from databaseType (strip 'standalone-' prefix)
        $imageIdentifier = str($databaseType)->after('standalone-')->value();

        // Try matching by base image name (after last '/')
        $baseImage = str($imageIdentifier)->contains('/')
            ? str($imageIdentifier)->afterLast('/')->value()
            : $imageIdentifier;

        if (isset(self::DATABASE_PORT_MAP[$baseImage])) {
            return self::DATABASE_PORT_MAP[$baseImage];
        }

        // Try matching by full image identifier (for namespaced images like 'supabase/postgres')
        if (isset(self::DATABASE_PORT_MAP[$imageIdentifier])) {
            return self::DATABASE_PORT_MAP[$imageIdentifier];
        }

        // Try partial match against known base names (handles variants like 'timescaledb-ha')
        foreach (self::DATABASE_PORT_MAP as $knownImage => $port) {
            if (str($baseImage)->contains($knownImage) || str($knownImage)->contains($baseImage)) {
                return $port;
            }
        }

        // For ServiceDatabase, try extracting port from the service's compose config
        if ($database instanceof ServiceDatabase) {
            $port = $this->extractPortFromCompose($database);
            if ($port !== null) {
                return $port;
            }
        }

        throw new \Exception(
            "Unable to determine internal port for database type: {$databaseType}. ".
            'Set a custom_type on the service database (e.g., postgresql, mysql, redis) '.
            'to use a known port mapping, or check that the service compose defines ports.'
        );
    }

    // Extract the first exposed port from a ServiceDatabase's compose configuration
    private function extractPortFromCompose(ServiceDatabase $database): ?int
    {
        try {
            $service = $database->service;
            if (! $service || ! $service->docker_compose_raw) {
                return null;
            }

            $compose = Yaml::parse($service->docker_compose_raw);
            $services = data_get($compose, 'services', []);
            $serviceName = $database->name;

            $serviceConfig = data_get($services, $serviceName);
            if (! $serviceConfig) {
                return null;
            }

            // Check 'ports' section for the first mapped port
            $ports = data_get($serviceConfig, 'ports', []);
            foreach ($ports as $port) {
                $portStr = is_string($port) ? $port : (string) $port;
                // Parse port mappings like "7687:7687", "0.0.0.0:7687:7687", or just "7687"
                $parts = explode(':', $portStr);
                $containerPort = (int) end($parts);
                if ($containerPort > 0) {
                    return $containerPort;
                }
            }

            // Check 'expose' section
            $expose = data_get($serviceConfig, 'expose', []);
            foreach ($expose as $port) {
                $p = (int) $port;
                if ($p > 0) {
                    return $p;
                }
            }
        } catch (\Throwable $e) {
            // Silently fall through to the exception in the caller
        }

        return null;
    }
    // [END DATABASE CLASSIFICATION OVERLAY]

    /**
     * Docker publishes the port on [::] too and forwards it to the container's IPv6 address
     * when the network has IPv6 enabled, so nginx must listen there as well.
     */
    private function isNetworkIpv6Enabled(string $network, Server $server): bool
    {
        $safeNetwork = escapeshellarg($network);
        $output = instant_remote_process(["docker network inspect {$safeNetwork} --format '{{.EnableIPv6}}'"], $server, false);

        return trim((string) $output) === 'true';
    }

    private function buildListenConfig(int $port, bool $ipv6Enabled): string
    {
        if (! $ipv6Enabled) {
            return "listen {$port};";
        }

        return "listen {$port};\n        listen [::]:{$port};";
    }

    /**
     * The upstream is a variable so nginx resolves it through Docker's DNS on new connections.
     * A literal host is resolved only once at startup, so a restarted database with a new IP would break the proxy.
     */
    private function buildUpstreamConfig(string $host, int $port): string
    {
        return "set \$upstream {$host}:{$port};\n        proxy_pass \$upstream;";
    }

    private function buildProxyTimeoutConfig(?int $timeout): string
    {
        if ($timeout === null || $timeout < 1) {
            $timeout = 3600;
        }

        return "proxy_timeout {$timeout}s;";
    }
}
