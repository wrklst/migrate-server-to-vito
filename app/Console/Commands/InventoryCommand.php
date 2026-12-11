<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:inventory {--server= : Only this server, by name or IP address}')]
#[Description('Servers and the sites on them')]
class InventoryCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $open = SetupItem::query()->blocking()->get();

        $servers = Server::query()
            ->when($this->option('server'), fn ($query, $reference) => $query->whereKey($this->server($reference)->id))
            ->with(['sites' => fn ($query) => $query->orderBy('domain'), 'sites.originServer', 'sites.targetServer'])
            ->orderBy('name')
            ->get();

        return ['servers' => $servers->map(fn (Server $server) => [
            'name' => $server->name,
            'ip' => $server->ip_address,
            'panel' => $server->panel->value,
            'size' => $server->size,
            'ubuntu' => $server->ubuntu_version,
            'database' => $server->database_server,
            'redis' => $server->has_redis,
            'disk_used' => $server->disk_total ? bytes($server->disk_used).' of '.bytes($server->disk_total) : null,
            'in_hetzner' => $server->hetzner_id !== null,
            'vito_project_id' => $server->vito_project_id,
            'open_setup' => $open->whereNull('site_id')->where('server_id', $server->id)->pluck('key')->values()->all(),
            'sites' => $server->sites->map(fn (Site $site) => array_filter([
                'domain' => $site->domain,
                'aliases' => $site->additional_domains ?: null,
                'php' => $site->php_version,
                'wordpress' => $site->is_wordpress,
                'came_from' => $site->origin_server_id !== $server->id ? $site->originServer->name : null,
                'final_home' => $site->targetServer?->name,
                'open_setup' => $open->where('site_id', $site->id)->pluck('key')->values()->all() ?: null,
            ], fn (mixed $value) => $value !== null))->all(),
        ])->all()];
    }
}
