<?php

namespace CorelixIo\Platform\Support;

use CorelixIo\Platform\Models\ManagedHostname;
use CorelixIo\Platform\Services\DnsResolutionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * One DNS writer per hostname (ADR-0003 Area 4 decision 1, ADR-0004 8c).
 *
 * Coolify 4.6+ writes A/AAAA records for resource domains (`managed_dns_records`, `owned = true`).
 * Corelix DNS Provider Management writes tunnel CNAMEs or A records for hostnames under its
 * managed Domains. Two writers on one hostname fight: a specific upstream A record also shadows
 * a Corelix wildcard CNAME. Each writer asks this class before writing and refuses a hostname
 * the other one owns.
 *
 * - Corelix owns a hostname when the team has a `managed_hostnames` row for it, or one of the
 *   team's active Domains covers it (longest-suffix, the same rule the capture layer uses), so
 *   the guard holds before the first deploy creates the row.
 * - Upstream owns a hostname when the team has an `owned` `managed_dns_records` row for it.
 *
 * Team-scoped on both sides (pitfall #60): another team's domain never blocks a write.
 */
final class HostnameOwnership
{
    public const UPSTREAM = 'upstream';

    public const CORELIX = 'corelix';

    private static ?bool $upstreamTable = null;

    public static function normalize(string $hostname): string
    {
        return rtrim(strtolower(trim($hostname)), '.');
    }

    public static function corelixOwns(int $teamId, string $hostname): bool
    {
        $hostname = self::normalize($hostname);
        if ($hostname === '') {
            return false;
        }

        $tracked = ManagedHostname::query()
            ->where('hostname', $hostname)
            ->whereHas('domain', fn ($query) => $query->where('team_id', $teamId))
            ->exists();

        return $tracked || DnsResolutionService::resolveDomain($hostname, $teamId) !== null;
    }

    public static function upstreamOwns(int $teamId, string $hostname): bool
    {
        $hostname = self::normalize($hostname);
        if ($hostname === '' || ! (self::$upstreamTable ??= Schema::hasTable('managed_dns_records'))) {
            return false;
        }

        return DB::table('managed_dns_records')
            ->where('team_id', $teamId)
            ->where('name', $hostname)
            ->where('owned', true)
            ->exists();
    }

    /** The refusal message for $writer, or null when $writer may write the hostname. */
    public static function refusal(int $teamId, string $hostname, string $writer): ?string
    {
        $hostname = self::normalize($hostname);

        if ($writer === self::UPSTREAM && self::corelixOwns($teamId, $hostname)) {
            return "{$hostname} is managed by Corelix DNS (Settings > DNS). Coolify's Cloudflare DNS records are not created for it; "
                .'remove the domain from Corelix DNS first to manage it here.';
        }

        if ($writer === self::CORELIX && self::upstreamOwns($teamId, $hostname)) {
            return "{$hostname} already has a DNS record created by Coolify's Cloudflare DNS integration. "
                .'Corelix DNS does not manage it; release that record (resource > DNS) to hand the hostname to Corelix DNS.';
        }

        return null;
    }

    /**
     * @throws ValidationException when the other writer owns the hostname. Upstream's DNS API answers it
     *                             with 422 and `errors.hostname`; ConfigureDnsRecordJob reports the message.
     */
    public static function assertWritable(int $teamId, string $hostname, string $writer): void
    {
        $refusal = self::refusal($teamId, $hostname, $writer);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['hostname' => $refusal]);
        }
    }

    public static function flushCache(): void
    {
        self::$upstreamTable = null;
    }
}
