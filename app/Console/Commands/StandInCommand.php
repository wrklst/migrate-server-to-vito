<?php

namespace App\Console\Commands;

use App\Enums\Panel;
use App\Models\Server;
use App\Services\Clients\HetznerClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('migrator:standin
    {name : The name of the stand-in server}
    {--for= : The server it stands in for: it is created in the same Hetzner project and location, in the same private networks}
    {--type= : The Hetzner server type, such as cx33. It is billed by the hour until it is deleted}
    {--location= : Another location than that of the server, such as fsn1; private networks reach across the locations of their zone}')]
#[Description('Create a temporary Hetzner server that answers for sites while their own server is rebuilt')]
class StandInCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $for = $this->server((string) $this->option('for'));
        $name = (string) $this->argument('name');
        $type = (string) $this->option('type');

        if ($for->hetzner_id === null) {
            throw new InvalidArgumentException("{$for->name} is in no connected Hetzner project.");
        }

        if (preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $name) !== 1 || preg_match('/^[a-z0-9-]+$/', $type) !== 1) {
            throw new InvalidArgumentException('Give a name of lower-case letters, digits and hyphens, and the server type with --type.');
        }

        $known = Server::query()->where('name', $name)->first();

        if ($known !== null && ($known->panel !== Panel::Wiped || $known->hetzner_id === null)) {
            throw new InvalidArgumentException("There is a server named {$name} already.");
        }

        $client = HetznerClient::make();
        $key = collect(['id_ed25519.pub', 'id_rsa.pub'])->map(fn (string $file) => ($_SERVER['HOME'] ?? getenv('HOME'))."/.ssh/{$file}")->first(fn (string $path) => is_file($path))
            ?? throw new InvalidArgumentException('This machine has no public SSH key in ~/.ssh.');

        // Hetzner gives the address at once, and the private one a moment later; asking again only reads.
        $data = $known !== null ? $client->serverById($for, (int) $known->hetzner_id) : $client->createNextTo($for, $name, $type, (string) file_get_contents($key), $this->option('location') ?: null);
        $address = $data['public_net']['ipv4']['ip'] ?? throw new InvalidArgumentException('Hetzner gave the server no IPv4 address.');

        $server = Server::query()->updateOrCreate(['name' => $name], [
            'ip_address' => $address,
            'ipv6_network' => $data['public_net']['ipv6']['ip'] ?? null,
            'ssh_port' => 22,
            'panel' => Panel::Wiped,
            'hetzner_id' => $data['id'],
            'hetzner_project' => $for->hetzner_project,
            'hosted_at_hetzner' => true,
            'ubuntu_version' => preg_match('/(\d+\.\d+)/', (string) ($data['image']['name'] ?? $client->image()), $version) === 1 ? $version[1] : null,
            'database_server' => $for->database_server,
            'has_redis' => $for->has_redis,
            'size' => $data['server_type']['name'] ?? $type,
            'region' => $data['datacenter']['location']['name'] ?? $data['location']['name'] ?? null,
        ]);

        return [
            'server' => $server->name,
            'ip_address' => $server->ip_address,
            'private_addresses' => array_column($data['private_net'] ?? [], 'ip'),
            'type' => $server->size,
            'status' => $data['status'] ?? null,
            'next' => "Create the plan with --parking={$server->name} and --live=<site>. Delete the server at Hetzner and in Vito when the sites are back on their own.",
        ];
    }
}
