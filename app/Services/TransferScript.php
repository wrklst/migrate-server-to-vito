<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\Provider;
use App\Enums\StepType;
use App\Models\Connection;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;

class TransferScript
{
    /**
     * The directory that holds the files of a site on a server managed by the given panel.
     */
    public static function sitePath(Panel $panel, Site $site, ?string $knownPath = null): string
    {
        if (filled($knownPath)) {
            return rtrim($knownPath, '/');
        }

        return match ($panel) {
            Panel::SpinupWp => "/sites/{$site->domain}/files",
            Panel::Forge => '/home/'.($site->site_user ?: 'forge')."/{$site->domain}",
            default => "/home/{$site->systemUser()}/{$site->domain}",
        };
    }

    /**
     * The directory the application of a site runs from on its old server. A Forge site with zero-downtime
     * deployments runs from the release its `current` link points at; every other site from its own directory.
     */
    public static function livePath(Panel $panel, Site $site): string
    {
        $path = self::sitePath($panel, $site);

        return $panel === Panel::Forge && SetupItem::query()->where('site_id', $site->id)->where('key', 'zero_downtime')->exists() ? "{$path}/current" : $path;
    }

    /**
     * The directory the web server answers from: the directory of the site, or the public folder inside it.
     * WordPress lives there, and WP-CLI only finds it from there or from below.
     */
    public static function webRoot(Panel $panel, Site $site, ?string $knownPath = null): string
    {
        $folder = trim((string) $site->public_folder, '/');

        return self::sitePath($panel, $site, $knownPath).($folder === '' || str_contains($folder, '..') ? '' : "/{$folder}");
    }

    /**
     * The user to log in with over SSH on a server of the given panel, for work that needs sudo.
     *
     * SpinupWP and Forge do not allow root logins: SpinupWP has a sudo user next to one user per site,
     * Forge has the forge user. A freshly rebuilt server only has root.
     */
    public static function loginUser(Panel $panel): string
    {
        return match ($panel) {
            Panel::SpinupWp => Connection::for(Provider::SpinupWp)->value('ssh_user'),
            Panel::Forge => Connection::for(Provider::Forge)->value('ssh_user'),
            Panel::Vito => Connection::for(Provider::Vito)->value('ssh_user'),
            Panel::Wiped => 'root',
        } ?? 'root';
    }

