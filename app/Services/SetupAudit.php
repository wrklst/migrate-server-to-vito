<?php

namespace App\Services;

use App\Enums\SetupSupport;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use Illuminate\Support\Str;

/**
 * Records everything a site or server is set up with on its old panel, and whether the migration
 * carries it over. Whatever is not carried over blocks the move until support for it was added
 * or somebody took it on by hand.
 */
class SetupAudit
{
    /**
     * What each kind of setup is, and what the migration does with it.
     *
     * @var array<string, array{label: string, outcome: string}>
     */
    public const array CATALOG = [
        'domains' => ['label' => 'Additional domains', 'outcome' => 'Added to the Vito site as aliases and repointed in DNS. They serve the site directly; redirects between them are left to the application.'],
        'php' => ['label' => 'PHP version', 'outcome' => 'Every site runs on the one PHP version that is set for Vito servers (8.5 unless changed in the settings), whatever version it ran before. Test sites that come from an older version.'],
        'https' => ['label' => 'HTTPS', 'outcome' => "A new Let's Encrypt certificate is requested in Vito after DNS was switched."],
        'database' => ['label' => 'Database', 'outcome' => 'A database and user are created in Vito; the data is copied with the copy commands.'],
        'redis' => ['label' => 'Redis', 'outcome' => 'Redis is installed on the rebuilt server.'],
        'database_server' => ['label' => 'Database server', 'outcome' => 'The same database server is installed, in the same or the next newer version Vito offers.'],
        'cron' => ['label' => 'Scheduled commands', 'outcome' => 'Start on the Vito server right after DNS was switched, with paths adjusted, so nothing runs twice.'],
        'page_cache' => ['label' => 'Nginx page cache', 'outcome' => 'Set up again on the Vito server with the same duration and the same path, cookie and query parameter rules. WordPress sites purge it through the SpinupWP plugin as before; other sites let it expire.'],
        'basic_auth' => ['label' => 'Password protection', 'outcome' => 'The password file is taken from the configuration backup of the server and the whole site asks for it again on Vito. Without that backup the site is not set up.'],
        'git' => ['label' => 'Git deployment', 'outcome' => 'The site is created in Vito from its repository through the source control of the same owner, with the deploy script of the old panel rewritten for Vito (paths, PHP version, no sudo). Push-to-deploy has to be switched on in Vito by hand; that setting has no API.'],
        'workers' => ['label' => 'Background processes of the site', 'outcome' => 'Created as workers of the site in Vito with the last step, once the site is in place, with the same command and number of processes.'],
        'backups' => ['label' => 'Scheduled backups', 'outcome' => 'The plan ends with a step that gives every site a daily backup of its files and its database in Vito, kept as 7 daily, 4 weekly and 12 monthly unless the plugin is set otherwise. It needs the plugin "Backup Policies" in Vito; the old schedule and bucket are not taken over.'],
        'nginx_rules' => ['label' => 'Nginx hardening rules', 'outcome' => 'Written into the vhost on the Vito server: XML-RPC and PHP in the uploads directory are blocked where they were.'],
        'domain_redirects' => ['label' => 'Domain redirects', 'outcome' => 'Additional domains redirect to the main domain on Vito as they did. A redirect to anywhere else is not recreated.'],
        'redirect_rules' => ['label' => 'Redirect rules', 'outcome' => 'Path redirects configured in the panel are not recreated.'],
        'disabled' => ['label' => 'Disabled site', 'outcome' => 'The site is switched off on the old panel; after the move it would be live.'],
        'unknown_database' => ['label' => 'Database unknown', 'outcome' => 'The old panel does not tell which database the site uses. Where a server is rebuilt in place, recording the settings of the site finds it in the configuration of the application.'],
        'zero_downtime' => ['label' => 'Zero-downtime deployments', 'outcome' => 'The site is created in Vito from its repository as a site that is updated in place, and the deploy script is rewritten for that. Deployments are no longer free of downtime unless modern deployment is switched on for the site in Vito.'],
        'wildcards' => ['label' => 'Wildcard subdomains', 'outcome' => 'The vhost on Vito answers for every name below the domain, as before, with the certificate the site had; every record of the zone that led to the old server follows the site when DNS is switched. Such a certificate is issued through DNS only and does not renew by itself: `php artisan migrator:certificate <domain>` issues a new one.'],
        'php_pool' => ['label' => 'PHP pool of its own', 'outcome' => 'A PHP-FPM pool somebody made beside the one of the panel is set up on Vito again, at the same socket, with its settings and environment, running as the user that owns the code it serves. On a Forge server only root can read its file: the plan asks for one command with sudo that makes it readable for the copy.'],
        'web_server_extras' => ['label' => 'Web server: files and servers of its own', 'outcome' => 'Files somebody put beside the configuration of the web server (lists of addresses, maps, settings for every site) are put on the new server again, and a server that turns away requests for names no site answers for is written again.'],
        'runtime' => ['label' => 'Non-PHP application', 'outcome' => 'The site is created as a PHP site, which does not run this kind of application.'],
        'maintenance' => ['label' => 'Maintenance mode', 'outcome' => 'The site is in maintenance mode on the old panel.'],
        'background_processes' => ['label' => 'Background processes without a site', 'outcome' => 'Processes that do not run in the directory of a site on the same server are not recreated: they belong to a site that lives elsewhere, or to software that was installed by hand.'],
        'server_cron' => ['label' => 'Server-wide scheduled jobs', 'outcome' => 'Scheduled jobs that do not belong to a site on the same server are not recreated: they run scripts or software that was installed on the old machine by hand.'],
        'postgres' => ['label' => 'PostgreSQL', 'outcome' => 'The copy commands only export and import MySQL and MariaDB databases.'],
        'timezone' => ['label' => 'Server timezone', 'outcome' => 'Set on the rebuilt server by the command that also authorizes the Vito key.'],
        'docker' => ['label' => 'Docker', 'outcome' => 'Docker is installed on the rebuilt server. Every image a container was made from travels as a file, and every named volume is copied as it is, so the applications start from what they had without asking a registry.'],
        'docker_app' => ['label' => 'Application in Docker', 'outcome' => 'The Compose project comes back in the directory of the site on Vito and is started there once its volumes and images are in place. Its containers stop before the copy and do not start by themselves on the old server again.'],
        'reverse_proxy' => ['label' => 'Vhost passes requests on', 'outcome' => 'A vhost that hands every request to an application does the same on Vito, with the rules the old vhost had for it (headers, rewrites of responses, redirects). A vhost that runs PHP and passes only some addresses on is not carried over yet.'],
        'inbound_mail' => ['label' => 'Mail server that accepts mail', 'outcome' => 'Postfix is installed on the rebuilt server with the configuration, the lookup tables and the delivery programs of the old one, mail that was still waiting is taken along, and port 25 is opened in the firewall through Vito.'],
        'user_cron' => ['label' => 'Scheduled jobs of the panel user', 'outcome' => 'What the one user of the old server had in its own crontab becomes cron jobs in Vito: jobs that run something in the directory of a site as root, with the directory named where it is now, the others as the user that manages the server. They start when the volume is attached, or with the last step of their site.'],
        'web_server_zones' => ['label' => 'Caches and limits of the web server', 'outcome' => 'Cache and rate-limit zones that were added to the main configuration of the web server are defined on the new server again, so vhosts that use them load. What a cache holds is copied with the volume, so the first visitors do not wait for everything to be made again.'],
        'tools' => ['label' => 'Packages installed by hand', 'outcome' => 'Packages somebody installed with apt on the old server, such as command line tools that scripts and scheduled jobs call, are installed on the rebuilt server again.'],
        'custom_vhost' => ['label' => 'Vhost with rules of its own', 'outcome' => 'What somebody wrote into the vhost of the site beyond what the panel writes (caches, own locations, rewrites, limits) is taken over as it is; only PHP is pointed at the pool of the site on Vito, and paths name where the site is now. Locations that are marked as no longer needed are left out.'],
        'software' => ['label' => 'Other software on the server', 'outcome' => 'A cache server (memcached), snaps, packages of npm that were installed for everybody, AppArmor profiles that belong to no package, fonts that were put in /usr/local/share/fonts, and the browsers Puppeteer downloaded are put on the rebuilt server again. Browsers move from the home directory of the old user to /opt/puppeteer, and what named the old place names the new one.'],
        'inspected' => ['label' => 'Looked at over SSH', 'outcome' => 'What runs on the server beside what its panel manages was read from the server itself.'],
        'unreadable' => ['label' => 'Could not be inspected', 'outcome' => 'Part of the setup could not be read from the old panel, so it is unknown whether something would be lost.'],
    ];

