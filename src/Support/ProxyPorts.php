<?php

namespace CorelixIo\Platform\Support;

use InvalidArgumentException;

/**
 * Validation for the multi-port ServiceDatabase proxy map (`service_databases.proxy_ports`).
 *
 * Its keys and `public_port` values are rendered into the TCP proxy's nginx `stream` config, and the
 * map is edited through a public (client-writable) Livewire property, so every value is untrusted.
 * Only integers in 1-65535 may ever reach the config (COR-124).
 */
final class ProxyPorts
{
    /**
     * Validate a client-submitted map against the ports declared by the `coolify.proxyPorts` label
     * (parsed server-side). Keys must be declared ports, `public_port` an integer in 1-65535 or empty,
     * and `enabled` a boolean. Labels always come from the declaration, never from the client.
     * Declared ports missing from the submission are filled with disabled defaults.
     *
     * @param  array<string|int, array{label?: string}>  $available  Output of ServiceDatabase::parseProxyPortsLabel().
     * @return array<string, array{public_port: int|null, label: string, enabled: bool}>
     *
     * @throws InvalidArgumentException
     */
    public static function normalize(mixed $submitted, array $available): array
    {
        if (! is_array($submitted)) {
            throw new InvalidArgumentException('Invalid proxy port configuration.');
        }

        $normalized = [];
        foreach ($submitted as $internalPort => $config) {
            $key = (string) $internalPort;
            if (! array_key_exists($key, $available) || self::port($internalPort) === null) {
                throw new InvalidArgumentException('Unknown proxy port. Only ports declared in the coolify.proxyPorts label can be mapped.');
            }
            if (! is_array($config)) {
                throw new InvalidArgumentException("Invalid configuration for port {$key}.");
            }

            $rawPublic = $config['public_port'] ?? null;
            $publicPort = null;
            if ($rawPublic !== null && $rawPublic !== '') {
                $publicPort = self::port($rawPublic);
                if ($publicPort === null) {
                    throw new InvalidArgumentException("Public port for {$key} must be a number between 1 and 65535.");
                }
            }

            $enabled = filter_var($config['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) {
                throw new InvalidArgumentException("Invalid enabled flag for port {$key}.");
            }

            $normalized[$key] = [
                'public_port' => $publicPort,
                'label' => self::label($available[$key], $key),
                'enabled' => $enabled,
            ];
        }

        foreach ($available as $port => $info) {
            $normalized[(string) $port] ??= [
                'public_port' => null,
                'label' => self::label($info, (string) $port),
                'enabled' => false,
            ];
        }

        return $normalized;
    }

    /**
     * Enabled, well-formed entries of a stored map as `[internalPort => publicPort]` integers.
     * Malformed rows, including ones stored before validation existed, are dropped.
     *
     * @return array<int, int>
     */
    public static function enabledEntries(mixed $stored): array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (! is_array($stored)) {
            return [];
        }

        $entries = [];
        foreach ($stored as $internalPort => $config) {
            if (! is_array($config) || filter_var($config['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                continue;
            }
            $internal = self::port($internalPort);
            $public = self::port($config['public_port'] ?? null);
            if ($internal !== null && $public !== null) {
                $entries[$internal] = $public;
            }
        }

        return $entries;
    }

    /**
     * A TCP port from an int or an all-digit string; anything else (including "7687; evil") is null.
     */
    public static function port(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^[0-9]{1,5}$/', $value) === 1) {
            $value = (int) $value;
        }
        if (! is_int($value)) {
            return null;
        }

        return $value >= 1 && $value <= 65535 ? $value : null;
    }

    private static function label(mixed $info, string $port): string
    {
        $label = is_array($info) ? ($info['label'] ?? null) : null;

        return is_string($label) && $label !== '' ? $label : "port-{$port}";
    }
}
