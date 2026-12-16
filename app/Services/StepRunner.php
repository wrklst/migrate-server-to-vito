<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Exceptions\StepBlocked;
use App\Exceptions\StepNotReady;
use App\Models\DnsRecord;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\Clients\DnsClient;
use App\Services\Clients\ForgeClient;
use App\Services\Clients\HetznerClient;
use App\Services\Clients\SpinupWpClient;
use App\Services\Clients\VitoClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class StepRunner
{
    /**
     * Run an automatic step against the provider APIs and record the outcome on the step.
     */
    /**
     * @param  array<string, mixed>  $input  What was entered with the step, such as the services to install.
     */
    public function run(MigrationStep $step, array $input = []): MigrationStep
    {
        if ($step->type === StepType::AddToVito && filled($input['services'] ?? null)) {
            $step->mergeMeta(['services' => (string) $input['services']]);
            $step->save();
        }

        try {
            $this->guard($step);

            // A site of some gigabytes travels for an hour. The plan says so meanwhile, instead of showing the last result.
            if ($step->type === StepType::BackupSite) {
                $step->fill(['status' => StepStatus::Waiting, 'output' => 'Saving the site to this machine. Large sites take an hour or more; the result appears here when it is done.'])->save();
            }

            if ($step->type === StepType::ReplicateDatabase && $step->status !== StepStatus::Waiting) {
                $step->fill(['status' => StepStatus::Waiting, 'output' => 'Copying the databases from server to server while they are in use. The result appears here when the copy is made.'])->save();
            }

            if (in_array($step->type, [StepType::CopyLive, StepType::SyncBack], true)) {
                $step->fill(['status' => StepStatus::Waiting, 'output' => 'Copying from server to server while the site runs. Some gigabytes take a few minutes; the result appears here when it is done.'])->save();
            }

            $output = match ($step->type) {
                StepType::CreateSite => $this->createSite($step),
                StepType::VerifyMove => $this->verifyMove($step),
                StepType::AuthorizeKey => $this->prepareServer($step),
                StepType::SwitchDns => $this->switchDns($step),
                StepType::ConfigureSite => $this->configureSite($step),
                StepType::EnableSsl => $this->enableSsl($step),
                StepType::RemoveOldSite => $this->removeOldSite($step),
                StepType::VerifyEmpty => $this->verifyEmpty($step),
                StepType::Snapshot => $this->snapshot($step),
                StepType::RemoveFromPanel => $this->removeFromPanel($step),
                StepType::RebuildServer => $this->rebuildServer($step),
                StepType::AddToVito => $this->addToVito($step),
                StepType::WaitVitoReady => $this->waitVitoReady($step),
                StepType::CaptureSetup => $this->captureSetup($step),
                StepType::BackupSite => $this->backupSite($step),
                StepType::TakeOffline => $this->takeOffline($step),
                StepType::FinalBackup => $this->finalBackup($step),
                StepType::RestoreSite => $this->restoreSite($step),
                StepType::SetupBackups => implode("\n", app(VitoBackups::class)->apply($step->targetServer)),
                StepType::CreateVolume => $this->createVolume($step),
                StepType::DumpDatabases => $this->dumpDatabases($step),
                StepType::CopyToVolume => $this->copyToVolume($step),
                StepType::MountVolume => $this->mountVolume($step),
                StepType::RemoveVolume => $this->removeVolume($step),
                StepType::CopyLive => $this->copyLive($step),
                StepType::SyncBack => $this->syncBack($step),
                StepType::ReplicateDatabase => $this->replicateDatabase($step),
                StepType::SwitchDatabase => $this->switchDatabase($step),
                StepType::HandOverState => $this->handOverState($step),
                default => throw new StepBlocked('This step is done by hand. Mark it as done once you finished it.'),
            };

            $this->finish($step, $output);
        } catch (StepNotReady $exception) {
            $step->fill(['status' => StepStatus::Waiting, 'output' => $exception->getMessage()])->save();
        } catch (StepBlocked $exception) {
            $step->fill(['output' => $exception->getMessage()])->save();
        } catch (Throwable $exception) {
            report($exception);

            $step->fill(['status' => StepStatus::Failed, 'output' => ApiError::describe($exception)])->save();
        }

        return $step;
    }

    /**
     * Mark a step as done, either after doing it by hand or to override an automatic step.
     */
    public function complete(MigrationStep $step): MigrationStep
    {
        try {
            $this->guard($step, callsApi: false);

            if ($step->type === StepType::SwitchDns && $this->standInLeg($step) !== 'out') {
                $this->arrive($step);
            }

            $output = match (true) {
                $step->type === StepType::BackupConfig => ConfigBackup::verify($step->targetServer),
                $step->type->isManual() => null,
                default => 'Marked as done by hand.',
            };

            $this->finish($step, $output);
        } catch (StepBlocked $exception) {
            $step->fill(['output' => $exception->getMessage()])->save();
        }

        return $step;
    }

    private function finish(MigrationStep $step, ?string $output): void
    {
        $step->fill(['status' => StepStatus::Done, 'output' => $output, 'completed_at' => now()])->save();
    }

    private function guard(MigrationStep $step, bool $callsApi = true): void
    {
        if ($callsApi && Server::query()->where('is_demo', true)->exists()) {
            throw new StepBlocked('Demo data is loaded, so nothing is sent to the provider APIs. Remove the demo data and sync your real inventory first.');
        }

        if ($step->status->isFinished()) {
            throw new StepBlocked('This step is already finished.');
        }

        if ($blocking = $step->blockedBy()) {
            throw new StepBlocked("Finish \"{$blocking->type->label()}\" first.");
        }

        $this->guardSetup($step);
    }

    /**
     * A site is not moved, and a server not wiped, while part of its setup would silently be lost.
     */
    private function guardSetup(MigrationStep $step, bool $recorded = false): void
    {
        // Where a server is rebuilt in place, its sites are gone once it is wiped. Whatever is not carried over has
        // to be settled before the sites go offline, not when they are created again.
        $inPlace = $step->plan->strategy->restoresFromBackup();
        $everythingOnServer = fn () => SetupItem::query()->blocking()->where(fn ($query) => $query
            ->where(fn ($query) => $query->whereNull('site_id')->where('server_id', $step->target_server_id))
            ->orWhereIn('site_id', Site::query()->where('current_server_id', $step->target_server_id)->select('id')))->get();

        $open = match (true) {
            $inPlace && in_array($step->type, [StepType::TakeOffline, StepType::RemoveFromPanel, StepType::RebuildServer], true) => $everythingOnServer(),
            default => null,
        };

        $open ??= match ($step->type) {
            // Recording a site can settle what was open, such as which database it uses, so it is judged afterwards.
            StepType::CaptureSetup => $recorded ? SetupItem::query()->blocking()->where('site_id', $step->site_id)->get() : collect(),
            StepType::CreateSite => SetupItem::query()->blocking()->where('site_id', $step->site_id)->get(),
            StepType::RemoveFromPanel, StepType::RebuildServer => SetupItem::query()->blocking()->whereNull('site_id')->where('server_id', $step->target_server_id)->get(),
            default => collect(),
        };

        if ($open->isNotEmpty()) {
            $labels = $open->map(fn (SetupItem $item) => ($step->site_id === null && $item->site ? "{$item->site->domain}: " : '').(SetupAudit::CATALOG[$item->key]['label'] ?? $item->key))->unique()->implode(', ');
            $subject = $step->site?->domain ?? $step->targetServer->name;

            throw new StepBlocked("Stopped: {$subject} uses setup the migration does not carry over yet: {$labels}. Open the Setup page to see the details and decide how to go on.");
        }
    }

    private function createSite(MigrationStep $step): string
    {
        $site = $step->site;
        $target = $step->targetServer;
        $user = $site->systemUser();
        $password = Str::password(24, symbols: false);

        if ($step->target_panel === Panel::Forge) {
            throw new StepBlocked("Sites cannot be created on a Forge server from here. Create {$site->domain} on {$target->name} in Forge with the user {$user}, then mark this step as done.");
        }

        if ($step->target_panel === Panel::SpinupWp) {
            $created = SpinupWpClient::make()->createSite([
                'server_id' => $target->spinupwp_id,
                'domain' => $site->domain,
                'site_user' => $user,
                'installation_method' => 'blank',
                'php_version' => $site->php_version,
                'public_folder' => $site->public_folder,
                'page_cache' => ['enabled' => $site->page_cache_enabled ? 'true' : 'false'],
                'database' => ['name' => $user, 'username' => $user, 'password' => $password],
            ]);

            $remoteId = $created['data']['id'];
            $step->mergeMeta(['remote_id' => $remoteId, 'user' => $user, 'database' => $user, 'database_password' => $password, 'event_id' => $created['event_id']]);
            $step->save();

            foreach ($site->additional_domains ?? [] as $domain) {
                SpinupWpClient::make()->addDomain($remoteId, $domain, $site->domain);
            }

            return "Site #{$remoteId} is being created on {$target->name} (SpinupWP event #{$created['event_id']}). Wait until SpinupWP shows it as deployed before copying data.";
        }

        if ($target->vito_id === null) {
            throw new StepBlocked("{$target->name} is not on Vito yet. Finish recycling it first.");
        }

        $client = VitoClient::make();
        $lines = [];

        // A site that comes back from a backup and is not WordPress keeps its database name, user and password, so
        // its own configuration still fits. Where it has no database, none is created.
        $inPlace = $step->plan->strategy->restoresFromBackup();
        $recorded = $inPlace ? $this->captureOf($step)?->metaValue('database') : null;
        $wanted = match (true) {
            $recorded !== null => ['name' => $recorded['name'], 'user' => $recorded['user'], 'password' => $recorded['password']],
            $inPlace && ! $site->is_wordpress => null,
            default => ['name' => $user, 'user' => $user, 'password' => $password],
        };

        if ($step->metaValue('database') === null && $wanted !== null) {
            $client->createDatabase($target, $wanted['name'], $wanted['user'], $wanted['password']);
            $step->mergeMeta(['user' => $user, 'database' => $wanted['name'], 'database_user' => $wanted['user'], 'database_password' => $wanted['password']]);
            $step->save();
        }

        $lines[] = $step->metaValue('database') ? "Database {$step->metaValue('database')} with the user {$step->metaValue('database_user')} was created on {$target->name}." : 'The site has no database on its server, so none was created.';

        $payload = [
            'type' => 'php-blank',
            'domain' => $site->domain,
            'aliases' => $site->additional_domains ?? [],
            'user' => $user,
            'php_version' => VitoServices::phpVersion(),
            'web_directory' => trim($site->public_folder, '/'),
        ];

        // A site that was deployed from a repository is created from that repository again, so Vito can deploy it.
        $git = SetupItem::query()->where('site_id', $site->id)->where('key', 'git')->value('data');
        $repository = preg_match('#[:/]([^/:]+)/([^/]+?)(?:\.git)?$#', (string) ($git['repo'] ?? ''), $found) === 1 ? "{$found[1]}/{$found[2]}" : null;
        $sourceControl = null;

        if ($repository !== null && $step->plan->vito_project_id !== null) {
            $sourceControl = collect($client->sourceControls($step->plan->vito_project_id))->first(fn (array $candidate) => strcasecmp((string) ($candidate['name'] ?? ''), $found[1]) === 0);
        }

        if ($sourceControl !== null) {
            $payload = [...$payload, 'type' => ($git['laravel'] ?? false) ? 'laravel' : 'php', 'source_control' => $sourceControl['id'], 'repository' => $repository, 'branch' => $git['branch'] ?? 'main', 'composer' => false];

            // Vito installs Composer for the user of every such site, and Node.js only when asked.
            if (ReleaseDeployment::needsNode((string) ($git['deploy_script'] ?? ''))) {
                $payload['package_manager'] = 'node';
            }
        }

        $release = $inPlace ? $this->captureOf($step)?->metaValue('release') : null;

        $created = $client->createSite($target, array_filter($payload, fn (mixed $value) => $value !== null));

        $step->mergeMeta(['user' => $user, 'remote_id' => $created['id'], 'path' => $created['path'] ?? null, 'git' => $sourceControl !== null]);
        $step->save();

        $lines[] = "Site #{$created['id']} was created on {$target->name}. Vito is installing it now.";

        if ($sourceControl !== null) {
            $forgeRelease = $release !== null && ($git['forge'] ?? false) ? ForgeScripts::release($site, (string) ($git['deploy_script'] ?? '')) : null;

            $translated = match (true) {
                $forgeRelease !== null => ['script' => ReleaseDeployment::script($forgeRelease['build'], $release['shared'], $forgeRelease['after'], $release['sources'] ?? []), 'notes' => $forgeRelease['notes']],
                (bool) ($git['forge'] ?? false) => ForgeScripts::deployment($site, (string) ($git['deploy_script'] ?? '')),
                $release !== null => ['script' => ReleaseDeployment::script((string) ($git['deploy_script'] ?? ''), $release['shared']), 'notes' => []],
                default => ['script' => trim("cd \$SITE_PATH\ngit pull origin \$BRANCH\n".trim((string) ($git['deploy_script'] ?? ''))), 'notes' => []],
            };

            $client->updateDeploymentScript($target, $created['id'], $translated['script']);

            $lines[] = "It is connected to {$repository} ({$payload['branch']}) through the source control \"{$sourceControl['name']}\", with the deploy script of ".$step->source_panel->label().'.';
            $lines = [...$lines, ...array_map(fn (string $note) => "! {$note}", $translated['notes'])];

            if ($release !== null) {
                $lines[] = 'Deployments build a new release in '.ReleaseDeployment::DIRECTORY.'/releases and switch to it when it is complete; the last '.ReleaseDeployment::KEEP.' stay. Shared between them: '.($release['shared'] === [] ? 'nothing' : implode(', ', $release['shared'])).'.';
            }

            if ($git['push_enabled'] ?? false) {
                // Vito has the switch only on the page of the site; the plugin "Backup Policies" adds an endpoint for it.
                $lines[] = rescue(fn () => $client->enableAutoDeployment($target, (int) $created['id']), false, report: false)
                    ? 'Auto deployment is on: every push to the branch deploys the site, as push-to-deploy did before.'
                    : '! Push-to-deploy was on before. Switch on auto deployment for the site in Vito; that could not be done from here.';
            }
        } elseif ($repository !== null) {
            $lines[] = "! {$repository} could not be connected: the Vito project has no source control named \"{$found[1]}\". The site is created without Git; connect it in Vito afterwards.";
        }

        return implode("\n", $lines);
    }

    /**
     * Carry over what SpinupWP gave the site and Vito does not have, see VitoSiteSetup.
     */
    private function configureSite(MigrationStep $step): string
    {
        $created = $step->sibling(StepType::CreateSite);
        $remoteId = $created?->metaValue('remote_id') ?? throw new StepBlocked('The site was not created in Vito from here, so its vhost cannot be taken over.');

        VitoClient::make()->disableVhostGeneration($step->targetServer, $remoteId);
        $inPlace = $step->plan->strategy->restoresFromBackup();
        $probe = $inPlace
            ? ($this->captureOf($step)?->metaValue('probe') ?? throw new StepBlocked("The settings {$step->site->domain} ran with were not recorded before its server was rebuilt."))
            : null;

        $lines = app(VitoSiteSetup::class)->configure($step->site, $step->sourceServer, $step->targetServer, $this->servedFrom($step, $created), $probe, $inPlace, $this->neighbours($step));

        $step->mergeMeta(['configured' => true]);

        // A stand-in is looked at before DNS points at it, and that needs its background processes. Their queues
        // are on the server they run on, so nothing is worked on twice. What is scheduled starts with the last step.
        if ($this->standInLeg($step) === 'out') {
            $step->save();
            $lines[] = trim($this->startScheduledWork($step, $created, (string) $this->servedFrom($step, $created), workersOnly: true));
        }

        return implode("\n", array_filter($lines));
    }

    /**
     * Check a site that was moved with "Move Site" in SpinupWP: it has to be deployed on the target server,
     * answer there over HTTPS, and have the settings of the original.
     */
    private function verifyMove(MigrationStep $step): string
    {
        $site = $step->site;
        $target = $step->targetServer;
        $copies = collect(SpinupWpClient::make()->sites())->where('domain', $site->domain);
        $moved = $copies->firstWhere('server_id', $target->spinupwp_id);

        if ($moved === null) {
            throw new StepBlocked("SpinupWP has no site {$site->domain} on {$target->name} yet. Start \"Move Site\" there first.");
        }

        if ($moved['status'] !== 'deployed') {
            throw new StepNotReady("SpinupWP is still moving the site (status: {$moved['status']}). Check again in a minute.");
        }

        $response = Http::withOptions(['curl' => [CURLOPT_RESOLVE => ["{$site->domain}:443:{$target->ip_address}"]]])
            ->timeout(30)->get("https://{$site->domain}/");

        if ($response->serverError()) {
            throw new RuntimeException("{$site->domain} answers with HTTP {$response->status()} on {$target->name}.");
        }

        $lines = ["Deployed on {$target->name} as site #{$moved['id']}; answers there with HTTP {$response->status()} and a valid certificate."];

        if ($original = $copies->firstWhere('id', $site->spinupwp_id)) {
            $compare = fn (array $data) => [
                'PHP version' => $data['php_version'] ?? null,
                'page cache' => ($data['page_cache']['enabled'] ?? false) ? ($data['page_cache']['duration'] ?? '').($data['page_cache']['duration_unit'] ?? '') : 'off',
                'Nginx rules' => json_encode($data['nginx'] ?? null),
                'cron' => json_encode($data['cron'] ?? null),
                'backup storage' => $data['backups']['storage_provider']['bucket'] ?? null,
                'backup schedule' => filled($data['backups']['next_run_time'] ?? null) ? 'active' : 'not scheduled',
                'basic auth' => json_encode($data['basic_auth']['enabled'] ?? false),
            ];

            foreach (array_diff_assoc($compare($original), $compare($moved)) as $setting => $value) {
                $lines[] = "! {$setting} differs: was {$value}, is {$compare($moved)[$setting]}. Correct it in SpinupWP.";
            }
        }

        $step->mergeMeta(['remote_id' => $moved['id']]);

        return implode("\n", [...$lines, 'Server-wide PHP, MySQL and Redis settings are not moved by SpinupWP; compare them with the configuration backup.']);
    }

    /**
     * Give Vito and this machine root access to a freshly rebuilt server and restore its timezone and name.
     *
     * A rebuilt Hetzner server only accepts the keys it was created with. Where that locks us out, the server
     * is booted into the rescue system once to write the keys to its disk.
     */
    private function prepareServer(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $vitoKey = VitoClient::make()->publicKey() ?? throw new StepBlocked('Save the public SSH key of Vito in the settings first.');
        $ownKey = collect(['id_ed25519.pub', 'id_rsa.pub'])->map(fn (string $file) => ($_SERVER['HOME'] ?? getenv('HOME'))."/.ssh/{$file}")->first(fn (string $path) => is_file($path))
            ?? throw new StepBlocked('This machine has no public SSH key in ~/.ssh.');
        $keys = trim($vitoKey)."\n".trim(file_get_contents($ownKey));
        $ssh = fn (string $command, array $options = []) => Process::timeout(60)->run(['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', '-o', 'StrictHostKeyChecking=accept-new', ...$options, "root@{$server->ip_address}", $command]);

        if (! $step->metaValue('known_host_cleared')) {
            Process::run(['ssh-keygen', '-R', $server->ip_address]);
            $step->mergeMeta(['known_host_cleared' => true]);
            $step->save();
        }

        $inRescue = $step->metaValue('rescue') === 'booting';
        $probe = $ssh('hostname', $inRescue ? ['-o', 'StrictHostKeyChecking=no', '-o', 'UserKnownHostsFile=/dev/null'] : []);

        if ($inRescue) {
            if ($probe->failed() || trim($probe->output()) !== 'rescue') {
                throw new StepNotReady('The rescue system is still booting. Check again in a minute.');
            }

            $ssh(
                'D=$(lsblk -lnpo NAME,FSTYPE | awk \'$2=="ext4"{print $1}\' | head -1); mkdir -p /mnt/r && mount $D /mnt/r && mkdir -p /mnt/r/root/.ssh && chmod 700 /mnt/r/root/.ssh'
                .' && printf \'%s\n\' '.escapeshellarg($keys).' >> /mnt/r/root/.ssh/authorized_keys && chmod 600 /mnt/r/root/.ssh/authorized_keys'
                // A server that was rebuilt without a key gets a root password that has to be changed at the first
                // login. With it SSH refuses every login that has no terminal, also one with a key.
                .' && sed -i -E "s/^(root:[^:]*):[0-9]*:/\\1:$(( $(date +%s) / 86400 )):/" /mnt/r/etc/shadow && umount /mnt/r',
                ['-o', 'StrictHostKeyChecking=no', '-o', 'UserKnownHostsFile=/dev/null'],
            )->throw();

            HetznerClient::make()->action($server, 'reset');
            Process::run(['ssh-keygen', '-R', $server->ip_address]);
            $step->mergeMeta(['rescue' => 'done']);
            $step->save();

            throw new StepNotReady('The keys were written through the rescue system; the server is rebooting. Check again in a minute.');
        }

        if ($probe->failed()) {
            if ($step->metaValue('rescue') === 'done') {
                // The first attempt after the rescue system may have met the rescue system still: its key is not
                // the key of the server, and remembered it would turn every later attempt away.
                Process::run(['ssh-keygen', '-R', $server->ip_address]);

                if (str_contains($probe->errorOutput().$probe->output(), 'password has expired')) {
                    $step->mergeMeta(['rescue' => null]);
                    $step->save();

                    throw new StepNotReady('The server answers, but its root password counts as expired, which keeps every login without a terminal out. Run this step again: it goes through the rescue system once more and clears that.');
                }

                throw new StepNotReady('The server is still rebooting. Check again in a minute.');
            }

            $client = HetznerClient::make();
            $keyId = $client->sshKeyId($server, file_get_contents($ownKey), 'vito-migrator');
            $client->action($server, 'enable_rescue', ['type' => 'linux64', 'ssh_keys' => [$keyId]]);
            $client->action($server, 'reset');
            $step->mergeMeta(['rescue' => 'booting']);
            $step->save();

            throw new StepNotReady('This machine has no access to the rebuilt server, so it is booting into the Hetzner rescue system to add the keys. Check again in a minute.');
        }

        $timezone = SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->where('key', 'timezone')->value('data')['timezone'] ?? null;
        $timezone = preg_match('#^[A-Za-z_+\-/0-9]+$#', (string) $timezone) === 1 ? $timezone : null;
        $hostname = Str::slug($server->name);

        // The key of the old panel that Hetzner put back during the rebuild has no business on the server any more.
        $ssh(
            'mkdir -p ~/.ssh && touch ~/.ssh/authorized_keys && sed -i -E "/ (spinupwp|worker@forge.laravel.com)$/d" ~/.ssh/authorized_keys'
            .' && while IFS= read -r key; do grep -qxF "$key" ~/.ssh/authorized_keys || echo "$key" >> ~/.ssh/authorized_keys; done <<< '.escapeshellarg($keys)
            .' && chmod 600 ~/.ssh/authorized_keys'
            .($timezone ? " && timedatectl set-timezone {$timezone}" : '')
            ." && hostnamectl set-hostname {$hostname}",
        )->throw();

        return "Vito and this machine can log in as root. Hostname {$hostname}".($timezone ? ", timezone {$timezone}" : '').'.';
    }

    private function switchDns(MigrationStep $step): string
    {
        $site = $step->site;
        $source = $step->sourceServer;
        $target = $step->targetServer;
        $lines = [];
        $handled = [];
        $leg = $this->standInLeg($step);

        // Between a stand-in and the server it stands in for, both answer for the site for a moment. A job that
        // is being worked on would finish where nobody asks for it any more, so DNS waits until none is, and
        // what the site has written so far is on the other server before the first request arrives there.
        // Where the plan hands the jobs of the site over afterwards, DNS does not wait for them: an application that
        // is always busy would never move. Who is signed in stays signed in: the sessions go ahead.
        $state = $leg !== null && $step->sibling(StepType::HandOverState) !== null ? $this->stateOf($step) : null;
        $handsOver = $state !== null;

        if ($leg !== null) {
            $busy = $handsOver ? 0 : rescue(fn () => $this->pendingJobs($step, $leg), null, report: false);

            if ($busy > 0) {
                throw new StepNotReady("{$busy} ".Str::plural('job', $busy)." of {$site->domain} ".($busy === 1 ? 'is' : 'are')." waiting or being worked on on {$source->name}. DNS was not touched. Run this step again in a moment.");
            }

            $this->handOver($step, $leg);

            if ($state !== null && ($sessions = array_values(array_filter($state['selection'], fn (array $part) => $part['sessions']))) !== []) {
                $copied = app(LocalState::class)->copy($source, $state['panel'], $target, $sessions, everything: false, keep: false, password: $state['password']);
                $lines[] = number_format($copied['keys']).' sessions and other short-lived entries of the site went ahead to '.$target->name.': who is signed in stays signed in.';
            }
        }

        // A site that answers for every name below its domain: every record of the zone that leads to its server
        // and belongs to no other site is one of its names.
        $wildcard = app(VitoSiteSetup::class)->wildcard($site);
        $others = $wildcard ? Site::query()->where('id', '!=', $site->id)->get()->flatMap(fn (Site $other) => $other->hostnames())->all() : [];
        $below = fn (array $record): bool => $wildcard && str_ends_with($record['fqdn'], ".{$site->domain}") && ! in_array($record['fqdn'], $others, true)
            && (($record['type'] === 'A' && $record['value'] === $source->ip_address) || ($record['type'] === 'AAAA' && $source->ownsIpv6($record['value'])));

        $records = collect(Dns::clients())->flatMap(fn (DnsClient $client, string $provider) => array_map(
            fn (array $record) => [...$record, 'provider' => $provider, 'client' => $client],
            $client->records(),
        ));

        foreach ($records as $record) {
            if (! in_array($record['fqdn'], $site->hostnames(), true) && ! $below($record)) {
                continue;
            }

            $handled[$record['fqdn']] = true;
            $label = "{$record['type']} {$record['fqdn']}";

            $value = match (true) {
                $record['type'] === 'A' && $record['value'] === $source->ip_address => $target->ip_address,
                $record['type'] === 'AAAA' && $source->ownsIpv6($record['value']) => $target->ipv6Address(),
                default => $record['value'],
            };

            if ($value === null) {
                $lines[] = "! {$label} still points at {$record['value']} because the IPv6 address of {$target->name} is unknown. Change it by hand.";
            } elseif ($value !== $record['value']) {
                $record['client']->updateRecordValue($record, $value);
                DnsRecord::query()->where('provider', $record['provider'])->where('account', $record['account'])->where('zone_id', $record['zone_id'])->where('record_id', $record['record_id'])->update(['value' => $value]);
                $lines[] = "{$label}: {$record['value']} → {$value}";
            } else {
                $lines[] = "{$label} left at {$record['value']}";
            }
        }

        foreach (array_diff($site->hostnames(), array_keys($handled)) as $hostname) {
            $lines[] = "! {$hostname} has no A, AAAA or CNAME record at a connected DNS provider. If its DNS is hosted elsewhere, point it at {$target->ip_address} by hand.";
        }

        // On a stand-in the site is a guest: where it lives stays its own server.
        if ($leg !== 'out') {
            $this->arrive($step);
        }

        if ($leg !== null) {
            // Whoever still had the old address for a second may have started a job there: its result follows.
            $lines[] = rescue(fn () => $this->handOver($step, $leg, 180), '! What the site wrote on '.$source->name.' in its last minutes could not be handed over. Compare the storage directories by hand.', report: false);

            // Who signed in on the old address in those minutes is known here too; what is here already stays.
            if ($state !== null && ($sessions = array_values(array_filter($state['selection'], fn (array $part) => $part['sessions']))) !== []) {
                $lines[] = rescue(function () use ($source, $target, $state, $sessions) {
                    $copied = app(LocalState::class)->copy($source, $state['panel'], $target, $sessions, everything: false, keep: true, password: $state['password']);

                    return 'Sessions that began on '.$source->name.' in those minutes followed ('.number_format($copied['keys']).' entries looked at, none that is here already was replaced).';
                }, '! The sessions that began on '.$source->name.' after the switch could not be handed over; those visitors sign in again.', report: false);
            }

            if ($handsOver) {
                $lines[] = "{$source->name} still runs the site for whoever has its old address, with its scheduler and its workers. The next step stops it there and brings its waiting jobs here.";
            }
        }

        return implode("\n", array_filter($lines));
    }

    /**
     * Whether a step belongs to a site that stays reachable on a stand-in server while its own is rebuilt, and
     * which way it goes: "out" to the stand-in, or "back" to its own server.
     */
    private function standInLeg(MigrationStep $step): ?string
    {
        if ($step->site_id === null || ! $step->plan->strategy->restoresFromBackup()) {
            return null;
        }

        if ($step->source_server_id !== $step->target_server_id) {
            return $step->target_server_id === $step->site->target_server_id ? 'back' : 'out';
        }

        // The steps that restore the site on its own server name that server on both sides.
        return $step->sibling(StepType::SyncBack) !== null ? 'back' : null;
    }

    /**
     * The step that copied a site to its stand-in, from any step of the plan about that site.
     */
    private function liveCopyOf(MigrationStep $step): ?MigrationStep
    {
        return MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CopyLive)->where('site_id', $step->site_id)->first();
    }

    /**
     * Copy a running site to its stand-in server, with what it needs of its old server: the home directory of
     * the old user, fonts, the browsers of Puppeteer, the configuration of the web server. Then the stand-in gets
     * the software the old server had. The old server is only read.
     */
    private function copyLive(MigrationStep $step): string
    {
        $site = $step->site;
        $source = $step->sourceServer;
        $target = $step->targetServer;
        $capture = $this->captureOf($step);

        if ($capture?->status !== StepStatus::Done) {
            throw new StepBlocked("Record the settings of {$site->domain} first.");
        }

        if ($target->panel !== Panel::Vito || $target->vito_id === null || $target->vito_status !== 'ready') {
            throw new StepBlocked("{$target->name} is not ready on Vito yet.");
        }

        // Two servers that answer for one site share what the site keeps elsewhere, never what it keeps on itself.
        if ($capture->metaValue('database') !== null) {
            throw new StepBlocked("{$site->domain} keeps its database on {$source->name}. On a stand-in it would write into a copy, and what it wrote there would be lost on the way back. Where the plan moves the databases first, finish that and record the settings of the site again; otherwise such a site moves with its server.");
        }

        if (($capture->metaValue('docker')['projects'] ?? []) !== []) {
            throw new StepBlocked("{$site->domain} runs in Docker with volumes on {$source->name}; a stand-in is built for sites that keep their data elsewhere.");
        }

        $copied = app(LiveCopy::class)->run($source, collect([$site]), $target);
        $files = $copied['sites'][$site->domain] ?? throw new RuntimeException("{$site->domain} did not arrive on {$target->name}.");
        $release = $capture->metaValue('release')['forge_release'] ?? '';

        // A site can be nothing but a vhost that answers from the directory of another one.
        if ($files['files'] === 0 && ($capture->metaValue('measured')['files'] ?? 1) > 0) {
            throw new RuntimeException("No file of {$site->domain} arrived on {$target->name}.");
        }

        if ($files['release'] !== $release) {
            throw new StepBlocked("{$site->domain} was deployed since its settings were recorded: release {$files['release']} is live, {$release} was recorded. Record its settings again, then copy again.");
        }

        $extras = HostExtras::of($source);

        if (($extras['software']['fonts']['files'] ?? 0) > 0 && ($copied['fonts'] === null || $copied['fonts']['files'] < $copied['fonts']['source'])) {
            throw new RuntimeException('The fonts in /usr/local/share/fonts did not arrive completely on '.$target->name.'.');
        }

        $step->mergeMeta(['copied' => [$site->domain => ['files' => $files['files']]]]);
        $step->save();

        $lines = [
            'Copied while the site runs: '.number_format($files['files'])." files of {$site->domain} (release {$release}), the home directory of the old user, and the configuration of the web server. {$source->name} was only read.",
            in_array($site->domain, $copied['certificates'], true)
                ? 'The certificate of the site came along, so the stand-in can answer over HTTPS before DNS points at it.'
                : '! The certificate of the site could not be read on '.$source->name.'. Without it the stand-in cannot answer over HTTPS before DNS points at it.',
            ...rescue(fn () => app(VolumeTransfer::class)->restoreWebServerExtras($target), [], report: false),
            ...app(HostExtras::class)->restore($target, $extras, '/home/'.TransferScript::loginUser($step->source_panel)),
        ];

        if (collect($lines)->contains(fn (string $line) => str_starts_with($line, '! This software') || str_starts_with($line, '! Only'))) {
            throw new RuntimeException(implode("\n", $lines));
        }

        return implode("\n", $lines);
    }

    /**
     * The addresses two servers have for each other in their private network.
     *
     * @return array{0: string, 1: string}
     */
    private function privateAddresses(Server $source, Server $target): array
    {
        $client = HetznerClient::make();
        $addresses = array_map(fn (Server $server) => $server->hetzner_id === null ? null : $client->privateAddress($server), [$source, $target]);

        if (in_array(null, $addresses, true)) {
            throw new StepBlocked("{$source->name} and {$target->name} have to be in one private network at Hetzner: the databases travel through it, and the applications reach them through it afterwards.");
        }

        return $addresses;
    }

    /**
     * The configuration files of the sites of a Forge server, where the account for the copy is looked for.
     *
     * @return list<string>
     */
    private function envFiles(Server $server, Panel $panel): array
    {
        return $panel !== Panel::Forge ? [] : Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get()
            ->map(fn (Site $site) => TransferScript::sitePath(Panel::Forge, $site).'/.env')->all();
    }

    /**
     * The servers that use the MySQL of the given one: itself, and every server of the inventory whose address in
     * the private network has connected to it. An address nobody knows stops the move.
     *
     * @return array<int, array{server: Server, panel: Panel, old: list<string>}> By server ID.
     */
    private function databaseClients(MigrationStep $step, string $sourceAddress): array
    {
        $source = $step->sourceServer;
        $connected = app(DatabaseMove::class)->clients($source, $step->source_panel, $this->envFiles($source, $step->source_panel));
        $hetzner = HetznerClient::make();
        $known = [];

        foreach (Server::query()->whereNotNull('hetzner_id')->where('is_demo', false)->get() as $server) {
            if (($address = rescue(fn () => $hetzner->privateAddress($server), null, report: false)) !== null) {
                $known[$address] = $server;
            }
        }

        // The target follows the source and is no application.
        foreach ($known as $address => $server) {
            if ($server->id === $step->target_server_id) {
                unset($connected[$address]);
            }
        }

        if ($unknown = array_diff(array_keys($connected), array_keys($known))) {
            throw new StepBlocked('These addresses have connected to the MySQL of '.$source->name.' and belong to no server of the inventory: '.implode(', ', $unknown).'. Whoever they are would keep talking to a server that takes no writes any more. Find out what they are, or restart MySQL once they are gone, and run this step again.');
        }

        $clients = [$source->id => ['server' => $source, 'panel' => $source->panel, 'old' => ['127.0.0.1', 'localhost', $sourceAddress]]];

        foreach (array_keys($connected) as $address) {
            $server = $known[$address];
            $clients[$server->id] ??= ['server' => $server, 'panel' => $server->panel, 'old' => [$sourceAddress]];
        }

        // Sites that stand in on the target for sites of the source brought the address of the source with them.
        $clients[$step->target_server_id] ??= ['server' => $step->targetServer, 'panel' => Panel::Vito, 'old' => [$sourceAddress]];

        return $clients;
    }

    /**
     * Fill the other server with the databases of this one and let it follow, while everything stays in use.
     */
    private function replicateDatabase(MigrationStep $step): string
    {
        $source = $step->sourceServer;
        $target = $step->targetServer;

        if ($target->panel !== Panel::Vito || $target->vito_id === null || $target->vito_status !== 'ready') {
            throw new StepBlocked("{$target->name} is not ready on Vito yet.");
        }

        [$sourceAddress, $targetAddress] = $this->privateAddresses($source, $target);
        $move = app(DatabaseMove::class);

        if (! $step->metaValue('started')) {
            $lines = $move->start($source, $step->source_panel, $sourceAddress, $target, $targetAddress, $this->envFiles($source, $step->source_panel));
            $step->mergeMeta(['started' => true, 'lines' => $lines, 'source_address' => $sourceAddress, 'target_address' => $targetAddress]);
            $step->save();
        }

        $behind = $move->lag($target);

        if ($behind > 0) {
            throw new StepNotReady("{$target->name} follows {$source->name} and is {$behind} seconds behind. Check again in a moment.");
        }

        return implode("\n", [...($step->metaValue('lines') ?? []), "{$target->name} has everything {$source->name} has, and keeps following it. Nothing changed for the applications yet."]);
    }

    /**
     * The applications that do not reach a writable database at the given address, one line each.
     *
     * @param  array<int, array{0: Server, 1: Panel}>  $servers
     * @param  array<int, list<array<string, mixed>>>  $found
     * @return list<string>
     */
    private function notReaching(array $servers, array $found, string $address): array
    {
        $problems = [];

        foreach ($servers as $id => [$server, $panel]) {
            $asked = $found[$id] ?? [];
            $answers = $asked === [] ? [] : rescue(fn () => app(DatabaseClients::class)->verify($server, $panel, $asked), [], report: false);

            foreach ($asked as $client) {
                $reached = $answers[$client['domain']] ?? 'no answer';

                if (! str_starts_with($reached, "{$address} ") || ! str_ends_with($reached, ' 0')) {
                    $problems[] = "! {$client['domain']} on {$server->name} does not reach a writable database at {$address}: {$reached}.";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<int, mixed>  $clients  Keyed by the ID of the server.
     * @return array<int, array{0: Server, 1: Panel}>
     */
    private function databaseServers(array $clients): array
    {
        return Server::query()->whereIn('id', array_keys($clients))->get()->mapWithKeys(fn (Server $server) => [$server->id => [$server, $server->panel]])->all();
    }

    /**
     * The other server takes over the databases, and every application that used the old address gets the new one.
     * Writes fail from the moment the source is frozen until an application has its new address: seconds.
     */
    private function switchDatabase(MigrationStep $step): string
    {
        $source = $step->sourceServer;
        $target = $step->targetServer;
        $replicate = $step->sibling(StepType::ReplicateDatabase);
        $sourceAddress = $replicate?->metaValue('source_address') ?? throw new StepBlocked('The databases were not copied from here.');
        $targetAddress = (string) $replicate->metaValue('target_address');
        $move = app(DatabaseMove::class);
        $apps = app(DatabaseClients::class);

        // The databases moved, and an application did not answer as it should: ask again, switch nothing twice.
        if (($switched = $step->metaValue('switched')) !== null) {
            if ($wrong = $this->notReaching($this->databaseServers($switched['clients']), $switched['clients'], $targetAddress)) {
                throw new RuntimeException(implode("\n", [...$switched['lines'], ...$wrong, "The databases are on {$target->name} and writable there; what is named above still has to be put right."]));
            }

            return implode("\n", [...$switched['lines'], 'Every application answered from the new address with a database that takes writes.']);
        }

        if (($behind = $move->lag($target)) > 0) {
            throw new StepNotReady("{$target->name} is {$behind} seconds behind {$source->name}. Nothing was changed. Run this step again in a moment.");
        }

        // The target carries the load of the source from here on, so it is set as the source is before it does.
        $tuned = $move->carrySettings($source, $step->source_panel, $target, $this->envFiles($source, $step->source_panel));

        if ($tuned) {
            retry(30, fn () => $move->lag($target) === 0 ?: throw new StepNotReady("{$target->name} was restarted with the settings of {$source->name} and is still catching up. Run this step again in a moment."), 2000);
        }

        // Everybody who talks to the database is found and prepared before anything is frozen.
        $servers = $this->databaseClients($step, $sourceAddress);
        // The applications have to get in at the new address, and only they. They do before anything is prepared: an
        // application may ask its database when it starts, also while its configuration is built. Until it takes over,
        // the target answers questions and takes no writes.
        if (! $step->metaValue('firewall')) {
            foreach ($servers as $client) {
                if ($client['server']->id !== $target->id && ($address = rescue(fn () => HetznerClient::make()->privateAddress($client['server']), null, report: false)) !== null) {
                    VitoClient::make()->allowPortFrom($target, "DB {$address}", 3306, $address);
                }
            }

            $step->mergeMeta(['firewall' => true]);
            $step->save();
        }

        foreach ($servers as $id => $client) {
            if ($id !== $target->id && ! $apps->reaches($client['server'], $client['panel'], $targetAddress)) {
                throw new StepNotReady("{$client['server']->name} does not reach MySQL on {$target->name} at {$targetAddress} yet. The rule of the firewall was asked for in Vito and can take a moment. Nothing was changed. Run this step again.");
            }
        }

        $found = [];

        foreach ($servers as $id => $client) {
            // On a stand-in the sites are guests: they live elsewhere on paper, and are here all the same.
            $guests = Site::query()->whereIn('id', MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CreateSite)
                ->where('target_server_id', $id)->where('status', StepStatus::Done)->select('site_id'))->get();
            $sites = Site::query()->where('current_server_id', $id)->get()->merge($guests)->unique('id')->sortBy('domain')->values();
            $found[$id] = $apps->find($client['server'], $client['panel'], $client['old'], $sites);
            $apps->prepare($client['server'], $client['panel'], $found[$id], $targetAddress);
        }

        if (array_sum(array_map('count', $found)) === 0) {
            throw new StepBlocked("No application was found that names {$source->name} as its database server. Nothing was changed; look at where the applications keep that setting.");
        }

        $started = microtime(true);
        $frozen = $move->takeOver($source, $step->source_panel, $target, $this->envFiles($source, $step->source_panel));
        $lines = ["{$target->name} took over the databases; {$source->name} was frozen {$frozen} seconds before that and takes no writes any more.", "MySQL on {$target->name} runs with the settings it had on {$source->name}."];
        $problems = [];

        foreach ($servers as $id => $client) {
            if ($found[$id] === []) {
                continue;
            }

            try {
                $switched = $apps->switch($client['server'], $client['panel'], $found[$id], $targetAddress);
                $lines[] = "{$client['server']->name}: ".implode(', ', $switched).' use the databases on '.$target->name.' now ('.implode(', ', array_unique(array_merge(...array_column($found[$id], 'keys')))).').';
            } catch (Throwable $exception) {
                $problems[] = "! {$client['server']->name}: ".$exception->getMessage();
            }
        }

        $lines[] = 'From the freeze to the last application: '.round(microtime(true) - $started, 1).' seconds.';

        $step->mergeMeta(['switched' => ['clients' => $found, 'lines' => $lines]]);
        $step->save();
        $problems = [...$problems, ...$this->notReaching(array_map(fn (array $client) => [$client['server'], $client['panel']], $servers), $found, $targetAddress)];

        $move->cleanUp($source, $step->source_panel, $target);

        if ($problems !== []) {
            throw new RuntimeException(implode("\n", [...$lines, ...$problems, 'The databases are on '.$target->name.' and writable there; what is named above still has to be put right.']));
        }

        return implode("\n", [...$lines, 'Every application answered from the new address with a database that takes writes.']);
    }

    /**
     * The other sites of the old server that are on the target of this step already, for a vhost that answers
     * from their directories: where those are now, and the pool that runs their PHP.
     *
     * @return list<array{directory: string, paths: array<string, string>, socket: string, user: string}>
     */
    private function neighbours(MigrationStep $step): array
    {
        $php = VitoServices::phpVersion();
        $panel = $step->source_panel === Panel::Vito ? Panel::Forge : $step->source_panel;

        return MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CreateSite)
            ->where('target_server_id', $step->target_server_id)->where('site_id', '!=', $step->site_id)->with('site')->get()
            ->filter(fn (MigrationStep $created) => $created->site !== null && $created->metaValue('remote_id') !== null)
            ->map(function (MigrationStep $created) use ($php, $panel): array {
                $site = $created->site;
                $user = $created->metaValue('user', $site->systemUser()) ?? $site->systemUser();
                $old = TransferScript::sitePath($panel, $site);
                $served = (string) ($this->servedFrom($created, $created) ?? TransferScript::sitePath(Panel::Vito, $site));
                $base = (string) preg_replace('#/'.preg_quote(ReleaseDeployment::DIRECTORY, '#').'/current$#', '', $served);

                return [
                    'domain' => $site->domain,
                    'served' => $served,
                    'directory' => $old,
                    'paths' => $base !== $served ? ["{$old}/current" => $served, "{$old}/releases" => $base.'/'.ReleaseDeployment::DIRECTORY.'/releases', "{$old}/" => $base.'/'.ReleaseDeployment::DIRECTORY.'/shared/'] : ["{$old}/" => "{$served}/"],
                    'socket' => "/run/php/php{$php}-fpm-{$user}.sock",
                    'user' => $user,
                ];
            })->values()->all();
    }

    /**
     * Where the site runs on the server it is about to leave, or left.
     *
     * @return array{0: Server, 1: Panel, 2: string, 3: string, 4: string} The server, its panel, the directory, the user and the PHP binary.
     */
    private function leaving(MigrationStep $step, string $leg): array
    {
        $site = $step->site;

        if ($leg === 'out') {
            return [$step->sourceServer, Panel::Forge, TransferScript::livePath(Panel::Forge, $site), TransferScript::loginUser(Panel::Forge), preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? "php{$site->php_version}" : 'php'];
        }

        $created = $step->sibling(StepType::CreateSite);

        return [$step->sourceServer, Panel::Vito, (string) $this->servedFrom($step, $created), $created?->metaValue('user', $site->systemUser()) ?? $site->systemUser(), 'php'.VitoServices::phpVersion()];
    }

    /**
     * What the application keeps in the Redis of the server it leaves, and which of those keys are its own.
     *
     * @return array{facts: array<string, mixed>, selection: list<array{db: int, include: list<string>, exclude: list<string>, sessions: bool}>, panel: Panel, password: ?string}|null Null where the site is no Laravel application.
     */
    private function stateOf(MigrationStep $step): ?array
    {
        $leg = $this->standInLeg($step);
        $facts = $this->captureOf($step)?->metaValue('state');

        if ($leg === null || ! is_array($facts)) {
            return null;
        }

        $others = MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CaptureSetup)->where('site_id', '!=', $step->site_id)->get()
            ->map(fn (MigrationStep $capture) => $capture->metaValue('state'))->filter(fn ($state) => is_array($state))->values()->all();
        [$server, $panel, $path, $user, $php] = $this->leaving($step, $leg);
        $needsPassword = collect([$facts['session']['redis'] ?? null, $facts['queue']['redis'] ?? null, $facts['horizon']['redis'] ?? null])->contains(fn (?array $redis) => $redis['auth'] ?? false);

        return [
            'facts' => $facts,
            'selection' => LocalState::selection($facts, $others),
            'panel' => $panel,
            'password' => $needsPassword ? app(LocalState::class)->password($server, $panel, $path, $user, $php) : null,
        ];
    }

    /**
     * After DNS moved: the site still runs on the server it left, for whoever has the old address, and its
     * scheduler and workers run there beside those of the new server, on the same database. Stop it there, wait
     * for the jobs it is working on, and bring what waits in its Redis over.
     */
    private function handOverState(MigrationStep $step): string
    {
        $site = $step->site;
        $leg = $this->standInLeg($step) ?? throw new StepBlocked('This step belongs to a site that moves between a server and its stand-in.');
        [$server, $panel, $path, $user, $php] = $this->leaving($step, $leg);
        $target = $step->targetServer;
        $state = $this->stateOf($step);
        $lines = [];

        if ($state === null) {
            // Not a Laravel application: nothing runs for it but the web server.
            $handed = rescue(fn () => app(LiveCopy::class)->handOver(...$this->handOverArguments($step, $leg)), null, report: false);

            return "{$site->domain} is no Laravel application: nothing of it runs on {$server->name} beside the web server, and it keeps nothing in Redis there."
                .($handed === null ? '' : "\nWhat it still wrote into its storage there followed: {$handed} files.");
        }

        if (($state['facts']['maintenance'] ?? 'file') !== 'file') {
            throw new StepBlocked("{$site->domain} keeps its maintenance mode in \"{$state['facts']['maintenance']}\", which both servers share: it cannot be stopped on {$server->name} alone. Stop its scheduler and its workers there by hand, then mark this step as done.");
        }

        $local = app(LocalState::class);
        $name = $site->domain;
        $selection = $state['selection'];

        if (! $step->metaValue('stopped')) {
            $workers = SetupItem::query()->where('site_id', $site->id)->where('key', 'workers')->value('data')['processes'] ?? [];
            $failed = $local->quiesce($server, $panel, $path, $user, $php, collect($workers)->contains(fn (array $process) => str_contains((string) $process['command'], 'reverb:start')));
            $step->mergeMeta(['stopped' => now()->toIso8601String(), 'stop_notes' => $failed]);
            $step->save();
        }

        $lines[] = "{$site->domain} is stopped on {$server->name}: it answers \"be right back\" there, its scheduler starts nothing and its workers take no new job. `artisan up` in {$path} undoes that."
            .(($notes = $step->metaValue('stop_notes', [])) ? ' Not done: '.implode('; ', $notes).'.' : '');

        if ($selection === []) {
            $lines[] = 'It keeps nothing in the Redis of that server that has to follow.';
        } elseif ($local->handedOver($server, $panel, $selection, $name, $state['password'])) {
            $lines[] = 'What it kept in Redis there was handed over before.';
        } else {
            $busy = $local->reserved($server, $panel, $selection, $state['password']);

            if ($busy > 0) {
                throw new StepNotReady(implode("\n", $lines)."\n{$busy} ".Str::plural('job', $busy).' '.($busy === 1 ? 'is' : 'are').' still being worked on there. Nothing was handed over yet. Run this step again in a moment.');
            }

            $copied = $local->copy($server, $panel, $target, $selection, everything: true, keep: true, password: $state['password']);

            if ($copied['errors'] > 0) {
                throw new RuntimeException("Redis on {$target->name} refused {$copied['errors']} of the commands that bring the keys of {$site->domain} over. Nothing was put aside on {$server->name}; run this step again.");
            }

            $aside = $local->mark($server, $panel, $selection, $name, $state['password']);
            $lines[] = number_format($copied['keys']).' keys of the site came over from the Redis of '.$server->name.' (databases '.implode(', ', array_column($selection, 'db')).'): waiting and delayed jobs behind those that wait here, what Horizon knows about them, sessions that were not here yet.'
                .($copied['skipped'] > 0 ? " {$copied['skipped']} keys of a kind that is not copied (streams) stayed." : '')
                ." Its {$aside} queues there were put aside under another name, so nothing is worked on twice.";
        }

        $lines[] = rescue(fn () => 'What it still wrote into its storage there followed: '.app(LiveCopy::class)->handOver(...$this->handOverArguments($step, $leg)).' files.', '! What the site wrote last on '.$server->name.' could not be handed over. Compare the storage directories by hand.', report: false);

        return implode("\n", array_filter($lines));
    }

    /**
     * On the way back: the site was restored on its rebuilt server as it was when the stand-in took over. Now it
     * gets what the stand-in holds.
     */
    private function syncBack(MigrationStep $step): string
    {
        $created = $step->sibling(StepType::CreateSite);
        $path = TransferScript::sitePath(Panel::Vito, $step->site, $created?->metaValue('path'));

        if ($step->sibling(StepType::ConfigureSite)?->status !== StepStatus::Done) {
            throw new StepBlocked('Set the site up on its rebuilt server first.');
        }

        $files = app(LiveCopy::class)->syncBack($step->sourceServer, $step->targetServer, $path);
        app(VitoSiteSetup::class)->bridge($step->site, $step->targetServer, $created?->metaValue('user', $step->site->systemUser()) ?? $step->site->systemUser(), (string) $this->servedFrom($step, $created), $this->neighbours($step));

        // As on the stand-in: the background processes run before DNS comes back, so the site can be looked at
        // with them and no job waits for them afterwards. Their queues are on the server they run on.
        $configure = $step->sibling(StepType::ConfigureSite);
        $workers = trim($this->startScheduledWork($configure, $created, (string) $this->servedFrom($step, $created), workersOnly: true));

        return implode("\n", array_filter([
            "{$path} is as it is on {$step->sourceServer->name}: ".number_format($files).' files, with what was uploaded, made and deployed there since it took over. Look at the site here before DNS comes back.',
            $workers,
        ]));
    }

    /**
     * After DNS moved: hand over the files the site wrote into its storage on the server it left since it was copied.
     */
    private function handOver(MigrationStep $step, string $leg, int $seconds = 0): ?string
    {
        $handed = app(LiveCopy::class)->handOver(...[...$this->handOverArguments($step, $leg), $seconds]);

        return $seconds === 0 ? null : 'For three minutes after the switch, what the site still wrote on '.$step->sourceServer->name.' was handed over: '.($handed > 0 ? "{$handed} ".Str::plural('file', $handed).'.' : 'nothing came any more.');
    }

    /**
     * Whose storage goes where when a site changes between a server and its stand-in.
     *
     * @return array{0: Server, 1: Panel, 2: string, 3: Server, 4: string, 5: string}
     */
    private function handOverArguments(MigrationStep $step, string $leg): array
    {
        $site = $step->site;
        $created = $step->sibling(StepType::CreateSite);
        $user = $created?->metaValue('user', $site->systemUser()) ?? $site->systemUser();
        $base = TransferScript::sitePath(Panel::Vito, $site, $created?->metaValue('path'));
        $released = $this->captureOf($step)?->metaValue('release') !== null;
        $onVito = ($released ? $base.'/'.ReleaseDeployment::DIRECTORY.'/shared' : $base).'/storage/app';
        $from = $leg === 'out' ? TransferScript::sitePath(Panel::Forge, $site).'/storage/app' : $onVito;

        return [$step->sourceServer, $leg === 'out' ? Panel::Forge : Panel::Vito, $from, $step->targetServer, $onVito, $user];
    }

    /**
     * The queued jobs of the site that wait or are worked on, on the server it is about to leave.
     */
    private function pendingJobs(MigrationStep $step, string $leg): ?int
    {
        $site = $step->site;

        if ($leg === 'out') {
            return app(LiveCopy::class)->pendingJobs($step->sourceServer, Panel::Forge, TransferScript::livePath(Panel::Forge, $site), TransferScript::loginUser(Panel::Forge), preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? "php{$site->php_version}" : 'php');
        }

        $created = $step->sibling(StepType::CreateSite);

        return app(LiveCopy::class)->pendingJobs($step->sourceServer, Panel::Vito, (string) $this->servedFrom($step, $created), $created?->metaValue('user', $site->systemUser()) ?? $site->systemUser(), 'php'.VitoServices::phpVersion());
    }

    /**
     * Record that the site is now served by the target server of the move.
     */
    private function arrive(MigrationStep $step): void
    {
        $site = $step->site;
        $created = $step->sibling(StepType::CreateSite) ?? $step->sibling(StepType::VerifyMove);

        $step->sibling(StepType::RemoveOldSite)?->fill(['meta' => [
            'old_remote_id' => $site->getAttribute($step->source_panel->idColumn()),
        ]])->save();

        $site->fill([
            'current_server_id' => $step->target_server_id,
            'spinupwp_id' => $step->target_panel === Panel::SpinupWp ? $created?->metaValue('remote_id') : null,
            'forge_id' => null,
            'vito_id' => $step->target_panel === Panel::Vito ? $created?->metaValue('remote_id') : null,
        ])->save();
    }

    private function enableSsl(MigrationStep $step): string
    {
        $created = $step->sibling(StepType::CreateSite);
        $remoteId = $created?->metaValue('remote_id');

        if ($remoteId === null) {
            throw new StepBlocked('The ID of the new site is unknown because it was not created from here. Enable HTTPS in the panel and mark this step as done.');
        }

        // Sites set up by the migrator have their certificate already; what is left starts only now that DNS points here.
        if ($step->sibling(StepType::ConfigureSite)?->metaValue('configured')) {
            $lines = app(VitoSiteSetup::class)->finish($step->site, $step->targetServer, $this->servedFrom($step, $created), $step->plan->strategy->restoresFromBackup());

            // What Forge scheduled and kept running for the site is not in a crontab of the site user; it is created in Vito.
            $work = trim($this->startScheduledWork($step, $created, (string) $this->servedFrom($step, $created)));

            return implode("\n", array_filter([...$lines, $work]));
        }

        if ($step->target_panel === Panel::Vito) {
            $client = VitoClient::make();

            if ($step->site->https_enabled) {
                $client->enableSsl($step->targetServer, $remoteId);
            }

            return ($step->site->https_enabled ? 'HTTPS was enabled in Vito.' : 'The site has no HTTPS, as before.')
                .$this->startScheduledWork($step, $created, TransferScript::sitePath(Panel::Vito, $step->site, $created->metaValue('path')));
        }

        if ($step->target_panel === Panel::Forge) {
            throw new StepBlocked('Request the certificate for the site in Forge, then mark this step as done.');
        }

        if ($step->target_panel === Panel::SpinupWp) {
            $eventId = SpinupWpClient::make()->enableHttps($remoteId);

            return "SpinupWP is requesting a Let's Encrypt certificate (event #{$eventId}).";
        }

        throw new StepBlocked('Enable HTTPS in the panel and mark this step as done.');
    }

    private function removeOldSite(MigrationStep $step): string
    {
        $site = $step->site;
        $source = $step->sourceServer;
        $remoteId = $step->metaValue('old_remote_id');

        if ($site->current_server_id === $source->id) {
            throw new StepBlocked("{$site->domain} is still served by {$source->name}.");
        }

        if ($remoteId === null) {
            throw new StepBlocked("The ID of the old copy on {$source->name} is unknown. Delete it in the panel and mark this step as done.");
        }

        if ($step->source_panel === Panel::Forge) {
            throw new StepBlocked("Delete the old copy on {$source->name} in Forge, then mark this step as done.");
        }

        if ($step->source_panel === Panel::SpinupWp) {
            $eventId = SpinupWpClient::make()->deleteSite($remoteId);

            return "SpinupWP is deleting the old copy on {$source->name} (event #{$eventId}). Backups and DNS records are kept.";
        }

        VitoClient::make()->deleteSite($source, $remoteId);

        return "The old copy on {$source->name} was deleted in Vito.";
    }

    private function verifyEmpty(MigrationStep $step): string
    {
        $server = $step->targetServer;

        foreach (array_keys(Dns::clients()) as $provider) {
            (new InventorySync)->syncDns(Provider::from($provider));
        }

        return implode("\n", ['No site and no DNS record points at the server.', ...$this->assertUnused($server)]);
    }

    /**
     * Make sure a server serves nothing any more, and return notes about what could not be checked.
     *
     * @return list<string>
     */
    private function assertUnused(Server $server): array
    {
        $sites = Site::query()->where('current_server_id', $server->id)->pluck('domain');

        if ($sites->isNotEmpty()) {
            throw new StepBlocked("{$server->name} still serves: ".$sites->implode(', ').'. Move these sites first.');
        }

        $records = DnsRecord::query()
            ->whereIn('type', ['A', 'AAAA'])
            ->get()
            ->filter(fn (DnsRecord $record) => $record->value === $server->ip_address || $server->ownsIpv6($record->value))
            ->filter(fn (DnsRecord $record) => Dns::isAuthoritative($record->provider, $record->zone_domain));

        if ($records->isNotEmpty()) {
            throw new StepBlocked("These DNS records still point at {$server->name}: ".$records->map(fn (DnsRecord $record) => "{$record->type} {$record->fqdn}")->implode(', ').'.');
        }

        $known = DnsRecord::query()->pluck('fqdn')->flip();

        return Site::query()
            ->where('origin_server_id', $server->id)
            ->orWhereIn('id', MigrationStep::query()->where('source_server_id', $server->id)->select('site_id'))
            ->get()
            ->flatMap(fn (Site $site) => $site->hostnames())
            ->unique()
            ->reject(fn (string $hostname) => $known->has($hostname))
            ->map(fn (string $hostname) => "! {$hostname} is not in a zone of a connected DNS provider, so its DNS could not be checked.")
            ->values()
            ->all();
    }

    /**
     * A server may only be wiped when nothing is lost with it: either nothing points at it any more, or, where it
     * is rebuilt in place, every site on it is offline and saved on this machine.
     */
    private function assertDispensable(MigrationStep $step, Server $server): void
    {
        if (! $step->plan->strategy->restoresFromBackup()) {
            $this->assertUnused($server);

            return;
        }

        $offlineSince = $step->sibling(StepType::TakeOffline)?->completed_at
            ?? throw new StepBlocked("The sites of {$server->name} were not taken offline from here, so their backups cannot be trusted to be the last state.");

        $sites = Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get();

        if ($step->plan->strategy->usesVolume()) {
            $copy = $step->sibling(StepType::CopyToVolume);
            $copied = $copy?->status === StepStatus::Done ? ($copy->metaValue('copied') ?? []) : [];
            $missing = $sites->reject(fn (Site $site) => isset($copied[$site->domain]))->pluck('domain');

            if ($missing->isNotEmpty()) {
                throw new StepBlocked("{$server->name} is not wiped: there is no checked copy on the volume, made after the sites went offline, for ".$missing->implode(', ').'.');
            }
        } else {
            $missing = $sites->reject(fn (Site $site) => SiteBackup::isFinal($site, $server, $offlineSince))->pluck('domain');

            if ($missing->isNotEmpty()) {
                throw new StepBlocked("{$server->name} is not wiped: there is no complete backup taken after the sites went offline for ".$missing->implode(', ').'.');
            }
        }

        $unrecorded = MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CaptureSetup)
            ->where('source_server_id', $server->id)->get()
            ->filter(fn (MigrationStep $capture) => $capture->status !== StepStatus::Done || ($capture->site->is_wordpress && $capture->metaValue('probe') === null))
            ->map(fn (MigrationStep $capture) => $capture->site->domain);

        if ($unrecorded->isNotEmpty()) {
            throw new StepBlocked("{$server->name} is not wiped: the settings of ".$unrecorded->implode(', ').' were not recorded.');
        }
    }

    /**
     * The step that recorded the settings of a site, where the plan has one.
     */
    /**
     * Create the scheduled commands and the background processes a site had in its old panel as cron jobs and
     * workers in Vito. They start with the last step, so nothing ran twice while the old copy was still live.
     */
    private function startScheduledWork(MigrationStep $step, MigrationStep $created, string $path, bool $workersOnly = false): string
    {
        if ($step->metaValue('work_started')) {
            return '';
        }

        // The workers of a stand-in were started when it was set up, by the step before.
        $workersCreated = $step->metaValue('workers_created') || $step->sibling(StepType::ConfigureSite)?->metaValue('workers_created');
        $client = VitoClient::make();
        $user = $created->metaValue('user', $step->site->systemUser());
        $php = 'php'.VitoServices::phpVersion();
        $jobs = $workersOnly ? [] : (SetupItem::query()->where('site_id', $step->site_id)->where('key', 'cron')->value('data')['jobs'] ?? []);
        $processes = $workersCreated ? [] : (SetupItem::query()->where('site_id', $step->site_id)->where('key', 'workers')->value('data')['processes'] ?? []);

        foreach ($jobs as $job) {
            // Forge ran a site with releases from {path}/current; on Vito the path given here is that directory already.
            $command = str_replace(['{path}/current', '{path}'], $path, $job['command']);
            $client->createCronJob($step->targetServer, $user, (string) preg_replace('/\bphp\d\.\d\b/', $php, $command), $job['expression']);
        }

        foreach ($processes as $index => $process) {
            $client->createWorker($step->targetServer, (int) $created->metaValue('remote_id'), [
                'name' => Str::limit(Str::slug($step->site->domain.' '.Str::afterLast(Str::before($process['command'].' ', ' --'), ' ').' '.($index + 1)), 60, ''),
                'command' => ForgeScripts::worker($step->site, $process['command'], $process['directory'] ?? null, $path),
                'user' => $user,
                'numprocs' => (int) ($process['processes'] ?? 1),
            ]);
        }

        // Jobs the one user of the old server had scheduled itself that run something in the directory of this site.
        $own = [];

        if (! $workersOnly && ($hand = $this->serverStep($step, StepType::CopyToVolume)?->metaValue('extras')) !== null) {
            $old = TransferScript::sitePath($step->source_panel, $step->site);
            $own = array_values(array_filter(HostExtras::schedule($hand['cron'], $this->sitePaths($step->targetServer), '/home/'.TransferScript::loginUser($step->source_panel)), fn (array $job) => $job['site'] === $old));

            foreach ($own as $job) {
                $client->createCronJob($step->targetServer, $job['user'], $job['command'], $job['expression']);
            }
        }

        if ($jobs !== [] || $processes !== [] || $own !== []) {
            $step->mergeMeta($workersOnly ? ['workers_created' => true] : ['workers_created' => true, 'work_started' => true]);
            $step->save();
        }

        return ($own ? ' '.count($own).' scheduled '.Str::plural('job', count($own)).' of the old user that '.(count($own) === 1 ? 'runs' : 'run').' in the directory of the site '.(count($own) === 1 ? 'is a cron job' : 'are cron jobs').' of root now: '.collect($own)->map(fn (array $job) => Str::limit($job['command'], 90))->implode('; ').'.' : '')
            .($jobs ? ' '.count($jobs).' scheduled '.Str::plural('command', count($jobs)).' created as cron jobs.' : '')
            .($processes ? ' '.count($processes).' background '.Str::plural('process', count($processes)).' created as workers.' : '');
    }

    /**
     * The directory a site answers from on Vito: its own, or the live release where it is deployed in releases.
     */
    private function servedFrom(MigrationStep $step, MigrationStep $created): ?string
    {
        $path = $created->metaValue('path');

        return $path !== null && $this->captureOf($step)?->metaValue('release') !== null ? ReleaseDeployment::current($path) : $path;
    }

    private function captureOf(MigrationStep $step, ?Site $site = null): ?MigrationStep
    {
        return MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CaptureSetup)->where('site_id', $site->id ?? $step->site_id)->first();
    }

    /**
     * Write down everything about a running site that cannot be looked up once its server is wiped: the PHP
     * settings and extensions it runs with, its cron entries, and its settings in SpinupWP as the API reports them.
     */
    private function captureSetup(MigrationStep $step): string
    {
        $site = $step->site;
        $server = $step->sourceServer;

        if ($step->source_panel === Panel::Forge) {
            return $this->captureForgeSetup($step);
        }

        $panel = $site->spinupwp_id ? SpinupWpClient::make()->site($site->spinupwp_id) : throw new StepBlocked("{$site->domain} is not known to SpinupWP any more.");

        // Everything from here on logs in as the user of the site. SpinupWP authorizes keys per site user, so the
        // key of this machine is added where it is missing. SpinupWP needs a moment to put it on the server.
        $key = collect(['id_ed25519.pub', 'id_rsa.pub'])->map(fn (string $file) => ($_SERVER['HOME'] ?? getenv('HOME'))."/.ssh/{$file}")->first(fn (string $path) => is_file($path))
            ?? throw new StepBlocked('This machine has no public SSH key in ~/.ssh.');
        $authorized = SpinupWpClient::make()->authorizeKey($site->spinupwp_id, (string) file_get_contents($key));

        if ($authorized !== null) {
            throw new StepNotReady($authorized.' SpinupWP is putting it on the server. Run this step again in a minute.');
        }

        // SpinupWP only tells that a site which is not WordPress has a database. Which one is found in its configuration.
        $database = null;

        if (! $site->is_wordpress && ($panel['database']['id'] ?? null) !== null) {
            $database = app(DatabaseDiscovery::class)->find($site, $server);
            $site->fill(['database_name' => $database['name'] ?? null])->save();
            $step->mergeMeta(['database' => $database]);
            $step->save();
        }

        // What the plan and the setup page work with has to be the state of today, not of the last sync.
        app(SetupAudit::class)->spinupWpSite($site, $panel);
        $this->guardSetup($step, recorded: true);

        $probe = $site->is_wordpress
            ? app(VitoSiteSetup::class)->probe($site, $server)
            : rescue(fn () => app(VitoSiteSetup::class)->probe($site, $server), null, report: false);

        $items = SetupItem::query()->where('site_id', $site->id)->get();
        $directory = SiteBackup::directory($site, $server);

        File::ensureDirectoryExists($directory);
        File::put("{$directory}/setup.json", json_encode([
            'recorded_at' => now()->toIso8601String(),
            'site' => $site->only(['domain', 'additional_domains', 'site_user', 'php_version', 'public_folder', 'is_wordpress', 'https_enabled', 'page_cache_enabled']),
            'spinupwp' => $panel,
            'setup' => $items->map(fn (SetupItem $item) => $item->only(['key', 'support', 'detail', 'data']))->all(),
            'running' => $probe,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $step->mergeMeta(['probe' => $probe]);

        $lines = [];

        // A site that is deployed from a repository comes to Vito with releases. Which of its files belong to the
        // installation and not to the repository can only be seen while it runs.
        if ($step->plan->strategy->restoresFromBackup() && SetupItem::query()->where('site_id', $site->id)->where('key', 'git')->exists()) {
            $release = app(ReleaseDeployment::class)->inspect($server, $site);
            $step->mergeMeta(['release' => $release]);

            if ($release !== null) {
                $lines[] = 'Deployed from its repository, at commit '.substr($release['commit'], 0, 7).'. On Vito every deployment gets its own release directory and goes live by switching a link.';
                $lines[] = 'Kept across deployments, because Git does not track them here: '.($release['shared'] === [] ? 'nothing' : implode(', ', $release['shared'])).'.';

                if ($release['refused'] !== []) {
                    $lines[] = '! `composer install` will stop on PHP '.VitoServices::phpVersion().' because of '.implode(', ', $release['refused']).'. The site comes over with the dependencies it has and runs, but no deployment gets through until these packages were updated in the repository.';
                }
            }
        }

        // With a volume no backup is rehearsed on this machine. What a rehearsal would have shown is checked here,
        // while the site still runs: that its files can be counted and its database can be read.
        if ($step->plan->strategy->usesVolume()) {
            $facts = app(SiteBackup::class)->facts($server, $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp), TransferScript::sitePath(Panel::SpinupWp, $site), $site, $database);
            $step->mergeMeta(['measured' => $facts]);
            $lines[] = 'On the server: '.number_format($facts['files']).' files ('.bytes($facts['bytes']).')'.($facts['tables'] > 0 ? ", database with {$facts['tables']} tables that can be read." : ', no database.');
        }

        if ($database) {
            $lines[] = "Database {$database['name']} (user {$database['user']}, {$database['tables']} tables), found in {$database['file']}. It is created again on Vito with the same name, user and password, so the configuration of the application stays as it is.";
        }

        $lines = [...$lines, 'Settings in SpinupWP recorded: '.($items->map(fn (SetupItem $item) => SetupAudit::CATALOG[$item->key]['label'] ?? $item->key)->implode(', ') ?: 'nothing beyond the defaults').'.',
        ];

        if ($probe) {
            $lines[] = 'PHP as it runs: '.collect($probe['ini'])->map(fn ($value, $key) => "{$key}={$value}")->implode(', ').", pm={$probe['pm']} with {$probe['children']} processes, ".count($probe['modules']).' extensions.';
            $lines[] = $probe['crontab'] === '' ? 'The site user has no cron entries.' : 'Cron entries of the site user: '.(substr_count($probe['crontab'], "\n") + 1).'.';
        } else {
            $lines[] = '! The PHP settings in effect could not be read from the running site. Compare them with the configuration backup after the move.';
        }

        return implode("\n", [...$lines, "Kept on this machine in {$directory}/setup.json."]);
    }

    /**
     * The same for a site on a Forge server. Forge runs every site as one user, which this machine logs in as; what
     * the site uses was read from Forge's API with the inventory.
     */
    private function captureForgeSetup(MigrationStep $step): string
    {
        $site = $step->site;
        $server = $step->sourceServer;
        $user = $site->site_user ?: TransferScript::loginUser(Panel::Forge);

        $this->guardSetup($step, recorded: true);

        // Forge's API does not tell whether Redis runs on the server; Vito can only install it with the server.
        if (! $server->has_redis && str_contains(Process::timeout(30)->run(app(SiteBackup::class)->sshCommand($server, $user)." 'redis-cli ping 2>/dev/null || true'")->output(), 'PONG')) {
            $server->forceFill(['has_redis' => true])->save();
        }

        $database = app(DatabaseDiscovery::class)->fromEnv($site, $server);
        $site->fill(['database_name' => $database['name'] ?? $site->database_name])->save();
        $step->mergeMeta(['database' => $database]);

        $live = TransferScript::livePath(Panel::Forge, $site);
        $webRoot = $live.(trim((string) $site->public_folder, '/') === '' ? '' : '/'.trim((string) $site->public_folder, '/'));
        $probe = rescue(fn () => app(VitoSiteSetup::class)->probe($site, $server, $webRoot, $user), null, report: false);

        // Forge runs all sites as one user, so that user's crontab belongs to the server, not to this site. What
        // the site itself has scheduled in Forge is among its setup and is created again in Vito.
        if ($probe !== null) {
            $probe['crontab'] = '';
        }

        $items = SetupItem::query()->where('site_id', $site->id)->get();
        $directory = SiteBackup::directory($site, $server);

        File::ensureDirectoryExists($directory);
        File::put("{$directory}/setup.json", json_encode([
            'recorded_at' => now()->toIso8601String(),
            'site' => $site->only(['domain', 'additional_domains', 'site_user', 'php_version', 'public_folder', 'is_wordpress', 'https_enabled', 'page_cache_enabled']),
            'setup' => $items->map(fn (SetupItem $item) => $item->only(['key', 'support', 'detail', 'data']))->all(),
            'running' => $probe,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $step->mergeMeta(['probe' => $probe]);

        $lines = [];

        if ($database) {
            $lines[] = "Database {$database['name']} (user {$database['user']}, {$database['tables']} tables), from .env. It is created again on Vito with the same name, user and password.";
        }

        $release = app(ReleaseDeployment::class)->inspectForge($server, $site);
        $step->mergeMeta(['release' => $release]);

        if ($release !== null) {
            $lines[] = 'Zero-downtime deployments: release '.$release['forge_release'].' is live'.($release['commit'] !== '' ? ', at commit '.substr($release['commit'], 0, 7) : '').'. On Vito it becomes the first release; every deployment builds a new one and goes live by switching a link.';
            $lines[] = 'Kept across deployments, as Forge links them into every release: '.($release['shared'] === [] ? 'nothing' : implode(', ', $release['shared'])).'.';

            if ($release['refused'] !== []) {
                $lines[] = '! `composer install` will stop on PHP '.VitoServices::phpVersion().' because of '.implode(', ', $release['refused']).'. The site comes over with the dependencies it has and runs, but no deployment gets through until these packages were updated in the repository.';
            }
        }

        $facts = app(SiteBackup::class)->facts($server, $user, TransferScript::sitePath(Panel::Forge, $site), $site, $database);
        $step->mergeMeta(['measured' => $facts]);
        $lines[] = 'On the server: '.number_format($facts['files']).' files ('.bytes($facts['bytes']).', older releases included)'.($facts['tables'] > 0 ? ", database with {$facts['tables']} tables that can be read." : ', no database.');

        // Applications in Docker: the images their containers were made from are written to files now, while the
        // site runs, so that the time it is offline is not spent on that.
        if (DockerApps::projects($site) !== []) {
            $saved = app(DockerApps::class)->saveImages($server, $site);
            $step->mergeMeta(['docker' => ['projects' => DockerApps::projects($site), 'images' => $saved['images']]]);
            $lines = [...$lines, ...$saved['lines']];
        }

        if (filled($proxy = SetupItem::query()->where('site_id', $site->id)->where('key', 'reverse_proxy')->value('data')['target'] ?? null)) {
            if ($probe === null) {
                throw new RuntimeException("The settings {$site->domain} runs with could not be read on {$server->name}.");
            }

            // Recorded with the settings the site runs with, which is what its vhost on Vito is written from.
            $probe['proxy'] = $proxy;
            $step->mergeMeta(['probe' => $probe]);
            $lines[] = "The vhost passes requests on to {$proxy}; the vhost on Vito does the same, with the rules of the old one.";
        }

        if (($custom = SetupItem::query()->where('site_id', $site->id)->where('key', 'custom_vhost')->value('data')) !== null) {
            if ($probe === null) {
                throw new RuntimeException("The settings {$site->domain} runs with could not be read on {$server->name}.");
            }

            // Recorded with the settings the site runs with, which is what its vhost on Vito is written from.
            $probe = [...$probe, 'custom_vhost' => true, 'omit' => $custom['omit'] ?? [], 'zones' => HostExtras::siteZones(HostExtras::of($server)['zones'], TransferScript::sitePath(Panel::Forge, $site))];
            $step->mergeMeta(['probe' => $probe]);
            $lines[] = 'The vhost holds rules of its own ('.(implode(', ', $custom['locations'] ?? []) ?: 'no own locations').'); they are taken over, with PHP at the pool of the site on Vito.'
                .(($custom['omit'] ?? []) ? ' Left out as no longer needed: locations that name '.implode(', ', $custom['omit']).'.' : '');
        }

        // A pool of PHP somebody made beside the one of Forge: its file is needed, and only root reads it there.
        foreach (SetupItem::query()->where('site_id', $site->id)->where('key', 'php_pool')->value('data')['sockets'] ?? [] as $socket) {
            $name = preg_quote((string) preg_replace('#^/var/run/#', '/run/', $socket), '#');
            $readable = Process::timeout(30)->run(app(SiteBackup::class)->sshCommand($server, $user).' '.escapeshellarg('for f in /etc/php/*/fpm/pool.d/*.conf ~/.vito-migrator/etc/php/*/fpm/pool.d/*.conf; do [ -r "$f" ] && grep -lE "^\s*listen\s*=\s*(/var)?'.str_replace('#', '\#', $name).'\s*$" "$f"; done 2> /dev/null | head -n 1'))->output();

            if (trim($readable) === '') {
                throw new StepBlocked("The vhost of {$site->domain} hands requests to a PHP pool of its own at {$socket}. Its file holds the settings and the environment of that pool, and only root can read it on {$server->name}. ".VitoSiteSetup::poolCommand($server).' Then run this step again.');
            }

            $lines[] = "A PHP pool of its own listens at {$socket}; its file can be read and is set up on Vito again, running as the user that owns the code it serves.";
        }

        // What the application keeps in the Redis of this server, which a stand-in does not have.
        $state = rescue(fn () => app(LocalState::class)->facts($server, Panel::Forge, $live, $user, preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? "php{$site->php_version}" : 'php'), null, report: false);
        $step->mergeMeta(['state' => $state]);

        if ($state !== null) {
            $where = fn (?array $redis, string $driver): string => $redis !== null ? "Redis database {$redis['db']}".(in_array($redis['host'], ['127.0.0.1', 'localhost', '::1'], true) ? ' of this server' : " on {$redis['host']}") : ($driver !== '' ? "the driver \"{$driver}\"" : 'nowhere');
            $lines[] = 'Laravel application. Sessions: '.$where($state['session']['redis'] ?? null, (string) ($state['session']['driver'] ?? '')).'. Queue: '.$where($state['queue']['redis'] ?? null, (string) ($state['queue']['driver'] ?? '')).'. Cache: '.$where($state['cache']['redis'] ?? null, (string) ($state['cache']['driver'] ?? '')).'.'
                .(($state['session']['driver'] ?? '') === 'memcached' ? ' ! Sessions in memcached are not handed over to another server: who is signed in signs in again after a move.' : '')
                .(($state['maintenance'] ?? 'file') !== 'file' ? ' ! Maintenance mode is kept in "'.$state['maintenance'].'", not in a file: it cannot be switched on for one server alone.' : '');
        }

        $lines[] = 'Settings in Forge: '.($items->map(fn (SetupItem $item) => SetupAudit::CATALOG[$item->key]['label'] ?? $item->key)->implode(', ') ?: 'nothing beyond the defaults').'.';
        $lines[] = $probe
            ? 'PHP as it runs: '.collect($probe['ini'])->map(fn ($value, $key) => "{$key}={$value}")->implode(', ').", pm={$probe['pm']} with {$probe['children']} processes, ".count($probe['modules']).' extensions.'
            : '! The PHP settings in effect could not be read from the running site. Compare them with the configuration backup after the move.';

        return implode("\n", [...$lines, "Kept on this machine in {$directory}/setup.json."]);
    }

    /**
     * Save the site to this machine while it keeps running. This shows that the backup works and how long it takes;
     * the copy the site is restored from is taken again once the site is offline.
     */
    private function backupSite(MigrationStep $step): string
    {
        // A rehearsal that was taken a few hours ago, for an earlier plan, does not have to travel again.
        $existing = SiteBackup::manifest($step->site, $step->sourceServer);

        if ($existing !== null && Carbon::parse($existing['taken_at'])->gt(now()->subHours(12)) && SiteBackup::isIntact($step->site, $step->sourceServer)) {
            return $this->describeBackup($existing)."\nThis backup from ".Carbon::parse($existing['taken_at'])->diffForHumans().' is on this machine already and was kept. Reopen and run the step again after 12 hours for a fresh one.';
        }

        $manifest = app(SiteBackup::class)->take($step->site, $step->sourceServer, final: false, database: $this->captureOf($step)?->metaValue('database'));

        return $this->describeBackup($manifest)."\nThe sites will be offline at least this long for the last backup, plus the rebuild and the restore.";
    }

    /**
     * From here on the sites of the server are offline until they are restored on the rebuilt server.
     */
    private function takeOffline(MigrationStep $step): string
    {
        $server = $step->targetServer;

        $open = MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('source_server_id', $server->id)
            ->whereIn('type', [StepType::CaptureSetup, StepType::BackupSite])->whereNot('status', StepStatus::Done)->with('site')->get();

        if ($open->isNotEmpty()) {
            throw new StepBlocked('Record the settings'.($step->plan->strategy->usesVolume() ? '' : ' and rehearse the backup').' of every site first. Open: '.$open->map(fn (MigrationStep $open) => $open->site->domain)->unique()->implode(', ').'.');
        }

        // A site that has to stay reachable goes offline here only once its stand-in answers for it.
        $away = MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('source_server_id', $server->id)->where('target_server_id', '!=', $server->id)
            ->whereIn('type', [StepType::SwitchDns, StepType::EnableSsl])->whereNot('status', StepStatus::Done)->with(['site', 'targetServer'])->get();

        if ($away->isNotEmpty()) {
            throw new StepBlocked('These sites have to stay reachable and are not answered by their stand-in yet: '.$away->map(fn (MigrationStep $open) => "{$open->site->domain} (on {$open->targetServer->name})")->unique()->implode(', ').'. Finish their steps first.');
        }

        $backup = app(SiteBackup::class);
        $sites = Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get();

        // The images that were saved have to be the ones the containers run from now: an update of an application
        // since then would start from an image that is not on the volume.
        if ($sites->contains(fn (Site $site) => DockerApps::projects($site) !== [])) {
            $now = app(ServerProbe::class)->read($server)['docker'] ?? throw new StepBlocked("{$server->name} did not tell which containers run on it. Nothing was stopped.");
            $running = collect($now['projects'])->flatMap(fn (array $project) => array_column($project['containers'], 'image_id'))->unique();
            $saved = $sites->flatMap(fn (Site $site) => array_column($this->captureOf($step, $site)?->metaValue('docker')['images'] ?? [], 'id'))->unique();

            if ($running->diff($saved)->isNotEmpty() || count($now['projects']) !== $sites->sum(fn (Site $site) => count(DockerApps::projects($site)))) {
                throw new StepBlocked('The containers on '.$server->name.' are not the ones that were recorded: an application was updated or added since. Sync the inventory, reopen "Record the settings" of the sites with Docker and run it again. Nothing was stopped.');
            }
        }

        return $sites
            ->map(fn (Site $site) => DockerApps::projects($site) !== [] ? app(DockerApps::class)->takeOffline($server, $site) : $backup->takeOffline($site, $server))
            ->implode("\n");
    }

    /**
     * Save every site of the server again now that it is offline, one site per run.
     */
    private function finalBackup(MigrationStep $step): string
    {
        $server = $step->targetServer;
        $offlineSince = $step->sibling(StepType::TakeOffline)->completed_at;
        $sites = Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get();
        $open = $sites->reject(fn (Site $site) => SiteBackup::isFinal($site, $server, $offlineSince))->values();

        if ($open->isNotEmpty()) {
            $manifest = app(SiteBackup::class)->take($open[0], $server, final: true, database: $this->captureOf($step, $open[0])?->metaValue('database'));

            if ($open->count() > 1) {
                throw new StepNotReady($this->describeBackup($manifest)."\n".($sites->count() - $open->count() + 1)." of {$sites->count()} sites are saved. Run the step again for the next one.");
            }
        }

        return $sites->map(fn (Site $site) => $this->describeBackup(SiteBackup::manifest($site, $server)))->implode("\n")
            ."\nEvery site is saved in its last state. The server can be rebuilt.";
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function describeBackup(array $manifest): string
    {
        return sprintf(
            '%s: %s files (%s, archive %s)%s, saved in %s.',
            $manifest['domain'],
            number_format($manifest['files']['count']),
            bytes($manifest['files']['bytes']),
            bytes($manifest['files']['archive_bytes']),
            $manifest['database']['saved'] ? ", database with {$manifest['database']['tables']} tables (".bytes($manifest['database']['archive_bytes']).')' : ', no database',
            $manifest['seconds'] < 120 ? "{$manifest['seconds']} seconds" : round($manifest['seconds'] / 60).' minutes',
        );
    }

    /**
     * Bring the site back from this machine onto its rebuilt server.
     */
    private function restoreSite(MigrationStep $step): string
    {
        $site = $step->site;
        $created = $step->sibling(StepType::CreateSite);
        $path = TransferScript::sitePath(Panel::Vito, $site, $created->metaValue('path'));
        $user = $created->metaValue('user', $site->systemUser());

        // Vito creates the user, the directory and, for a site from a repository, the clone in the background.
        $status = strtolower((string) (collect(VitoClient::make()->sites($step->targetServer))->firstWhere('id', $created->metaValue('remote_id'))['status'] ?? ''));

        if (str_contains($status, 'fail')) {
            throw new RuntimeException("Vito could not install the site ({$status}). Look at the logs of the site in Vito, repair or delete it there, and run \"Create site\" again if it had to be deleted.");
        }

        if ($status !== 'ready') {
            throw new StepNotReady('Vito is still installing the site'.($status ? " (status: {$status})" : '').'. Check again in a minute.');
        }

        $database = $created->metaValue('database', $user);

        $volume = null;

        $standIn = $this->standInLeg($step) === 'out';

        if ($standIn) {
            // On a stand-in the copy lies where a volume would be mounted, laid out the same way.
            $copy = $step->sibling(StepType::CopyLive);
            $copied = $copy?->status === StepStatus::Done ? ($copy->metaValue('copied')[$site->domain] ?? null) : null;
            $volume = ['mount' => VolumeTransfer::MOUNT, 'files' => ($copied ?? throw new StepBlocked("{$site->domain} was not copied to {$step->targetServer->name}."))['files'], 'tables' => 0];
        } elseif ($step->plan->strategy->usesVolume()) {
            $server = $this->serverStep($step, StepType::CopyToVolume);
            $copied = $server?->metaValue('copied')[$site->domain] ?? throw new StepBlocked("{$site->domain} was not copied to the volume.");

            if ($this->serverStep($step, StepType::MountVolume)?->status !== StepStatus::Done) {
                throw new StepBlocked('Attach the volume to the rebuilt server first.');
            }

            $volume = ['mount' => VolumeTransfer::MOUNT, 'files' => $copied['files'], 'tables' => $this->serverStep($step, StepType::DumpDatabases)?->metaValue('dumps')[$site->domain]['tables'] ?? 0];
        }

        $restored = app(SiteBackup::class)->restore(
            $site, $step->sourceServer, $step->targetServer, $path, $user,
            $database, $created->metaValue('database_user', $database), (string) $created->metaValue('database_password'),
            keepGitConfig: (bool) $created->metaValue('git'),
            volume: $volume,
            shared: $this->captureOf($step)?->metaValue('release')['shared'] ?? null,
            forgeRelease: $this->captureOf($step)?->metaValue('release')['forge_release'] ?? null,
            sources: $this->captureOf($step)?->metaValue('release')['sources'] ?? [],
        );

        if ($standIn) {
            return "Restored {$restored['files']} files to {$path} on the stand-in server, from the copy made while the site runs. {$step->sourceServer->name} still answers for the site.";
        }

        // The site lives in Vito from here on; SpinupWP no longer knows it.
        $site->fill(['spinupwp_id' => null, 'vito_id' => $created->metaValue('remote_id')])->save();

        // An application in Docker starts once its files are in place; its volumes and images came with the server.
        $projects = $this->captureOf($step)?->metaValue('docker')['projects'] ?? [];
        $started = $volume !== null && $projects !== []
            ? app(DockerApps::class)->start($step->targetServer, $site, $projects, $path, TransferScript::sitePath($step->source_panel, $site), $this->sitePaths($step->targetServer))
            : [];

        if ($started !== []) {
            // The backups of the sites save their directories; what a database in a container holds is dumped
            // into them every night. The dumps of every project are taken by one program, scheduled once.
            // Only where a container holds a database there is something to dump.
            $databases = collect($projects)->flatMap(fn (array $project) => $project['containers'])->contains(fn (array $container) => preg_match('/postgres|pgvector|postgis|timescale|mysql|mariadb|percona/i', (string) $container['image']) === 1);

            if (! $databases) {
                return implode("\n", ["Restored {$restored['files']} files to {$path} from the volume.", ...$started]);
            }

            $started[] = app(DockerApps::class)->installDumps($step->targetServer);
            $mount = $this->serverStep($step, StepType::MountVolume);

            if ($mount !== null && ! $mount->metaValue('docker_dumps')) {
                VitoClient::make()->createCronJob($step->targetServer, 'root', '/usr/local/bin/vito-docker-dumps > /dev/null', '30 0 * * *');
                $mount->mergeMeta(['docker_dumps' => true]);
                $mount->save();
            }

            return implode("\n", ["Restored {$restored['files']} files to {$path} from the volume.", ...$started, 'Docker: the dumps are scheduled in Vito as a cron job of root at 00:30.']);
        }

        return "Restored {$restored['files']} files and {$restored['tables']} database tables to {$path}".($volume ? ' from the volume' : '').'; the database credentials of the new server are in the configuration of the site.';
    }

    /**
     * Where the directory of every site of a server was on its old panel, and where it is on Vito.
     *
     * @return array<string, string>
     */
    private function sitePaths(Server $server): array
    {
        $panel = MigrationStep::query()->where('target_server_id', $server->id)->where('type', StepType::CaptureSetup)->latest('id')->value('source_panel') ?? Panel::Forge;

        return Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get()
            ->mapWithKeys(fn (Site $site) => [TransferScript::sitePath($panel instanceof Panel ? $panel : Panel::from($panel), $site) => TransferScript::sitePath(Panel::Vito, $site)])->all();
    }

    /**
     * The step of the given type that belongs to the server of a site step, in the same plan.
     */
    private function serverStep(MigrationStep $step, StepType $type): ?MigrationStep
    {
        return MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', $type)->where('target_server_id', $step->target_server_id)->whereNull('site_id')->first();
    }

    private function volumeOf(MigrationStep $step): ?int
    {
        return $this->serverStep($step, StepType::CreateVolume)?->metaValue('volume_id');
    }

    /**
     * Take the volume off the server and wait until Hetzner has done so.
     */
    private function detachVolume(HetznerClient $client, Server $server, int $volumeId): void
    {
        if (($client->volume($server, $volumeId)['server'] ?? null) === null) {
            return;
        }

        $client->volumeAction($server, $volumeId, 'detach');

        retry(20, fn () => ($client->volume($server, $volumeId)['server'] ?? null) === null ? true : throw new RuntimeException('Hetzner did not detach the volume.'), 3000);
    }

    /**
     * Create the volume the sites are parked on, next to the server, and attach it. The server keeps running;
     * a volume that is attached and not mounted changes nothing on it.
     */
    private function createVolume(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $client = HetznerClient::make();
        $volumeId = $step->metaValue('volume_id');

        if ($volumeId === null) {
            $sites = Site::query()->where('current_server_id', $server->id)->get();
            $measured = MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CaptureSetup)
                ->whereIn('site_id', $sites->pluck('id'))->get()->sum(fn (MigrationStep $capture) => $capture->metaValue('measured')['bytes'] ?? 0);
            // What Docker keeps outside the directories of the sites travels too: its volumes and the saved images.
            $measured += array_sum(array_column(DockerApps::of($server)['volumes'] ?? [], 'bytes'))
                + MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CaptureSetup)->whereIn('site_id', $sites->pluck('id'))->get()
                    ->flatMap(fn (MigrationStep $capture) => $capture->metaValue('docker')['images'] ?? [])->unique('file')->sum('bytes');
            // And what the caches of the web server hold.
            $measured += array_sum(array_column(HostExtras::serverZones(HostExtras::of($server)['zones']), 'bytes'))
                + (HostExtras::of($server)['software']['fonts']['bytes'] ?? 0) + (HostExtras::of($server)['software']['browsers'] ?? 0);
            // Room for the sites as they were measured when their settings were recorded, their dumps, the configuration and growth since.
            $gigabytes = max(10, (int) ceil(max($measured, (int) $server->disk_used / 2) * 1.3 / 1024 ** 3) + 3);

            $volume = $client->createVolume($server, 'vito-migrator-'.Str::slug($server->name), $gigabytes);
            $volumeId = $volume['id'];
            $step->mergeMeta(['volume_id' => $volumeId, 'gigabytes' => $gigabytes]);
            $step->save();
        }

        $attachedTo = $client->volume($server, $volumeId)['server'] ?? null;

        if ($attachedTo === null) {
            if (! $step->metaValue('attaching')) {
                $client->volumeAction($server, $volumeId, 'attach', ['server' => $server->hetzner_id, 'automount' => false]);
                $step->mergeMeta(['attaching' => true]);
                $step->save();
            }

            throw new StepNotReady("Hetzner is attaching volume #{$volumeId}. Check again in a moment.");
        }

        return "Volume #{$volumeId} with {$step->metaValue('gigabytes')} GB is attached to {$server->name}, not mounted, and protected against deletion. It is billed by Hetzner until the last step of this server deletes it.";
    }

    /**
     * Every site writes the dump of its database next to its files, as its own user. A database cannot be read
     * from a disk that is not running, which is all the rescue system sees.
     */
    private function dumpDatabases(MigrationStep $step): string
    {
        $server = $step->targetServer;
        $transfer = app(VolumeTransfer::class);
        $dumps = $step->metaValue('dumps') ?? [];
        $lines = [];

        foreach (Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get() as $site) {
            if (! array_key_exists($site->domain, $dumps)) {
                $dumps[$site->domain] = $transfer->dump($site, $server, $this->captureOf($step, $site)?->metaValue('database'));
                $step->mergeMeta(['dumps' => $dumps]);
                $step->save();
            }

            $lines[] = $dumps[$site->domain] === null
                ? "{$site->domain}: no database on this server."
                : "{$site->domain}: {$dumps[$site->domain]['tables']} tables, ".bytes($dumps[$site->domain]['bytes']).'.';
        }

        // Databases that run in containers are dumped as a second copy, then every container stops: the volumes
        // are copied from the disk and nothing may write to them from here on.
        $stopped = $step->metaValue('docker_stopped') ?? [];

        foreach (Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get()->filter(fn (Site $site) => DockerApps::projects($site) !== []) as $site) {
            if (! array_key_exists($site->domain, $stopped)) {
                $stopped[$site->domain] = app(DockerApps::class)->dumpAndStop($server, $site);
                $step->mergeMeta(['docker_stopped' => $stopped]);
                $step->save();
            }

            $lines = [...$lines, ...$stopped[$site->domain]];
        }

        return implode("\n", [...$lines, 'The dumps lie next to the files of each site and are copied to the volume with them.']);
    }

    /**
     * Boot the rescue system, let it copy the sites and the configuration to the volume, and check what arrived.
     * Run again while it answers "in progress".
     */
    private function copyToVolume(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $client = HetznerClient::make();
        $transfer = app(VolumeTransfer::class);
        $volumeId = $this->volumeOf($step) ?? throw new StepBlocked('The volume was not created from here.');
        $sites = Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get();
        $state = $step->metaValue('copy');

        if ($state === null) {
            $key = collect(['id_ed25519.pub', 'id_rsa.pub'])->map(fn (string $file) => ($_SERVER['HOME'] ?? getenv('HOME'))."/.ssh/{$file}")->first(fn (string $path) => is_file($path))
                ?? throw new StepBlocked('This machine has no public SSH key in ~/.ssh.');

            // A clean shutdown, not a reset: the disk is read afterwards.
            $client->action($server, 'enable_rescue', ['type' => 'linux64', 'ssh_keys' => [$client->sshKeyId($server, (string) file_get_contents($key), 'vito-migrator')]]);
            $client->action($server, 'reboot');
            $step->mergeMeta(['copy' => 'booting']);
            $step->save();

            throw new StepNotReady('The server is booting into the Hetzner rescue system, which only the key of this machine can log in to. Check again in a minute.');
        }

        if ($state === 'booting') {
            if (! $transfer->inRescue($server)) {
                throw new StepNotReady('The rescue system is still booting. Check again in a minute.');
            }

            $transfer->startCopy($server, $sites, $volumeId);
            $step->mergeMeta(['copy' => 'copying']);
            $step->save();

            throw new StepNotReady('The rescue system is copying the sites and the configuration to the volume. Check again in a few minutes.');
        }

        $progress = $transfer->copyState($server);

        if ($progress['state'] === 'running') {
            throw new StepNotReady('Still copying. '.count($progress['sites'])." of {$sites->count()} sites are on the volume. Check again in a few minutes.");
        }

        if ($progress['state'] !== 'done') {
            // The next run starts the copy again; rsync continues where it stopped.
            $step->mergeMeta(['copy' => 'booting']);
            $step->save();

            throw new RuntimeException('The copy to the volume did not finish: '.Str::limit(Str::afterLast("\n".$progress['log'], "\n"), 300));
        }

        $dumps = $this->serverStep($step, StepType::DumpDatabases)?->metaValue('dumps') ?? [];
        $lines = [];

        foreach ($sites as $site) {
            $copied = $progress['sites'][$site->domain] ?? throw new RuntimeException("{$site->domain} was not copied to the volume.");
            $dump = $dumps[$site->domain] ?? null;

            // A site without a single file is only accepted when it was measured that way while it was running.
            $knownEmpty = (MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('type', StepType::CaptureSetup)
                ->where('site_id', $site->id)->first()?->metaValue('measured')['files'] ?? null) === 0;

            if ($copied['files'] < $copied['source'] || ($copied['files'] === 0 && ! $knownEmpty)) {
                throw new RuntimeException("The volume holds {$copied['files']} files of {$site->domain}, the disk of the server {$copied['source']}.");
            }

            if ($dump !== null && $copied['dump'] !== $dump['bytes']) {
                throw new RuntimeException("The database dump of {$site->domain} on the volume has {$copied['dump']} bytes, the one the site wrote {$dump['bytes']}.");
            }

            $lines[] = "{$site->domain}: ".number_format($copied['files']).' files'.($dump ? ", database with {$dump['tables']} tables" : ', no database').'.';
        }

        // What Docker held outside the directories of the sites: every volume and every image that was saved.
        if (($docker = DockerApps::of($server)) !== null && $docker['projects'] !== []) {
            foreach ($docker['volumes'] as $volume) {
                $copied = $progress['volumes'][$volume['name']] ?? throw new RuntimeException("The Docker volume {$volume['name']} was not copied to the volume.");

                if ($copied['files'] < $copied['source']) {
                    throw new RuntimeException("The volume holds {$copied['files']} files of the Docker volume {$volume['name']}, the disk of the server {$copied['source']}.");
                }
            }

            $images = $sites->flatMap(fn (Site $site) => $this->captureOf($step, $site)?->metaValue('docker')['images'] ?? [])->unique('file');

            foreach ($images as $image) {
                if (($progress['images'][$image['file']] ?? null) !== $image['bytes']) {
                    throw new RuntimeException("The image {$image['reference']} did not arrive on the volume as it was saved.");
                }
            }

            $lines[] = 'Docker: '.count($docker['volumes']).' volumes ('.number_format(array_sum(array_column($progress['volumes'], 'files'))).' files) and '.$images->count().' images ('.bytes($images->sum('bytes')).').';
        }

        $extras = HostExtras::of($server);

        foreach (HostExtras::caches($extras['zones']) as $index => $cache) {
            $copied = $progress['caches'][$index] ?? null;

            // A cache directory that is not there has nothing to bring along; one that is has to arrive whole.
            if ($copied !== null && $copied['files'] < $copied['source']) {
                throw new RuntimeException("The volume holds {$copied['files']} files of the cache {$cache}, the disk of the server {$copied['source']}.");
            }

            if ($copied !== null) {
                $lines[] = "Web server: the cache {$cache} with ".number_format($copied['files']).' files.';
            }
        }

        // Fonts installed by hand belong to no package: what is not on the volume is gone with the old disk.
        if (($extras['software']['fonts']['files'] ?? 0) > 0) {
            $fonts = $progress['fonts'] ?? null;

            if ($fonts === null || $fonts['files'] < $fonts['source'] || $fonts['files'] === 0) {
                throw new RuntimeException('The fonts in /usr/local/share/fonts ('.$extras['software']['fonts']['files'].' files when the server was read) are not complete on the volume'.($fonts ? ": {$fonts['files']} of {$fonts['source']}." : '.'));
            }

            $lines[] = 'Fonts installed by hand: '.number_format($fonts['files']).' files.';
        }

        $mail = InboundMail::of($server);

        if ($mail !== null) {
            $lines[] = 'Mail: the configuration of Postfix and '.(int) $progress['mail'].' waiting messages.';
        }

        $transfer->downloadConfiguration($server);
        $lines[] = ConfigBackup::verify($server);

        // Kept with the step: the rebuilt server is restored from this, whatever the inventory says by then.
        $step->mergeMeta(['copy' => 'done', 'copied' => $progress['sites'], 'docker' => $docker, 'mail' => $mail, 'extras' => $extras]);
        $step->save();

        // A server that accepts mail would accept it again once its own system runs, and lose it with the rebuild.
        // It stays in the rescue system, where nothing of it runs; mail servers that send to it try again later.
        if ($mail !== null) {
            return implode("\n", [...$lines, 'Everything is on the volume and was checked against the disk of the server. The server stays in the rescue system until it is rebuilt, so that it accepts no mail it would lose; the sites stay offline.']);
        }

        // Back to its own system, so the server is as it was, with its sites still offline, should the rebuild wait.
        $client->action($server, 'reboot');

        return implode("\n", [...$lines, 'Everything is on the volume and was checked against the disk of the server. The server is booting its own system again; the sites stay offline.']);
    }

    /**
     * Attach the volume to the rebuilt server and mount it read-only, for root only.
     */
    private function mountVolume(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $client = HetznerClient::make();
        $volumeId = $this->volumeOf($step) ?? throw new StepBlocked('The volume was not created from here.');

        if (($client->volume($server, $volumeId)['server'] ?? null) === null) {
            if (! $step->metaValue('attaching')) {
                $client->volumeAction($server, $volumeId, 'attach', ['server' => $server->hetzner_id, 'automount' => false]);
                $step->mergeMeta(['attaching' => true]);
                $step->save();
            }

            throw new StepNotReady("Hetzner is attaching volume #{$volumeId}. Check again in a moment.");
        }

        app(VolumeTransfer::class)->mount($server, $volumeId);

        // Forge servers carry settings of the web server that belong to no site.
        $extras = $step->source_panel === Panel::Forge ? rescue(fn () => app(VolumeTransfer::class)->restoreWebServerExtras($server), [], report: false) : [];

        // Software the old panel knew nothing of comes back before the sites that need it.
        $copy = $this->serverStep($step, StepType::CopyToVolume);

        if (($docker = $copy?->metaValue('docker')) !== null && $docker['projects'] !== []) {
            $extras = [...$extras, ...app(DockerApps::class)->restoreServer($server, $docker)];
        }

        if (($mail = $copy?->metaValue('mail')) !== null) {
            $extras = [...$extras, ...app(InboundMail::class)->restore($server, $mail)];

            if (! $step->metaValue('mail_port')) {
                VitoClient::make()->allowPort($server, 'SMTP', 25);
                $step->mergeMeta(['mail_port' => true]);
                $step->save();
            }

            $extras[] = 'Mail: port 25 is open in the firewall, as a rule in Vito.';
        }

        if ($step->source_panel === Panel::Forge) {
            $extras = [...$extras, ...app(VolumeTransfer::class)->restoreHome($server, $this->sitePaths($server), $copy?->metaValue('extras')['cron'] ?? [], '/home/'.TransferScript::loginUser($step->source_panel))];
        }

        // Tools, zones of the web server with their caches, and the jobs of the old user that belong to no site.
        if (($hand = $copy?->metaValue('extras')) !== null) {
            $extras = [...$extras, ...app(HostExtras::class)->restore($server, $hand, '/home/'.TransferScript::loginUser($step->source_panel))];
            $jobs = array_values(array_filter(HostExtras::schedule($hand['cron'], $this->sitePaths($server), '/home/'.TransferScript::loginUser($step->source_panel)), fn (array $job) => $job['site'] === null));

            if ($jobs !== [] && ! $step->metaValue('user_cron')) {
                foreach ($jobs as $job) {
                    VitoClient::make()->createCronJob($server, $job['user'], $job['command'], $job['expression']);
                }

                $step->mergeMeta(['user_cron' => true]);
                $step->save();
            }

            if ($jobs !== []) {
                $extras[] = count($jobs).' scheduled '.Str::plural('job', count($jobs)).' of the old user '.(count($jobs) === 1 ? 'is a cron job' : 'are cron jobs').' in Vito now, run as '.$jobs[0]['user'].': '.collect($jobs)->map(fn (array $job) => Str::limit($job['command'], 90))->implode('; ').'.';
            }
        }

        return implode("\n", ['The volume is mounted on the rebuilt server at '.VolumeTransfer::MOUNT.', read-only and for root only.', ...$extras]);
    }

    /**
     * Delete the volume once every site was restored from it and looked at. After this the copy on this machine
     * from the rehearsal and the Hetzner snapshot are what is left of the old server.
     */
    private function removeVolume(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $client = HetznerClient::make();
        $volumeId = $this->volumeOf($step) ?? throw new StepBlocked('The volume was not created from here. Delete it in the Hetzner console and mark this step as done.');

        $open = MigrationStep::query()->where('migration_plan_id', $step->migration_plan_id)->where('target_server_id', $server->id)
            ->whereIn('type', [StepType::RestoreSite, StepType::VerifySite])->whereNot('status', StepStatus::Done)->with('site')->get();

        if ($open->isNotEmpty()) {
            throw new StepBlocked('The volume is kept until every site was restored and looked at. Open: '.$open->map(fn (MigrationStep $open) => $open->site->domain)->unique()->implode(', ').'.');
        }

        rescue(fn () => app(VolumeTransfer::class)->unmount($server), report: false);
        $this->detachVolume($client, $server, $volumeId);
        $client->volumeAction($server, $volumeId, 'change_protection', ['delete' => false]);
        Sleep::for(3)->seconds();
        $client->deleteVolume($server, $volumeId);

        return "Volume #{$volumeId} was detached and deleted. It is no longer billed.";
    }

    private function snapshot(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $client = HetznerClient::make();
        $imageId = $step->metaValue('image_id');

        if ($imageId === null) {
            $imageId = $client->snapshot($server, "{$server->name} before Vito rebuild")['image']['id'] ?? null;
            $step->mergeMeta(['image_id' => $imageId]);
            $step->save();
        }

        if ($client->imageStatus($server, $imageId) !== 'available') {
            throw new StepNotReady("Hetzner is creating snapshot #{$imageId}. Check again in a minute.");
        }

        return "Snapshot #{$imageId} is finished. Delete it at Hetzner once the migration is through.";
    }

    private function removeFromPanel(MigrationStep $step): string
    {
        $server = $step->targetServer;
        $this->assertDispensable($step, $server);
        ConfigBackup::verify($server);

        if ($step->source_panel === Panel::Forge) {
            if ($server->forge_id === null) {
                return 'The server is not known to Forge any more.';
            }

            ForgeClient::make()->archiveServer($server->forge_organization, $server->forge_id);
            $server->fill(['forge_id' => null, 'panel' => Panel::Wiped])->save();

            return 'Forge is archiving the server. It is not deleted there, so the machine at Hetzner is kept.';
        }

        if ($server->spinupwp_id === null) {
            return 'The server is not known to SpinupWP any more.';
        }

        try {
            $eventId = SpinupWpClient::make()->deleteServer($server->spinupwp_id);
        } catch (RequestException $exception) {
            if ($exception->response->status() !== 404) {
                throw $exception;
            }

            $server->fill(['spinupwp_id' => null, 'panel' => Panel::Wiped])->save();

            return 'The server was already removed from SpinupWP.';
        }
        $server->fill(['spinupwp_id' => null, 'panel' => Panel::Wiped])->save();

        return "SpinupWP is removing the server (event #{$eventId}). The machine at Hetzner is kept.";
    }

    private function rebuildServer(MigrationStep $step): string
    {
        $server = $this->hetznerServer($step);
        $this->assertDispensable($step, $server);
        ConfigBackup::verify($server);

        $client = HetznerClient::make();
        $protected = (bool) ($client->server($server)['protection']['rebuild'] ?? false);

        // The volume with the copy of the sites is taken off the machine while its disk is overwritten.
        if ($volumeId = $this->volumeOf($step)) {
            $this->detachVolume($client, $server, $volumeId);
        }

        // The typed confirmation of this step is the decision to wipe the server, so its protection is lifted
        // for the rebuild and put back right after.
        if ($protected) {
            $client->action($server, 'change_protection', ['delete' => false, 'rebuild' => false]);
            Sleep::for(5)->seconds();
        }

        // A server never stays unprotected after this step, whether it was protected before or not, and whether
        // Hetzner took the rebuild or refused it.
        try {
            $response = $client->rebuild($server);
        } finally {
            Sleep::for(5)->seconds();
            retry(5, fn () => $client->action($server, 'change_protection', ['delete' => true, 'rebuild' => true]), 3000);
        }

        rescue(fn () => $client->rename($server, Str::slug($server->name)));

        $server->fill(['panel' => Panel::Wiped, 'spinupwp_id' => null, 'forge_id' => null, 'ssh_port' => 22, 'ubuntu_version' => Str::after($client->image(), 'ubuntu-'), 'disk_used' => null])->save();

        $password = $response['root_password'] ?? null;
        $step->mergeMeta(['root_password' => $password]);

        return "Hetzner is rebuilding the server with {$client->image()}. It keeps the IP {$server->ip_address}."
            .' Delete and rebuild protection are switched on at Hetzner.';
    }

    /**
     * Switch on what Vito's Security page offers, right after the installation: SSH with keys only and no root
     * login. The same drop-in files are written that Vito writes, so its Security page shows them as enabled.
     * Vito has no API for this page. ufw and fail2ban are installed with the server.
     */
    private function harden(Server $server): string
    {
        $user = TransferScript::loginUser(Panel::Vito);
        $script = <<<'BASH'
        set -e
        sudo mkdir -p /etc/ssh/sshd_config.d
        printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\nPubkeyAuthentication yes\n' | sudo tee /etc/ssh/sshd_config.d/00-vito-hardening.conf > /dev/null
        printf 'PermitRootLogin no\n' | sudo tee /etc/ssh/sshd_config.d/00-vito-root-login.conf > /dev/null
        sudo sshd -t && sudo systemctl reload ssh
        echo "password=$(sudo sshd -T | awk '/^passwordauthentication /{print $2}') root=$(sudo sshd -T | awk '/^permitrootlogin /{print $2}') fail2ban=$(systemctl is-active fail2ban) ufw=$(systemctl is-active ufw)"
        BASH;

        // Vito needs a moment to put the key in place.
        $result = retry(6, fn () => Process::timeout(60)->run(['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', '-o', 'StrictHostKeyChecking=accept-new', "{$user}@{$server->ip_address}", $script])->throw(), 10000);
        $state = trim($result->output());

        if ($state !== 'password=no root=no fail2ban=active ufw=active') {
            throw new RuntimeException("The server is not fully hardened: {$state}.");
        }

        return 'Security: SSH accepts keys only, root login is off, ufw and fail2ban are active. Switch on automatic updates on the Security page of the server in Vito; that setting has no API.';
    }

    private function hetznerServer(MigrationStep $step): Server
    {
        $server = $step->targetServer;

        if ($server->hetzner_id === null) {
            throw new StepBlocked($server->hosted_at_hetzner === false
                ? "{$server->name} is not at Hetzner. Do this step at its provider and mark it as done."
                : "{$server->name} is at Hetzner in a project that is not connected. Add the token of that project in the settings and sync, or do this step in the Hetzner console and mark it as done.");
        }

        return $server;
    }

    private function addToVito(MigrationStep $step): string
    {
        $server = $step->targetServer;
        $projectId = $step->plan->vito_project_id;

        if ($projectId === null) {
            throw new StepBlocked('No Vito project was chosen for this plan. Add the server in Vito by hand and mark this step as done, or create the plan again with a project.');
        }

        $client = VitoClient::make();

        $services = VitoServices::fromText((string) $step->metaValue('services', VitoServices::toText(VitoServices::for($server))));

        if ($services === []) {
            throw new StepBlocked('List at least one service to install, one per line as type:name:version.');
        }

        $created = $client->createServer($projectId, [
            'provider' => 'custom',
            'name' => $server->name,
            'os' => 'ubuntu_'.Str::before((string) $server->ubuntu_version, '.'),
            'ip' => $server->ip_address,
            'port' => $server->ssh_port,
            'services' => $services,
        ]);

        $server->fill(['vito_id' => $created['id'], 'vito_project_id' => $projectId, 'vito_status' => $created['status'] ?? 'installing', 'panel' => Panel::Vito])->save();

        return "Vito server #{$created['id']} was created and is being installed.";
    }

    private function waitVitoReady(MigrationStep $step): string
    {
        $server = $step->targetServer;

        if ($server->vito_id === null) {
            throw new StepBlocked('The server was not added to Vito from here. Mark this step as done once Vito shows it as ready.');
        }

        $data = VitoClient::make()->server($server);
        $server->fill(['vito_status' => $data['status'] ?? null])->save();

        if ($server->vito_status === 'installation_failed') {
            throw new RuntimeException('Vito reports that the installation failed. Check the server logs in Vito.');
        }

        if ($server->vito_status !== 'ready') {
            throw new StepNotReady(sprintf('Vito is still installing: %d%% %s. Check again in a few minutes.', $data['progress'] ?? 0, $data['progress_step'] ?? ''));
        }

        // Vito replaces the keys of root during the installation. From here on this machine logs in as the Vito user.
        $key = collect(['id_ed25519.pub', 'id_rsa.pub'])->map(fn (string $file) => ($_SERVER['HOME'] ?? getenv('HOME'))."/.ssh/{$file}")->first(fn (string $path) => is_file($path));
        $deployed = $key !== null && rescue(function () use ($server, $key) {
            VitoClient::make()->deployKey($server, 'vito-migrator '.gethostname(), file_get_contents($key), TransferScript::loginUser(Panel::Vito));

            return true;
        }, false);

        if (! $deployed) {
            throw new RuntimeException('The server is ready in Vito, but the SSH key of this machine could not be deployed for the Vito user. Deploy it in Vito and run this step again; the SSH hardening needs it.');
        }

        return "The server is ready in Vito.\n".$this->harden($server)."\n".$this->protect($server);
    }

    /**
     * Make sure the server is protected against deletion and rebuild at Hetzner, and say what was found. The rebuild
     * switches it back on itself; this looks again once the server is set up, because nothing may stay unlocked.
     */
    private function protect(Server $server): string
    {
        if ($server->hetzner_id === null) {
            return '! This server is in no connected Hetzner project, so its delete and rebuild protection could not be checked. Switch it on at Hetzner.';
        }

        return rescue(function () use ($server) {
            $client = HetznerClient::make();
            $isOn = fn (): bool => ($protection = $client->server($server)['protection'] ?? []) && ($protection['delete'] ?? false) && ($protection['rebuild'] ?? false);

            if ($isOn()) {
                return 'Hetzner: protection against deletion and rebuild is on.';
            }

            retry(5, fn () => $client->action($server, 'change_protection', ['delete' => true, 'rebuild' => true]), 3000);
            Sleep::for(3)->seconds();

            return $isOn()
                ? 'Hetzner: protection against deletion and rebuild was off and is switched on again.'
                : '! Hetzner does not report the protection against deletion and rebuild as on. Switch it on at Hetzner.';
        }, '! The protection against deletion and rebuild could not be checked at Hetzner. Look at the server there.', report: false);
    }
}
