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

/**
 * Sets up the backups of every site of a Vito server: its files and its databases in one archive, taken every night
 * and kept as daily, weekly, monthly and yearly backups.
 *
 * Vito's API has no endpoints for backups, and its own backups fail on sites that change while they are packed. The
 * backups are taken by the plugin "Backup Policies"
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
        $known = $client->siteBackups($server);

        if ($known === null) {
            throw new StepBlocked('The plugin "Backup Policies" is not installed in Vito or older than 0.2.0, and Vito itself has no API for backups. Install or update it under Admin → Plugins (https://github.com/wrklst/vito-backup-policies), then run this again.');
        }

        $storage = $this->storage($client, $server);
        $lines = array_filter([$this->installStorageTool($server, $storage)]);
        $known = collect($known)->keyBy('site');

        foreach ($client->sites($server) as $remote) {
            $site = Site::query()->where('domain', strtolower((string) $remote['domain']))->first();

            // The database of a site that was created from here is known. For the others the plugin reads
            // wp-config.php or takes the database named like the site user.
            $database = $site === null ? null : MigrationStep::query()->where('type', StepType::CreateSite)->where('site_id', $site->id)
                ->where('target_server_id', $server->id)->latest('id')->first()?->metaValue('database');

            $had = $known->get($remote['id'])['plan'] ?? null;

            // The first backup of a site starts at once; the plugin takes them one after the other.
            $result = $client->planSiteBackup($server, (int) $remote['id'], array_filter([
                'storage' => $storage['id'],
                'databases' => $database === null ? null : [$database],
                'excludes' => $site === null ? null : (self::cacheDirectories($site) ?: null),
                'run' => $had === null ? true : null,
                ...self::POLICY,
            ], fn (mixed $value) => $value !== null));

            if ($site !== null && ($left = self::cacheDirectories($site)) !== []) {
                $lines[] = "{$remote['domain']}: the cache of the web server is not part of the backup (".implode(', ', $left).'); it fills again by itself.';
            }

            $lines[] = "{$remote['domain']}: ".($had === null ? 'is backed up every night from now on, the first backup is in line' : 'was backed up already')
                .'. Files and '.($database === null ? 'the database the plugin finds' : "the database {$database}").' in one archive. Keeps '.($result['plan']['keeps'] ?? '?').'.';
        }

        return [...$lines, "Storage provider: #{$storage['id']} ".($storage['profile'] ?? $storage['provider'] ?? '').'. The sites of a server are backed up one after the other, every night from 01:00 (Vito\'s timezone).'];
    }

    /**
     * The caches of the web server that lie in the directory of a site, as paths inside it. They are large, change
     * with every request and can be made again, so they stay out of the nightly backup.
     *
     * @return list<string>
     */
    public static function cacheDirectories(Site $site): array
    {
        $capture = MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', $site->id)->latest('id')->first();
        $old = TransferScript::sitePath(Panel::Forge, $site).'/';
        $prefix = $capture?->metaValue('release') !== null ? ReleaseDeployment::DIRECTORY.'/shared/' : '';

        return collect($capture?->metaValue('probe')['zones'] ?? [])->pluck('cache')
            ->filter(fn (?string $cache) => $cache !== null && str_starts_with($cache, $old))
            ->map(fn (string $cache) => $prefix.trim(substr($cache, strlen($old)), '/'))
            ->unique()->values()->all();
    }

    /**
     * Delete the backups Vito takes itself, with their files in the storage. Only for sites whose backup by the
     * plugin is there: a backup of Vito whose site has none of the new kind yet is kept.
     *
     * @return list<string>
     */
    public function removeNative(Server $server): array
    {
        $client = VitoClient::make();
        $covered = collect($client->siteBackups($server) ?? [])->filter(fn (array $site) => ($site['last_good'] ?? null) !== null);
        $sites = collect($client->sites($server))->keyBy('id');
        $lines = [];

        foreach ($client->backups($server) ?? [] as $backup) {
            $what = $backup['path'] ?? $backup['database'];
            // A backup of files belongs to the site whose directory it packs; one of a database to the site the
            // plugin noted with it, or the site whose new backup holds that database.
            $site = $covered->first(fn (array $site) => ($backup['site'] ?? null) === $site['site']
                || ($backup['path'] !== null && rtrim((string) $backup['path'], '/') === rtrim((string) preg_replace('#/current$#', '', (string) ($sites->get($site['site'])['path'] ?? '')), '/'))
                || ($backup['database'] !== null && collect($site['last_good']['databases'] ?? [])->contains('name', $backup['database'])));

            if ($site === null) {
                $lines[] = "! Backup #{$backup['id']} of {$what} was kept: no site with a backup of the new kind holds it.";

                continue;
            }

            $result = $client->deleteBackup($server, (int) $backup['id']);
            $lines[] = ($result['deleted'] ?? false)
                ? "Backup #{$backup['id']} of {$what} is being deleted with its ".($result['files'] ?? '?')." files; {$site['domain']} is backed up by the plugin."
                : "! Backup #{$backup['id']} of {$what} was not deleted: ".($result['message'] ?? 'no reason given').'.';
        }

        return $lines === [] ? ['Vito has no backups of its own on this server.'] : $lines;
    }

    /**
     * Take the backups of the server again whose last run failed.
     *
     * @return list<string>
     */
    public function retryFailed(Server $server): array
    {
        $client = VitoClient::make();

        return collect($client->siteBackups($server) ?? [])
            ->filter(fn (array $site) => ($site['last']['status'] ?? null) === 'failed')
            ->map(function (array $site) use ($client, $server): string {
                $client->runSiteBackup($server, (int) $site['site']);

                return "The backup of {$site['domain']} was started again. It had failed".(filled($site['last']['message'] ?? null) ? ': '.$site['last']['message'] : ' without a reason being recorded').'.';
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

        // Its installer runs as root, so the archive is only unpacked when Amazon signed it.
        $verified = AwsCli::fetchVerified();
        $script = <<<BASH
        set -e
        if command -v aws >/dev/null 2>&1; then echo present; exit 0; fi
        D=\$(mktemp -d)
        cd "\$D"
        if {$verified}; then
            unzip -q aws.zip
            sudo ./aws/install --bin-dir /usr/local/bin --install-dir /usr/local/aws-cli --update >/dev/null
        else
            echo unsigned
        fi
        cd / && rm -rf "\$D"
        command -v aws >/dev/null 2>&1 && echo installed
        BASH;

        $output = rescue(fn () => Process::timeout(600)->input($script)->run([
            'ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', '-o', 'StrictHostKeyChecking=accept-new',
            '-p', (string) $server->ssh_port, TransferScript::loginUser(Panel::Vito)."@{$server->ip_address}", 'bash -s',
        ])->throw()->output(), '', report: false);

        return match (true) {
            str_contains($output, 'installed') => 'The AWS CLI was installed on the server for the uploads, before the first backup starts.',
            str_contains($output, 'present') => null,
            str_contains($output, 'unsigned') => '! The AWS CLI was not installed: its download could not be fetched or does not carry the signature of the AWS CLI team. No backup can be uploaded until it is there.',
            default => '! The AWS CLI could not be installed on the server beforehand. Backups that start together may fail on a new server; take them again with --retry-failed.',
        };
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