    /**
     * @param  array<string, mixed>  $data  The site as returned by the SpinupWP API.
     */
    public function spinupWpSite(Site $site, array $data): void
    {
        $items = $this->common($site);

        if ($data['cron']['enabled'] ?? false) {
            $interval = max(1, (int) ($data['cron']['interval'] ?? 5));
            $folder = trim((string) ($data['public_folder'] ?? $site->public_folder), '/');
            $folder = $folder === '' ? '' : "/{$folder}";

            $items[] = $this->item('cron', SetupSupport::Automatic, "WordPress cron every {$interval} minutes", [
                'jobs' => [['command' => "php {path}{$folder}/wp-cron.php > /dev/null 2>&1", 'expression' => "*/{$interval} * * * *"]],
            ]);
        }

        if ($data['page_cache']['enabled'] ?? false) {
            $items[] = $this->item('page_cache', SetupSupport::Automatic, sprintf('Cached for %s%s', $data['page_cache']['duration'] ?? '?', $data['page_cache']['duration_unit'] ?? ''), $data['page_cache']);
        }

        if ($data['basic_auth']['enabled'] ?? false) {
            $items[] = $this->item('basic_auth', SetupSupport::Automatic, 'User '.($data['basic_auth']['username'] ?? '?'), $data['basic_auth']);
        }

        if (filled($data['git']['repo'] ?? null)) {
            $items[] = $this->item('git', SetupSupport::Automatic, trim(sprintf(
                "%s (%s)%s\n%s",
                $data['git']['repo'],
                $data['git']['branch'] ?? '?',
                ($data['git']['push_enabled'] ?? false) ? ', push to deploy' : '',
                $data['git']['deploy_script'] ?? '',
            )), $data['git']);
        }

        if (($data['backups']['files'] ?? false) || ($data['backups']['database'] ?? false)) {
            $items[] = $this->item('backups', SetupSupport::Automatic, sprintf(
                '%s, kept %s days, bucket %s',
                implode(' and ', array_keys(array_filter(['files' => $data['backups']['files'] ?? false, 'database' => $data['backups']['database'] ?? false]))),
                $data['backups']['retention_period'] ?? '?',
                $data['backups']['storage_provider']['bucket'] ?? '?',
            ), $data['backups']);
        }

        $rules = array_keys(array_filter([
            'uploads directory protected' => $data['nginx']['uploads_directory_protected'] ?? false,
            'XML-RPC protected' => $data['nginx']['xmlrpc_protected'] ?? false,
            'subdirectory rewrite' => $data['nginx']['subdirectory_rewrite_in_place'] ?? false,
        ]));

        if ($rules !== []) {
            $items[] = $this->item('nginx_rules', SetupSupport::Automatic, ucfirst(implode(', ', $rules)), $data['nginx']);
        }

        $redirects = collect($data['additional_domains'] ?? [])->filter(fn (array $domain) => $domain['redirect']['enabled'] ?? false);

        // On Vito every additional domain redirects to the main domain. That is all SpinupWP offers in its dashboard,
        // but the API could report another destination.
        $elsewhere = $redirects->contains(fn (array $domain) => ! in_array(
            strtolower(rtrim(preg_replace('#^https?://#', '', (string) ($domain['redirect']['destination'] ?? '')), '/')),
            [strtolower($site->domain), ''],
            true,
        ));

        if ($redirects->isNotEmpty() && (! $site->is_wordpress || $elsewhere)) {
            $items[] = $this->item('domain_redirects', $elsewhere ? SetupSupport::Unsupported : SetupSupport::Automatic, $redirects->map(fn (array $domain) => "{$domain['domain']} → {$domain['redirect']['destination']}")->implode("\n"));
        }

        if (filled($data['disabled_at'] ?? null)) {
            $items[] = $this->item('disabled', SetupSupport::Unsupported, "Disabled since {$data['disabled_at']}");
        }

        if (! $site->is_wordpress && ($data['database']['id'] ?? null) !== null && blank($site->database_name)) {
            $items[] = $this->item('unknown_database', SetupSupport::Unsupported, 'Not a WordPress site, and SpinupWP only reports the ID of its database.');
        }

        $this->store($site->currentServer, $site, $items);
    }

