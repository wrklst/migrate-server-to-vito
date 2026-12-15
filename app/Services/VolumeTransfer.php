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
 * Parks the sites of a server on a Hetzner volume while the server is rebuilt, so their data never leaves the
 * data centre and nothing travels through this machine while the sites are offline.
 *
 * The copy is made by the Hetzner rescue system, which is root on the server's disk without the server having to
 * give anybody sudo. Databases cannot be read from a disk that is not running, so every site dumps its own before.
 * The volume is only ever attached to this one server, its contents belong to root, and it is protected against
 * deletion until the step that removes it.
 */
class VolumeTransfer
{
    /** Where a site keeps the dump of its database for the copy, next to its files. */
    public const string DUMP = 'vito-migrator-db.sql.gz';

    /** Where the volume is mounted on the rebuilt server. */
    public const string MOUNT = '/mnt/vito-migrator';

    /**
     * The device of a volume on any server it is attached to.
     */
    public static function device(int $volumeId): string
    {
        return "/dev/disk/by-id/scsi-0HC_Volume_{$volumeId}";
    }

    /**
     * Let a site dump its database into its own directory, as its own user, and check the dump.
     *
     * @param  array{name: string, user: string, password: string, host: string}|null  $database  The database of a site that is
     *                                                                                            not WordPress.
     * @return array{tables: int, bytes: int}|null Null when the site has no database on the server.
     */
    public function dump(Site $site, Server $server, ?array $database = null): ?array
    {
        if (! $site->is_wordpress && $database === null) {
            return null;
        }

        $path = TransferScript::sitePath(Panel::SpinupWp, $site);
        $file = dirname($path).'/'.self::DUMP;
        $wordpress = TransferScript::webRoot(Panel::SpinupWp, $site);
        $user = $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp);
        $prepare = 'true';

        // On a Forge server all sites share one home directory; their dumps lie side by side in a directory of their own.
        if ($server->panel === Panel::Forge) {
            $file = self::forgeDump($site);
            $user = $site->site_user ?: TransferScript::loginUser(Panel::Forge);
            $prepare = 'mkdir -p '.dirname($file).' && chmod 700 '.dirname($file);
        }
        $export = $site->is_wordpress
            ? "cd {$wordpress} && wp db export - --single-transaction --skip-plugins --skip-themes"
            : SiteBackup::mysql('mysqldump --single-transaction --no-tablespaces', $database).' '.escapeshellarg($database['name']);
        $count = $site->is_wordpress
            ? "cd {$wordpress} && wp db tables --all-tables --skip-plugins --skip-themes 2>/dev/null | wc -l | tr -d ' '"
            : SiteBackup::mysql('mysql -N', $database).' '.escapeshellarg($database['name'])." -e 'SHOW TABLES' 2>/dev/null | wc -l | tr -d ' '";

        $script = <<<BASH
        set -o pipefail
        umask 077
        {$prepare}
        TABLES=\$({$count})
        {$export} | gzip -c > {$file}.part || { rm -f {$file}.part; echo "dump-failed"; exit 0; }
        gzip -t {$file}.part || { rm -f {$file}.part; echo "dump-damaged"; exit 0; }
        CREATED=\$(gunzip -c {$file}.part | grep -c '^CREATE TABLE' || true)
        ENDED=\$(gunzip -c {$file}.part | tail -c 300 | grep -c 'Dump completed' || true)
        mv {$file}.part {$file}
        echo "tables=\$TABLES created=\$CREATED ended=\$ENDED bytes=\$(wc -c < {$file} | tr -d ' ')"
        BASH;

        $output = Process::timeout(3 * 3600)->input($script)->run(
            $this->ssh($server, $user).' bash -s'
        )->throw()->output();

        if (preg_match('/tables=(\d+) created=(\d+) ended=(\d+) bytes=(\d+)/', $output, $found) !== 1) {
            throw new RuntimeException("The database of {$site->domain} could not be dumped on {$server->name}: ".trim($output));
        }

        [, $tables, $created, $ended, $bytes] = array_map('intval', $found);

