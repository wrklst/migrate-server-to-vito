<?php

namespace App\Services;

use App\Enums\Panel;
use App\Exceptions\StepBlocked;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Applications that run in Docker on a server that is rebuilt in place. Their Compose projects lie in the
 * directories of sites and travel with them. What Docker keeps elsewhere is taken along here: the images the
 * containers were made from, as files, and the named volumes, as they are on the disk.
 */
class DockerApps
{
    /**
     * Where images and dumps wait on the old server until the rescue system copies them to the volume.
     */
    public const STAGE = '.vito-migrator/docker';

    /**
     * The Compose projects of a site, with directories relative to the directory of the site.
     *
     * @return list<array<string, mixed>>
     */
    public static function projects(Site $site): array
    {
        return SetupItem::query()->where('site_id', $site->id)->where('key', 'docker_app')->value('data')['projects'] ?? [];
    }

    /**
     * What Docker holds on a server, as it was last read from it.
     *
     * @return array<string, mixed>|null
     */
    public static function of(Server $server): ?array
    {
        return SetupItem::query()->whereNull('site_id')->where('server_id', $server->id)->where('key', 'docker')->value('data');
    }

    /**
     * Write every image the containers of the site were made from to a file, while the site keeps running. An
     * image that is saved already, under the ID it has now, is not saved again.
     *
     * @return array{images: list<array{reference: string, id: string, file: string, bytes: int}>, lines: list<string>}
     */
    public function saveImages(Server $server, Site $site): array
    {
        $docker = self::of($server) ?? throw new StepBlocked("What Docker holds on {$server->name} was not read. Sync the inventory first.");
        $wanted = collect(self::projects($site))->flatMap(fn (array $project) => array_column($project['containers'], 'image_id'))->unique();
        $images = collect($docker['images'])->whereIn('id', $wanted)->values();
        $user = TransferScript::loginUser(Panel::Forge);
        $stage = "/home/{$user}/".self::STAGE.'/images';
        $saved = [];

        foreach ($images as $image) {
            $name = substr((string) preg_replace('/^sha256:/', '', $image['id']), 0, 24);
            $file = "{$stage}/{$name}.tar.gz";
            // A reference that is pinned to a digest is saved by its name and tag; the digest is not part of a name.
            $reference = escapeshellarg((string) preg_replace('/@sha256:[0-9a-f]+$/', '', $image['reference']));
            $needed = (int) ceil($image['bytes'] * 0.7 / 1024);

            $script = <<<BASH
            set -o pipefail
            umask 077
            mkdir -p {$stage}
            if [ -f {$file} ]; then echo "saved bytes=\$(wc -c < {$file} | tr -d ' ') kept=1"; exit 0; fi
            [ "\$(docker image inspect {$reference} --format '{{.Id}}' 2>/dev/null)" = "{$image['id']}" ] || { echo "changed"; exit 0; }
            FREE=\$(df -Pk {$stage} | tail -n 1 | awk '{print \$4}')
            [ "\$FREE" -gt \$(( {$needed} + 2097152 )) ] || { echo "no-space free=\$FREE"; exit 0; }
            docker save {$reference} | gzip -1 > {$file}.part || { rm -f {$file}.part; echo "save-failed"; exit 0; }
            gzip -t {$file}.part || { rm -f {$file}.part; echo "save-damaged"; exit 0; }
            mv {$file}.part {$file}
            echo "saved bytes=\$(wc -c < {$file} | tr -d ' ') kept=0"
            BASH;

            $output = trim(Process::timeout(3 * 3600)->input($script)->run($this->ssh($server, $user).' bash -s')->throw()->output());

            if (preg_match('/saved bytes=(\d+) kept=(\d)/', $output, $found) !== 1) {
                throw match (true) {
                    str_contains($output, 'no-space') => new StepBlocked("{$server->name} has too little free disk space to save the image {$image['reference']} (".bytes($image['bytes']).'). Free space on the server, then run this step again.'),
                    str_contains($output, 'changed') => new StepBlocked("The image {$image['reference']} on {$server->name} is not the one the inventory knows. Sync the inventory, then run this step again."),
                    default => new RuntimeException("The image {$image['reference']} could not be saved on {$server->name}: {$output}"),
                };
            }

            $saved[] = ['reference' => $image['reference'], 'id' => $image['id'], 'file' => basename($file), 'bytes' => (int) $found[1]];
        }

        return [
            'images' => $saved,
            'lines' => $saved === [] ? [] : [
                'Docker: '.collect(self::projects($site))->map(fn (array $project) => "{$project['name']} (".implode(', ', array_column($project['containers'], 'service')).')')->implode('; ').'.',
                count($saved).' '.(count($saved) === 1 ? 'image is' : 'images are').' saved as files on the server ('.bytes(array_sum(array_column($saved, 'bytes'))).'): '.implode(', ', array_column($saved, 'reference')).'. They travel with the site, so no registry is asked when it starts again.',
            ],
        ];
    }

