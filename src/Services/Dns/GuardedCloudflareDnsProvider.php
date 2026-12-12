<?php

namespace CorelixIo\Platform\Services\Dns;

use App\Models\DnsProviderZone;
use App\Models\ManagedDnsRecord;
use App\Services\Dns\CloudflareDnsProvider;
use CorelixIo\Platform\Support\HostnameOwnership;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-0004 8c: the choke point of every upstream Cloudflare record write.
 *
 * ConfigureDnsRecordJob (method injection), ResourceDnsRecords (constructor) and the Domains
 * page (`app(CloudflareDnsProvider::class)`) all resolve upstream's provider from the container,
 * so DnsProviderManagementProvider binds this subclass in its place: one guard covers the
 * automatic records, the DNS API create/replace and the UI, with no overlay.
 *
 * The signatures are upstream v4.7.10's, verbatim. overlays.lock pins
 * app/Services/Dns/CloudflareDnsProvider.php, so the parity check fails when upstream changes
 * them; a mismatch would be a fatal error on class load.
 */
class GuardedCloudflareDnsProvider extends CloudflareDnsProvider
{
    public function createRecord(DnsProviderZone $zone, string $hostname, string $content, ?Model $resource = null, array $additionalResources = [], ?bool $proxied = null): ManagedDnsRecord
    {
        HostnameOwnership::assertWritable((int) $zone->integrationToken->team_id, $hostname, HostnameOwnership::UPSTREAM);

        return parent::createRecord($zone, $hostname, $content, $resource, $additionalResources, $proxied);
    }

    public function replaceRecord(
        DnsProviderZone $zone,
        string $recordId,
        string $hostname,
        string $content,
        ?Model $resource = null,
        ?string $expectedCurrent = null,
        array $additionalResources = [],
        bool $proxied = false,
    ): ManagedDnsRecord {
        HostnameOwnership::assertWritable((int) $zone->integrationToken->team_id, $hostname, HostnameOwnership::UPSTREAM);

        return parent::replaceRecord($zone, $recordId, $hostname, $content, $resource, $expectedCurrent, $additionalResources, $proxied);
    }
}
