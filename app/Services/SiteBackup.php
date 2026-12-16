<?php

namespace App\Services;

use App\Enums\Panel;
use App\Exceptions\StepBlocked;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The copy of a site on this machine that the site is restored from after its server was rebuilt: all files as one
 * archive, the database as one dump, and a manifest that says what is in them.
 *
 * Files travel as a tar archive and are never unpacked here: the file system of this machine may not tell upper
 * from lower case, and it knows nothing about the owners on the server. Every archive is checked after it arrived,
 * because once the server is wiped there is nothing to fetch it from again.
 */
class SiteBackup
{
    public static function directory(Site $site, Server $server): string
    {
        return Storage::disk('local')->path('site-backups/'.Str::slug($server->name).'-'.str_replace('.', '-', $server->ip_address).'/'.$site->domain);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function manifest(Site $site, Server $server): ?array
    {
        $file = self::directory($site, $server).'/manifest.json';

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }

    /**
     * Whether the backup on this machine was taken after the site went offline and is still complete.
     */
    public static function isFinal(Site $site, Server $server, ?Carbon $offlineSince): bool
    {
        $manifest = self::manifest($site, $server);

        return $manifest !== null
            && ($manifest['final'] ?? false)
            && $offlineSince !== null
            && Carbon::parse($manifest['taken_at'])->gte($offlineSince)
            && self::isIntact($site, $server);
    }

    /**
     * Whether the archives on this machine are still what the manifest describes.
     */
    public static function isIntact(Site $site, Server $server): bool
    {
        $manifest = self::manifest($site, $server);
        $directory = self::directory($site, $server);

        return $manifest !== null
            && is_file("{$directory}/files.tar.gz") && filesize("{$directory}/files.tar.gz") === ($manifest['files']['archive_bytes'] ?? -1)
            && (! ($manifest['database']['saved'] ?? false) || (is_file("{$directory}/db.sql.gz") && filesize("{$directory}/db.sql.gz") === ($manifest['database']['archive_bytes'] ?? -1)));
    }

    /**
     * Save the files and the database of a site as it is on its SpinupWP server right now.
     *
     * @param  array{name: string, user: string, password: string, host: string}|null  $database  The database of a site that is not
     *                                                                                            WordPress, as found in its configuration.
     * @return array<string, mixed> The manifest.
     */
    public function take(Site $site, Server $server, bool $final, ?array $database = null): array
    {
        set_time_limit(0);

        $started = now();
        $directory = self::directory($site, $server);
        $path = TransferScript::sitePath(Panel::SpinupWp, $site);
        $root = dirname($path);
        $folder = basename($path);
        $user = $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp);
        $ssh = $this->sshCommand($server, $user);

        File::ensureDirectoryExists($directory);

        $facts = $this->facts($server, $user, $path, $site, $database);
        $free = disk_free_space($directory);

        // The archives are compressed, but pictures and videos hardly shrink, so the full size has to fit.
        if ($free !== false && $free < $facts['bytes'] * 1.1 + 1024 ** 3) {
            throw new StepBlocked(sprintf('%s needs %s on this machine, and only %s are free in %s.', $site->domain, bytes((int) ($facts['bytes'] * 1.1)), bytes((int) $free), $directory));
        }

        $credentials = $database;
        $database = ['saved' => false, 'tables' => 0, 'archive_bytes' => 0];

        if ($facts['tables'] > 0) {
            $file = "{$directory}/db.sql.gz";
            $export = $site->is_wordpress
                ? 'cd '.TransferScript::webRoot(Panel::SpinupWp, $site).' && wp db export - --single-transaction --skip-plugins --skip-themes'
                : self::mysql('mysqldump --single-transaction --no-tablespaces', $credentials).' '.escapeshellarg($credentials['name']);

            $this->download($ssh, "set -o pipefail\n{$export} | gzip -c", $file);

            $created = (int) trim(Process::timeout(3600)->run(['bash', '-c', 'gunzip -c '.escapeshellarg($file).' | grep -c "^CREATE TABLE"'])->output());
            $ending = Process::timeout(3600)->run(['bash', '-c', 'gunzip -c '.escapeshellarg($file).' | tail -c 300'])->output();

            if ($created < $facts['tables'] || ! str_contains($ending, 'Dump completed')) {
                throw new RuntimeException("The database dump of {$site->domain} is incomplete: {$created} of {$facts['tables']} tables, ".(str_contains($ending, 'Dump completed') ? 'finished' : 'not finished').'.');
            }

            $database = ['saved' => true, 'tables' => $created, 'archive_bytes' => filesize($file), 'name' => $credentials['name'] ?? null];
        }

        $file = "{$directory}/files.tar.gz";

        // tar answers 1 when a file changed while it was read, which a running site does all the time.
        $this->download($ssh, "tar -C {$root} -cf - {$folder} | gzip -1; s=\${PIPESTATUS[0]}; [ \$s -le 1 ]", $file);

        $entries = (int) trim(Process::timeout(7200)->run(['bash', '-c', 'set -o pipefail; tar -tzf '.escapeshellarg($file).' | { grep -cv "/$" || [ $? -eq 1 ]; }'])->throw()->output());

        // A running site gains and loses files while it is saved. Once it is offline, nothing may be missing.
        if ($final ? $entries < $facts['files'] : $entries < $facts['files'] * 0.98) {
            throw new RuntimeException("The file archive of {$site->domain} holds {$entries} files, the server has {$facts['files']}.");
        }

        $manifest = [
            'domain' => $site->domain,
            'server' => $server->name,
            'ip_address' => $server->ip_address,
            'site_user' => $user,
            'remote_path' => $path,
            'final' => $final,
            'taken_at' => now()->toIso8601String(),
            'seconds' => (int) $started->diffInSeconds(now()),
            'files' => ['count' => $entries, 'bytes' => $facts['bytes'], 'archive_bytes' => filesize($file)],
            'database' => $database,
        ];

        File::put("{$directory}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $manifest;
    }

    /**
     * Put the backup on the rebuilt server, now managed by Vito: files into the directory of the new site, the dump
     * into its new database, and the new database credentials into the configuration of the site.
     *
     * @param  string  $databaseUser  The user the site logs in to its database with.
     * @param  bool  $keepGitConfig  Vito cloned the site from its repository: its own remote and deploy key stay in place.
     * @param  array{mount: string, files: int, tables: int}|null  $volume  Restore from a volume mounted on the server instead of from this machine.
     * @return array{files: int, tables: int}
     */
    public function restore(Site $site, Server $origin, Server $target, string $path, string $user, string $database, string $databaseUser, string $password, bool $keepGitConfig = false, ?array $volume = null, ?array $shared = null, ?string $forgeRelease = null, array $sources = []): array
    {
        set_time_limit(0);

        // The copy comes either from this machine or from a volume that is mounted on the server. What it holds is
        // described the same way for both.
        $manifest = $volume !== null
            ? ['remote_path' => '/files', 'files' => ['count' => $volume['files']], 'database' => ['saved' => $volume['tables'] > 0, 'tables' => $volume['tables']]]
            : (self::manifest($site, $origin) ?? throw new StepBlocked("There is no backup of {$site->domain} on this machine."));
        $directory = self::directory($site, $origin);
        $ssh = $this->sshCommand($target, TransferScript::loginUser(Panel::Vito));
        $stage = 'migrate-restore/'.$site->domain;
        $folder = basename($manifest['remote_path']);

        if ($volume === null) {
            $this->upload("{$ssh} ".escapeshellarg("rm -rf {$stage} && mkdir -p {$stage} && cat > {$stage}/files.tar.gz"), "{$directory}/files.tar.gz");

            if ($manifest['database']['saved']) {
                $this->upload("{$ssh} ".escapeshellarg("cat > {$stage}/db.sql.gz"), "{$directory}/db.sql.gz");
            }
        }

        // From this machine the files arrive as an archive that is unpacked first; on a volume they lie ready.
        $unpack = $volume === null
            ? "mkdir -p \$S/unpacked && tar -xzf \$S/files.tar.gz -C \$S/unpacked\nFILES_FROM=\$S/unpacked/{$folder}\nDUMP=\$S/db.sql.gz"
            : "mkdir -p \$S\nFILES_FROM={$volume['mount']}/sites/{$site->domain}/files\nDUMP={$volume['mount']}/sites/{$site->domain}/".VolumeTransfer::DUMP."\n[ -d \$FILES_FROM ]";

        // WordPress gets the credentials of its new database written into wp-config.php. Any other application keeps
        // its configuration untouched: its database is created again with the name, user and password it had.
        $credentials = $site->is_wordpress
            ? "C=\$(find {$path} -maxdepth 2 -name wp-config.php | head -n 1)\n[ -n \"\$C\" ] && sed -i -E \"s/(define\\( *'DB_NAME', *)'[^']*'/\\1'{$database}'/; s/(define\\( *'DB_USER', *)'[^']*'/\\1'{$databaseUser}'/; s/(define\\( *'DB_PASSWORD', *)'[^']*'/\\1'{$password}'/; s/(define\\( *'DB_HOST', *)'[^']*'/\\1'localhost'/\" \"\$C\""
            : 'true';
        $saveGit = $keepGitConfig ? "[ -f {$path}/.git/config ] && cp {$path}/.git/config \$S/git-config" : 'true';
        $restoreGit = $keepGitConfig ? "[ -f \$S/git-config ] && [ -d {$path}/.git ] && cp \$S/git-config {$path}/.git/config" : 'true';
        $login = $manifest['database']['saved']
            ? self::mysql('mysql', ['user' => $databaseUser, 'password' => $password, 'host' => 'localhost']).' '.escapeshellarg($database)." -e 'SELECT 1' > /dev/null || { echo 'login-failed'; exit 0; }"
            : 'true';

        // A site that is deployed in releases keeps the clone Vito made. The copy of the old site becomes its first
        // release, and what belongs to the installation moves to the shared directory.
        $target = $shared === null ? $path : $path.'/'.ReleaseDeployment::DIRECTORY.'/releases/initial';
        $counted = $shared === null ? $path : $path.'/'.ReleaseDeployment::DIRECTORY;
        $adopt = $shared === null ? 'true' : ReleaseDeployment::adoptCommands($shared, $path);
        $refresh = 'true';

        // A Forge site arrives as its directory with the live release in it. That is sorted into our layout, and a
        // Laravel application forgets what it had cached of its old paths.
        if ($shared !== null && $forgeRelease !== null) {
            $base = $path.'/'.ReleaseDeployment::DIRECTORY;
            $target = "{$base}/forge";
            $adopt = ReleaseDeployment::adoptForgeCommands($shared, $path, $forgeRelease, TransferScript::sitePath(Panel::Forge, $site), $sources);
            $php = '/usr/bin/php'.VitoServices::phpVersion();
            $volumeHome = $volume !== null ? "{$volume['mount']}/home" : '';
            $oldBrowsers = '/home/'.TransferScript::loginUser(Panel::Forge).'/.cache/puppeteer';
            $newBrowsers = HostExtras::BROWSERS;
            $refresh = <<<BASH
            # What the one user of the old server had for all sites, each site user gets for itself: the key that
            # private repositories and packages are fetched with, and the settings of Git, Composer and npm.
            V={$volumeHome}
            H=\$(eval echo ~{$user})
            if [ -n "\$V" ] && [ -d "\$V" ]; then
                install -d -m 700 -o {$user} -g {$user} \$H/.ssh
                for f in id_rsa id_rsa.pub id_ed25519 id_ed25519.pub known_hosts; do [ -f "\$V/.ssh/\$f" ] && [ ! -e "\$H/.ssh/\$f" ] && install -o {$user} -g {$user} -m 600 "\$V/.ssh/\$f" "\$H/.ssh/\$f"; done
                for f in .gitconfig .npmrc; do [ -f "\$V/\$f" ] && [ ! -e "\$H/\$f" ] && install -o {$user} -g {$user} -m 600 "\$V/\$f" "\$H/\$f"; done
                for f in .config/composer/auth.json .composer/auth.json; do [ -f "\$V/\$f" ] && [ ! -e "\$H/.config/composer/auth.json" ] && install -d -o {$user} -g {$user} \$H/.config \$H/.config/composer && install -o {$user} -g {$user} -m 600 "\$V/\$f" \$H/.config/composer/auth.json; done
            fi
            # Vito gives the site user a Node.js of its own. Packages of npm that were installed for everybody are
            # not in it, so its npm is told where they are; the programs that ask npm for that place find them then.
            if [ -x /usr/bin/npm ] && [ -n "\$(ls "\$(/usr/bin/npm root -g 2>/dev/null)" 2>/dev/null | grep -vxE 'npm|corepack')" ] && ! grep -q '^prefix=' \$H/.npmrc 2>/dev/null; then
                echo "prefix=\$(/usr/bin/npm config get prefix 2>/dev/null || echo /usr/local)" >> \$H/.npmrc
                chown {$user}:{$user} \$H/.npmrc && chmod 600 \$H/.npmrc
            fi
            # Browsers Puppeteer downloaded lay in the home directory of the old user and are in a place for all now.
            [ -f {$base}/shared/.env ] && sed -i 's#{$oldBrowsers}#{$newBrowsers}#g' {$base}/shared/.env
            R={$base}/releases/initial
            rm -f \$R/bootstrap/cache/*.php {$base}/shared/storage/framework/down {$base}/shared/storage/framework/maintenance.php
            if [ -f \$R/artisan ]; then
                rm -rf \$R/public/storage
                sudo -u {$user} bash -c "cd {$base}/current && {$php} artisan storage:link && {$php} artisan optimize" > /dev/null 2>&1 || echo "note: artisan optimize did not run"
            fi
            BASH;
        }

        if ($shared !== null) {
            $saveGit = $restoreGit = 'true';
        }

        // Root unpacks the archive, so owners and modes arrive as they were; the site user of Vito takes them over.
        $script = <<<BASH
        set -euo pipefail
        S=\$(eval echo ~\${SUDO_USER:-\$USER})/{$stage}
        {$unpack}
        {$saveGit}
        mkdir -p {$target}
        rsync -a --delete \$FILES_FROM/ {$target}/
        {$restoreGit}
        {$adopt}
        FILES=\$(find {$counted} ! -type d | wc -l | tr -d ' ')
        # The note that kept the site offline for the move does not come along.
        find {$path} -maxdepth 3 -name .maintenance -exec grep -l 'Vito migrator' {} + 2>/dev/null | xargs -r rm -f
        if [ -f \$DUMP ]; then gunzip -c \$DUMP | mysql {$database}; fi
        # The dump a site made for the copy lay next to its files, not among them; should it be there, it goes.
        rm -f {$path}/vito-migrator-db.sql.gz
        {$credentials}
        chown -R {$user}:{$user} {$path}
        {$refresh}
        # On Vito the web server reads the files of a site through the group of the site user. Sites come with modes
        # such as 604 and 705 that leave the group out, which was enough where the web server was "everybody else".
        chmod -R g+rX {$path}
        rm -rf \$S
        # The site has to be able to log in with what its configuration says.
        {$login}
        # A server without a database server of its own has no tables to count.
        echo "files=\$FILES tables=\$(mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '{$database}'" 2>/dev/null || echo 0)"
        BASH;

        $output = Process::timeout(7200)->input($script)->run("{$ssh} 'sudo bash -s'")->throw()->output();

        if (str_contains($output, 'login-failed')) {
            throw new RuntimeException("{$site->domain} was restored, but the user {$databaseUser} cannot log in to the database {$database} with the password of the site.");
        }

        if (preg_match('/files=(\d+) tables=(\d+)/', $output, $found) !== 1) {
            throw new RuntimeException("The restore of {$site->domain} did not report what it put in place.");
        }

        [$files, $tables] = [(int) $found[1], (int) $found[2]];

        if ($files < $manifest['files']['count'] || $tables < $manifest['database']['tables']) {
            throw new RuntimeException("{$site->domain} was not restored completely: {$files} of {$manifest['files']['count']} files, {$tables} of {$manifest['database']['tables']} tables.");
        }

        return ['files' => $files, 'tables' => $tables];
    }

    /**
     * Keep WordPress from serving and changing anything while its last backup is taken. The file answers every
     * request with "briefly unavailable"; unlike the one WordPress writes during updates it does not expire.
     */
    public function takeOffline(Site $site, Server $server): string
    {
        // A Laravel application on a Forge server has a maintenance mode of its own. Its queue workers finish the
        // job they are on and take no new one, so nothing is written while the databases are dumped.
        if ($server->panel === Panel::Forge) {
            $live = TransferScript::livePath(Panel::Forge, $site);
            $php = preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? "php{$site->php_version}" : 'php';
            $script = "cd {$live} 2>/dev/null && [ -f artisan ] || { echo not-laravel; exit 0; }\n{$php} artisan down --retry=60 > /dev/null 2>&1 && echo offline\n({$php} artisan horizon:pause || {$php} artisan queue:restart) > /dev/null 2>&1 || true";
            $output = Process::timeout(120)->input($script)->run($this->sshCommand($server, $site->site_user ?: TransferScript::loginUser(Panel::Forge)).' bash -s')->throw()->output();

            return match (true) {
                str_contains($output, 'offline') => "{$site->domain} is in maintenance mode (503); its queue is paused.",
                str_contains($output, 'not-laravel') => "{$site->domain} is not a Laravel application and stays reachable until the server is rebuilt. Changes made until then are not in the backup.",
                default => throw new RuntimeException("{$site->domain} could not be put into maintenance mode."),
            };
        }

        if (! $site->is_wordpress) {
            return "{$site->domain} is not a WordPress site and stays reachable until the server is rebuilt. Changes made until then are not in the backup.";
        }

        $path = TransferScript::webRoot(Panel::SpinupWp, $site);
        $script = "cd {$path} && D=\$(wp eval 'echo ABSPATH;' --skip-plugins --skip-themes) && [ -d \"\$D\" ]"
            ." && printf '<?php \$upgrading = time(); // Vito migrator: offline for the move to Vito\\n' > \"\$D/.maintenance\" && echo offline";

        $output = Process::timeout(120)->input($script)->run($this->sshCommand($server, $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp)).' bash -s')->throw()->output();

        if (! str_contains($output, 'offline')) {
            throw new RuntimeException("{$site->domain} could not be taken offline.");
        }

        return "{$site->domain} answers with \"briefly unavailable for scheduled maintenance\".";
    }

    /**
     * How much there is to save: the number and size of the files and the number of database tables.
     *
     * @param  array{name: string, user: string, password: string, host: string}|null  $database
     * @return array{files: int, bytes: int, tables: int}
     */
    public function facts(Server $server, string $user, string $path, Site $site, ?array $database = null): array
    {
        $tables = match (true) {
            $site->is_wordpress => '$(cd '.TransferScript::webRoot(Panel::SpinupWp, $site)." && wp db tables --all-tables --skip-plugins --skip-themes 2>/dev/null | wc -l | tr -d ' ')",
            $database !== null => '$('.self::mysql('mysql -N', $database).' '.escapeshellarg($database['name'])." -e 'SHOW TABLES' 2>/dev/null | wc -l | tr -d ' ')",
            default => '0',
        };
        $script = "[ -d {$path} ] || exit 3\necho \"files=\$(find {$path} ! -type d | wc -l | tr -d ' ') kilobytes=\$(du -sk {$path} | cut -f1) tables={$tables}\"";

        $output = Process::timeout(900)->input($script)->run($this->sshCommand($server, $user).' bash -s')->throw()->output();

        if (preg_match('/files=(\d+) kilobytes=(\d+) tables=(\d+)/', $output, $found) !== 1) {
            throw new RuntimeException("{$site->domain} could not be measured on {$server->name}.");
        }

        // A WordPress site without tables means its database could not be read, not that there is nothing to save.
        if (($site->is_wordpress || $database !== null) && (int) $found[3] === 0) {
            throw new RuntimeException("The database of {$site->domain} could not be read on {$server->name}, so the site cannot be saved.");
        }

        return ['files' => (int) $found[1], 'bytes' => (int) $found[2] * 1024, 'tables' => (int) $found[3]];
    }

    /**
     * A MySQL client command that logs in with the given credentials. The password travels in the environment of
     * the command, not on its command line.
     *
     * @param  array{user: string, password: string, host: string}  $credentials
     */
    public static function mysql(string $command, array $credentials): string
    {
        [$host, $port] = array_pad(explode(':', $credentials['host'] ?: 'localhost'), 2, null);

        return 'MYSQL_PWD='.escapeshellarg($credentials['password'])." {$command} -h ".escapeshellarg($host).($port ? ' -P '.(int) $port : '').' -u '.escapeshellarg($credentials['user']);
    }

    /**
     * Run a script with bash on the server and write its output to a file. The file is only kept when the script
     * succeeded and gzip agrees with what arrived.
     */
    private function download(string $ssh, string $script, string $file): void
    {
        $part = "{$file}.part";

        Process::timeout(6 * 3600)->input($script)->run(['bash', '-c', "{$ssh} bash -s > ".escapeshellarg($part)])->throw();
        Process::timeout(3600)->run(['gzip', '-t', $part])->throw();

        File::move($part, $file);
    }

    private function upload(string $command, string $file): void
    {
        Process::timeout(6 * 3600)->run(['bash', '-c', "{$command} < ".escapeshellarg($file)])->throw();
    }

    /**
     * The command that opens a shell for the user on the server; scripts are passed to it on standard input.
     */
    public function sshCommand(Server $server, string $user): string
    {
        return "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$server->ssh_port} {$user}@{$server->ip_address}";
    }
}
