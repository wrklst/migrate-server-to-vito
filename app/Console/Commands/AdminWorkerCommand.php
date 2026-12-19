<?php

namespace App\Console\Commands;

use App\Services\VitoAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;

#[Signature('admin:worker {domain} {--add= : A command to keep running; without it the workers of the site are listed} {--name= : Name in Vito} {--processes=1}')]
#[Description('Workers (processes Supervisor keeps running) of a site in Vito, run as the user of the site; with --add one is added')]
class AdminWorkerCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $admin = app(VitoAdmin::class);
        $found = $admin->locate($this->argument('domain'));
        $site = $found['site'];
        $command = trim((string) $this->option('add'));
        $existing = array_values(array_filter(
            $admin->call(fn () => $admin->client()->serverWorkers($found['project_id'], $found['server_id'])),
            fn (array $worker): bool => ($worker['user'] ?? null) === $site['user'] || ($worker['site_id'] ?? null) === $site['id'],
        ));

        if ($command === '') {
            return ['site' => $site['domain'], 'user' => $site['user'], 'workers' => $existing];
        }

        foreach ($existing as $worker) {
            if (trim((string) $worker['command']) === $command) {
                return ['site' => $site['domain'], 'already_there' => $worker];
            }
        }

        $name = $this->option('name') ?: Str::slug(Str::before($site['domain'], '.').' '.Str::afterLast(Str::before($command, ' --'), ' '));
        $worker = $admin->call(fn () => $admin->client()->addWorker($found['project_id'], $found['server_id'], (int) $site['id'], $name, (string) $site['user'], $command, max(1, (int) $this->option('processes'))));

        return ['site' => $site['domain'], 'server' => $found['server'], 'added' => array_intersect_key($worker, array_flip(['id', 'name', 'user', 'command', 'numprocs', 'status']))];
    }
}
