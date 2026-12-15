<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * What runs on a server that its panel knows nothing about: applications in Docker, a mail server that accepts
 * mail from outside, and vhosts that pass requests on to such an application. The panel's API reports none of
 * it, so the server itself is asked, over SSH, reading only.
 */
class ServerProbe
{
    /**
     * Images that hold data of their own. Their containers are the last to stop and are dumped before.
     */
    private const DATASTORES = '/(^|[\/_-])(postgres|postgresql|pgvector|postgis|timescaledb|mysql|mariadb|percona|redis|valkey|keydb|mongo|mongodb|memcached)([:@_-]|$)/i';

    /**
     * @return array{docker: array<string, mixed>|null, mail: array<string, mixed>|null, cron: list<array{expression: string, command: string}>, zones: list<array{line: string, cache: ?string, bytes: int}>, tools: list<string>, proxies: array<string, array{target: string, php: bool}>}|null Null when
     *                                                                                                                                                                                                                                                                                             the server did not answer.
     */
    public function read(Server $server): ?array
    {
        $user = TransferScript::loginUser($server->panel ?? Panel::Forge);

        $result = Process::timeout(120)->input(self::script())->run(
            "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -p {$server->ssh_port} {$user}@{$server->ip_address} bash -s"
        );

        if ($result->failed() || ! str_contains($result->output(), '---END---')) {
            return null;
        }

        return self::parse($result->output());
    }