    /**
     * @param  array<string, mixed>  $data  The server as returned by the SpinupWP API.
     */
    public function spinupWpServer(Server $server, array $data): void
    {
        $items = [
            $this->item('redis', SetupSupport::Automatic, 'Used for the WordPress object cache'),
            $this->item('database_server', SetupSupport::Automatic, $this->databaseDetail($server)),
        ];

        if (($data['timezone'] ?? 'UTC') !== 'UTC') {
            $items[] = $this->item('timezone', SetupSupport::Automatic, $data['timezone'], ['timezone' => $data['timezone']]);
        }

        $this->store($server, null, $items);
    }

    /**
     * @param  array<string, mixed>  $data  The site attributes from the Forge API.
     * @param  array{redirects: ?list<array<string, mixed>>, security: ?list<array<string, mixed>>, jobs: ?list<array<string, mixed>>, processes?: list<array<string, mixed>>}  $extras
     */
    public function forgeSite(Site $site, array $data, array $extras): void
    {
        $items = $this->common($site);
        $path = '/home/'.($site->site_user ?: 'forge')."/{$site->domain}";

        if ($extras['jobs'] ?? []) {
            $items[] = $this->item('cron', SetupSupport::Automatic, collect($extras['jobs'])->map(fn (array $job) => "{$job['cron']}  {$job['command']}")->implode("\n"), [
                'jobs' => array_map(fn (array $job) => [
                    'command' => str_replace($path, '{path}', $job['command']),
                    'expression' => $job['cron'],
                ], $extras['jobs']),
            ]);
        }

        if (filled($data['repository']['url'] ?? null)) {
            $items[] = $this->item('git', SetupSupport::Automatic, trim(sprintf(
                "%s (%s)%s\n%s",
                $data['repository']['url'],
                $data['repository']['branch'] ?? '?',
                ($data['quick_deploy'] ?? false) ? ', quick deploy' : '',
                $data['deployment_script'] ?? '',
            )), [
                'repo' => $data['repository']['url'],
                'branch' => $data['repository']['branch'] ?? null,
                'push_enabled' => (bool) ($data['quick_deploy'] ?? false),
                'deploy_script' => $data['deployment_script'] ?? '',
                'forge' => true,
                'laravel' => ($data['app_type'] ?? null) === 'Laravel' || str_contains((string) ($data['deployment_script'] ?? ''), 'artisan'),
            ]);
        }

        if (($data['zero_downtime_deployments'] ?? false) && filled($data['repository']['url'] ?? null)) {
            $items[] = $this->item('zero_downtime', SetupSupport::Automatic, 'Keeps '.($data['deployment_retention'] ?? '?').' releases');
        } elseif ($data['zero_downtime_deployments'] ?? false) {
            $items[] = $this->item('zero_downtime', SetupSupport::Unsupported, 'Release directories without a repository to create the site from');
        }

        if ($extras['processes'] ?? []) {
            $items[] = $this->item('workers', SetupSupport::Automatic, collect($extras['processes'])->map(fn (array $process) => ($process['processes'] ?? 1).' × '.$process['command'])->implode("\n"), [
                'processes' => array_map(fn (array $process) => [
                    'command' => $process['command'],
                    'directory' => $process['directory'] ?? null,
                    'processes' => max(1, (int) ($process['processes'] ?? 1)),
                ], $extras['processes']),
            ]);
        }

        if ($data['wildcards'] ?? false) {
            $items[] = $this->item('wildcards', SetupSupport::Automatic, "*.{$site->domain}");
        }

        if (in_array($data['app_type'] ?? null, ['Next.js', 'Nuxt.js', 'Minecraft'], true)) {
            $items[] = $this->item('runtime', SetupSupport::Unsupported, $data['app_type']);
        }

        if ($data['maintenance_mode']['enabled'] ?? false) {
            $items[] = $this->item('maintenance', SetupSupport::Unsupported, 'Enabled');
        }

        if ($extras['redirects'] ?? []) {
            $items[] = $this->item('redirect_rules', SetupSupport::Unsupported, collect($extras['redirects'])->map(fn (array $rule) => "{$rule['from']} → {$rule['to']} ({$rule['type']})")->implode("\n"));
        }

        if ($extras['security'] ?? []) {
            $items[] = $this->item('basic_auth', SetupSupport::Unsupported, collect($extras['security'])->map(fn (array $rule) => trim("{$rule['name']} ".($rule['path'] ?? '')))->implode("\n"));
        }

        if (in_array(null, [$extras['redirects'] ?? null, $extras['security'] ?? null, $extras['jobs'] ?? null], true)) {
            $items[] = $this->item('unreadable', SetupSupport::Unsupported, 'Redirect rules, security rules or scheduled jobs of the site could not be read from Forge.');
        }

        // What the server itself told. Where it did not answer this time, what it told before stays.
        if (array_key_exists('host', $extras) && $extras['host'] === null) {
            foreach (SetupItem::query()->where('site_id', $site->id)->whereIn('key', ['docker_app', 'reverse_proxy', 'custom_vhost', 'php_pool'])->get() as $kept) {
                $items[] = $this->item($kept->key, $kept->support, $kept->detail, $kept->data);
            }
        } elseif (($host = $extras['host'] ?? null) !== null) {
            $projects = array_values(array_filter($host['docker']['projects'] ?? [], fn (array $project) => $project['directory'] === $path || str_starts_with($project['directory'], "{$path}/")));

            if ($projects !== []) {
                $items[] = $this->item('docker_app', SetupSupport::Automatic, collect($projects)->map(fn (array $project) => "{$project['name']} in ".ltrim(substr($project['directory'], strlen($path)), '/').': '
                    .collect($project['containers'])->map(fn (array $container) => "{$container['service']} ({$container['image']})")->implode(', '))->implode("\n"), [
                        'projects' => array_map(fn (array $project) => [...$project, 'directory' => ltrim(substr($project['directory'], strlen($path)), '/'), 'config_files' => array_map(fn (string $file) => ltrim(substr($file, strlen($project['directory'])), '/'), $project['config_files'])], $projects),
                    ]);
            }

            $vhost = $host['vhosts'][(string) $site->forge_id] ?? null;

            if (($vhost['custom'] ?? false) && ($vhost['php'] ?? false)) {
                // What was decided about single locations stays when the server is read again.
                $omit = SetupItem::query()->where('site_id', $site->id)->where('key', 'custom_vhost')->value('data')['omit'] ?? [];
                $items[] = $this->item('custom_vhost', SetupSupport::Automatic, trim('Own locations: '.(implode(', ', $vhost['locations']) ?: 'none').'.'
                    .($omit ? "\nLeft out, no longer needed: locations that name ".implode(', ', $omit).'.' : '')), ['locations' => $vhost['locations'], 'omit' => $omit]);
            }

            if (($vhost['sockets'] ?? []) !== []) {
                $items[] = $this->item('php_pool', SetupSupport::Automatic, implode("\n", $vhost['sockets']), ['sockets' => $vhost['sockets']]);
            }

            if (($proxy = $host['proxies'][(string) $site->forge_id] ?? null) !== null && ! (($vhost['custom'] ?? false) && $proxy['php'])) {
                // A vhost that hands everything to an application is taken over as it is. One that runs PHP and
                // passes only some addresses on is written for PHP on Vito, without those addresses.
                $items[] = $proxy['php']
                    ? $this->item('reverse_proxy', SetupSupport::Unsupported, "Next to PHP, some requests go to {$proxy['target']}", ['target' => $proxy['target'], 'php' => true])
                    : $this->item('reverse_proxy', SetupSupport::Automatic, "→ {$proxy['target']}", ['target' => $proxy['target']]);
            }
        }

        $this->store($site->currentServer, $site, $items);
    }

