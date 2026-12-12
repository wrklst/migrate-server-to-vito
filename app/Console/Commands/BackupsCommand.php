<?php

namespace App\Console\Commands;

use App\Services\Clients\VitoClient;
use App\Services\VitoBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:backups
    {server : A server on Vito, by name or IP address}
    {--apply : Give every site of the server a daily backup of its files and its database}
    {--retry-failed : Take the backups again whose last run failed}')]
#[Description('The backups of the sites of a Vito server; with --apply they are set up. Needs the plugin "Backup Policies" in Vito.')]
class BackupsCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $server = $this->server($this->argument('server'));

        return array_filter([
            'server' => $server->name,
            'applied' => $this->option('apply') ? app(VitoBackups::class)->apply($server) : null,
            'retried' => $this->option('retry-failed') ? app(VitoBackups::class)->retryFailed($server) : null,
            'backups' => VitoClient::make()->backups($server) ?? 'The plugin "Backup Policies" is not installed in Vito.',
        ], fn (mixed $value) => $value !== null);
    }
}