    /**
     * Everything is read as the user of the panel, without sudo.
     */
    public static function script(): string
    {
        return <<<'BASH'
        section() { echo; echo "---$1---"; }
        section DOCKER
        if command -v docker >/dev/null 2>&1 && docker version --format '{{.Server.Version}}' 2>/dev/null; then
            docker compose version --short 2>/dev/null || echo none
            section CONTAINERS
            ids=$(docker ps -aq); [ -n "$ids" ] && docker inspect $ids || echo '[]'
            section IMAGES
            ids=$(docker images -q | sort -u); [ -n "$ids" ] && docker image inspect $ids || echo '[]'
            section VOLUMES
            ids=$(docker volume ls -q); [ -n "$ids" ] && docker volume inspect $ids || echo '[]'
            section SIZES
            docker system df -v --format '{{range .Volumes}}{{.Name}} {{.Size}}{{println}}{{end}}' 2>/dev/null
        fi
        section MAIL
        if command -v postconf >/dev/null 2>&1; then
            postconf -n 2>/dev/null
            section MASTER
            postconf -M 2>/dev/null | grep -E '[[:space:]]pipe[[:space:]]' || true
            section PACKAGES
            dpkg-query -W -f='${Package} ${Status}\n' postfix postfix-mta-sts-resolver postfix-pcre postfix-lmdb procmail opendkim 2>/dev/null | grep 'install ok installed' | cut -d' ' -f1
        fi
        # What the user of the panel has scheduled itself, beside what the panel schedules.
        section CRON
        crontab -l 2>/dev/null | grep -vE '^[[:space:]]*(#|$)' || true
        # Zones somebody added to the main configuration of the web server; vhosts that name them do not load without.
        section ZONES
        grep -hE '^[[:space:]]*(proxy_cache_path|fastcgi_cache_path|limit_req_zone|limit_conn_zone)[[:space:]]' /etc/nginx/nginx.conf /etc/nginx/forge-conf/*/before/*.conf 2>/dev/null || true
        section CACHES
        for dir in $(grep -hoE '^[[:space:]]*(proxy|fastcgi)_cache_path[[:space:]]+[^[:space:];]+' /etc/nginx/nginx.conf /etc/nginx/forge-conf/*/before/*.conf 2>/dev/null | awk '{print $2}'); do
            echo "$dir $(du -sb "$dir" 2>/dev/null | cut -f1)"
        done
        # Packages somebody installed by hand, as apt noted it with the user who asked.
        section TOOLS
        zcat -f /var/log/apt/history.log* 2>/dev/null | awk '/^Commandline:/{line=$0} /^Requested-By:/{print line}' | grep -E ' install ' | grep -v -- '--only-upgrade' || true
        # Other software somebody put on the server: a cache server, snaps, packages of npm for everybody, and
        # AppArmor profiles that belong to no package.
        section SERVICES
        systemctl is-active --quiet memcached 2>/dev/null && echo memcached
        { systemctl is-active --quiet redis-server 2>/dev/null || systemctl is-active --quiet redis 2>/dev/null; } && echo redis
        [ "$(redis-cli CONFIG GET appendonly 2>/dev/null | tail -n 1)" = yes ] && echo redis-appendonly
        section SNAPS
        snap list 2>/dev/null | awk 'NR > 1 {print $1}' || true
        section NPM
        if command -v npm >/dev/null 2>&1; then ls -1 "$(npm root -g 2>/dev/null)" 2>/dev/null | while read -r name; do
            version=$(grep -m1 -oE '"version": *"[^"]+"' "$(npm root -g)/$name/package.json" 2>/dev/null | cut -d'"' -f4); echo "$name $version"; done; fi
        section APPARMOR
        for file in /etc/apparmor.d/*; do [ -f "$file" ] && ! dpkg -S "$file" >/dev/null 2>&1 && basename "$file"; done 2>/dev/null || true
        # Fonts somebody put on the server for all: documents are rendered with them.
        section FONTS
        [ -d /usr/local/share/fonts ] && echo "$(find /usr/local/share/fonts -type f 2>/dev/null | wc -l) $(du -sb /usr/local/share/fonts 2>/dev/null | cut -f1)"
        section BROWSERS
        [ -d "$HOME/.cache/puppeteer" ] && du -sb "$HOME/.cache/puppeteer" 2>/dev/null | cut -f1
        # The body of every vhost, to tell the ones somebody wrote rules into from those of the panel.
        section VHOSTS
        for file in /etc/nginx/forge-conf/*/site.conf; do
            [ -f "$file" ] && echo "$(basename "$(dirname "$file")") $(base64 -w0 "$file" 2>/dev/null)"
        done
        # What somebody put beside the configuration of the web server, and whether a server turns away unknown names.
        section WEBFILES
        for file in /etc/nginx/* /etc/nginx/conf.d/*; do
            [ -f "$file" ] || continue
            case "$(basename "$file")" in nginx.conf|dhparams.pem|forge_fastcgi_defaults|gzip.conf) continue;; esac
            dpkg -S "$file" > /dev/null 2>&1 || echo "${file#/etc/nginx/}"
        done
        section CATCHALL
        grep -lE '^[[:space:]]*return[[:space:]]+444;' /etc/nginx/sites-enabled/* 2>/dev/null | xargs -r grep -lE 'default_server' 2>/dev/null | head -n 1
        section PROXIES
        for file in /etc/nginx/forge-conf/*/site.conf; do
            [ -f "$file" ] || continue
            target=$(grep -vE '^[[:space:]]*#' "$file" | grep -oE 'proxy_pass[[:space:]]+[^;]+' | head -n 1 | awk '{print $2}')
            # A vhost that also runs PHP only passes some of its requests on.
            [ -n "$target" ] && echo "$(basename "$(dirname "$file")") $target $(grep -vE '^[[:space:]]*#' "$file" | grep -q fastcgi_pass && echo php)"
        done
        section END
        BASH;
    }

