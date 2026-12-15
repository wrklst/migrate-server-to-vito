<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Copies sites of a Forge server to a stand-in server while they run, for sites that must not go offline while
 * their own server is rebuilt.
 *
 * What arrives on the stand-in is laid out like the volume the rescue system fills, in the same place, so the
 * site is restored and set up there by the very steps that restore it on its rebuilt server later. The copy
 * goes from server to server; this machine only starts it and lends its SSH key through the agent for the time
 * it runs. Nothing is written on the old server but one archive in the home directory, which is fetched and
 * removed again.
 */
class LiveCopy
{
    private const string ARCHIVE = '.vito-migrator-live-config.tar.gz';

    /**
     * The program that runs on the old server, as its one user.
     *
     * @param  Collection<int, Site>  $sites  The sites that get a stand-in.
     * @param  Collection<int, Site>  $all  Every site of the server; their directories are not part of the home directory.
     */
    public function script(Collection $sites, Collection $all, Server $target, string $user): string
    {
        $mount = VolumeTransfer::MOUNT;
        $login = TransferScript::loginUser(Panel::Vito);
        $domains = $sites->pluck('domain')->implode(' ');
        $excludes = $all->map(fn (Site $site) => "--exclude=/{$site->domain}")->implode(' ');
        $archive = self::ARCHIVE;

        return <<<BASH
        set -uo pipefail
        fail() { echo "FAILED: \$1"; exit 1; }
        T={$login}@{$target->ip_address}
        M={$mount}
        SSH="ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15 -p {$target->ssh_port}"
        HOME_DIR=/home/{$user}
        # This program arrives on standard input; a command on the other server must not read it away.
        remote() { \$SSH \$T "\$@" < /dev/null; }

        remote "sudo install -d -m 700 -o root -g root \$M && sudo mkdir -p \$M/sites \$M/home \$M/etc \$M/config" || fail "the stand-in server does not let this server in with the key of the machine that runs the migrator"

        # A site that runs writes while it is read: a file that is gone again by the time it is its turn is no error.
        push() { rsync -aH --numeric-ids --delete -e "\$SSH" --rsync-path="sudo rsync" "\$@"; local code=\$?; [ \$code -eq 0 ] || [ \$code -eq 24 ]; }

        for domain in {$domains}; do
            SRC="\$HOME_DIR/\$domain"
            [ -d "\$SRC" ] || fail "\$domain has no directory on the server"
            remote "sudo mkdir -p \$M/sites/\$domain/files"
            FILTER=(); LIVE=
            if [ -L "\$SRC/current" ] && [ -d "\$SRC/releases" ]; then
                LIVE=\$(basename "\$(readlink "\$SRC/current")")
                [ -d "\$SRC/releases/\$LIVE" ] || fail "the live release of \$domain was not found"
                FILTER=(--include="/releases/\$LIVE/***" --exclude='/releases/*' --exclude=/current)
            fi
            push "\${FILTER[@]}" "\$SRC/" "\$T:\$M/sites/\$domain/files/" || fail "copying \$domain"
            echo "SITE \$domain files=\$(remote "sudo find \$M/sites/\$domain/files ! -type d | wc -l") release=\$LIVE"
        done

        # What else the user of the sites had: keys, the configuration of tools, the browsers of Puppeteer.
        push {$excludes} --exclude=/.vito-migrator --exclude=/{$archive} --include=/.cache/ --include='/.cache/puppeteer/***' --exclude='/.cache/*' --exclude=/.npm --exclude=/.composer/cache "\$HOME_DIR/" "\$T:\$M/home/" || fail "copying the home directory"

        # Of the configuration only what this user can read: the web server and AppArmor profiles. What it cannot
        # read is left out, which rsync reports as an incomplete transfer.
        rsync -aH --numeric-ids --delete -e "\$SSH" --rsync-path="sudo rsync" --include=/nginx/ --include='/nginx/***' --include=/apparmor.d/ --include='/apparmor.d/***' --exclude='/*' /etc/ "\$T:\$M/etc/" 2> /dev/null
        remote "sudo test -f \$M/etc/nginx/nginx.conf" || fail "copying the configuration of the web server"

        if [ -d /usr/local/share/fonts ] && [ -n "\$(find /usr/local/share/fonts -type f -print -quit)" ]; then
            remote "sudo mkdir -p \$M/fonts"
            push /usr/local/share/fonts/ "\$T:\$M/fonts/" || fail "copying the fonts in /usr/local/share/fonts"
            echo "FONTS files=\$(remote "sudo find \$M/fonts -type f | wc -l") source=\$(find /usr/local/share/fonts -type f | wc -l)"
        fi

        # The archive the vhosts and certificates of the sites are read from, as the rescue system writes it.
        B=\$(mktemp -d); mkdir -p \$B/etc \$B/sites
        cp -a /etc/nginx \$B/etc/nginx 2> /dev/null; rm -rf \$B/etc/nginx/ssl
        # The pools of PHP: those this user can read, and those somebody with sudo made readable for this copy.
        for file in /etc/php/*/fpm/pool.d/*.conf; do [ -r "\$file" ] && mkdir -p "\$B\$(dirname "\$file")" && cp "\$file" "\$B\$file"; done
        [ -d "\$HOME_DIR/.vito-migrator/etc/php" ] && cp -a "\$HOME_DIR/.vito-migrator/etc/php" \$B/etc/ 2> /dev/null
        for domain in {$domains}; do
            mkdir -p "\$B/sites/\$domain"
            for file in .env auth.json; do [ -f "\$HOME_DIR/\$domain/\$file" ] && cp -a "\$HOME_DIR/\$domain/\$file" "\$B/sites/\$domain/"; done
            VHOST="/etc/nginx/sites-available/\$domain"
            INCLUDED=\$(grep -hoE "include[[:space:]]+forge-conf/[0-9]+/site.conf" "\$VHOST" 2> /dev/null | awk '{print "/etc/nginx/"\$2}' | head -n 1)
            CRT=\$(grep -hoE "ssl_certificate[[:space:]]+[^;]+" "\$VHOST" \$INCLUDED 2> /dev/null | awk '{print \$2}' | head -n 1)
            KEY=\$(grep -hoE "ssl_certificate_key[[:space:]]+[^;]+" "\$VHOST" \$INCLUDED 2> /dev/null | awk '{print \$2}' | head -n 1)
            if [ -r "\$CRT" ] && [ -r "\$KEY" ]; then
                mkdir -p "\$B/sites/\$domain/certificate" && cp "\$CRT" "\$B/sites/\$domain/certificate/fullchain.pem" && cp "\$KEY" "\$B/sites/\$domain/certificate/privkey.pem"
                echo "CERTIFICATE \$domain"
            fi
        done
        ( umask 077; tar -czf "\$HOME_DIR/{$archive}" -C \$B . ) || fail "writing the configuration archive"
        rm -rf \$B
        echo "COPIED"
        BASH;
    }

    /**
     * Copy the sites to the stand-in and fetch the archive with their vhosts and certificates.
     *
     * @param  Collection<int, Site>  $sites
     * @return array{sites: array<string, array{files: int, release: string}>, fonts: array{files: int, source: int}|null, certificates: list<string>}
     */
    public function run(Server $source, Collection $sites, Server $target): array
    {
        set_time_limit(0);

        $user = TransferScript::loginUser(Panel::Forge);
        $all = Site::query()->where('current_server_id', $source->id)->get();
        $output = Process::timeout(6 * 3600)->input($this->script($sites, $all, $target, $user))->run($this->ssh($source, $user, agent: true).' bash -s 2>&1')->output();

        if (! str_contains($output, "\nCOPIED") && ! str_starts_with($output, 'COPIED')) {
            throw new RuntimeException('The copy to the stand-in server stopped: '.(preg_match('/^FAILED: (.+)$/m', $output, $failed) === 1 ? $failed[1] : trim(substr($output, -400))).'.');
        }

        // The archive holds private keys: it goes where the configuration backups are, and leaves the server again.
        $path = ConfigBackup::path($source);
        File::ensureDirectoryExists(dirname($path));
        $archive = self::ARCHIVE;
        $fetched = Process::timeout(300)->run($this->ssh($source, $user).' '.escapeshellarg("cat ~/{$archive} && rm -f ~/{$archive}"))->throw()->output();

        if ($fetched === '') {
            throw new RuntimeException("The archive with the vhosts and certificates could not be fetched from {$source->name}.");
        }

        File::put($path, $fetched);
        chmod($path, 0600);

        preg_match_all('/^SITE (\S+) files=(\d+) release=(\S*)$/m', $output, $found, PREG_SET_ORDER);
        preg_match('/^FONTS files=(\d+) source=(\d+)/m', $output, $fonts);
        preg_match_all('/^CERTIFICATE (\S+)$/m', $output, $certificates);

        return [
            'sites' => collect($found)->mapWithKeys(fn (array $site) => [$site[1] => ['files' => (int) $site[2], 'release' => $site[3]]])->all(),
            'fonts' => $fonts ? ['files' => (int) $fonts[1], 'source' => (int) $fonts[2]] : null,
            'certificates' => $certificates[1],
        ];
    }

    /**
     * Bring the directory of a site on its rebuilt server to the state it has on the stand-in: what was uploaded,
     * made and deployed there since the stand-in took over. Both are servers of Vito with the same users and
     * paths, so the directory is mirrored as it is.
     *
     * @return int The number of files in the directory afterwards.
     */
    public function syncBack(Server $standIn, Server $target, string $path): int
    {
        set_time_limit(0);

        $login = TransferScript::loginUser(Panel::Vito);
        $path = rtrim($path, '/');
        $php = VitoServices::phpVersion();
        $script = <<<BASH
        set -euo pipefail
        sudo --preserve-env=SSH_AUTH_SOCK rsync -aH --delete -e "ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15 -p {$standIn->ssh_port}" --rsync-path="sudo rsync" {$login}@{$standIn->ip_address}:{$path}/ {$path}/ || [ \$? -eq 24 ]
        # PHP forgets what it had read of the release that was live here.
        sudo systemctl reload php{$php}-fpm
        echo "FILES \$(sudo find {$path} ! -type d | wc -l)"
        BASH;

        $output = Process::timeout(6 * 3600)->input($script)->run($this->ssh($target, $login, agent: true).' bash -s')->throw()->output();

        return preg_match('/^FILES (\d+)$/m', $output, $found) === 1 ? (int) $found[1] : throw new RuntimeException('The directory of the site could not be brought up to date from the stand-in server.');
    }

    /**
     * What a site writes into its storage on the server it leaves: files the other server does not have, or has
     * in an older state, are handed over; nothing is removed. Around the moment DNS moves this is repeated for a
     * while, because a job that was started on the old server finishes there and its result is asked for here.
     *
     * @param  string  $from  The storage directory on the server the site leaves.
     * @param  string  $to  The storage directory on the server it goes to.
     * @param  int  $seconds  How long to keep handing over, every two seconds; 0 for once.
     * @return int The number of files handed over.
     */
    public function handOver(Server $left, Panel $leftPanel, string $from, Server $now, string $to, string $user, int $seconds = 0): int
    {
        $login = TransferScript::loginUser(Panel::Vito);
        $remote = '-e "ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15';

        // From a Forge server its user pushes; from a server of Vito the new one pulls, as root on both ends.
        [$exists, $once] = $leftPanel === Panel::Forge
            ? ["[ -d {$from} ]", "rsync -a --update --itemize-changes {$remote} -p {$now->ssh_port}\" --rsync-path=\"sudo rsync\" --chown={$user}:{$user} {$from}/ {$login}@{$now->ip_address}:{$to}/ < /dev/null | grep -c '^<f'"]
            : ["sudo test -d {$to}", "sudo --preserve-env=SSH_AUTH_SOCK rsync -a --update --itemize-changes {$remote} -p {$left->ssh_port}\" --rsync-path=\"sudo rsync\" {$login}@{$left->ip_address}:{$from}/ {$to}/ < /dev/null | grep -c '^>f'"];

        $script = <<<BASH
        {$exists} || { echo "HANDED 0"; exit 0; }
        TOTAL=0; END=\$((SECONDS + {$seconds}))
        while :; do
            N=\$({$once}); TOTAL=\$((TOTAL + \${N:-0}))
            [ \$SECONDS -ge \$END ] && break
            sleep 2
        done
        echo "HANDED \$TOTAL"
        BASH;

        $output = Process::timeout($seconds + 3600)->input($script)->run($this->ssh($leftPanel === Panel::Forge ? $left : $now, $leftPanel === Panel::Forge ? TransferScript::loginUser(Panel::Forge) : $login, agent: true).' bash -s')->output();

        return preg_match('/^HANDED (\d+)$/m', $output, $found) === 1 ? (int) $found[1] : throw new RuntimeException('What the site wrote last on the server it left could not be handed over: '.trim(substr($output, -300)));
    }

    /**
     * How many queued jobs of a Laravel application with Horizon are waiting or being worked on right now; null
     * where that cannot be told.
     */
    public function pendingJobs(Server $server, Panel $panel, string $path, string $user, string $php): ?int
    {
        $code = 'echo "PENDING ".(interface_exists(\Laravel\Horizon\Contracts\JobRepository::class) ? app(\Laravel\Horizon\Contracts\JobRepository::class)->countPending() : "unknown");';
        $run = "cd {$path} 2> /dev/null && [ -f artisan ] && {$php} artisan tinker --execute=".escapeshellarg($code).' 2> /dev/null';
        $command = $panel === Panel::Forge ? $run : "sudo -u {$user} bash -c ".escapeshellarg($run);

        $output = Process::timeout(60)->input($command)->run($this->ssh($server, TransferScript::loginUser($panel)).' bash -s')->output();

        return preg_match('/PENDING (\d+)/', $output, $found) === 1 ? (int) $found[1] : null;
    }

    private function ssh(Server $server, string $user, bool $agent = false): string
    {
        return 'ssh '.($agent ? '-A ' : '')."-o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$server->ssh_port} {$user}@{$server->ip_address}";
    }
}