    /**
     * The commands that copy the files and the database of a site to its target server.
     *
     * Files and the database dump go from server to server into a staging directory in the home of the
     * login user on the target, which needs no special rights. A second, short script then puts them in
     * place with sudo.
     */
    public static function copy(MigrationStep $step): string
    {
        $site = $step->site;
        $source = $step->sourceServer;
        $target = $step->targetServer;
        $created = $step->sibling(StepType::CreateSite);

        $sourcePath = self::sitePath($step->source_panel, $site);
        $targetPath = self::sitePath($step->target_panel, $site, $created?->metaValue('path'));
        $user = $created?->metaValue('user', $site->systemUser()) ?? $site->systemUser();
        $database = $created?->metaValue('database', $user) ?? $user;
        $password = $created?->metaValue('database_password', '<database password>') ?? '<database password>';

        // On SpinupWP the user of the site owns its files and can run WP-CLI, so no sudo is needed to read them.
        $sourceUser = $step->source_panel === Panel::SpinupWp && filled($site->site_user) ? $site->site_user : self::loginUser($step->source_panel);
        $targetUser = self::loginUser($step->target_panel);
        $sudo = $step->source_panel === Panel::Vito ? 'sudo --preserve-env=SSH_AUTH_SOCK ' : '';

        $stage = "migrate-{$site->domain}";
        $sourceSsh = self::ssh($source, $sourceUser);
        $targetSsh = self::ssh($target, $targetUser);
        $remoteShell = '-e "ssh -o StrictHostKeyChecking=accept-new'.($target->ssh_port === 22 ? '' : " -p {$target->ssh_port}").'"';
        $destination = "{$targetUser}@{$target->ip_address}:{$stage}";

        $export = match (true) {
            $step->source_panel === Panel::Vito => "sudo mysqldump --single-transaction --no-tablespaces {$site->systemUser()} > ~/migrate-db.sql",
            $site->is_wordpress => 'wp db export ~/migrate-db.sql --single-transaction',
            filled($site->database_name) => "( set -a; . <(grep -E '^DB_(HOST|PORT|USERNAME|PASSWORD)=' .env); MYSQL_PWD=\"\$DB_PASSWORD\" mysqldump --single-transaction --no-tablespaces -h \"\${DB_HOST:-127.0.0.1}\" -u \"\$DB_USERNAME\" {$site->database_name} > ~/migrate-db.sql )",
            default => '# No database is known for this site. If it has one, export it to ~/migrate-db.sql here.',
        };

        $lines = [
            "# 1. As {$sourceUser} on {$source->name}: export the database and send everything to a staging directory on {$target->name}.",
            '#    -A forwards your SSH agent, so the source can log in to the target with your key.',
            "{$targetSsh} 'mkdir -p {$stage}/files'",
            "{$sourceSsh} -A <<'REMOTE'",
            'set -euo pipefail',
            "cd {$sourcePath}",
            $export,
            "{$sudo}rsync -az --delete {$remoteShell} {$sourcePath}/ {$destination}/files/",
            "[ -f ~/migrate-db.sql ] && rsync -az {$remoteShell} ~/migrate-db.sql {$destination}/db.sql && rm ~/migrate-db.sql",
            'REMOTE',
            '',
            "# 2. As {$targetUser} on {$target->name}: put the files in place and import the database, with sudo.",
            "{$targetSsh} 'cat > {$stage}.sh' <<'REMOTE'",
            'set -euo pipefail',
            "S=\$(eval echo ~\${SUDO_USER:-\$USER})/{$stage}",
            "rsync -a --delete \$S/files/ {$targetPath}/",
            "[ -f \$S/db.sql ] && MYSQL_PWD='{$password}' mysql -u {$database} {$database} < \$S/db.sql",
        ];

        if ($site->is_wordpress) {
            $config = "{$targetPath}/wp-config.php";
            $lines[] = "sed -i -E \"s/(define\\( *'DB_NAME', *)'[^']*'/\\1'{$database}'/; s/(define\\( *'DB_USER', *)'[^']*'/\\1'{$database}'/; s/(define\\( *'DB_PASSWORD', *)'[^']*'/\\1'{$password}'/\" {$config}";
        } else {
            $env = "{$targetPath}/.env";
            $lines[] = "[ -f {$env} ] && sed -i -E \"s/^DB_DATABASE=.*/DB_DATABASE={$database}/; s/^DB_USERNAME=.*/DB_USERNAME={$database}/; s/^DB_PASSWORD=.*/DB_PASSWORD={$password}/\" {$env}";
        }

        return implode("\n", [
            ...$lines,
            "chown -R {$user}:{$user} {$targetPath}",
            'rm -rf $S $S.sh',
            'REMOTE',
            "{$targetSsh} -t 'sudo bash {$stage}.sh'",
        ]);
    }

    /**
     * The command that checks the site on the target server before DNS is switched.
     */
    public static function verify(MigrationStep $step): string
    {
        $domain = $step->site->domain;
        $ip = $step->targetServer->ip_address;

        return "curl -sI --resolve {$domain}:80:{$ip} http://{$domain}/ | head -n 5\n\n"
            ."# Or browse the site on the new server by adding this line to /etc/hosts for a moment:\n"
            ."{$ip} ".implode(' ', $step->site->hostnames());
    }

    /**
     * The command that lets Vito log in to a freshly rebuilt server.
     */
    public static function authorizeKey(Server $server, ?string $publicKey): string
    {
        $key = filled($publicKey) ? trim($publicKey) : '<paste the Vito public key here, or save it in the settings>';

        $timezone = SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->where('key', 'timezone')->value('data')['timezone'] ?? null;
        $setTimezone = preg_match('#^[A-Za-z_+\-/0-9]+$#', (string) $timezone) === 1 ? " && timedatectl set-timezone {$timezone}" : '';

        return "ssh-keygen -R {$server->ip_address}\n"
            .self::ssh($server)." \"mkdir -p ~/.ssh && echo '{$key}' >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys{$setTimezone}\"";
    }

    public static function ssh(Server $server, string $user = 'root'): string
    {
        return 'ssh'.($server->ssh_port === 22 ? '' : " -p {$server->ssh_port}")." {$user}@{$server->ip_address}";
    }
}