    /**
     * @return array{docker: array<string, mixed>|null, mail: array<string, mixed>|null, cron: list<array{expression: string, command: string}>, zones: list<array{line: string, cache: ?string, bytes: int}>, tools: list<string>, proxies: array<string, array{target: string, php: bool}>}
     */
    public static function parse(string $output): array
    {
        $sections = [];

        foreach (preg_split('/^---([A-Z]+)---$/m', $output, -1, PREG_SPLIT_DELIM_CAPTURE) as $index => $part) {
            if ($index % 2 === 1) {
                $name = $part;
            } elseif (isset($name)) {
                $sections[$name] = trim($part);
            }
        }

        return [
            'docker' => self::docker($sections),
            'mail' => self::mail($sections),
            'cron' => self::cron($sections['CRON'] ?? ''),
            'zones' => self::zones($sections['ZONES'] ?? '', $sections['CACHES'] ?? ''),
            'tools' => self::tools($sections['TOOLS'] ?? ''),
            'software' => self::software($sections),
            'vhosts' => self::vhosts($sections['VHOSTS'] ?? ''),
            'web' => array_key_exists('WEBFILES', $sections) ? ['files' => array_values(array_filter(explode("\n", $sections['WEBFILES']))), 'catch_all' => trim($sections['CATCHALL'] ?? '') !== ''] : null,
            'proxies' => collect(explode("\n", $sections['PROXIES'] ?? ''))->filter()->mapWithKeys(function (string $line) {
                [$id, $target, $php] = array_pad(explode(' ', trim($line), 3), 3, '');

                return [$id => ['target' => $target, 'php' => $php === 'php']];
            })->filter(fn (array $proxy) => $proxy['target'] !== '')->all(),
        ];
    }

    /**
     * The lines of a crontab that are jobs: five fields of time and a command.
     *
     * @return list<array{expression: string, command: string}>
     */
    public static function cron(string $crontab): array
    {
        $jobs = [];

        foreach (preg_split('/\R/', $crontab) ?: [] as $line) {
            if (preg_match('/^\s*((?:[\d*\/,-]+\s+){4}[\d*\/,A-Za-z-]+)\s+(\S.*)$/', $line, $found) === 1) {
                $jobs[] = ['expression' => (string) preg_replace('/\s+/', ' ', trim($found[1])), 'command' => trim($found[2])];
            }
        }

        return $jobs;
    }

    /**
     * @return list<array{line: string, cache: ?string, bytes: int}>
     */
    private static function zones(string $lines, string $caches): array
    {
        $sizes = [];

        foreach (preg_split('/\R/', trim($caches)) ?: [] as $line) {
            [$path, $bytes] = array_pad(explode(' ', trim($line), 2), 2, '0');
            $sizes[$path] = (int) $bytes;
        }

        $zones = [];

        foreach (preg_split('/\R/', trim($lines)) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/', ' ', $line));

            // One directive on one line, nothing else: the line is written into the configuration of the new server.
            if (preg_match('/^(proxy_cache_path|fastcgi_cache_path|limit_req_zone|limit_conn_zone) [^;{}]+;$/', $line) !== 1) {
                continue;
            }

            $cache = preg_match('#^(?:proxy|fastcgi)_cache_path (/[A-Za-z0-9._/-]+) #', $line, $found) === 1 && ! str_contains($found[1], '..') ? $found[1] : null;
            $zones[] = ['line' => $line, 'cache' => $cache, 'bytes' => $cache === null ? 0 : ($sizes[$cache] ?? 0)];
        }

        return $zones;
    }

    /**
     * @param  array<string, string>  $sections
     * @return array{memcached: bool, snaps: list<string>, npm: array<string, string>, apparmor: list<string>, browsers: int, fonts: array{files: int, bytes: int}}
     */
    private static function software(array $sections): array
    {
        $lines = fn (string $name): array => array_values(array_filter(array_map('trim', preg_split('/\R/', $sections[$name] ?? '') ?: [])));
        $npm = [];

        foreach ($lines('NPM') as $line) {
            [$name, $version] = array_pad(explode(' ', $line, 2), 2, '');

            // npm and corepack come with Node.js itself.
            if (preg_match('/^(@[a-z0-9._-]+\/)?[a-z0-9._-]+$/', $name) === 1 && ! in_array($name, ['npm', 'corepack'], true) && preg_match('/^[0-9A-Za-z.+-]*$/', $version) === 1) {
                $npm[$name] = $version;
            }
        }

        return [
            'memcached' => in_array('memcached', $lines('SERVICES'), true),
            'redis' => in_array('redis', $lines('SERVICES'), true),
            'redis_appendonly' => in_array('redis-appendonly', $lines('SERVICES'), true),
            // What snapd brings itself and what other snaps pull in is not something somebody chose.
            'snaps' => array_values(array_filter($lines('SNAPS'), fn (string $snap) => preg_match('/^[a-z0-9][a-z0-9-]*$/', $snap) === 1
                && preg_match('/^(snapd|bare|core\d*|gnome-|gtk-common-themes|mesa-|cups$|kf\d|lxd$)/', $snap) !== 1)),
            'npm' => $npm,
            'apparmor' => array_values(array_filter($lines('APPARMOR'), fn (string $file) => preg_match('/^[A-Za-z0-9._-]+$/', $file) === 1)),
            'browsers' => (int) ($lines('BROWSERS')[0] ?? 0),
            'fonts' => ['files' => (int) (explode(' ', $lines('FONTS')[0] ?? '0 0')[0] ?? 0), 'bytes' => (int) (explode(' ', $lines('FONTS')[0] ?? '0 0')[1] ?? 0)],
        ];
    }

