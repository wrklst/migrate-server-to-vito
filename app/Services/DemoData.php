<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Models\DnsRecord;
use App\Models\MigrationPlan;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

class DemoData
{
    private const int GB = 1024 ** 3;

    /**
     * Fill the inventory with made-up servers and sites to try the planner without any API keys.
     */
    public function load(): void
    {
        $servers = [
            ['web-fsn-01', '203.0.113.11', 'cx32', 80, 31, ['atelier-nord.example' => '8.3', 'galerie-weiss.example' => '8.3', 'studio-kern.example' => '8.2']],
            ['web-fsn-02', '203.0.113.12', 'cx42', 160, 58, ['kunsthaus-mitte.example' => '8.3', 'edition-blau.example' => '8.3', 'sammlung-ost.example' => '8.1', 'archiv-lumen.example' => '8.3']],
            ['web-nbg-01', '203.0.113.13', 'cx32', 80, 44, ['projektraum-sued.example' => '8.2', 'verlag-linie.example' => '8.3']],
            ['web-nbg-02', '203.0.113.14', 'cx22', 40, 12, ['werkstatt-form.example' => '8.3', 'salon-papier.example' => '8.3']],
        ];

        DB::transaction(function () use ($servers): void {
            foreach ($servers as $index => [$name, $ip, $size, $total, $used, $sites]) {
                $server = Server::query()->create([
                    'name' => $name,
                    'ip_address' => $ip,
                    'ipv6_network' => sprintf('2001:db8:%d::/64', $index + 1),
                    'panel' => Panel::SpinupWp,
                    'spinupwp_id' => 100 + $index,
                    'hetzner_id' => 5000 + $index,
                    'ubuntu_version' => '20.04',
                    'size' => $size,
                    'region' => str_contains($name, 'fsn') ? 'Falkenstein' : 'Nuremberg',
                    'disk_total' => $total * self::GB,
                    'disk_used' => $used * self::GB,
                    'is_demo' => true,
                ]);

                foreach ($sites as $domain => $php) {
                    $site = Site::query()->create([
                        'domain' => $domain,
                        'additional_domains' => ["www.{$domain}"],
                        'origin_server_id' => $server->id,
                        'current_server_id' => $server->id,
                        'spinupwp_id' => crc32($domain) % 100000,
                        'site_user' => str($domain)->before('.')->replace('-', '')->toString(),
                        'php_version' => $php,
                    ]);

                    foreach ($site->hostnames() as $recordId => $hostname) {
                        DnsRecord::query()->create([
                            'provider' => $site->id % 2 ? Provider::Bunny : Provider::Cloudflare,
                            'zone_id' => $site->id,
                            'zone_domain' => $domain,
                            'record_id' => $recordId + 1,
                            'type' => 'A',
                            'name' => $hostname === $domain ? '' : 'www',
                            'fqdn' => $hostname,
                            'value' => $ip,
                            'ttl' => 300,
                        ]);
                    }
                }
            }
        });
    }

    /**
     * Remove the demo inventory together with the plan that was built on it.
     */
    public function clear(): void
    {
        if (! Server::query()->where('is_demo', true)->exists()) {
            return;
        }

        DB::transaction(function (): void {
            MigrationPlan::query()->get()->each->delete();
            DnsRecord::query()->delete();
            Server::query()->get()->each->delete();
        });
    }
}
