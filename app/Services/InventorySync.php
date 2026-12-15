<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\Clients\ForgeClient;
use App\Services\Clients\HetznerClient;
use App\Services\Clients\SpinupWpClient;
use App\Services\Clients\VitoClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class InventorySync
{
    public function __construct(private SetupAudit $audit = new SetupAudit) {}

    /**
     * Pull the inventory of every connected provider.
     *
     * @return array<string, array{ok: bool, message: string}>
     */
    public function sync(): array
    {
        $results = [];

        // Hetzner comes after every panel, so a server that was read for the first time in this run is matched too.
        foreach ([Provider::SpinupWp, Provider::Forge, Provider::Vito, Provider::Hetzner, ...Dns::providers()] as $provider) {
            $connection = Connection::for($provider);

            if (! $connection->isConfigured()) {
                $results[$provider->value] = ['ok' => false, 'message' => 'Not connected.'];

                continue;
            }

            try {
                $message = match ($provider) {
                    Provider::SpinupWp => $this->syncSpinupWp(),
                    Provider::Forge => $this->syncForge(),
                    Provider::Hetzner => $this->syncHetzner(),
                    Provider::Vito => $this->syncVito(),
                    Provider::Bunny, Provider::Cloudflare => $this->syncDns($provider),
                };

                $connection->update(['status' => 'ok', 'status_message' => $message, 'last_synced_at' => now(), 'last_checked_at' => now()]);
                $results[$provider->value] = ['ok' => true, 'message' => $message];
            } catch (Throwable $exception) {
                report($exception);

                $connection->update(['status' => 'failed', 'status_message' => ApiError::describe($exception), 'last_checked_at' => now()]);
                $results[$provider->value] = ['ok' => false, 'message' => ApiError::describe($exception)];
            }
        }

        return $results;
    }

    public function syncSpinupWp(): string
    {
        $client = SpinupWpClient::make();
        $servers = $client->servers();
        $sites = $client->sites();

        DB::transaction(function () use ($servers, $sites): void {
            $serverIds = [];

            foreach ($servers as $data) {
                if (blank($data['ip_address'] ?? null)) {
                    continue;
                }

                $server = Server::query()->firstOrNew(['ip_address' => $data['ip_address']]);

                $server->fill([
                    'name' => $data['name'],
                    'ssh_port' => $data['ssh_port'] ?? 22,
                    'panel' => Panel::SpinupWp,
                    'spinupwp_id' => $data['id'],
                    'ubuntu_version' => $data['ubuntu_version'] ?? null,
                    'database_server' => $data['database']['server'] ?? null,
                    'has_redis' => true,
                    'size' => $data['size'] ?? null,
                    'region' => $data['region'] ?? null,
                    'disk_total' => $data['disk_space']['total'] ?? null,
                    'disk_used' => $data['disk_space']['used'] ?? null,
                ])->save();

                $serverIds[$data['id']] = $server->id;
                $this->audit->spinupWpServer($server, $data);
            }

            foreach ($sites as $data) {
                $serverId = $serverIds[$data['server_id']] ?? null;

                if ($serverId === null) {
                    continue;
                }

                $site = Site::query()->firstOrNew(['domain' => strtolower($data['domain'])]);

                // A second copy of a known site on another server is a staged or left-over copy of a move.
                if ($site->exists && $site->current_server_id !== $serverId) {
                    continue;
                }

                $site->fill([
                    'additional_domains' => collect($data['additional_domains'] ?? [])->pluck('domain')->map(strtolower(...))->values()->all(),
                    'origin_server_id' => $site->origin_server_id ?? $serverId,
                    'current_server_id' => $serverId,
                    'spinupwp_id' => $data['id'],
                    'site_user' => $data['site_user'] ?? null,
                    'php_version' => $data['php_version'] ?? null,
                    'public_folder' => $data['public_folder'] ?? '/',
                    'is_wordpress' => (bool) ($data['is_wordpress'] ?? false),
                    'https_enabled' => (bool) ($data['https']['enabled'] ?? false),
                    'page_cache_enabled' => (bool) ($data['page_cache']['enabled'] ?? false),
                ])->save();

                $this->audit->spinupWpSite($site, $data);
            }
        });

        return sprintf('%d servers and %d sites read.', count($servers), count($sites));
    }

    public function syncForge(): string
    {
        $client = ForgeClient::make();
        $servers = array_values(array_filter($client->servers(), fn (array $data) => filled($data['ip_address'] ?? null)));
        $siteCount = 0;

        // First, so a site that was last seen on an archived server is found on the live server it runs on now.
        $gone = $this->forgetArchivedForgeServers(array_column($servers, 'ip_address'));

        foreach ($servers as $data) {
            $server = Server::query()->firstOrNew(['ip_address' => $data['ip_address']]);

            $server->fill([
                'name' => $data['name'],
                'ssh_port' => $data['ssh_port'] ?? 22,
                'panel' => Panel::Forge,
                'forge_id' => $data['id'],
                'forge_organization' => $data['organization'],
                'ubuntu_version' => $data['ubuntu_version'] ?? null,
                'database_server' => $data['database_type'] ?? null,
                // Forge does not tell of every Redis; what the server itself told before is not taken back.
                'has_redis' => filled($data['redis_status'] ?? null) || (bool) $server->has_redis,
                'size' => $data['size'] ?? null,
                'region' => $data['region'] ?? null,
            ])->save();

            // Forge lists jobs and background processes per server. Those that run inside the directory of a site
            // belong to that site.
            $serverJobs = $client->optional($data['organization'], (int) $data['id'], 'scheduled-jobs');
            $serverProcesses = $client->optional($data['organization'], (int) $data['id'], 'background-processes');
            $claimedJobIds = [];
            $claimedProcessIds = [];
            // What Forge does not know of: Docker, a mail server, vhosts that pass requests on.
            $host = app(ServerProbe::class)->read($server);

            // A stand-in and the rebuilt server get Redis only when the plan knows of it at the start.
            if (($host['software']['redis'] ?? false) && ! $server->has_redis) {
                $server->forceFill(['has_redis' => true])->save();
            }

            foreach ($client->sites($data['organization'], (int) $data['id']) as $siteData) {
                $site = Site::query()->firstOrNew(['domain' => strtolower($siteData['name'])]);

                if ($site->exists && $site->current_server_id !== $server->id) {
                    continue;
                }

                // Forge reports the domains of a site on their own; "aliases" on the site itself is empty since then.
                $domains = $client->optional($data['organization'], (int) $data['id'], "sites/{$siteData['id']}/domains");
                $siteUser = $siteData['user'] ?? 'forge';
                $root = "/home/{$siteUser}/".strtolower($siteData['name']);

                $site->fill([
                    'additional_domains' => collect($domains ?? [])
                        ->flatMap(fn (array $domain) => [
                            ($domain['type'] ?? null) === 'primary' ? null : ($domain['name'] ?? null),
                            // A main domain that redirects from or to its www name answers under both, if that name
                            // points at this server. Subdomains such as app.example.com get no www name: Forge sets the
                            // redirect up for every site, but nobody uses www.app.example.com.
                            in_array($domain['www_redirect_type'] ?? null, ['from-www', 'to-www'], true) && substr_count((string) ($domain['name'] ?? ''), '.') === 1 && $this->pointsAt('www.'.($domain['name'] ?? ''), $data['ip_address']) ? 'www.'.$domain['name'] : null,
                        ])
                        ->merge(collect($siteData['aliases'] ?? [])->map(fn (mixed $alias) => is_array($alias) ? ($alias['name'] ?? $alias['domain'] ?? null) : $alias))
                        ->filter()->map(strtolower(...))->reject(fn (string $name) => $name === strtolower($siteData['name']))->unique()->values()->all(),
                    'origin_server_id' => $site->origin_server_id ?? $server->id,
                    'current_server_id' => $server->id,
                    'forge_id' => $siteData['id'],
                    'site_user' => $siteUser,
                    'database_name' => $siteData['database'] ?? null,
                    'php_version' => $this->phpVersion($siteData['php_version'] ?? $data['php_version'] ?? null),
                    // Forge reports the full path, with "current" for sites that deploy into release directories.
                    'public_folder' => '/'.ltrim((string) preg_replace('#^'.preg_quote($root, '#').'(/current)?#', '', (string) ($siteData['web_directory'] ?? '/public')), '/'),
                    'is_wordpress' => ($siteData['app_type'] ?? null) === 'WordPress',
                    'https_enabled' => (bool) ($siteData['https'] ?? false),
                ])->save();

                $jobs = $client->optional($data['organization'], (int) $data['id'], "sites/{$siteData['id']}/scheduled-jobs");
                $sitePath = '/home/'.($site->site_user ?: 'forge')."/{$site->domain}";

                if ($jobs !== null) {
                    $known = array_column($jobs, 'id');

                    foreach ($serverJobs ?? [] as $job) {
                        if (! in_array($job['id'], $known) && preg_match('#'.preg_quote($sitePath, '#').'(/|\s|$)#', $job['command']) === 1) {
                            $jobs[] = $job;
                        }
                    }

                    $claimedJobIds = [...$claimedJobIds, ...array_column($jobs, 'id')];
                }

                $processes = array_values(array_filter(
                    $serverProcesses ?? [],
                    fn (array $process) => preg_match('#'.preg_quote($sitePath, '#').'(/|\s|$)#', ($process['directory'] ?? '').' '.$process['command']) === 1,
                ));
                $claimedProcessIds = [...$claimedProcessIds, ...array_column($processes, 'id')];

                $this->audit->forgeSite($site, [...$siteData, 'wildcards' => ($siteData['wildcards'] ?? false) || collect($domains ?? [])->contains(fn (array $domain) => $domain['allow_wildcard_subdomains'] ?? false)], [
                    'processes' => $processes,
                    'redirects' => $client->optional($data['organization'], (int) $data['id'], "sites/{$siteData['id']}/redirect-rules"),
                    'security' => $client->optional($data['organization'], (int) $data['id'], "sites/{$siteData['id']}/security-rules"),
                    'jobs' => $jobs,
                    'host' => $host,
                ]);

                $siteCount++;
            }

            $this->audit->forgeServer($server, $data, [
                'processes' => $serverProcesses === null ? null : array_values(array_filter($serverProcesses, fn (array $process) => ! in_array($process['id'], $claimedProcessIds))),
                'jobs' => $this->serverWideJobs($serverJobs, $claimedJobIds),
                'host' => $host,
            ]);
        }

        return sprintf('%d servers and %d sites read.', count($servers), $siteCount).($gone > 0 ? " {$gone} archived ".Str::plural('server', $gone).' removed from the inventory.' : '');
    }

    /**
     * Drop servers that Forge no longer lists as live, with their sites and recorded setup. A server that was
     * archived by a step of the current plan is no longer on Forge and is not touched here, and neither is one
     * the plan still refers to.
     *
     * @param  list<string>  $liveIpAddresses
     */
    private function forgetArchivedForgeServers(array $liveIpAddresses): int
    {
        $gone = Server::query()->where('panel', Panel::Forge)->where('is_demo', false)->whereNotIn('ip_address', $liveIpAddresses)->get()
            ->reject(fn (Server $server) => MigrationStep::query()->where('source_server_id', $server->id)->orWhere('target_server_id', $server->id)->exists());

        foreach ($gone as $server) {
            $sites = Site::query()->where('current_server_id', $server->id)->pluck('id');

            SetupItem::query()->where('server_id', $server->id)->orWhereIn('site_id', $sites)->delete();
            Site::query()->whereKey($sites)->delete();
            $server->delete();
        }

        return $gone->count();
    }

    /**
     * The scheduled jobs of a Forge server that do not belong to one of its sites.
     *
     * @param  list<array<string, mixed>>|null  $jobs
     * @param  list<int|string>  $siteJobIds
     * @return list<array<string, mixed>>|null
     */
    private function serverWideJobs(?array $jobs, array $siteJobIds): ?array
    {
        if ($jobs === null) {
            return null;
        }

        // Forge's own housekeeping is installed by Forge on every server and not worth carrying over.
        return array_values(array_filter(
            $jobs,
            fn (array $job) => ! in_array($job['id'], $siteJobIds)
                && ! str_contains($job['command'], 'composer self-update')
                && ! str_contains($job['command'], 'apt-get autoremove'),
        ));
    }

    /**
     * Whether a hostname resolves to the given address.
     */
    protected function pointsAt(string $hostname, string $ipAddress): bool
    {
        return in_array($ipAddress, rescue(fn () => gethostbynamel($hostname.'.') ?: [], [], report: false), true);
    }

    /**
     * Forge writes PHP versions as "php84"; everything else here uses "8.4".
     */
    private function phpVersion(mixed $version): ?string
    {
        if (! is_string($version) || $version === '') {
            return null;
        }

        return match (true) {
            preg_match('/^php(\d)(\d+)$/', $version, $matches) === 1 => "{$matches[1]}.{$matches[2]}",
            // The API writes "php84" for a server and "PHP 8.4" for a site.
            preg_match('/^PHP (\d+\.\d+)$/i', $version, $matches) === 1 => $matches[1],
            default => $version,
        };
    }

    public function syncHetzner(): string
    {
        $matched = 0;
        $found = HetznerClient::make()->servers();

        // What was matched earlier only counts while the machine is still in a connected project.
        Server::query()->where('is_demo', false)->whereNotNull('hetzner_id')->whereNotIn('hetzner_id', array_column($found, 'id'))
            ->update(['hetzner_id' => null, 'hetzner_project' => null]);

        foreach ($found as $data) {
            $matched += Server::query()
                ->where('ip_address', $data['public_net']['ipv4']['ip'] ?? null)
                ->update([
                    'hosted_at_hetzner' => true,
                    'hetzner_id' => $data['id'],
                    'hetzner_project' => $data['project']['id'],
                    'ipv6_network' => $data['public_net']['ipv6']['ip'] ?? null,
                    'size' => $data['server_type']['name'] ?? null,
                    'region' => $data['location']['name'] ?? $data['datacenter']['location']['name'] ?? null,
                ]);
        }

        // A machine that is in no connected project can still be at Hetzner, in a project whose token is missing.
        // The name its address resolves to tells: Hetzner's addresses resolve to names under your-server.de.
        foreach (Server::query()->where('is_demo', false)->whereNull('hetzner_id')->get() as $server) {
            $server->update(['hosted_at_hetzner' => preg_match('/\.(your-server\.de|hetzner\.(com|de|cloud))$/i', $this->reverseName($server->ip_address)) === 1]);
        }

        $elsewhere = Server::query()->where('is_demo', false)->whereNull('hetzner_id');
        $otherProject = (clone $elsewhere)->where('hosted_at_hetzner', true)->pluck('name');
        $notHetzner = (clone $elsewhere)->where('hosted_at_hetzner', false)->pluck('name');

        return "{$matched} servers matched by IP address."
            .($otherProject->isNotEmpty() ? " {$otherProject->count()} are at Hetzner in a project that is not connected ({$otherProject->implode(', ')}): add the token of that project in the settings." : '')
            .($notHetzner->isNotEmpty() ? " {$notHetzner->count()} are not at Hetzner ({$notHetzner->implode(', ')})." : '');
    }

    /**
     * The name an IP address resolves to, or the address itself when it has none.
     */
    protected function reverseName(string $ipAddress): string
    {
        // Tests do not ask a name server.
        return app()->runningUnitTests() ? $ipAddress : (string) rescue(fn () => gethostbyaddr($ipAddress), $ipAddress, report: false);
    }

    public function syncVito(): string
    {
        $client = VitoClient::make();
        $servers = $client->servers();
        $siteCount = 0;

        foreach ($servers as $data) {
            $server = Server::query()->firstOrNew(['ip_address' => $data['ip']]);

            // A machine its old panel still manages is not on Vito yet, whatever Vito remembers about its IP.
            if ($server->exists && $server->panel->isSource()) {
                continue;
            }

            $server->fill([
                'name' => $server->name ?? $data['name'],
                'ssh_port' => $data['port'] ?? 22,
                'panel' => Panel::Vito,
                'vito_id' => $data['id'],
                'vito_project_id' => $data['project_id'],
                'vito_status' => $data['status'] ?? null,
            ])->save();

            foreach ($client->sites($server) as $siteData) {
                $site = Site::query()->firstOrNew(['domain' => strtolower($siteData['domain'])]);

                if ($site->exists && $site->current_server_id !== $server->id) {
                    continue;
                }

                $site->fill([
                    'origin_server_id' => $site->origin_server_id ?? $server->id,
                    'current_server_id' => $server->id,
                    'vito_id' => $siteData['id'],
                    'site_user' => $site->site_user ?? $siteData['user'] ?? null,
                    'php_version' => $siteData['php_version'] ?? $site->php_version,
                ])->save();

                $siteCount++;
            }
        }

        return sprintf('%d servers and %d sites read.', count($servers), $siteCount);
    }

    public function syncDns(Provider $provider): string
    {
        $records = array_map(
            fn (array $record) => [...$record, 'provider' => $provider->value],
            Dns::client($provider)->records(),
        );

        DB::transaction(function () use ($provider, $records): void {
            DnsRecord::query()->where('provider', $provider)->delete();

            foreach (array_chunk($records, 200) as $chunk) {
                DnsRecord::query()->insert(array_map(
                    fn (array $record) => [...$record, 'created_at' => now(), 'updated_at' => now()],
                    $chunk,
                ));
            }
        });

        return sprintf('%d records in %d zones read.', count($records), count(array_unique(array_column($records, 'zone_id'))));
    }
}