    /**
     * Which vhosts hold rules somebody wrote: anything beyond what Forge writes for a PHP site.
     *
     * @return array<string, array{custom: bool, php: bool, locations: list<string>}>
     */
    private static function vhosts(string $section): array
    {
        $vhosts = [];

        foreach (preg_split('/\R/', trim($section)) ?: [] as $line) {
            [$id, $encoded] = array_pad(explode(' ', trim($line), 2), 2, '');
            $body = (string) preg_replace('/^\s*#.*$/m', '', (string) base64_decode($encoded, true));

            if ($id === '' || trim($body) === '') {
                continue;
            }

            preg_match_all('/^\s*location\s+([^{]+?)\s*\{/m', $body, $locations);
            $own = array_values(array_filter(array_map('trim', $locations[1]), fn (string $location) => ! in_array($location, ['/', '= /favicon.ico', '= /favicon.svg', '= /robots.txt', '~ \.php$', '~ /\.(?!well-known).*'], true)));

            $vhosts[$id] = [
                'custom' => $own !== [] || preg_match('/^\s*(fastcgi_cache|proxy_|rewrite|return|alias|limit_req|limit_conn|auth_basic|set\s|if\s*\(|sub_filter|merge_slashes|try_files(?!\s+\$uri\s+\$uri\/\s+\/index\.php\?\$query_string;))/m', $body) === 1,
                'php' => str_contains($body, 'fastcgi_pass'),
                'locations' => $own,
                // Pools somebody made beside the one of the panel.
                'sockets' => array_values(array_unique(array_filter(preg_match_all('#fastcgi_pass\s+unix:([^;\s]+);#', $body, $sockets) > 0 ? $sockets[1] : [], fn (string $socket) => preg_match('#^/(?:var/)?run/php/php(?:\d+\.\d+)?-fpm\.sock$#', $socket) !== 1))),
            ];
        }

        return $vhosts;
    }

    /**
     * Packages somebody installed by hand that are tools: not what a panel or the migration installs itself.
     *
     * @return list<string>
     */
    private static function tools(string $commands): array
    {
        $packages = [];

        foreach (preg_split('/\R/', $commands) ?: [] as $line) {
            foreach (preg_split('/\s+/', (string) preg_replace('/^.*?\sinstall\s/', '', $line)) ?: [] as $word) {
                $name = strtolower((string) preg_replace('#[/=].*$#', '', $word));

                if (preg_match('/^[a-z0-9][a-z0-9.+-]+$/', $name) === 1
                    && preg_match('/^(nginx|php|mysql|mariadb|postgresql|redis|memcached|supervisor|certbot|python3-certbot|docker|containerd|postfix|sendmail|apache2|nodejs|linux-|grub|cloud-|snapd|ufw|fail2ban|debsuryorg|open-vm)/', $name) !== 1) {
                    $packages[$name] = true;
                }
            }
        }

        ksort($packages);

        return array_keys($packages);
    }