    /**
     * @param  array<string, mixed>  $data  The server attributes from the Forge API.
     * @param  array{processes: ?list<array<string, mixed>>, jobs: ?list<array<string, mixed>>}  $extras
     */
    public function forgeServer(Server $server, array $data, array $extras): void
    {
        $items = [];

        if ($server->has_redis) {
            $items[] = $this->item('redis', SetupSupport::Automatic, 'Installed on the server');
        }

        if (filled($server->database_server)) {
            $items[] = str_starts_with($server->database_server, 'postgres')
                ? $this->item('postgres', SetupSupport::Unsupported, $server->database_server)
                : $this->item('database_server', SetupSupport::Automatic, $this->databaseDetail($server));
        }

        if ($extras['processes'] ?? []) {
            $items[] = $this->item('background_processes', SetupSupport::Unsupported, collect($extras['processes'])->map(fn (array $process) => "{$process['user']}: {$process['command']}".(filled($process['directory'] ?? null) ? " (in {$process['directory']})" : ''))->implode("\n"));
        }

        if ($extras['jobs'] ?? []) {
            $items[] = $this->item('server_cron', SetupSupport::Unsupported, collect($extras['jobs'])->map(fn (array $job) => "{$job['cron']}  {$job['user']}: {$job['command']}")->implode("\n"));
        }

        if (($data['timezone'] ?? 'UTC') !== 'UTC') {
            $items[] = $this->item('timezone', SetupSupport::Automatic, $data['timezone'], ['timezone' => $data['timezone']]);
        }

        if (in_array(null, [$extras['processes'] ?? null, $extras['jobs'] ?? null], true)) {
            $items[] = $this->item('unreadable', SetupSupport::Unsupported, 'Background processes or scheduled jobs of the server could not be read from Forge.');
        }

        if (array_key_exists('host', $extras)) {
            $items = [...$items, ...$this->host($server, $extras['host'])];
        }

        $this->store($server, null, $items);
    }

