<?php

namespace LiveNet\StatusPage\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use LiveNet\StatusPage\Models\StatusPage;

class Hostnames
{
    /**
     * Public hostnames per server: the optional manual subdomain of a status page entry, plus every
     * subdomain created with the Subdomains plugin (read live, so renames are picked up automatically).
     * Only hostnames under the configured base domain are returned.
     *
     * A hostname claimed by more than one server is dropped for all of them and logged, instead of letting
     * whichever server was read last quietly take over another server's status page. The whole table is read
     * even when one server is asked for, so that a clash with another server is still seen.
     *
     * @return array<int, array<int, string>> server id => hostnames
     */
    public static function all(?int $serverId = null): array
    {
        $domain = strtolower(trim((string) config('statuspage.domain', 'livenet.host'), '.'));
        $map = [];

        $manual = StatusPage::query()->whereNotNull('subdomain');
        foreach ($manual->get(['server_id', 'subdomain']) as $entry) {
            $map[(int) $entry->server_id][] = strtolower($entry->subdomain . '.' . $domain);
        }

        if (self::subdomainsPluginAvailable()) {
            $query = DB::table('subdomains')
                ->join('cloudflare_domains', 'cloudflare_domains.id', '=', 'subdomains.domain_id')
                ->where('subdomains.record_type', '!=', 'SRV'); // SRV rows are helper records, not addresses

            foreach ($query->get(['subdomains.server_id', 'subdomains.name', 'cloudflare_domains.name as domain', 'cloudflare_domains.prefix']) as $row) {
                $prefix = trim((string) $row->prefix, '.');
                $host = strtolower($row->name . ($prefix !== '' ? '.' . $prefix : '') . '.' . trim((string) $row->domain, '.'));

                if (str_ends_with($host, '.' . $domain)) {
                    $map[(int) $row->server_id][] = $host;
                }
            }
        }

        $owners = [];
        foreach ($map as $id => $hosts) {
            foreach (array_unique($hosts) as $host) {
                $owners[$host][$id] = true;
            }
        }

        $duplicates = array_keys(array_filter($owners, fn (array $ids): bool => count($ids) > 1));

        if ($duplicates !== []) {
            sort($duplicates);

            // The feed is read every few seconds, so say it once an hour rather than every time.
            if (Cache::add('statuspage.duplicate-hostnames.' . md5(implode(',', $duplicates)), true, 3600)) {
                Log::warning('Status pages: these hostnames belong to more than one server, so none of them is served: ' . implode(', ', $duplicates));
            }
        }

        $map = array_map(fn (array $hosts): array => array_values(array_diff(array_unique($hosts), $duplicates)), $map);
        $map = array_filter($map, fn (array $hosts): bool => $hosts !== []);

        return $serverId !== null ? array_intersect_key($map, [$serverId => true]) : $map;
    }

    /**
     * The Subdomains plugin is optional. Follow it only while it is installed and enabled: its classes
     * are only loaded when enabled, and its tables must exist (a disabled plugin keeps them).
     */
    public static function subdomainsPluginAvailable(): bool
    {
        static $available = null;

        return $available ??= class_exists(\Boy132\Subdomains\Models\Subdomain::class)
            && Schema::hasTable('subdomains')
            && Schema::hasTable('cloudflare_domains');
    }
}