    /**
     * @param  array<string, string>  $sections
     * @return array<string, mixed>|null
     */
    private static function docker(array $sections): ?array
    {
        $lines = array_values(array_filter(explode("\n", $sections['DOCKER'] ?? '')));

        if ($lines === [] || ! isset($sections['CONTAINERS'])) {
            return null;
        }

        $containers = json_decode($sections['CONTAINERS'], true) ?: [];
        $images = collect(json_decode($sections['IMAGES'] ?? '[]', true) ?: [])->keyBy('Id');
        $volumes = collect(json_decode($sections['VOLUMES'] ?? '[]', true) ?: []);

        $sizes = collect(explode("\n", $sections['SIZES'] ?? ''))->filter()->mapWithKeys(function (string $line) {
            [$name, $size] = array_pad(explode(' ', trim($line), 2), 2, '0B');

            return [$name => self::bytes($size)];
        });

        $projects = [];
        $loose = [];
        $used = [];

        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'] ?? [];
            $name = ltrim((string) ($container['Name'] ?? ''), '/');
            $project = $labels['com.docker.compose.project'] ?? null;
            $image = (string) ($container['Config']['Image'] ?? '');
            $imageId = (string) ($container['Image'] ?? '');
            $used[$imageId] = $image;

            if ($project === null) {
                $loose[] = $name;

                continue;
            }

            $projects[$project] ??= [
                'name' => $project,
                'directory' => rtrim((string) ($labels['com.docker.compose.project.working_dir'] ?? ''), '/'),
                'config_files' => array_values(array_filter(explode(',', (string) ($labels['com.docker.compose.project.config_files'] ?? '')))),
                'containers' => [],
                'volumes' => [],
            ];

            $ports = [];

            foreach ($container['HostConfig']['PortBindings'] ?? [] as $inside => $bindings) {
                foreach ($bindings ?? [] as $binding) {
                    $ports[] = ['address' => (string) ($binding['HostIp'] ?? ''), 'port' => (int) ($binding['HostPort'] ?? 0), 'container' => (string) $inside];
                }
            }

            $binds = [];

            foreach ($container['Mounts'] ?? [] as $mount) {
                if (($mount['Type'] ?? '') === 'volume' && filled($mount['Name'] ?? null)) {
                    $projects[$project]['volumes'][] = $mount['Name'];
                } elseif (($mount['Type'] ?? '') === 'bind') {
                    $binds[] = (string) $mount['Source'];
                }
            }

            $projects[$project]['containers'][] = [
                'name' => $name,
                'service' => (string) ($labels['com.docker.compose.service'] ?? $name),
                'image' => $image,
                'image_id' => $imageId,
                'state' => (string) ($container['State']['Status'] ?? ''),
                'restart' => (string) ($container['HostConfig']['RestartPolicy']['Name'] ?? ''),
                'datastore' => preg_match(self::DATASTORES, Str::before($image, '@')) === 1,
                'ports' => $ports,
                'binds' => $binds,
            ];
        }

        foreach ($projects as &$project) {
            $project['volumes'] = array_values(array_unique($project['volumes']));
            usort($project['containers'], fn (array $a, array $b) => $a['name'] <=> $b['name']);
        }

        ksort($projects);