    /**
     * Stop the containers that serve the application and leave those that hold its data running, so they can be
     * dumped. No container starts by itself again, whatever its restart policy says: the old server boots once
     * more after the copy, and nothing may write there any more.
     */
    public function takeOffline(Server $server, Site $site): string
    {
        $stopped = [];

        foreach (self::projects($site) as $project) {
            $all = implode(' ', array_map(escapeshellarg(...), array_column($project['containers'], 'name')));
            $serving = implode(' ', array_map(escapeshellarg(...), array_column(array_filter($project['containers'], fn (array $container) => ! $container['datastore']), 'name')));

            $script = "docker update --restart=no {$all} > /dev/null || { echo failed; exit 0; }\n"
                .($serving === '' ? '' : "docker stop -t 60 {$serving} > /dev/null || { echo failed; exit 0; }\n")
                .'echo stopped';

            $output = Process::timeout(600)->input($script)->run($this->ssh($server, TransferScript::loginUser(Panel::Forge)).' bash -s')->throw()->output();

            if (! str_contains($output, 'stopped')) {
                throw new RuntimeException("The containers of {$project['name']} could not be stopped on {$server->name}.");
            }

            $stopped[] = $project['name'];
        }

        return "{$site->domain}: the containers of ".implode(', ', $stopped).' that serve the application are stopped; those that hold its data run until they were dumped. None of them starts by itself again.';
    }

    /**
     * Dump what the data containers hold, as a second copy next to their volumes, and stop them. The volumes are
     * what the application is restored from; the dumps are for the day a volume does not come back as it should.
     *
     * @return list<string>
     */
    public function dumpAndStop(Server $server, Site $site): array
    {
        $user = TransferScript::loginUser(Panel::Forge);
        $stage = "/home/{$user}/".self::STAGE.'/dumps';
        $lines = [];

        foreach (self::projects($site) as $project) {
            foreach (array_filter($project['containers'], fn (array $container) => $container['datastore']) as $container) {
                $name = escapeshellarg($container['name']);
                $file = "{$stage}/{$container['name']}.sql.gz";

                $command = match (true) {
                    preg_match('/postgres|pgvector|postgis|timescale/i', $container['image']) === 1 => 'pg_dumpall -U "${POSTGRES_USER:-postgres}"',
                    preg_match('/mysql|mariadb|percona/i', $container['image']) === 1 => '$(command -v mariadb-dump || command -v mysqldump) --all-databases --single-transaction -uroot -p"${MYSQL_ROOT_PASSWORD:-$MARIADB_ROOT_PASSWORD}"',
                    default => null,
                };

                if ($command === null) {
                    continue;
                }

                $script = <<<BASH
                set -o pipefail
                umask 077
                mkdir -p {$stage}
                docker exec {$name} sh -c '{$command}' | gzip -c > {$file}.part || { rm -f {$file}.part; echo "dump-failed"; exit 0; }
                gzip -t {$file}.part || { rm -f {$file}.part; echo "dump-damaged"; exit 0; }
                ENDED=\$(gunzip -c {$file}.part | tail -c 400 | grep -cE 'dump complete|Dump completed' || true)
                mv {$file}.part {$file}
                echo "dumped bytes=\$(wc -c < {$file} | tr -d ' ') ended=\$ENDED"
                BASH;

                $output = Process::timeout(3 * 3600)->input($script)->run($this->ssh($server, $user).' bash -s')->throw()->output();

                if (preg_match('/dumped bytes=(\d+) ended=(\d+)/', $output, $found) !== 1 || (int) $found[2] === 0) {
                    throw new RuntimeException("The database in the container {$container['name']} could not be dumped completely on {$server->name}: ".trim($output));
                }

                $lines[] = "{$site->domain}: container {$container['name']} dumped (".bytes((int) $found[1]).').';
            }

            $all = implode(' ', array_map(escapeshellarg(...), array_column($project['containers'], 'name')));
            $output = Process::timeout(600)->input("docker stop -t 120 {$all} > /dev/null && [ -z \"\$(docker ps -q --filter label=com.docker.compose.project={$project['name']})\" ] && echo stopped")
                ->run($this->ssh($server, $user).' bash -s')->throw()->output();

            if (! str_contains($output, 'stopped')) {
                throw new RuntimeException("Containers of {$project['name']} still run on {$server->name}; their volumes cannot be copied while they write.");
            }

            $lines[] = "{$site->domain}: every container of {$project['name']} is stopped.";
        }

        return $lines;
    }