    /**
     * What the server itself told about software its panel does not manage. A server that does not answer keeps
     * what it told before; one that never answered is not known well enough to be wiped.
     *
     * @param  array<string, mixed>|null  $host
     * @return list<array{key: string, support: SetupSupport, detail: ?string, data: ?array<string, mixed>}>
     */
    private function host(Server $server, ?array $host): array
    {
        if ($host === null) {
            $kept = SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->whereIn('key', ['inspected', 'docker', 'inbound_mail'])->get();

            $kept = $kept->merge(SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->whereIn('key', ['user_cron', 'web_server_zones', 'tools', 'software', 'web_server_extras'])->get());

            return $kept->where('key', 'inspected')->isEmpty()
                ? [$this->item('unreadable', SetupSupport::Unsupported, 'The server did not answer over SSH, so it is unknown whether Docker, a mail server or other software runs on it beside what Forge manages.')]
                : $kept->map(fn (SetupItem $item) => $this->item($item->key, $item->support, $item->detail, $item->data))->all();
        }

        $items = [$this->item('inspected', SetupSupport::Automatic, 'Docker: '.($host['docker'] ? $host['docker']['version'] : 'not installed').'. Mail from outside: '.($host['mail'] ? implode(', ', $host['mail']['domains']) : 'not accepted').'.')];

        if (($docker = $host['docker']) !== null && ($docker['projects'] !== [] || $docker['loose'] !== [])) {
            $obstacles = ServerProbe::obstacles($docker, Site::query()->where('current_server_id', $server->id)->get()->map(fn (Site $site) => TransferScript::sitePath($server->panel, $site))->all());
            $summary = count($docker['projects']).' Compose '.(count($docker['projects']) === 1 ? 'project' : 'projects').' ('.implode(', ', array_column($docker['projects'], 'name')).'), '
                .count($docker['volumes']).' volumes ('.bytes(array_sum(array_column($docker['volumes'], 'bytes'))).'), '
                .count($docker['images']).' images ('.bytes(array_sum(array_column($docker['images'], 'bytes'))).").\nDocker {$docker['version']}, Compose {$docker['compose']}.";

            $items[] = $this->item('docker', $obstacles === [] ? SetupSupport::Automatic : SetupSupport::Unsupported, trim($summary."\n".implode("\n", $obstacles)), $docker);
        }

        if (($host['cron'] ?? []) !== []) {
            $items[] = $this->item('user_cron', SetupSupport::Automatic, collect($host['cron'])->map(fn (array $job) => "{$job['expression']}  ".Str::limit($job['command'], 160))->implode("\n"), ['jobs' => $host['cron']]);
        }

        if (($host['zones'] ?? []) !== []) {
            $items[] = $this->item('web_server_zones', SetupSupport::Automatic, collect($host['zones'])->map(fn (array $zone) => Str::limit($zone['line'], 140).($zone['cache'] ? ' ('.bytes($zone['bytes']).' in the cache)' : ''))->implode("\n"), ['zones' => $host['zones']]);
        }

        $web = $host['web'] ?? null;

        if ($web !== null && ($web['files'] !== [] || $web['catch_all'])) {
            $items[] = $this->item('web_server_extras', SetupSupport::Automatic, implode("\n", array_filter([
                $web['files'] ? 'Files of its own: '.implode(', ', $web['files']) : null,
                $web['catch_all'] ? 'A server that turns away requests for names no site answers for' : null,
            ])), $web);
        }

        if (($host['tools'] ?? []) !== []) {
            $items[] = $this->item('tools', SetupSupport::Automatic, implode(', ', $host['tools']), ['packages' => $host['tools']]);
        }

        $software = $host['software'] ?? null;

        if ($software !== null && ($software['memcached'] || ($software['redis_appendonly'] ?? false) || $software['snaps'] !== [] || $software['npm'] !== [] || $software['apparmor'] !== [] || $software['browsers'] > 0 || ($software['fonts']['files'] ?? 0) > 0)) {
            $items[] = $this->item('software', SetupSupport::Automatic, implode("\n", array_filter([
                $software['memcached'] ? 'memcached' : null,
                ($software['redis_appendonly'] ?? false) ? 'Redis writes every change to disk (appendonly)' : null,
                $software['snaps'] ? 'Snaps: '.implode(', ', $software['snaps']) : null,
                $software['npm'] ? 'npm, for everybody: '.collect($software['npm'])->map(fn (string $version, string $name) => trim("{$name} {$version}"))->implode(', ') : null,
                $software['apparmor'] ? 'AppArmor profiles: '.implode(', ', $software['apparmor']) : null,
                $software['browsers'] > 0 ? 'Browsers of Puppeteer: '.bytes($software['browsers']) : null,
                ($software['fonts']['files'] ?? 0) > 0 ? "Fonts installed by hand: {$software['fonts']['files']} files, ".bytes($software['fonts']['bytes']).', in /usr/local/share/fonts' : null,
            ])), $software);
        }

        if (($mail = $host['mail']) !== null) {
            $items[] = $this->item('inbound_mail', SetupSupport::Automatic, 'Accepts mail for '.implode(', ', $mail['domains']).' as '.($mail['hostname'] ?? '?')
                .($mail['programs'] ? ' and hands it to '.implode(', ', $mail['programs']) : '').'.', $mail);
        }

        return $items;
    }

