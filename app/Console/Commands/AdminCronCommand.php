<?php

namespace App\Console\Commands;

use App\Services\VitoAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('admin:cron {domain} {--add= : A command to run; without it the cron jobs of the site are listed} {--every= : When it runs, as a cron expression; every minute when left out}')]
#[Description('Cron jobs of a site in Vito, run as the user of the site; with --add one is added')]
class AdminCronCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $admin = app(VitoAdmin::class);
        $found = $admin->locate($this->argument('domain'));
        $user = (string) $found['site']['user'];
        $command = trim((string) $this->option('add'));
        $existing = fn () => array_values(array_filter(
            $admin->call(fn () => $admin->client()->serverCronJobs($found['project_id'], $found['server_id'])),
            fn (array $job): bool => ($job['user'] ?? null) === $user,
        ));

        if ($command === '') {
            return ['site' => $found['site']['domain'], 'user' => $user, 'cron_jobs' => $existing()];
        }

        $every = trim((string) ($this->option('every') ?: '* * * * *'));

        if (count(preg_split('/\s+/', $every)) !== 5) {
            throw new InvalidArgumentException("\"{$every}\" is not a cron expression of five fields.");
        }

        foreach ($existing() as $job) {
            if (trim((string) $job['command']) === $command) {
                return ['site' => $found['site']['domain'], 'user' => $user, 'already_there' => $job];
            }
        }

        $job = $admin->call(fn () => $admin->client()->addCronJob($found['project_id'], $found['server_id'], $user, $command, $every));

        return ['site' => $found['site']['domain'], 'server' => $found['server'], 'added' => array_intersect_key($job, array_flip(['id', 'user', 'frequency', 'command', 'status']))];
    }
}