        return [
            'version' => $lines[0],
            'compose' => $lines[1] ?? 'none',
            'projects' => array_values($projects),
            'loose' => $loose,
            'volumes' => $volumes->map(fn (array $volume) => [
                'name' => (string) $volume['Name'],
                'driver' => (string) ($volume['Driver'] ?? 'local'),
                'options' => array_filter((array) ($volume['Options'] ?? [])),
                'project' => $volume['Labels']['com.docker.compose.project'] ?? null,
                'key' => $volume['Labels']['com.docker.compose.volume'] ?? null,
                'bytes' => (int) ($sizes[$volume['Name']] ?? 0),
            ])->sortBy('name')->values()->all(),
            // Every image that a container was made from travels as it is. What a registry holds under the same name
            // may have moved on, and an image that was built on the server is in no registry at all.
            'images' => collect($used)->map(fn (string $reference, string $id) => [
                'reference' => $reference,
                'id' => $id,
                'bytes' => (int) ($images[$id]['Size'] ?? 0),
            ])->sortBy('reference')->values()->all(),
        ];
    }

    /**
     * Docker reports sizes as "168.7MB" or "1.2GB".
     */
    private static function bytes(string $size): int
    {
        if (preg_match('/^([\d.]+)\s*([kMGT]?)i?B$/i', trim($size), $found) !== 1) {
            return 0;
        }

        return (int) round((float) $found[1] * 1000 ** (int) array_search(strtoupper($found[2]), ['', 'K', 'M', 'G', 'T'], true));
    }

    /**
     * A Postfix that only sends what the server itself produces is nothing to carry over. One that accepts mail
     * for domains is.
     *
     * @param  array<string, string>  $sections
     * @return array<string, mixed>|null
     */
    private static function mail(array $sections): ?array
    {
        $settings = [];

        foreach (explode("\n", $sections['MAIL'] ?? '') as $line) {
            if (preg_match('/^([a-z0-9_]+)\s*=\s*(.*)$/', trim($line), $found) === 1) {
                $settings[$found[1]] = trim($found[2]);
            }
        }

        if ($settings === [] || in_array($settings['inet_interfaces'] ?? 'all', ['loopback-only', 'localhost', '127.0.0.1'], true)) {
            return null;
        }

        $domains = collect(['relay_domains', 'virtual_mailbox_domains', 'virtual_alias_domains'])
            ->flatMap(fn (string $key) => preg_split('/[\s,]+/', $settings[$key] ?? '', -1, PREG_SPLIT_NO_EMPTY))
            ->reject(fn (string $domain) => str_contains($domain, ':') || str_starts_with($domain, '$'))
            ->unique()->values()->all();

        if ($domains === []) {
            return null;
        }

        preg_match_all('/argv=(\/\S+)/', $sections['MASTER'] ?? '', $programs);

        return [
            'hostname' => $settings['myhostname'] ?? null,
            'domains' => $domains,
            'programs' => array_values(array_unique($programs[1])),
            'packages' => array_values(array_filter(explode("\n", $sections['PACKAGES'] ?? ''))),
        ];
    }

    /**
     * Why the Docker setup of a server cannot be carried over as it is, if it cannot.
     *
     * @param  array<string, mixed>  $docker
     * @param  list<string>  $sitePaths  The directories of the sites of the server.
     * @return list<string>
     */
    public static function obstacles(array $docker, array $sitePaths): array
    {
        $reasons = [];
        $inSite = fn (string $path) => collect($sitePaths)->contains(fn (string $site) => $path === $site || str_starts_with($path, "{$site}/"));

        foreach ($docker['loose'] as $name) {
            $reasons[] = "Container {$name} was started without Docker Compose, so there is no file to start it from again.";
        }

        foreach ($docker['projects'] as $project) {
            if (! $inSite($project['directory'])) {
                $reasons[] = "The Compose project {$project['name']} lives in {$project['directory']}, outside the directory of every site.";
            }

            foreach ($project['containers'] as $container) {
                foreach ($container['binds'] as $bind) {
                    if (! $inSite($bind)) {
                        $reasons[] = "Container {$container['name']} mounts {$bind}, which is outside the directory of every site.";
                    }
                }

                foreach ($container['ports'] as $port) {
                    if (! in_array($port['address'], ['127.0.0.1', '::1'], true)) {
                        $reasons[] = "Container {$container['name']} publishes port {$port['port']} to every network; Docker opens it past the firewall.";
                    }
                }
            }
        }

        foreach ($docker['volumes'] as $volume) {
            if ($volume['driver'] !== 'local' || $volume['options'] !== []) {
                $reasons[] = "Volume {$volume['name']} is not a plain local volume.";
            }
        }

        if ($docker['projects'] !== [] && $docker['compose'] === 'none') {
            $reasons[] = 'The containers carry Compose labels, but Docker Compose is not installed.';
        }

        return array_values(array_unique($reasons));
    }
}
