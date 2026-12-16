<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\SetupItem;
use Illuminate\Support\Facades\Process;

/**
 * What somebody set up on a server by hand, beside its sites, and what a rebuilt server needs of it: zones of the
 * web server that vhosts name (and what its caches hold), tools that were installed with apt, and the jobs in the
 * crontab of the one user all sites ran as.
 */
class HostExtras
{
    /**
     * Where the browsers Puppeteer downloaded live on a rebuilt server.
     */
    public const string BROWSERS = '/opt/puppeteer';

    /**
     * @return array{cron: list<array{expression: string, command: string}>, zones: list<array{line: string, cache: ?string, bytes: int}>, tools: list<string>}
     */
    public static function of(Server $server): array
    {
        $items = SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->whereIn('key', ['user_cron', 'web_server_zones', 'tools', 'software'])->get()->keyBy('key');

        return [
            'cron' => $items->get('user_cron')?->data['jobs'] ?? [],
            'zones' => $items->get('web_server_zones')?->data['zones'] ?? [],
            'tools' => $items->get('tools')?->data['packages'] ?? [],
            'software' => $items->get('software')?->data,
        ];
    }

    /**
     * The directories of caches, in the order they are numbered on the volume.
     *
     * @param  list<array{line: string, cache: ?string, bytes: int}>  $zones
     * @return list<string>
     */
    public static function caches(array $zones): array
    {
        return array_values(array_unique(array_filter(array_column(self::serverZones($zones), 'cache'))));
    }

    /**
     * A zone whose cache lies in the directory of a site belongs to that site: its files travel with the site, and
     * it can only be defined once the site is in place. The others belong to the server.
     *
     * @param  list<array{line: string, cache: ?string, bytes: int}>  $zones
     * @return list<array{line: string, cache: ?string, bytes: int}>
     */
    public static function serverZones(array $zones): array
    {
        return array_values(array_filter($zones, fn (array $zone) => ! str_starts_with((string) $zone['cache'], '/home/')));
    }

    /**
     * @param  list<array{line: string, cache: ?string, bytes: int}>  $zones
     * @return list<array{line: string, cache: ?string, bytes: int}>
     */
    public static function siteZones(array $zones, string $sitePath): array
    {
        return array_values(array_filter($zones, fn (array $zone) => str_starts_with((string) $zone['cache'], rtrim($sitePath, '/').'/')));
    }

    /**
     * The part of the program of the rescue system that copies what the caches of the web server hold. A cache
     * can be made again, but an image server that starts with an empty one makes every picture again, for days.
     *
     * @param  list<array{line: string, cache: ?string, bytes: int}>  $zones
     */
    public static function copyCommands(array $zones): string
    {
        $lines = [];

        foreach (self::caches($zones) as $index => $path) {
            $source = escapeshellarg("/mnt/old{$path}");
            $lines[] = <<<BASH
            if [ -d {$source} ]; then
                mkdir -p /mnt/volume/nginx-cache/{$index}
                rsync -aH --numeric-ids --delete {$source}/ /mnt/volume/nginx-cache/{$index}/ || fail "copying the cache {$path}"
                echo "CACHE {$index} files=\$(find /mnt/volume/nginx-cache/{$index} -type f | wc -l) source=\$(find {$source} -type f | wc -l)"
            fi
            BASH;
        }

        // Fonts somebody put on the server for all. They belong to no package, so nothing brings them back.
        $lines[] = <<<'BASH'
        if [ -d /mnt/old/usr/local/share/fonts ] && [ -n "$(find /mnt/old/usr/local/share/fonts -type f -print -quit)" ]; then
            mkdir -p /mnt/volume/fonts
            rsync -aH --numeric-ids --delete /mnt/old/usr/local/share/fonts/ /mnt/volume/fonts/ || fail "copying the fonts in /usr/local/share/fonts"
            echo "FONTS files=$(find /mnt/volume/fonts -type f | wc -l) source=$(find /mnt/old/usr/local/share/fonts -type f | wc -l)"
        fi
        BASH;

        return "\n# The caches of the web server, and fonts installed by hand.\n".implode("\n", $lines);
    }

