<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Enums\StepType;
use App\Exceptions\StepBlocked;
use App\Models\Connection;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\Site;
use App\Services\Clients\VitoClient;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Sets up the backups of every site of a Vito server: its files and its database, taken daily and kept as daily,
 * weekly, monthly and yearly backups.
 *
 * Vito's API has no endpoints for backups. They come with the plugin "Backup Policies"
 * (https://github.com/wrklst/vito-backup-policies), which has to be installed and enabled in Vito.
 */
class VitoBackups
{
    /** How many backups are kept, unless set otherwise with the Vito connection; no yearly number keeps one of every year. */
    public const array POLICY = ['daily' => 7, 'weekly' => 4, 'monthly' => 12];

    /**
     * @return list<string> What was done, one line per site.
     */
    public function apply(Server $server): array
    {
        if ($server->vito_id === null) {
            throw new StepBlocked("{$server->name} is not on Vito.");
        }

        $client = VitoClient::make();

        if ($client->backups($server) === null) {
            throw new StepBlocked('The plugin "Backup Policies" is not installed in Vito, and Vito itself has no API for backups. Install and enable it under Admin → Plugins (https://github.com/wrklst/vito-backup-policies), then run this again.');
        }

        $storage = $this->storage($client, $server);
        $lines = array_filter([$this->installStorageTool($server, $storage)]);

        foreach ($client->sites($server) as $index => $remote) {
            // The first backup to a storage installs the tool for it on the server. Backups that start beside it
            // try the same at the same moment and can fail, so the first one is given time to finish.
            if ($index === 1) {
                $this->waitForFirstBackups($client, $server);
            }

            $site = Site::query()->where('domain', strtolower((string) $remote['domain']))->first();

            // The database of a site that was created from here is known; otherwise the plugin looks for one that
            // carries the name of the site user.
            $database = $site === null ? null : MigrationStep::query()->where('type', StepType::CreateSite)->where('site_id', $site->id)
                ->where('target_server_id', $server->id)->latest('id')->first()?->metaValue('database');

            $result = $client->backUpSite($server, (int) $remote['id'], array_filter(['storage' => $storage['id'], 'database' => $database, ...self::POLICY]));

            $lines[] = "{$remote['domain']}: ".collect($result['backups'])->map(fn (array $backup) => "{$backup['type']} backup #{$backup['id']} ".($backup['created'] ? 'created and started' : 'was there already')." ({$backup['interval']})")->implode(', ')
                .'. Keeps '.($result['backups'][0]['keeps'] ?? '?').'.'
                .collect($result['notes'] ?? [])->map(fn (string $note) => " ! {$note}")->implode('');
        }

        return [...$lines, "Storage provider: #{$storage['id']} ".($storage['profile'] ?? $storage['provider'] ?? '').'.'];
    }

    /**
     * Take the backups of the server again whose last run failed.
     *
     * @return list<string>
     */
    public function retryFailed(Server $server): array
    {
        $client = VitoClient::make();

        return collect($client->backups($server) ?? [])
            ->filter(fn (array $backup) => ($backup['last_file']['status'] ?? null) === 'failed')
            ->map(function (array $backup) use ($client, $server): string {
                $client->runBackup($server, (int) $backup['id']);

                return "Backup #{$backup['id']} of ".($backup['path'] ?? $backup['database']).' was started again. It had failed'.(filled($backup['last_file']['message'] ?? null) ? ': '.$backup['last_file']['message'] : ' without a reason being recorded').'.';
            })->values()->all();
    }

    /**
     * Vito installs the AWS CLI with the first upload to an S3 storage, in the home directory of its user. Several
     * backups that start on a new server do that at once, unpack over each other and hang on the question whether to
     * overwrite, which holds Vito's queue for an hour. So the tool is installed before any backup is created.
     *
     * @param  array<string, mixed>  $storage
     */
    private function installStorageTool(Server $server, array $storage): ?string
    {
        if (! in_array(strtolower((string) ($storage['provider'] ?? '')), ['s3', 'wasabi'], true)) {
            return null;
        }

        $script = <<<'BASH'
        set -e
        if command -v aws >/dev/null 2>&1; then echo present; exit 0; fi
        D=$(mktemp -d)
        cd "$D"
        curl -fsS "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" -o aws.zip
        unzip -q aws.zip
        sudo ./aws/install --bin-dir /usr/local/bin --install-dir /usr/local/aws-cli --update >/dev/null
        cd / && rm -rf "$D"
        command -v aws >/dev/null 2>&1 && echo installed
        BASH;

        $output = rescue(fn () => Process::timeout(600)->input($script)->run([
            'ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', '-o', 'StrictHostKeyChecking=accept-new',
            '-p', (string) $server->ssh_port, TransferScript::loginUser(Panel::Vito)."@{$server->ip_address}", 'bash -s',
        ])->throw()->output(), '', report: false);

        return match (true) {
            str_contains($output, 'installed') => 'The AWS CLI was installed on the server for the uploads, before the first backup starts.',
            str_contains($output, 'present') => null,
            default => '! The AWS CLI could not be installed on the server beforehand. Backups that start together may fail on a new server; take them again with --retry-failed.',
        };
    }

    private function waitForFirstBackups(VitoClient $client, Server $server): void
    {
        rescue(fn () => retry(30, fn () => collect($client->backups($server) ?? [])->contains(fn (array $backup) => ($backup['last_file']['status'] ?? null) === 'creating')
            ? throw new RuntimeException('The first backups are still being taken.')
            : true, 5000), report: false);
    }

    /**
     * The storage provider backups go to: the one set with the Vito connection, or the only one of the project.
     *
     * @return array<string, mixed>
     */
    private function storage(VitoClient $client, Server $server): array
    {
        $providers = collect($client->storageProviders((int) $server->vito_project_id));
        $wanted = Connection::for(Provider::Vito)->value('backup_storage');

        if (filled($wanted)) {
            return $providers->first(fn (array $provider) => (string) $provider['id'] === (string) $wanted || strcasecmp((string) ($provider['profile'] ?? ''), (string) $wanted) === 0)
                ?? throw new StepBlocked("The storage provider \"{$wanted}\" that is set for backups was not found in the Vito project of {$server->name}.");
        }

        return match ($providers->count()) {
            0 => throw new StepBlocked("The Vito project of {$server->name} has no storage provider. Add one in Vito (Settings → Storage Providers), then run this again."),
            1 => $providers->first(),
            default => throw new StepBlocked('The Vito project has several storage providers. Set the one for backups with the Vito connection ("Storage provider for backups"): '.$providers->map(fn (array $provider) => "#{$provider['id']} ".($provider['profile'] ?? $provider['provider'] ?? ''))->implode(', ').'.'),
        };
    }
}
