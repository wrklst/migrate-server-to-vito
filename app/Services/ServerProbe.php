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
        grep -hE '^[[:space:]]*(proxy_cache_path|fastcgi_cache_path|limit_req_zone|limit_conn_zone)[[:space:]]' /etc/nginx/nginx.conf 2>/dev/null || true
        section CACHES
        for dir in $(grep -hoE '^[[:space:]]*(proxy|fastcgi)_cache_path[[:space:]]+[^[:space:];]+' /etc/nginx/nginx.conf 2>/dev/null | awk '{print $2}'); do
            echo "$dir $(du -sb "$dir" 2>/dev/null | cut -f1)"
        done
        # Packages somebody installed by hand, as apt noted it with the user who asked.
        section TOOLS
        zcat -f /var/log/apt/history.log* 2>/dev/null | awk '/^Commandline:/{line=$0} /^Requested-By:/{print line}' | grep -E ' install ' | grep -v -- '--only-upgrade' || true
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