    /**
     * What every site has, whatever panel it comes from.
     *
     * @return list<array{key: string, support: SetupSupport, detail: ?string, data: ?array<string, mixed>}>
     */
    private function common(Site $site): array
    {
        $items = [];

        if ($site->additional_domains) {
            $items[] = $this->item('domains', SetupSupport::Automatic, implode(', ', $site->additional_domains));
        }

        if ($site->php_version) {
            $items[] = $this->item('php', SetupSupport::Automatic, "PHP {$site->php_version}");
        }

        if ($site->https_enabled) {
            $items[] = $this->item('https', SetupSupport::Automatic, null);
        }

        if ($site->is_wordpress || filled($site->database_name)) {
            $items[] = $this->item('database', SetupSupport::Automatic, $site->database_name ?: 'Read from wp-config.php');
        }

        return $items;
    }

    private function databaseDetail(Server $server): string
    {
        $target = collect(VitoServices::for($server))->firstWhere('type', 'database');

        return ($server->database_server ?: 'unknown').($target ? " → {$target['name']} {$target['version']} on Vito" : '');
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array{key: string, support: SetupSupport, detail: ?string, data: ?array<string, mixed>}
     */
    private function item(string $key, SetupSupport $support, ?string $detail, ?array $data = null): array
    {
        return ['key' => $key, 'support' => $support, 'detail' => $detail, 'data' => $data];
    }

    /**
     * Replace the recorded setup, keeping what was already taken on by hand.
     *
     * @param  list<array{key: string, support: SetupSupport, detail: ?string, data: ?array<string, mixed>}>  $items
     */
    private function store(Server $server, ?Site $site, array $items): void
    {
        $existing = SetupItem::query()->where('site_id', $site?->id)
            ->when($site === null, fn ($query) => $query->where('server_id', $server->id))
            ->get()
            ->keyBy('key');

        foreach ($items as $item) {
            $record = $existing->pull($item['key']) ?? new SetupItem(['site_id' => $site?->id, 'key' => $item['key']]);

            $record->fill([...$item, 'server_id' => $server->id])->save();
        }

        $existing->each->delete();
    }
}