    /**
     * Put tools, zones and caches in place on the rebuilt server. Each part is done once.
     *
     * @param  array{cron: list<array{expression: string, command: string}>, zones: list<array{line: string, cache: ?string, bytes: int}>, tools: list<string>}  $extras
     * @return list<string>
     */
    public function restore(Server $target, array $extras, string $oldHome = '/home/forge'): array
    {
        $mount = VolumeTransfer::MOUNT;
        $user = TransferScript::loginUser(Panel::Vito);
        $tools = implode(' ', array_filter($extras['tools'], fn (string $package) => preg_match('/^[a-z0-9][a-z0-9.+-]+$/', $package) === 1));
        $zones = implode("\n", array_column(self::serverZones($extras['zones']), 'line'));
        $software = $extras['software'] ?? null;
        $memcached = ($software['memcached'] ?? false) ? '1' : '0';
        $appendOnly = ($software['redis_appendonly'] ?? false) ? '1' : '0';
        $snaps = implode(' ', $software['snaps'] ?? []);
        $npm = collect($software['npm'] ?? [])->map(fn (string $version, string $name) => escapeshellarg($version === '' ? $name : "{$name}@{$version}"))->implode(' ');
        $profiles = implode(' ', array_map('escapeshellarg', $software['apparmor'] ?? []));
        $browsers = self::BROWSERS;
        $oldBrowsers = rtrim($oldHome, '/').'/.cache/puppeteer';
        $caches = collect(self::caches($extras['zones']))->map(fn (string $path, int $index) => "cache {$index} ".escapeshellarg($path))->implode("\n");

        $zoneBlock = $zones === '' ? '' : <<<BASH
        cat > /etc/nginx/conf.d/zones-from-old-server.conf <<'ZONES'
        # Written by the Vito migrator: zones the main configuration of the web server held on the old server.
        {$zones}
        ZONES
        if nginx -t > /dev/null 2>&1; then systemctl reload nginx; echo "ZONES ok"; else nginx -t 2>&1 | tail -n 2; rm -f /etc/nginx/conf.d/zones-from-old-server.conf; echo "ZONES refused"; fi
        BASH;

        $script = <<<BASH
        set -uo pipefail
        export DEBIAN_FRONTEND=noninteractive
        M={$mount}
        install -d -m 700 /var/lib/vito-migrator

        # Tools somebody installed by hand: what scripts and scheduled jobs call.
        for package in {$tools}; do
            if dpkg -s "\$package" > /dev/null 2>&1; then echo "TOOL \$package present"; continue; fi
            [ -f /var/lib/vito-migrator/apt-updated ] || { apt-get update -q > /dev/null 2>&1; touch /var/lib/vito-migrator/apt-updated; }
            # These fonts are only fetched once their licence was agreed to, which it was where the package was installed.
            [ "\$package" = ttf-mscorefonts-installer ] && echo "ttf-mscorefonts-installer msttcorefonts/accepted-mscorefonts-eula select true" | debconf-set-selections
            if apt-get install -y -q "\$package" > /dev/null 2>&1; then echo "TOOL \$package installed"; else echo "TOOL \$package failed"; fi
        done

        # What a tool of the old user needs to reach its storages.
        if [ -f \$M/home/.config/rclone/rclone.conf ] && [ ! -e /home/{$user}/.config/rclone/rclone.conf ]; then
            install -d -o {$user} -g {$user} -m 700 /home/{$user}/.config /home/{$user}/.config/rclone
            install -o {$user} -g {$user} -m 600 \$M/home/.config/rclone/rclone.conf /home/{$user}/.config/rclone/rclone.conf
            echo "RCLONE"
        fi

        # Zones the vhosts name. The web server is only left with them when it accepts them.
        WEB=\$(awk '\$1 == "user" {gsub(";", "", \$2); print \$2; exit}' /etc/nginx/nginx.conf); WEB=\${WEB:-www-data}
        cache() {
            install -d -o "\$WEB" -g "\$WEB" -m 750 "\$2"
            if [ -d "\$M/nginx-cache/\$1" ] && [ ! -f "/var/lib/vito-migrator/cache-\$1" ]; then
                rsync -aH --delete "\$M/nginx-cache/\$1/" "\$2/" && chown -R "\$WEB":"\$WEB" "\$2" && touch "/var/lib/vito-migrator/cache-\$1"
                echo "CACHE \$2 files=\$(find "\$2" -type f | wc -l)"
            fi
        }
        {$caches}
        {$zoneBlock}

        # A cache server the sites keep sessions or caches in. Only this server may talk to it.
        if [ "{$memcached}" = "1" ]; then
            dpkg -s memcached > /dev/null 2>&1 || apt-get install -y -q memcached > /dev/null 2>&1
            [ -f /etc/memcached.conf ] && sed -i -E 's/^-l .*/-l 127.0.0.1/' /etc/memcached.conf
            systemctl enable memcached > /dev/null 2>&1; systemctl restart memcached 2> /dev/null
            systemctl is-active --quiet memcached && echo "SOFT memcached ok" || echo "SOFT memcached failed"
        fi

        # Redis that wrote every change to disk does so again: queued jobs survive a restart.
        if [ "{$appendOnly}" = "1" ] && command -v redis-cli > /dev/null 2>&1; then
            if [ "\$(redis-cli CONFIG GET appendonly 2> /dev/null | tail -n 1)" = yes ] || { redis-cli CONFIG SET appendonly yes > /dev/null 2>&1 && redis-cli CONFIG REWRITE > /dev/null 2>&1; }; then echo "SOFT redis-appendonly ok"; else echo "SOFT redis-appendonly failed"; fi
        fi

        # Packages of npm that were installed for everybody, such as the one that drives a browser.
        if [ -n "{$npm}" ]; then
            command -v npm > /dev/null 2>&1 || apt-get install -y -q nodejs npm > /dev/null 2>&1
            for package in {$npm}; do
                name=\${package%@*}; [ -n "\$name" ] || name=\$package
                if [ -d "\$(npm root -g 2> /dev/null)/\$name" ]; then echo "NPM \$package present"; continue; fi
                # Browsers are not downloaded again: the ones the old server had come with the volume.
                if PUPPETEER_SKIP_DOWNLOAD=1 npm install -g --silent --no-fund --no-audit "\$package" > /dev/null 2>&1; then echo "NPM \$package installed"; else echo "NPM \$package failed"; fi
            done
        fi

        for snap in {$snaps}; do
            command -v snap > /dev/null 2>&1 || apt-get install -y -q snapd > /dev/null 2>&1
            if snap list "\$snap" > /dev/null 2>&1 || snap install "\$snap" > /dev/null 2>&1; then echo "SNAP \$snap ok"; else echo "SNAP \$snap failed"; fi
        done

        # The browsers Puppeteer downloaded lay in the home directory of the one user all sites ran as. Every site has
        # a user of its own now, so they go where each of them can run them.
        if [ -d \$M/home/.cache/puppeteer ] && [ ! -d {$browsers} ]; then
            mkdir -p {$browsers} && rsync -a \$M/home/.cache/puppeteer/ {$browsers}/ && chown -R root:root {$browsers} && chmod -R a+rX,go-w {$browsers}
            echo "BROWSERS \$(du -sm {$browsers} | cut -f1)"
        fi

        # Fonts somebody put on the old server for all. Documents are rendered with them, so they have to be there
        # before the first one is.
        if [ -d \$M/fonts ]; then
            mkdir -p /usr/local/share/fonts && rsync -a \$M/fonts/ /usr/local/share/fonts/ && chown -R root:root /usr/local/share/fonts && chmod -R a+rX,go-w /usr/local/share/fonts
            command -v fc-cache > /dev/null 2>&1 || apt-get install -y -q fontconfig > /dev/null 2>&1
            fc-cache -f > /dev/null 2>&1
            # .uuid is a mark of the font cache, which fc-cache takes away itself.
            echo "FONTS \$(find /usr/local/share/fonts -type f ! -name .uuid | wc -l) \$(find \$M/fonts -type f ! -name .uuid | wc -l)"
        fi

        # AppArmor profiles somebody wrote, such as the one that lets a browser use its sandbox.
        for profile in {$profiles}; do
            [ -f "\$M/etc/apparmor.d/\$profile" ] || { echo "APPARMOR \$profile missing"; continue; }
            sed 's#{$oldBrowsers}#{$browsers}#g' "\$M/etc/apparmor.d/\$profile" > "/etc/apparmor.d/\$profile"
            if apparmor_parser -r "/etc/apparmor.d/\$profile" > /dev/null 2>&1; then echo "APPARMOR \$profile ok"; else rm -f "/etc/apparmor.d/\$profile"; echo "APPARMOR \$profile failed"; fi
        done
        BASH;

        $output = Process::timeout(3 * 3600)->input($script)->run(
            "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$target->ssh_port} {$user}@{$target->ip_address} 'sudo bash -s'"
        )->throw()->output();

        preg_match_all('/^TOOL (\S+) (present|installed|failed)$/m', $output, $tools, PREG_SET_ORDER);
        preg_match_all('/^CACHE (\S+) files=(\d+)$/m', $output, $caches, PREG_SET_ORDER);
        $done = collect($tools)->whereIn(2, ['present', 'installed'])->pluck(1);
        $failed = collect($tools)->where(2, 'failed')->pluck(1);

        preg_match_all('/^(SOFT|NPM|SNAP|APPARMOR) (\S+) (\S+)$/m', $output, $software, PREG_SET_ORDER);
        preg_match('/^BROWSERS (\d+)$/m', $output, $browsersCopied);
        preg_match('/^FONTS (\d+) (\d+)$/m', $output, $fonts);
        $ok = collect($software)->whereIn(3, ['ok', 'installed', 'present'])->map(fn (array $line) => strtolower($line[1]) === 'soft' ? $line[2] : strtolower($line[1]).' '.$line[2]);
        $bad = collect($software)->whereIn(3, ['failed', 'missing'])->map(fn (array $line) => strtolower($line[1]) === 'soft' ? $line[2] : strtolower($line[1]).' '.$line[2]);

        return array_values(array_filter([
            $ok->isNotEmpty() ? 'Other software of the old server is in place: '.$ok->implode(', ').'.' : null,
            $bad->isNotEmpty() ? '! This software of the old server could not be put in place: '.$bad->implode(', ').'.' : null,
            $fonts && $fonts[1] >= $fonts[2] ? "Fonts installed by hand are in /usr/local/share/fonts again: {$fonts[1]} ".($fonts[1] === '1' ? 'file' : 'files').', known to fontconfig.' : null,
            $fonts && $fonts[1] < $fonts[2] ? "! Only {$fonts[1]} of the {$fonts[2]} fonts installed by hand arrived in /usr/local/share/fonts." : null,
            $browsersCopied ? "The browsers of Puppeteer ({$browsersCopied[1]} MB) are in {$browsers}; what named {$oldBrowsers} names that place now." : null,
            $done->isNotEmpty() ? 'Tools of the old server are installed: '.$done->implode(', ').'.' : null,
            $failed->isNotEmpty() ? '! These packages of the old server could not be installed: '.$failed->implode(', ').'. Scripts and scheduled jobs may call them.' : null,
            str_contains($output, 'RCLONE') ? "rclone: the configuration of the old user is in /home/{$user}/.config/rclone, for that user only." : null,
            str_contains($output, 'ZONES ok') ? 'Web server: '.($n = count(self::serverZones($extras['zones']))).' cache and limit '.($n === 1 ? 'zone' : 'zones').' of the old main configuration '.($n === 1 ? 'is' : 'are').' defined again.' : null,
            str_contains($output, 'ZONES refused') ? '! Web server: the zones of the old main configuration were not accepted. Vhosts that name them will not load: '.trim((string) strstr($output, 'nginx:')) : null,
            ...array_map(fn (array $cache) => "Web server: the cache {$cache[1]} holds what it held, ".number_format((int) $cache[2]).' files.', $caches),
        ]));
    }

