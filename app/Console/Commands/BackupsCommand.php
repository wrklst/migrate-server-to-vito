<?php

namespace App\Console\Commands;

use App\Services\Clients\VitoClient;
use App\Services\VitoBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:backups
    {server : A server on Vito, by name or IP address}
    {--apply : Have every site of the server backed up every night, files and databases in one archive}
    {--retry-failed : Take the backups again whose last run failed}
    {--remove-native : Delete the backups Vito takes itself, with their files, for sites the plugin backs up}
    {--native : Also list the backups Vito takes itself, from before the plugin took its own}')]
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
            'removed' => $this->option('remove-native') ? app(VitoBackups::class)->removeNative($server) : null,
            'backups' => VitoClient::make()->siteBackups($server) ?? 'The plugin "Backup Policies" is not installed in Vito or older than 0.2.0.',
            'native' => $this->option('native') ? VitoClient::make()->backups($server) : null,
        ], fn (mixed $value) => $value !== null);
    }
}