    /**
     * The part of the program of the rescue system that copies what Docker keeps outside the directories of the
     * sites. Runs as root with the old disk at /mnt/old and the volume at /mnt/volume.
     *
     * @param  array<string, mixed>|null  $docker
     */
    public static function copyCommands(?array $docker, string $user): string
    {
        if ($docker === null || $docker['projects'] === []) {
            return '';
        }

        $volumes = implode(' ', array_map(escapeshellarg(...), array_column($docker['volumes'], 'name')));
        $stage = self::STAGE;

        return <<<BASH

        # Docker: the named volumes as they are on the disk, and the images and dumps the sites wrote for the move.
        mkdir -p /mnt/volume/docker/volumes
        for name in {$volumes}; do
            SRC="/mnt/old/var/lib/docker/volumes/\$name/_data"
            [ -d "\$SRC" ] || fail "the Docker volume \$name is not on the disk"
            mkdir -p "/mnt/volume/docker/volumes/\$name/_data"
            rsync -aHAX --numeric-ids --delete "\$SRC/" "/mnt/volume/docker/volumes/\$name/_data/" || fail "copying the Docker volume \$name"
            echo "VOLUME \$name files=\$(find "/mnt/volume/docker/volumes/\$name/_data" ! -type d | wc -l) source=\$(find "\$SRC" ! -type d | wc -l)"
        done
        if [ -d "\$HOME_DIR/{$stage}" ]; then
            rsync -a --delete "\$HOME_DIR/{$stage}/" /mnt/volume/docker/stage/ || fail "copying the saved images"
            for file in /mnt/volume/docker/stage/images/*.tar.gz; do [ -f "\$file" ] && echo "IMAGE \$(basename "\$file") bytes=\$(stat -c %s "\$file")"; done
        fi
        BASH;
    }

    /**
     * Install Docker on the rebuilt server, put the volumes back and load the images. A volume that was put
     * back once is never written again from here: by then an application may run on it.
     *
     * @param  array<string, mixed>  $docker
     * @return list<string>
     */
    public function restoreServer(Server $target, array $docker): array
    {
        $mount = VolumeTransfer::MOUNT;
        $create = collect($docker['volumes'])->map(function (array $volume) {
            $labels = collect(['com.docker.compose.project' => $volume['project'], 'com.docker.compose.volume' => $volume['key']])
                ->filter()->map(fn (string $value, string $label) => '--label '.escapeshellarg("{$label}={$value}"))->implode(' ');

            return 'put_back '.escapeshellarg($volume['name']).' '.escapeshellarg($labels);
        })->implode("\n");

        $script = <<<BASH
        set -euo pipefail
        export DEBIAN_FRONTEND=noninteractive
        M={$mount}
        [ -d \$M/docker/volumes ] || { echo "The volume holds no copy of Docker's volumes."; exit 1; }

        if ! command -v docker > /dev/null 2>&1; then
            CODENAME=\$(. /etc/os-release && echo "\${UBUNTU_CODENAME:-\$VERSION_CODENAME}")
            install -m 0755 -d /etc/apt/keyrings
            if curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc && curl -fsSI "https://download.docker.com/linux/ubuntu/dists/\$CODENAME/Release" > /dev/null 2>&1; then
                echo "deb [arch=\$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu \$CODENAME stable" > /etc/apt/sources.list.d/docker.list
                apt-get update -q > /dev/null
                apt-get install -y -q docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin > /dev/null
            else
                # Docker has no packages for this release of Ubuntu yet; Ubuntu's own are used.
                rm -f /etc/apt/sources.list.d/docker.list
                apt-get update -q > /dev/null
                apt-get install -y -q docker.io docker-compose-v2 docker-buildx > /dev/null
            fi
        fi
        systemctl enable --now docker > /dev/null 2>&1
        docker compose version > /dev/null
        echo "DOCKER \$(docker version --format '{{.Server.Version}}') compose \$(docker compose version --short)"

        install -d -m 700 /var/lib/vito-migrator/volumes
        put_back() {
            if [ -f "/var/lib/vito-migrator/volumes/\$1" ]; then echo "VOLUME \$1 files=\$(cat "/var/lib/vito-migrator/volumes/\$1") kept=1"; return; fi
            docker volume inspect "\$1" > /dev/null 2>&1 || eval docker volume create \$2 "\$1" > /dev/null
            D=\$(docker volume inspect -f '{{.Mountpoint}}' "\$1")
            [ -z "\$(docker ps -aq --filter volume="\$1")" ] || { echo "The Docker volume \$1 is in use by a container already."; exit 1; }
            rsync -aHAX --numeric-ids --delete "\$M/docker/volumes/\$1/_data/" "\$D/"
            find "\$D" ! -type d | wc -l | tr -d ' ' > "/var/lib/vito-migrator/volumes/\$1"
            echo "VOLUME \$1 files=\$(cat "/var/lib/vito-migrator/volumes/\$1") kept=0"
        }
        {$create}

        for file in \$M/docker/stage/images/*.tar.gz; do
            [ -f "\$file" ] || continue
            gunzip -c "\$file" | docker load > /dev/null
            echo "IMAGE \$(basename "\$file")"
        done
        BASH;

        $output = Process::timeout(3 * 3600)->input($script)->run($this->ssh($target, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->throw()->output();

        preg_match('/^DOCKER (.+)$/m', $output, $version);
        preg_match_all('/^VOLUME (\S+) files=(\d+) kept=\d/m', $output, $volumes, PREG_SET_ORDER);
        preg_match_all('/^IMAGE (\S+)$/m', $output, $images);

        $restored = collect($volumes)->mapWithKeys(fn (array $volume) => [$volume[1] => (int) $volume[2]]);

        foreach ($docker['volumes'] as $volume) {
            if (! $restored->has($volume['name'])) {
                throw new RuntimeException("The Docker volume {$volume['name']} was not put back on {$target->name}.");
            }
        }

        return [
            'Docker '.($version[1] ?? '?').' is installed.',
            count($volumes).' Docker '.(count($volumes) === 1 ? 'volume is' : 'volumes are').' in place again: '.$restored->map(fn (int $files, string $name) => "{$name} ({$files} files)")->implode(', ').'.',
            count($images[1]).' '.(count($images[1]) === 1 ? 'image was' : 'images were').' loaded from the volume.',
        ];
    }

    /**
     * Start the Compose projects of a site in its new directory. Directories a container mounts keep the owners
     * they had, which are users inside the containers and not the user of the site; and what named the old
     * directory by its full path names the new one.
     *
     * @param  list<array<string, mixed>>  $projects  As they were recorded while the site ran.
     * @param  array<string, string>  $paths  Old directory of every site of the server => its new one.
     * @return list<string>
     */
    public function start(Server $target, Site $site, array $projects, string $path, string $oldPath, array $paths): array
    {
        $mount = VolumeTransfer::MOUNT;
        $from = "{$mount}/sites/{$site->domain}/files";
        $lines = [];

        foreach ($projects as $project) {
            $directory = rtrim("{$path}/{$project['directory']}", '/');
            $files = implode(' ', array_map(fn (string $file) => '-f '.escapeshellarg($file), $project['config_files']));
            $name = escapeshellarg($project['name']);
            $before = collect($project['containers'])->where('state', 'running')->count();

            // Directories below the old directory of the site that containers mount, relative to it.
            $binds = collect($project['containers'])->flatMap(fn (array $container) => $container['binds'])->unique()
                ->filter(fn (string $bind) => str_starts_with($bind, "{$oldPath}/"))->map(fn (string $bind) => substr($bind, strlen($oldPath) + 1))->values();
            $owners = $binds->map(fn (string $bind) => '[ -d '.escapeshellarg("{$from}/{$bind}").' ] && rsync -aH --numeric-ids '.escapeshellarg("{$from}/{$bind}/").' '.escapeshellarg("{$path}/{$bind}/"))->implode("\n");
            // Scripts and notes of the application lie in the directory of the site, around the project.
            $rewrite = self::rewriteCommands($paths, $path, 3);

            $script = <<<BASH
            set -uo pipefail
            cd {$directory} || { echo "The directory of the project is missing."; exit 1; }
            {$owners}
            {$rewrite}
            docker compose -p {$name} {$files} up -d > /root/compose-{$project['name']}.log 2>&1 || { tail -n 15 /root/compose-{$project['name']}.log; exit 1; }
            # Until every container that has a health check reports healthy, and none is restarting.
            for i in \$(seq 1 90); do
                STATES=\$(docker ps -a --filter label=com.docker.compose.project={$project['name']} --format '{{.Names}} {{.State}} {{.Status}}')
                echo "\$STATES" | grep -qE ' (restarting|created) |health: starting' || break
                sleep 5
            done
            echo "\$STATES" | sed 's/^/CONTAINER /'
            BASH;

            $output = Process::timeout(1800)->input($script)->run($this->ssh($target, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->throw()->output();

            preg_match_all('/^CONTAINER (\S+) (\S+) (.*)$/m', $output, $containers, PREG_SET_ORDER);
            $running = collect($containers)->filter(fn (array $container) => $container[2] === 'running' && ! str_contains($container[3], 'unhealthy') && ! str_contains($container[3], 'starting'));
            $failed = collect($containers)->filter(fn (array $container) => str_contains($container[3], 'unhealthy') || str_contains($container[3], 'health: starting') || $container[2] === 'restarting' || ($container[2] === 'exited' && ! str_contains($container[3], 'Exited (0)')));

            if ($failed->isNotEmpty() || $running->count() < $before) {
                throw new RuntimeException("{$project['name']} did not come up on {$target->name}: ".collect($containers)->map(fn (array $container) => "{$container[1]} {$container[3]}")->implode('; ').'. See `docker compose logs` in '.$directory.'.');
            }

            $lines[] = "Docker: {$project['name']} runs again in {$directory}, {$running->count()} of {$before} containers up".($binds->isEmpty() ? '' : ', mounted directories with the owners they had').'.';
        }

        return $lines;
    }

    /**
     * The nightly backup of a site saves its directory. A database in a container keeps its data in a Docker
     * volume, outside of it, so a program on the server dumps every such database into the directory of its
     * Compose project shortly before, and the dump travels with the backup of the site.
     */
    public function installDumps(Server $target): string
    {
        $script = <<<'BASH'
        cat > /usr/local/bin/vito-docker-dumps <<'PROGRAM'
        #!/bin/bash
        # Written by the Vito migrator. Dumps every PostgreSQL, MySQL and MariaDB that runs in a container of a
        # Compose project into <directory of the project>/.dumps, so that the backup of the site holds it.
        set -uo pipefail
        umask 077
        status=0
        for id in $(docker ps -q); do
            image=$(docker inspect -f '{{.Config.Image}}' "$id")
            name=$(docker inspect -f '{{.Name}}' "$id" | sed 's#^/##')
            dir=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.working_dir"}}' "$id" 2>/dev/null)
            [ -n "$dir" ] && [ -d "$dir" ] || continue
            case "$image" in
                *postgres*|*pgvector*|*postgis*|*timescale*) dump='pg_dumpall -U "${POSTGRES_USER:-postgres}"' ;;
                *mysql*|*mariadb*|*percona*) dump='$(command -v mariadb-dump || command -v mysqldump) --all-databases --single-transaction -uroot -p"${MYSQL_ROOT_PASSWORD:-$MARIADB_ROOT_PASSWORD}"' ;;
                *) continue ;;
            esac
            mkdir -p "$dir/.dumps"
            file="$dir/.dumps/$name.sql.gz"
            if docker exec "$id" sh -c "$dump" | gzip -c > "$file.part" && gzip -t "$file.part" && [ "$(gunzip -c "$file.part" | tail -c 400 | grep -cE 'dump complete|Dump completed')" -gt 0 ]; then
                mv "$file.part" "$file"
                echo "dumped $name $(wc -c < "$file" | tr -d ' ')"
            else
                rm -f "$file.part"; echo "FAILED $name" >&2; status=1
            fi
            chown -R --reference="$dir" "$dir/.dumps"
        done
        exit $status
        PROGRAM
        chmod 755 /usr/local/bin/vito-docker-dumps
        /usr/local/bin/vito-docker-dumps
        BASH;

        $output = Process::timeout(3600)->input($script)->run($this->ssh($target, TransferScript::loginUser(Panel::Vito))." 'sudo bash -s'")->throw()->output();

        preg_match_all('/^dumped (\S+) (\d+)$/m', $output, $dumped, PREG_SET_ORDER);

        return 'Docker: databases in containers are dumped into `.dumps` in the directory of their project every night, before the backup of the site, which saves the directory and not the Docker volumes'
            .($dumped ? '. First dumps: '.collect($dumped)->map(fn (array $dump) => "{$dump[1]} (".bytes((int) $dump[2]).')')->implode(', ') : '').'.';
    }

    /**
     * Shell commands that replace the old directory of every site with its new one in the text files of a
     * directory: scripts and notes that name a path in full.
     *
     * @param  array<string, string>  $paths
     */
    public static function rewriteCommands(array $paths, string $directory, int $depth): string
    {
        $expressions = collect($paths)->flatMap(function (string $new, string $old) {
            $relative = preg_replace('#^/home/[^/]+/#', '', $old);

            return [
                // Up to the end of the name: app.example-staging is another directory than app.example.
                '-e '.escapeshellarg('s#'.preg_quote($old, '#').'([^A-Za-z0-9._-]|$)#'.$new.'\1#g'),
                // Scripts of the one user all sites ran as name them through its home directory as well.
                '-e '.escapeshellarg('s#(\$HOME|\$\{HOME\}|~)/'.preg_quote((string) $relative, '#').'([^A-Za-z0-9._-]|$)#'.$new.'\2#g'),
            ];
        })->implode(' ');

        if ($expressions === '') {
            return 'true';
        }

        // Only files that name one of the old directories are written, and they keep their owner.
        $pattern = escapeshellarg('(/home/[a-z0-9_-]+|\$HOME|\$\{HOME\}|~)/('.collect($paths)->keys()->map(fn (string $old) => preg_quote(basename($old)))->implode('|').')([^A-Za-z0-9._-]|$)');

        return 'find '.escapeshellarg($directory)." -maxdepth {$depth} -type f -size -1024k \\( -name '*.sh' -o -name '*.md' -o -name '*.yml' -o -name '*.yaml' -o -name '*.env' -o -name '.env' -o -name '*.conf' \\) -print0 2>/dev/null"
            ." | xargs -0 -r grep -lIE {$pattern} 2>/dev/null | while read -r file; do owner=\$(stat -c %u:%g \"\$file\"); sed -i -E {$expressions} \"\$file\"; chown \"\$owner\" \"\$file\"; done || true";
    }

    private function ssh(Server $server, string $user): string
    {
        return "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$server->ssh_port} {$user}@{$server->ip_address}";
    }
}