        if ($tables === 0 || $created < $tables || $ended === 0) {
            throw new RuntimeException("The database dump of {$site->domain} is incomplete: {$created} of {$tables} tables, ".($ended ? 'finished' : 'not finished').'.');
        }

        return ['tables' => $created, 'bytes' => $bytes];
    }

    /**
     * Where the dump of a site lies on a Forge server until the rescue system fetches it.
     */
    public static function forgeDump(Site $site): string
    {
        return '/home/'.($site->site_user ?: TransferScript::loginUser(Panel::Forge))."/.vito-migrator/{$site->domain}.sql.gz";
    }

    /**
     * The program the rescue system runs as root: copy every site and the configuration of the server to the
     * volume, and build the same configuration archive that "Back up the server configuration" builds with sudo.
     *
     * @param  Collection<int, Site>  $sites
     */
    public function copyScript(Collection $sites, int $volumeId): string
    {
        $device = self::device($volumeId);
        $domains = $sites->pluck('domain')->implode(' ');
        $dump = self::DUMP;

        return <<<BASH
        #!/bin/bash
        # Written by the Vito migrator. Runs in the Hetzner rescue system.
        set -uo pipefail
        exec > /root/vito-copy.log 2>&1
        fail() { echo "FAILED: \$1"; echo failed > /root/vito-copy.state; exit 1; }
        echo running > /root/vito-copy.state

        VOLUME={$device}
        [ -b "\$VOLUME" ] || fail "the volume is not attached"

        # The disk of the server: the largest ext4 file system that is not the volume.
        DISK=\$(lsblk -blnpo NAME,FSTYPE,SIZE | awk '\$2=="ext4"{print \$3" "\$1}' | grep -v " \$(readlink -f "\$VOLUME")\$" | sort -n | tail -n 1 | cut -d' ' -f2)
        [ -n "\$DISK" ] || fail "the disk of the server was not found"

        mkdir -p /mnt/old /mnt/volume
        mountpoint -q /mnt/old || mount -o ro "\$DISK" /mnt/old || fail "the disk of the server cannot be mounted"
        mountpoint -q /mnt/volume || mount "\$VOLUME" /mnt/volume || fail "the volume cannot be mounted"
        [ -d /mnt/old/sites ] || fail "the disk has no /sites directory"

        # Only root gets at what is on the volume.
        chown root:root /mnt/volume && chmod 700 /mnt/volume
        mkdir -p /mnt/volume/sites

        for domain in {$domains}; do
            [ -d "/mnt/old/sites/\$domain/files" ] || fail "\$domain has no files on the disk"
            mkdir -p "/mnt/volume/sites/\$domain"
            rsync -aH --numeric-ids --delete --exclude=/logs --exclude=/cache --exclude=/backups "/mnt/old/sites/\$domain/" "/mnt/volume/sites/\$domain/" || fail "copying \$domain"
            echo "SITE \$domain files=\$(find "/mnt/volume/sites/\$domain/files" ! -type d | wc -l) source=\$(find "/mnt/old/sites/\$domain/files" ! -type d | wc -l) dump=\$(stat -c %s "/mnt/volume/sites/\$domain/{$dump}" 2>/dev/null || echo 0)"
        done

        # The whole configuration stays on the volume, and what the migration needs of it goes into an archive.
        rsync -aH --numeric-ids --delete /mnt/old/etc/ /mnt/volume/etc/ || fail "copying /etc"
        mkdir -p /mnt/volume/cron && cp -a /mnt/old/var/spool/cron/crontabs/. /mnt/volume/cron/ 2>/dev/null

        B=\$(mktemp -d); mkdir -p \$B/etc \$B/runtime \$B/sites
        for path in nginx php mysql redis supervisor cron.d crontab logrotate.d letsencrypt/renewal ssh/sshd_config sysctl.conf sysctl.d security/limits.conf fail2ban ufw; do
            [ -e "/mnt/old/etc/\$path" ] && mkdir -p "\$B/etc/\$(dirname "\$path")" && cp -a "/mnt/old/etc/\$path" "\$B/etc/\$path"
        done
        for file in /mnt/old/var/spool/cron/crontabs/*; do [ -f "\$file" ] && cp "\$file" "\$B/runtime/crontab-\$(basename "\$file").txt"; done
        cat /mnt/old/etc/timezone > \$B/runtime/time.txt 2>/dev/null

        for domain in {$domains}; do
            mkdir -p "\$B/sites/\$domain"
            for file in wp-config.php .env .user.ini .htaccess php.ini; do
                for dir in "/mnt/old/sites/\$domain/files" "/mnt/old/sites/\$domain"; do
                    [ -f "\$dir/\$file" ] && cp -a "\$dir/\$file" "\$B/sites/\$domain/" && break
                done
            done
            grep -rl -- "\$domain" /mnt/old/etc/nginx /mnt/old/etc/php 2>/dev/null | sed 's#^/mnt/old##' > "\$B/sites/\$domain/config-files.txt"

            # The password file of a site that is protected with basic auth. Paths in the configuration are those
            # of the running server, so they are looked up below the mounted disk.
            for file in \$( (sed 's#^#/mnt/old#' "\$B/sites/\$domain/config-files.txt"; find /mnt/old/etc/nginx -type f -path "*\$domain*" 2>/dev/null) | sort -u | xargs -r grep -hoE "auth_basic_user_file[[:space:]]+[^;]+" 2>/dev/null | awk '{print \$2}' | sort -u); do
                [ -f "/mnt/old\$file" ] && cp "/mnt/old\$file" "\$B/sites/\$domain/htpasswd" && break
            done

            # The certificate of the site with its key, the one that is valid longest.
            best=""; best_end=0
            for live in /mnt/old/etc/letsencrypt/live/*/; do
                name=\$(basename "\$live"); archive="/mnt/old/etc/letsencrypt/archive/\$name"
                chain=\$(ls -1v "\$archive"/fullchain*.pem 2>/dev/null | tail -n 1); key=\$(ls -1v "\$archive"/privkey*.pem 2>/dev/null | tail -n 1)
                [ -f "\$chain" ] && [ -f "\$key" ] || continue
                openssl x509 -in "\$chain" -noout -ext subjectAltName 2>/dev/null | grep -qE "DNS:\$domain(,|[[:space:]]*\$)" || continue
                end=\$(date -d "\$(openssl x509 -in "\$chain" -noout -enddate | cut -d= -f2)" +%s 2>/dev/null || echo 0)
                [ "\$end" -gt "\$best_end" ] && best="\$chain|\$key" && best_end=\$end
            done
            [ -n "\$best" ] && mkdir -p "\$B/sites/\$domain/certificate" && cp "\${best%%|*}" "\$B/sites/\$domain/certificate/fullchain.pem" && cp "\${best##*|}" "\$B/sites/\$domain/certificate/privkey.pem"
        done

        mkdir -p /mnt/volume/config
        tar -czf /mnt/volume/config/config-backup.tar.gz -C \$B . || fail "writing the configuration archive"
        cp /mnt/volume/config/config-backup.tar.gz /root/config-backup.tar.gz && chmod 600 /root/config-backup.tar.gz
        rm -rf \$B

        sync
        umount /mnt/volume || fail "the volume cannot be unmounted"
        umount /mnt/old
        echo "COPIED"
        echo done > /root/vito-copy.state
        BASH;
    }

    /**
     * The same program for a Forge server. Forge keeps every site in the home directory of one user and, with
     * zero-downtime deployments, several releases of it; only the live release travels, with what lies beside the
     * releases. What else is in that home directory (keys, scripts, tool configuration) is kept on the volume too.
     *
     * @param  Collection<int, Site>  $sites
     */
    public function forgeCopyScript(Collection $sites, int $volumeId, string $user, ?array $docker = null, ?array $mail = null, array $zones = []): string
    {
        $cacheCopy = HostExtras::copyCommands($zones);
        $dockerCopy = DockerApps::copyCommands($docker, $user);
        $mailCopy = InboundMail::copyCommands($mail);
        $device = self::device($volumeId);
        $domains = $sites->pluck('domain')->implode(' ');
        $dump = self::DUMP;
        $excludes = $sites->map(fn (Site $site) => "--exclude=/{$site->domain}")->implode(' ');

        return <<<BASH
        #!/bin/bash
        # Written by the Vito migrator. Runs in the Hetzner rescue system.
        set -uo pipefail
        exec > /root/vito-copy.log 2>&1
        fail() { echo "FAILED: \$1"; echo failed > /root/vito-copy.state; exit 1; }
        echo running > /root/vito-copy.state

        VOLUME={$device}
        [ -b "\$VOLUME" ] || fail "the volume is not attached"

        # The disk of the server: the largest ext4 file system that is not the volume.
        DISK=\$(lsblk -blnpo NAME,FSTYPE,SIZE | awk '\$2=="ext4"{print \$3" "\$1}' | grep -v " \$(readlink -f "\$VOLUME")\$" | sort -n | tail -n 1 | cut -d' ' -f2)
        [ -n "\$DISK" ] || fail "the disk of the server was not found"

        mkdir -p /mnt/old /mnt/volume
        mountpoint -q /mnt/old || mount -o ro "\$DISK" /mnt/old || fail "the disk of the server cannot be mounted"
        mountpoint -q /mnt/volume || mount "\$VOLUME" /mnt/volume || fail "the volume cannot be mounted"
        HOME_DIR=/mnt/old/home/{$user}
        [ -d "\$HOME_DIR" ] || fail "the disk has no /home/{$user} directory"

        # Only root gets at what is on the volume.
        chown root:root /mnt/volume && chmod 700 /mnt/volume
        mkdir -p /mnt/volume/sites

        for domain in {$domains}; do
            SRC="\$HOME_DIR/\$domain"
            [ -d "\$SRC" ] || fail "\$domain has no directory on the disk"
            mkdir -p "/mnt/volume/sites/\$domain/files"
            FILTER=(); SOURCE=0
            if [ -L "\$SRC/current" ] && [ -d "\$SRC/releases" ]; then
                LIVE=\$(basename "\$(readlink "\$SRC/current")")
                [ -d "\$SRC/releases/\$LIVE" ] || fail "the live release of \$domain was not found"
                FILTER=(--include="/releases/\$LIVE/***" --exclude='/releases/*' --exclude=/current)
                SOURCE=\$(( \$(find "\$SRC" -path "\$SRC/releases" -prune -o ! -type d -print | grep -cvx "\$SRC/current") + \$(find "\$SRC/releases/\$LIVE" ! -type d | wc -l) ))
                echo "\$LIVE" > "/mnt/volume/sites/\$domain/live-release"
            else
                SOURCE=\$(find "\$SRC" ! -type d | wc -l)
            fi
            rsync -aH --numeric-ids --delete "\${FILTER[@]}" "\$SRC/" "/mnt/volume/sites/\$domain/files/" || fail "copying \$domain"
            [ -f "\$HOME_DIR/.vito-migrator/\$domain.sql.gz" ] && cp -p "\$HOME_DIR/.vito-migrator/\$domain.sql.gz" "/mnt/volume/sites/\$domain/{$dump}"
            echo "SITE \$domain files=\$(find "/mnt/volume/sites/\$domain/files" ! -type d | wc -l) source=\$SOURCE dump=\$(stat -c %s "/mnt/volume/sites/\$domain/{$dump}" 2>/dev/null || echo 0)"
        done

        # What else the user of the sites had: keys, scripts, the configuration of tools. Not the sites again.
        mkdir -p /mnt/volume/home
        rsync -aH --numeric-ids --delete {$excludes} --exclude=/.vito-migrator --include=/.cache/ --include='/.cache/puppeteer/***' --exclude='/.cache/*' --exclude=/.npm --exclude=/.composer/cache "\$HOME_DIR/" /mnt/volume/home/ || fail "copying the home directory"

        {$dockerCopy}
        {$mailCopy}
        {$cacheCopy}

        # The whole configuration stays on the volume, and what the migration needs of it goes into an archive.
        rsync -aH --numeric-ids --delete /mnt/old/etc/ /mnt/volume/etc/ || fail "copying /etc"
        mkdir -p /mnt/volume/var/spool && rsync -aH --numeric-ids --delete /mnt/old/var/spool/cron/ /mnt/volume/var/spool/cron/ 2>/dev/null

        B=\$(mktemp -d); mkdir -p \$B/etc \$B/runtime \$B/sites
        for path in nginx php mysql redis supervisor cron.d crontab logrotate.d ssh/sshd_config sysctl.conf sysctl.d security/limits.conf fail2ban ufw memcached.conf; do
            [ -e "/mnt/old/etc/\$path" ] && mkdir -p "\$B/etc/\$(dirname "\$path")" && cp -a "/mnt/old/etc/\$path" "\$B/etc/\$path"
        done
        # Forge keeps certificates and keys below /etc/nginx/ssl; the archive holds them per site, not twice.
        rm -rf "\$B/etc/nginx/ssl"
        for file in /mnt/old/var/spool/cron/crontabs/*; do [ -f "\$file" ] && cp "\$file" "\$B/runtime/crontab-\$(basename "\$file").txt"; done
        cat /mnt/old/etc/timezone > \$B/runtime/time.txt 2>/dev/null

        for domain in {$domains}; do
            mkdir -p "\$B/sites/\$domain"
            for file in .env auth.json; do [ -f "\$HOME_DIR/\$domain/\$file" ] && cp -a "\$HOME_DIR/\$domain/\$file" "\$B/sites/\$domain/"; done
            grep -rl -- "\$domain" /mnt/old/etc/nginx /mnt/old/etc/supervisor 2>/dev/null | grep -v '/ssl/' | sed 's#^/mnt/old##' > "\$B/sites/\$domain/config-files.txt"

            for file in \$(sed 's#^#/mnt/old#' "\$B/sites/\$domain/config-files.txt" | xargs -r grep -hoE "auth_basic_user_file[[:space:]]+[^;]+" 2>/dev/null | awk '{print \$2}' | sort -u); do
                [ -f "/mnt/old\$file" ] && cp "/mnt/old\$file" "\$B/sites/\$domain/htpasswd" && break
            done

            # The certificate the vhost of the site names, with its key.
            VHOST="/mnt/old/etc/nginx/sites-available/\$domain"
            # Forge writes it into the vhost itself or into the site.conf the vhost includes.
            INCLUDED=\$(grep -hoE "include[[:space:]]+forge-conf/[0-9]+/site.conf" "\$VHOST" 2>/dev/null | awk '{print "/mnt/old/etc/nginx/"\$2}' | head -n 1)
            CRT=\$(grep -hoE "ssl_certificate[[:space:]]+[^;]+" "\$VHOST" \$INCLUDED 2>/dev/null | awk '{print \$2}' | head -n 1)
            KEY=\$(grep -hoE "ssl_certificate_key[[:space:]]+[^;]+" "\$VHOST" \$INCLUDED 2>/dev/null | awk '{print \$2}' | head -n 1)
            if [ -f "/mnt/old\$CRT" ] && [ -f "/mnt/old\$KEY" ]; then
                mkdir -p "\$B/sites/\$domain/certificate" && cp "/mnt/old\$CRT" "\$B/sites/\$domain/certificate/fullchain.pem" && cp "/mnt/old\$KEY" "\$B/sites/\$domain/certificate/privkey.pem"
            fi
        done

        mkdir -p /mnt/volume/config
        tar -czf /mnt/volume/config/config-backup.tar.gz -C \$B . || fail "writing the configuration archive"
        cp /mnt/volume/config/config-backup.tar.gz /root/config-backup.tar.gz && chmod 600 /root/config-backup.tar.gz
        rm -rf \$B

        sync
        umount /mnt/volume || fail "the volume cannot be unmounted"
        umount /mnt/old
        echo "COPIED"
        echo done > /root/vito-copy.state
        BASH;
    }

    /**
     * Start the copy in the rescue system. It keeps running when the connection drops.
     *
     * @param  Collection<int, Site>  $sites
     */
    public function startCopy(Server $server, Collection $sites, int $volumeId): void
    {
        $script = $server->panel === Panel::Forge
            ? $this->forgeCopyScript($sites, $volumeId, TransferScript::loginUser(Panel::Forge), DockerApps::of($server), InboundMail::of($server), HostExtras::of($server)['zones'])
            : $this->copyScript($sites, $volumeId);

        Process::timeout(120)->input($script)->run(
            $this->rescue($server)." 'cat > /root/vito-copy.sh && chmod 700 /root/vito-copy.sh && rm -f /root/vito-copy.state && (nohup /root/vito-copy.sh > /dev/null 2>&1 &) && sleep 1 && echo started'"
        )->throw();
    }

    /**
     * How the copy in the rescue system is doing.
     *
     * @return array{state: string, log: string, sites: array<string, array{files: int, source: int, dump: int}>, volumes: array<string, array{files: int, source: int}>, images: array<string, int>, mail: ?int, caches: array<int, array{files: int, source: int}>}
     */
    public function copyState(Server $server): array
    {
        $output = Process::timeout(60)->run(
            $this->rescue($server)." 'cat /root/vito-copy.state 2>/dev/null || echo none; echo ---LOG---; tail -n 200 /root/vito-copy.log 2>/dev/null'"
        )->throw()->output();

        [$state, $log] = array_pad(explode('---LOG---', $output, 2), 2, '');
        preg_match_all('/^SITE (\S+) files=(\d+) source=(\d+) dump=(\d+)/m', $log, $found, PREG_SET_ORDER);
        preg_match_all('/^VOLUME (\S+) files=(\d+) source=(\d+)/m', $log, $volumes, PREG_SET_ORDER);
        preg_match_all('/^IMAGE (\S+) bytes=(\d+)/m', $log, $images, PREG_SET_ORDER);
        preg_match('/^MAIL waiting=(\d+)/m', $log, $mail);
        preg_match_all('/^CACHE (\d+) files=(\d+) source=(\d+)/m', $log, $caches, PREG_SET_ORDER);
        preg_match('/^FONTS files=(\d+) source=(\d+)/m', $log, $fonts);

        return [
            'state' => trim($state),
            'log' => trim($log),
            'sites' => collect($found)->mapWithKeys(fn (array $site) => [$site[1] => ['files' => (int) $site[2], 'source' => (int) $site[3], 'dump' => (int) $site[4]]])->all(),
            'volumes' => collect($volumes)->mapWithKeys(fn (array $volume) => [$volume[1] => ['files' => (int) $volume[2], 'source' => (int) $volume[3]]])->all(),
            'images' => collect($images)->mapWithKeys(fn (array $image) => [$image[1] => (int) $image[2]])->all(),
            'mail' => isset($mail[1]) ? (int) $mail[1] : null,
            'caches' => collect($caches)->mapWithKeys(fn (array $cache) => [(int) $cache[1] => ['files' => (int) $cache[2], 'source' => (int) $cache[3]]])->all(),
            'fonts' => $fonts ? ['files' => (int) $fonts[1], 'source' => (int) $fonts[2]] : null,
        ];
    }

    /**
     * Fetch the configuration archive the rescue system built, to where the configuration backup of the server is kept.
     */
    public function downloadConfiguration(Server $server): void
    {
        $path = ConfigBackup::path($server);
        File::ensureDirectoryExists(dirname($path));

        Process::timeout(600)->run(['bash', '-c', $this->rescue($server)." 'cat /root/config-backup.tar.gz' > ".escapeshellarg("{$path}.part")])->throw();
        Process::timeout(120)->run(['gzip', '-t', "{$path}.part"])->throw();
        File::move("{$path}.part", $path);
        chmod($path, 0600);
    }

    /**
     * Whether the rescue system of the server answers.
     */
    public function inRescue(Server $server): bool
    {
        $probe = Process::timeout(30)->run($this->rescue($server).' hostname');

        return $probe->successful() && trim($probe->output()) === 'rescue';
    }

    /**
     * Mount the volume on the rebuilt server, read-only and for root only.
     */
    public function mount(Server $server, int $volumeId): void
    {
        $device = self::device($volumeId);
        $mount = self::MOUNT;

        Process::timeout(120)->input(<<<BASH
        set -e
        # Hetzner reports the volume as attached a moment before the server sees the device.
        for i in \$(seq 1 20); do [ -b {$device} ] && break; sleep 2; done
        [ -b {$device} ] || { echo "The volume is not attached to the server yet."; exit 1; }
        mkdir -p {$mount}
        mountpoint -q {$mount} || mount -o ro {$device} {$mount}
        [ -d {$mount}/sites ]
        BASH)->run($this->ssh($server, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->throw();
    }

    /**
     * Put back what the old server had in the web server's conf.d and the new one lacks: the addresses of a proxy
     * in front of the sites whose visitors' addresses are to be seen, limits for requests, sizes of uploads. A file
     * the new web server does not accept is taken out again.
     *
     * @return list<string> What was carried over and what was not.
     */
    public function restoreWebServerExtras(Server $server): array
    {
        $mount = self::MOUNT;

        $output = Process::timeout(120)->input(<<<BASH
        # Files somebody put beside the configuration: lists of addresses and maps that files in conf.d and vhosts read.
        for file in {$mount}/etc/nginx/*; do
            [ -f "\$file" ] || continue
            name=\$(basename "\$file")
            case "\$name" in nginx.conf|dhparams.pem|forge_fastcgi_defaults) continue;; esac
            [ -e "/etc/nginx/\$name" ] && continue
            install -m 644 -o root -g root "\$file" "/etc/nginx/\$name" && echo "beside \$name"
        done
        for file in {$mount}/etc/nginx/conf.d/*.conf; do
            [ -f "\$file" ] || continue
            name=\$(basename "\$file")
            [ -e "/etc/nginx/conf.d/\$name" ] && { echo "present \$name"; continue; }
            # Compression is set up for every site by the migrator itself; Forge's own file would say it twice.
            [ "\$name" = gzip.conf ] && continue
            cp "\$file" "/etc/nginx/conf.d/\$name"
            if nginx -t > /dev/null 2>&1; then echo "added \$name"; else rm -f "/etc/nginx/conf.d/\$name"; echo "refused \$name"; fi
        done
        # A server that turns away what is asked of names no site answers for, where the old server had one and
        # nothing here is the default yet. Without it the first site in the alphabet answers for every unknown name.
        if grep -lsE '^[[:space:]]*return[[:space:]]+444;' {$mount}/etc/nginx/sites-enabled/* {$mount}/etc/nginx/sites-available/* 2> /dev/null | xargs -r grep -lsE 'default_server' > /dev/null 2>&1 \\
            && ! grep -rsqE 'listen[^;]*443[^;]*default_server' /etc/nginx/sites-enabled /etc/nginx/conf.d /etc/nginx/nginx.conf; then
            cat > /etc/nginx/sites-available/000-catch-all <<'CATCHALL'
        # Written by the Vito migrator, as the old server had it: names no site answers for get no answer over HTTPS.
        # Over HTTP the default server of Vito answers them, which also checks the domains of new sites.
        server {
            listen 443 ssl default_server;
            listen [::]:443 ssl default_server;
            server_name _;
            ssl_reject_handshake on;
            return 444;
        }
        CATCHALL
            ln -sf /etc/nginx/sites-available/000-catch-all /etc/nginx/sites-enabled/000-catch-all
            if nginx -t > /dev/null 2>&1; then echo "catchall ok"; else rm -f /etc/nginx/sites-enabled/000-catch-all /etc/nginx/sites-available/000-catch-all; echo "catchall refused"; fi
        fi
        nginx -t > /dev/null 2>&1 && systemctl reload nginx
        BASH)->run($this->ssh($server, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->output();

        preg_match_all('/^(added|refused) (\S+)$/m', $output, $found, PREG_SET_ORDER);
        preg_match_all('/^beside (\S+)$/m', $output, $beside);

        return [
            ...($beside[1] ? ['Web server: what lay beside its configuration on the old server is in place again: '.implode(', ', $beside[1]).'.'] : []),
            ...array_map(fn (array $line) => $line[1] === 'added'
                ? "Web server: {$line[2]} of the old server is in place again."
                : "! Web server: {$line[2]} of the old server was not taken over, the new web server does not accept it next to its own configuration.", $found),
            ...(str_contains($output, 'catchall ok') ? ['Web server: names no site answers for get no answer, as on the old server.'] : []),
            ...(str_contains($output, 'catchall refused') ? ['! Web server: the server that turns away unknown names could not be written; the first site in the alphabet answers for them.'] : []),
        ];
    }

    /**
     * What the one user of a Forge server kept in its home directory beside the sites: scripts, notes, files it
     * put there by hand. On Vito every site has a user of its own, so these go to the user that manages the
     * server, with the directories of the sites named where they are now. Hidden files (keys, the settings of
     * tools) are given to the site users when their sites are restored and are not copied here.
     *
     * A hidden directory comes along where a scheduled job of the old user runs something in it, such as the
     * scripts of a backup: without it the job would start nothing. What those scripts name in the old home
     * directory they name where it is now.
     *
     * @param  array<string, string>  $paths  Old directory of every site => its new one.
     * @param  list<array{expression: string, command: string}>  $jobs  What the old user had scheduled itself.
     * @return list<string>
     */
    public function restoreHome(Server $server, array $paths, array $jobs = [], string $oldHome = '/home/forge'): array
    {
        $mount = self::MOUNT;
        $user = TransferScript::loginUser(Panel::Vito);
        $target = "/home/{$user}/from-old-server";
        $rewrite = DockerApps::rewriteCommands($paths, $target, 3);
        $hidden = collect($jobs)->flatMap(fn (array $job) => preg_match_all('#'.preg_quote(rtrim($oldHome, '/'), '#').'/(\.[A-Za-z0-9_][A-Za-z0-9._-]*)/#', $job['command'], $found) > 0 ? $found[1] : [])
            ->reject(fn (string $name) => in_array($name, ['.config', '.cache', '.ssh', '.vito-migrator'], true))->unique()->values();
        $include = $hidden->map(fn (string $name) => '--include='.escapeshellarg("/{$name}/***"))->implode(' ');
        $named = $hidden->map(fn (string $name) => escapeshellarg("{$target}/{$name}"))->implode(' ');
        $home = rtrim($oldHome, '/');
        $ofHome = $hidden->isEmpty() ? 'true' : "grep -rlIZ --include='*.sh' -- '{$home}/' {$named} 2> /dev/null | xargs -0 -r sed -i 's#{$home}/\\.config/rclone#/home/{$user}/.config/rclone#g; s#{$home}/#{$target}/#g'";

        $output = Process::timeout(600)->input(<<<BASH
        [ -d {$mount}/home ] || exit 0
        [ -e {$target} ] && { echo "present \$(ls -A {$target} | wc -l)"; exit 0; }
        COUNT=\$(( \$(find {$mount}/home -mindepth 1 -maxdepth 1 ! -name '.*' | wc -l) + {$hidden->count()} ))
        [ "\$COUNT" -gt 0 ] || exit 0
        mkdir -p {$target}
        rsync -a {$include} --exclude='/.*' {$mount}/home/ {$target}/
        {$rewrite}
        {$ofHome}
        for dir in {$named}; do [ -d "\$dir" ] && echo "hidden \$(basename "\$dir")"; done
        chown -R {$user}:{$user} {$target} && chmod 700 {$target}
        echo "copied \$COUNT"
        BASH)->run($this->ssh($server, $user)." 'sudo bash -s'")->output();

        preg_match_all('/^hidden (\S+)$/m', $output, $came);

        return preg_match('/^(copied|present) (\d+)/m', $output, $found) === 1
            ? ["What lay in the home directory of the old server beside the sites ({$found[2]} entries: scripts, notes) is in {$target}, with the directories of the sites named where they are now."
                .($came[1] ? ' With it '.implode(', ', $came[1]).', which scheduled jobs of the old user run something in.' : '')]
            : [];
    }

    public function unmount(Server $server): void
    {
        $mount = self::MOUNT;

        Process::timeout(120)->input("if mountpoint -q {$mount}; then umount {$mount}; fi; rmdir {$mount} 2>/dev/null || true")
            ->run($this->ssh($server, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->throw();
    }

    private function ssh(Server $server, string $user): string
    {
        return "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$server->ssh_port} {$user}@{$server->ip_address}";
    }

    /**
     * The rescue system has another host key on every boot, and nothing of it is remembered.
     */
    private function rescue(Server $server): string
    {
        return "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR -o ServerAliveInterval=30 root@{$server->ip_address}";
    }
}
