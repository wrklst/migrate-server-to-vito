<?php

namespace App\Console\Commands;

use App\Services\VitoAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('admin:sites {domain? : One site, with its cron jobs and workers} {--server= : Only the sites of this server}')]
#[Description('Servers and sites as Vito knows them now; with a domain: that site with its user, path, repository, cron jobs and workers')]
class AdminSitesCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $admin = app(VitoAdmin::class);

        if ($domain = $this->argument('domain')) {
            $found = $admin->locate($domain);
            $site = $found['site'];
            $mine = fn (array $job): bool => ($job['user'] ?? null) === $site['user'] || ($job['site_id'] ?? null) === $site['id'];

            return [
                'project' => $found['project'], 'server' => $found['server'], 'ip' => $found['ip'],
                'site' => array_intersect_key($site, array_flip(['id', 'domain', 'type', 'user', 'path', 'web_directory', 'php_version', 'repository', 'branch', 'auto_deploy', 'status', 'url', 'vhost_generation_enabled'])),
                'cron_jobs' => array_values(array_map(fn (array $j) => array_intersect_key($j, array_flip(['id', 'user', 'frequency', 'command', 'status'])), array_filter($admin->call(fn () => $admin->client()->serverCronJobs($found['project_id'], $found['server_id'])), $mine))),
                'workers' => array_values(array_map(fn (array $w) => array_intersect_key($w, array_flip(['id', 'name', 'user', 'command', 'numprocs', 'status'])), array_filter($admin->call(fn () => $admin->client()->serverWorkers($found['project_id'], $found['server_id'])), $mine))),
                'ssh' => $found['ip'] ? "ssh vito@{$found['ip']} (sudo works; run site commands as: sudo -u {$site['user']})" : null,
            ];
        }

        $overview = $admin->overview();
        $only = $this->option('server');

        return array_filter([
            'error' => $overview['error'],
            'projects' => array_map(fn (array $project) => [
                'name' => $project['name'],
                'servers' => array_values(array_filter($project['servers'], fn (array $server) => $only === null || $server['name'] === $only)),
            ], $overview['projects']),
        ], fn (mixed $value) => $value !== null);
    }
}
