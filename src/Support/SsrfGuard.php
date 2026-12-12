<?php

namespace CorelixIo\Platform\Support;

/**
 * Centralized SSRF guard for server-side requests to user/credential-controlled URLs.
 *
 * Single source of truth reused by:
 *  - PowerDnsDriver (DNS provider api_url)
 *  - RegistryService (Docker registry URLs + Bearer-token auth realms)
 *
 * Rejects non-http(s) schemes, localhost / *.local, and — after DNS resolution — any
 * loopback / link-local / reserved IP (e.g. cloud metadata 169.254.169.254). RFC1918
 * private ranges are rejected by default but may be permitted for legitimate internal
 * targets (e.g. a self-hosted Docker registry) via the $allowPrivate flag.
 *
 * Every A and AAAA record is checked, IPv4-mapped / NAT64 IPv6 forms are unwrapped, and
 * special-use ranges PHP's filter flags miss (CGNAT 100.64.0.0/10 incl. the 100.100.100.200
 * metadata endpoint, benchmarking, TEST-NETs, 6to4/Teredo) are denied.
 *
 * DNS rebinding: isAllowedUrl() alone validates at check time and the HTTP client would
 * resolve again at connect time. Callers that issue the request should use pinnedOptions(),
 * which resolves once (A + AAAA), validates every answer, and returns Guzzle options that
 * pin the connection to those exact IPs via CURLOPT_RESOLVE. The URL (and so Host header,
 * SNI and TLS verification) is left untouched. Redirects are disabled in the same options.
 * Build the client with SsrfGuard::http() so a 30x cannot pivot to an internal host either.
 */
class SsrfGuard
{
    /** @var (callable(string): list<string>)|null test seam replacing real DNS lookups */
    protected static $resolver = null;

    /**
     * Override the resolver (tests). Pass null to restore the system resolver.
     *
     * @param  (callable(string): list<string>)|null  $resolver  host => list of IP strings
     */
    public static function setResolver(?callable $resolver): void
    {
        static::$resolver = $resolver;
    }

    /**
     * Resolve once, validate every answer, and return Guzzle request options that pin the
     * connection to the validated IPs (closes the check-then-connect DNS-rebinding gap).
     *
     * @return array<string, mixed>|null  null when the URL is not allowed; otherwise options
     *                                    to pass to Http::withOptions() / Guzzle.
     */
    public static function pinnedOptions(string $url, bool $allowPrivate = false): ?array
    {
        $options = ['verify' => true, 'allow_redirects' => false];

        $ips = static::validatedIps($url, $allowPrivate);
        if ($ips === null) {
            return null;
        }
        if ($ips === []) {
            // IP-literal host: nothing to resolve, nothing to pin.
            return $options;
        }

        $parts = parse_url(trim($url));
        $host = strtolower((string) $parts['host']);
        $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
        $addresses = array_map(fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips);

        $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $addresses)]];

        return $options;
    }

    /**
     * Special-use ranges denied even when $allowPrivate is true. FILTER_FLAG_NO_RES_RANGE
     * does not cover these.
     */
    protected const DENIED_CIDRS = [
        '0.0.0.0/8',
        '100.64.0.0/10',    // CGNAT / shared address space (Alibaba metadata 100.100.100.200, Tailscale)
        '127.0.0.0/8',
        '169.254.0.0/16',
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // TEST-NET-1
        '192.88.99.0/24',   // 6to4 relay anycast
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // TEST-NET-2
        '203.0.113.0/24',   // TEST-NET-3
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved + broadcast
        '::/128',
        '::1/128',
        '64:ff9b::/96',     // NAT64 (embeds an IPv4 target)
        '64:ff9b:1::/48',
        '100::/64',         // discard-only
        '2001::/32',        // Teredo
        '2001:db8::/32',    // documentation
        '2002::/16',        // 6to4
        'fe80::/10',        // link-local
        'ff00::/8',         // multicast
    ];

    /**
     * Whether a URL is safe to fetch server-side.
     *
     * @param  bool  $allowPrivate  permit RFC1918 / ULA private ranges. Reserved / link-local /
     *                              loopback / CGNAT are ALWAYS blocked regardless of this flag.
     */
    public static function isAllowedUrl(string $url, bool $allowPrivate = false): bool
    {
        return static::validatedIps($url, $allowPrivate) !== null;
    }

    /**
     * Validate a URL and return the IPs it resolved to.
     *
     * @return list<string>|null  null = rejected; [] = allowed IP-literal (no DNS involved)
     */
    protected static function validatedIps(string $url, bool $allowPrivate): ?array
    {
        $url = trim($url);
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local')) {
            return null;
        }

        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP)) {
            return static::isAllowedIp($literal, $allowPrivate) ? [] : null;
        }

        $resolved = static::resolveHost($host);
        if ($resolved === []) {
            // Unresolvable host: fail closed.
            return null;
        }

        // Every address the client might connect to must pass (A and AAAA).
        foreach ($resolved as $ip) {
            if (! static::isAllowedIp($ip, $allowPrivate)) {
                return null;
            }
        }

        return $resolved;
    }

    /**
     * HTTP client for guarded targets: redirects are never followed, so a 30x from an
     * allowed host cannot pivot to an internal one.
     */
    public static function http(): \Illuminate\Http\Client\PendingRequest
    {
        return \Illuminate\Support\Facades\Http::withoutRedirecting();
    }

    /**
     * All A and AAAA addresses for a hostname. Tests swap it via setResolver() or a subclass.
     *
     * @return list<string>
     */
    protected static function resolveHost(string $host): array
    {
        if (static::$resolver !== null) {
            return array_values((static::$resolver)($host));
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            // dns_get_record can be unavailable or empty for /etc/hosts-only names.
            $ips = gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($ips));
    }

    /**
     * An IP is allowed unless it is in a denied special-use range, or private when
     * $allowPrivate is false.
     */
    protected static function isAllowedIp(string $ip, bool $allowPrivate): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $ip = static::unwrapMappedIpv4($ip);

        foreach (static::DENIED_CIDRS as $cidr) {
            if (static::inCidr($ip, $cidr)) {
                return false;
            }
        }

        // Anything else PHP knows to be reserved.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // RFC1918 / fc00::/7 private ranges are gated by the caller.
        if (! $allowPrivate && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
            return false;
        }

        return true;
    }

    /**
     * True when an IP is NOT publicly routable (private OR reserved OR special-use).
     */
    public static function isPrivateOrReservedIp(string $ip): bool
    {
        return ! static::isAllowedIp($ip, false);
    }

    /**
     * ::ffff:a.b.c.d (IPv4-mapped IPv6) is evaluated as its embedded IPv4 address.
     */
    protected static function unwrapMappedIpv4(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($bin, 12));
        }

        return $ip;
    }

    protected static function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        if ($ipBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