    /**
     * The jobs of the old user as they are scheduled on Vito. A job that runs something in the directory of a
     * site belongs to that site and runs as root there: the directory is another user's now, and such jobs talk
     * to Docker or the web server. Every other job runs as the user that manages the server.
     *
     * @param  list<array{expression: string, command: string}>  $jobs
     * @param  array<string, string>  $paths  Old directory of every site => its new one.
     * @return list<array{expression: string, command: string, user: string, site: ?string}> `site` is the old directory of the site the job belongs to.
     */
    public static function schedule(array $jobs, array $paths, string $oldHome): array
    {
        $manager = TransferScript::loginUser(Panel::Vito);
        $scheduled = [];

        foreach ($jobs as $job) {
            $site = collect($paths)->keys()->first(fn (string $old) => preg_match('#'.preg_quote($old, '#').'(/|\s|$)#', $job['command']) === 1);
            $command = $job['command'];

            foreach ($paths as $old => $new) {
                $command = (string) preg_replace('#'.preg_quote($old, '#').'(?=[^A-Za-z0-9._-]|$)#', $new, $command);
            }

            // What lay in the home directory itself: the settings of rclone where rclone looks for them, the rest
            // where the home directory of the old user was put.
            $command = str_replace(["{$oldHome}/.config/rclone", "{$oldHome}/"], ["/home/{$manager}/.config/rclone", "/home/{$manager}/from-old-server/"], $command);

            $scheduled[] = ['expression' => $job['expression'], 'command' => $command, 'user' => $site === null ? $manager : 'root', 'site' => $site];
        }

        return $scheduled;
    }
}
