<?php

namespace App\Console\Commands;

use App\Services\VitoAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('admin:deploy {domain} {--no-wait : Start it and answer at once}')]
#[Description('Deploy a site in Vito and wait until the deployment finished or failed. Changes the live site.')]
class AdminDeployCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $admin = app(VitoAdmin::class);
        $found = $admin->locate($this->argument('domain'));

        if (empty($found['site']['repository'])) {
            throw new InvalidArgumentException("{$found['site']['domain']} has no repository in Vito, so there is nothing to deploy.");
        }

        $ids = [$found['project_id'], $found['server_id'], (int) $found['site']['id']];
        $deployment = $admin->call(fn () => $admin->client()->deploy(...$ids));

        // A deployment builds the release first: composer, npm and migrations take minutes.
        for ($i = 0; ! $this->option('no-wait') && ($deployment['status'] ?? '') === 'deploying' && $i < 120; $i++) {
            sleep(app()->runningUnitTests() ? 0 : 10);
            $deployment = $admin->call(fn () => $admin->client()->deployment(...[...$ids, (int) $deployment['id']]));
        }

        $status = (string) ($deployment['status'] ?? 'unknown');

        return array_filter([
            'site' => $found['site']['domain'],
            'server' => $found['server'],
            'deployment' => $deployment['id'] ?? null,
            'commit' => substr((string) ($deployment['commit_id'] ?? ''), 0, 7) ?: null,
            'status' => $status,
            'error' => $status === 'failed' ? 'The deployment failed. Its log is on the deployments page of the site in Vito.' : null,
        ], fn (mixed $value) => $value !== null);
    }
}
