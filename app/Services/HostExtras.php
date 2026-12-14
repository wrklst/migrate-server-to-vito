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
     * @return array{cron: list<array{expression: string, command: string}>, zones: list<array{line: string, cache: ?string, bytes: int}>, tools: list<string>}
     */
    public static function of(Server $server): array
    {
        $items = SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->whereIn('key', ['user_cron', 'web_server_zones', 'tools'])->get()->keyBy('key');

        return [
            'cron' => $items->get('user_cron')?->data['jobs'] ?? [],
            'zones' => $items->get('web_server_zones')?->data['zones'] ?? [],
            'tools' => $items->get('tools')?->data['packages'] ?? [],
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
        return array_values(array_unique(array_filter(array_column($zones, 'cache'))));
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

        return $lines === [] ? '' : "\n# The caches of the web server.\n".implode("\n", $lines);
    }

    /**
     * Put tools, zones and caches in place on the rebuilt server. Each part is done once.
     *
     * @param  array{cron: list<array{expression: string, command: string}>, zones: list<array{line: string, cache: ?string, bytes: int}>, tools: list<string>}  $extras
     * @return list<string>
     */
    public function restore(Server $target, array $extras): array
    {
        $mount = VolumeTransfer::MOUNT;
        $user = TransferScript::loginUser(Panel::Vito);
        $tools = implode(' ', array_filter($extras['tools'], fn (string $package) => preg_match('/^[a-z0-9][a-z0-9.+-]+$/', $package) === 1));
        $zones = implode("\n", array_column($extras['zones'], 'line'));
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
        BASH;

        $output = Process::timeout(3 * 3600)->input($script)->run(
            "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$target->ssh_port} {$user}@{$target->ip_address} 'sudo bash -s'"
        )->throw()->output();

        preg_match_all('/^TOOL (\S+) (present|installed|failed)$/m', $output, $tools, PREG_SET_ORDER);
        preg_match_all('/^CACHE (\S+) files=(\d+)$/m', $output, $caches, PREG_SET_ORDER);
        $done = collect($tools)->whereIn(2, ['present', 'installed'])->pluck(1);
        $failed = collect($tools)->where(2, 'failed')->pluck(1);

        return array_values(array_filter([
            $done->isNotEmpty() ? 'Tools of the old server are installed: '.$done->implode(', ').'.' : null,
            $failed->isNotEmpty() ? '! These packages of the old server could not be installed: '.$failed->implode(', ').'. Scripts and scheduled jobs may call them.' : null,
            str_contains($output, 'RCLONE') ? "rclone: the configuration of the old user is in /home/{$user}/.config/rclone, for that user only." : null,
            str_contains($output, 'ZONES ok') ? 'Web server: '.count($extras['zones']).' cache and limit '.(count($extras['zones']) === 1 ? 'zone' : 'zones').' of the old main configuration '.(count($extras['zones']) === 1 ? 'is' : 'are').' defined again.' : null,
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
