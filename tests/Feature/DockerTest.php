<?php

use App\Enums\Panel;
use App\Enums\SetupSupport;
use App\Exceptions\StepBlocked;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\ConfigBackup;
use App\Services\DockerApps;
use App\Services\InboundMail;
use App\Services\ReleaseDeployment;
use App\Services\ServerProbe;
use App\Services\SetupAudit;
use App\Services\VitoSiteSetup;
use App\Services\VolumeTransfer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * What a server with one Compose project, a mail server and a vhost that passes requests on answers the probe.
 *
 * @param  array<string, mixed>  $overrides  Of the application container.
 */
function probeOutput(array $overrides = [], bool $mail = true): string
{
    $labels = fn (string $service) => [
        'com.docker.compose.project' => 'desk',
        'com.docker.compose.service' => $service,
        'com.docker.compose.project.working_dir' => '/home/forge/desk.example/stack',
        'com.docker.compose.project.config_files' => '/home/forge/desk.example/stack/docker-compose.yml,/home/forge/desk.example/stack/docker-compose.override.yml',
    ];

    $containers = [
        array_replace_recursive([
            'Name' => '/desk-web-1', 'Image' => 'sha256:aaa', 'State' => ['Status' => 'running'],
            'Config' => ['Image' => 'desk-custom:v2', 'Labels' => $labels('web'), 'Env' => ['SECRET_KEY=never-stored']],
            'HostConfig' => ['RestartPolicy' => ['Name' => 'always'], 'PortBindings' => ['3000/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '3003']]]],
            'Mounts' => [['Type' => 'volume', 'Name' => 'desk_storage'], ['Type' => 'bind', 'Source' => '/home/forge/desk.example/stack/data']],
        ], $overrides),
        [
            'Name' => '/desk-postgres-1', 'Image' => 'sha256:bbb', 'State' => ['Status' => 'running'],
            'Config' => ['Image' => 'pgvector/pgvector:pg16', 'Labels' => $labels('postgres')],
            'HostConfig' => ['RestartPolicy' => ['Name' => 'always'], 'PortBindings' => []],
            'Mounts' => [['Type' => 'volume', 'Name' => 'desk_pgdata']],
        ],
    ];

    $volume = fn (string $name, string $key) => ['Name' => $name, 'Driver' => 'local', 'Options' => null, 'Labels' => ['com.docker.compose.project' => 'desk', 'com.docker.compose.volume' => $key]];

    return implode("\n", [
        '', '---DOCKER---', '29.1.0', '5.8.1',
        '---CONTAINERS---', json_encode($containers),
        '---IMAGES---', json_encode([['Id' => 'sha256:aaa', 'Size' => 8_000_000_000], ['Id' => 'sha256:bbb', 'Size' => 600_000_000]]),
        '---VOLUMES---', json_encode([$volume('desk_pgdata', 'pgdata'), $volume('desk_storage', 'storage')]),
        '---SIZES---', 'desk_pgdata 90.1MB', 'desk_storage 1.2GB',
        '---MAIL---', ...($mail ? [
            'inet_interfaces = all', 'myhostname = mx.desk.example', 'mydestination = localhost', 'relay_domains = desk.example', 'transport_maps = hash:/etc/postfix/transport',
            '---MASTER---', 'desk       unix  -       n       n       -       -       pipe flags=ORq user=nobody argv=/usr/local/bin/desk-ingress',
            '---PACKAGES---', 'postfix', 'postfix-mta-sts-resolver',
        ] : ['inet_interfaces = loopback-only', 'myhostname = forge-one']),
        '---PROXIES---', '77 http://127.0.0.1:3003 ', '78 http://127.0.0.1:8084 php',
        '---END---',
    ]);
}

test('what runs in docker is read from the server: projects with their containers, volumes and images, and nothing of their secrets', function () {
    $read = ServerProbe::parse(probeOutput());
    $docker = $read['docker'];

    expect($docker['version'])->toBe('29.1.0')
        ->and($docker['projects'])->toHaveCount(1)
        ->and($docker['projects'][0])->name->toBe('desk')->directory->toBe('/home/forge/desk.example/stack')
        ->and($docker['projects'][0]['volumes'])->toEqualCanonicalizing(['desk_storage', 'desk_pgdata'])
        ->and(collect($docker['projects'][0]['containers'])->pluck('datastore', 'name')->all())->toBe(['desk-postgres-1' => true, 'desk-web-1' => false])
        ->and($docker['projects'][0]['containers'][1]['binds'])->toBe(['/home/forge/desk.example/stack/data'])
        ->and(collect($docker['volumes'])->pluck('bytes', 'name')->all())->toBe(['desk_pgdata' => 90_100_000, 'desk_storage' => 1_200_000_000])
        ->and(array_column($docker['images'], 'reference'))->toBe(['desk-custom:v2', 'pgvector/pgvector:pg16'])
        ->and(json_encode($read))->not->toContain('never-stored')
        ->and($read['mail'])->toBe(['hostname' => 'mx.desk.example', 'domains' => ['desk.example'], 'programs' => ['/usr/local/bin/desk-ingress'], 'packages' => ['postfix', 'postfix-mta-sts-resolver']])
        ->and($read['proxies'])->toBe(['77' => ['target' => 'http://127.0.0.1:3003', 'php' => false], '78' => ['target' => 'http://127.0.0.1:8084', 'php' => true]])
        // A Postfix that only sends what the server itself produces is nothing to carry over.
        ->and(ServerProbe::parse(probeOutput(mail: false))['mail'])->toBeNull()
        ->and(ServerProbe::obstacles($docker, ['/home/forge/desk.example']))->toBe([]);
});

test('docker that cannot be carried over as it is says why', function (array $overrides, string $reason) {
    $docker = ServerProbe::parse(probeOutput($overrides))['docker'];

    expect(implode(' ', ServerProbe::obstacles($docker, ['/home/forge/desk.example'])))->toContain($reason);
})->with([
    'a container that was started by hand' => [['Config' => ['Labels' => ['com.docker.compose.project' => null]]], 'started without Docker Compose'],
    'a port that is open to every network' => [['HostConfig' => ['PortBindings' => ['3000/tcp' => [['HostIp' => '0.0.0.0']]]]], 'past the firewall'],
    'a mount outside the sites' => [['Mounts' => [1 => ['Source' => '/srv/data']]], 'outside the directory of every site'],
]);

test('the setup of a forge server and its sites names docker, the proxy and the mail server, and keeps them when the server does not answer', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $desk = Site::factory()->on($forge)->create(['domain' => 'desk.example', 'site_user' => 'forge', 'forge_id' => 77, 'is_wordpress' => false, 'database_name' => null]);
    $other = Site::factory()->on($forge)->create(['domain' => 'other.example', 'site_user' => 'forge', 'forge_id' => 78, 'is_wordpress' => false, 'database_name' => null]);
    $host = ServerProbe::parse(probeOutput());
    $audit = new SetupAudit;
    $extras = ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => []];

    $audit->forgeSite($desk, [], [...$extras, 'host' => $host]);
    $audit->forgeSite($other, [], [...$extras, 'host' => $host]);
    $audit->forgeServer($forge, [], ['processes' => [], 'jobs' => [], 'host' => $host]);

    $items = fn (?Site $site) => SetupItem::query()->where('site_id', $site?->id)->when($site === null, fn ($query) => $query->where('server_id', $forge->id))->get()->keyBy('key');

    expect($items(null)->map->support->all())->toMatchArray(['inspected' => SetupSupport::Automatic, 'docker' => SetupSupport::Automatic, 'inbound_mail' => SetupSupport::Automatic])
        ->and($items(null)['docker']->detail)->toContain('1 Compose project (desk), 2 volumes')
        ->and($items($desk)->keys()->all())->toContain('docker_app', 'reverse_proxy')
        // Kept relative to the directory of the site, which is somewhere else on Vito.
        ->and($items($desk)['docker_app']->data['projects'][0])->directory->toBe('stack')->config_files->toBe(['docker-compose.yml', 'docker-compose.override.yml'])
        ->and($items($desk)['reverse_proxy']->data)->toBe(['target' => 'http://127.0.0.1:3003'])
        // A vhost that runs PHP and passes only some requests on is not written from the old one.
        ->and($items($other)->keys()->all())->not->toContain('docker_app')
        ->and($items($other)['reverse_proxy']->support)->toBe(SetupSupport::Unsupported);

    // The server is in the rescue system, say: what it told before stays, and nothing new blocks.
    $audit->forgeSite($desk, [], [...$extras, 'host' => null]);
    $audit->forgeServer($forge, [], ['processes' => [], 'jobs' => [], 'host' => null]);

    expect($items(null)->keys()->all())->toContain('inspected', 'docker', 'inbound_mail')->not->toContain('unreadable')
        ->and($items($desk)->keys()->all())->toContain('docker_app', 'reverse_proxy');

    // A server that never answered is not known well enough to be wiped.
    $silent = Server::factory()->create(['name' => 'forge-two', 'panel' => Panel::Forge]);
    $audit->forgeServer($silent, [], ['processes' => [], 'jobs' => [], 'host' => null]);

    expect(SetupItem::query()->where('server_id', $silent->id)->firstWhere('key', 'unreadable')->support)->toBe(SetupSupport::Unsupported);

    // Docker that cannot be carried over stops the server.
    $audit->forgeServer($forge, [], ['processes' => [], 'jobs' => [], 'host' => ServerProbe::parse(probeOutput(['Mounts' => [1 => ['Source' => '/srv/data']]]))]);

    expect($items(null)['docker']->support)->toBe(SetupSupport::Unsupported);
});

test('the rescue system copies docker volumes, the saved images and the waiting mail along with a forge server', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $sites = collect([Site::factory()->on($forge)->create(['domain' => 'desk.example', 'site_user' => 'forge'])]);
    $host = ServerProbe::parse(probeOutput());

    $script = app(VolumeTransfer::class)->forgeCopyScript($sites, 77, 'forge', $host['docker'], $host['mail']);

    $file = tempnam(sys_get_temp_dir(), 'forge-copy');
    file_put_contents($file, $script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $output))
        ->and($script)->toContain("for name in 'desk_pgdata' 'desk_storage'; do")
        ->toContain('SRC="/mnt/old/var/lib/docker/volumes/$name/_data"')
        ->toContain('rsync -aHAX --numeric-ids --delete "$SRC/" "/mnt/volume/docker/volumes/$name/_data/"')
        ->toContain('"$HOME_DIR/.vito-migrator/docker/" /mnt/volume/docker/stage/')
        ->toContain('/mnt/old/usr/local/bin/ /mnt/volume/usr/local/bin/')
        ->toContain('for queue in maildrop incoming active deferred hold')
        // A server without Docker and without mail gets none of it.
        ->and(app(VolumeTransfer::class)->forgeCopyScript($sites, 77, 'forge'))->not->toContain('docker')->not->toContain('postfix');
});

test('going offline stops what serves the application, leaves its data stores for the dump, and no container starts by itself again', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $desk = Site::factory()->on($forge)->create(['domain' => 'desk.example', 'site_user' => 'forge', 'forge_id' => 77]);
    $host = ServerProbe::parse(probeOutput());
    (new SetupAudit)->forgeSite($desk, [], ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => [], 'host' => $host]);

    Process::fake(fn ($process) => match (true) {
        str_contains((string) $process->input, 'pg_dumpall') => Process::result('dumped bytes=4200 ended=1'),
        default => Process::result('stopped'),
    });

    expect(app(DockerApps::class)->takeOffline($forge, $desk))->toContain('None of them starts by itself again');

    Process::assertRan(fn ($process) => str_contains((string) $process->input, "docker update --restart=no 'desk-postgres-1' 'desk-web-1'")
        && str_contains((string) $process->input, "docker stop -t 60 'desk-web-1'") && ! str_contains((string) $process->input, "docker stop -t 60 'desk-postgres-1'"));

    expect(app(DockerApps::class)->dumpAndStop($forge, $desk))->toBe([
        'desk.example: container desk-postgres-1 dumped (4 KB).',
        'desk.example: every container of desk is stopped.',
    ]);

    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'docker exec \'desk-postgres-1\' sh -c \'pg_dumpall -U "${POSTGRES_USER:-postgres}"\''));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "docker stop -t 120 'desk-postgres-1' 'desk-web-1'"));
});

test('a dump of a database in a container that did not finish stops the server', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $desk = Site::factory()->on($forge)->create(['domain' => 'desk.example', 'site_user' => 'forge', 'forge_id' => 77]);
    (new SetupAudit)->forgeSite($desk, [], ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => [], 'host' => ServerProbe::parse(probeOutput())]);

    Process::fake(fn () => Process::result('dumped bytes=120 ended=0'));

    expect(fn () => app(DockerApps::class)->dumpAndStop($forge, $desk))->toThrow(RuntimeException::class, 'could not be dumped completely');
});

test('images are saved while the site runs, once, and only as the inventory knows them', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $desk = Site::factory()->on($forge)->create(['domain' => 'desk.example', 'site_user' => 'forge', 'forge_id' => 77]);
    $host = ServerProbe::parse(probeOutput());
    (new SetupAudit)->forgeSite($desk, [], ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => [], 'host' => $host]);
    (new SetupAudit)->forgeServer($forge, [], ['processes' => [], 'jobs' => [], 'host' => $host]);

    Process::fake(fn () => Process::result('saved bytes=2500000000 kept=0'));

    $saved = app(DockerApps::class)->saveImages($forge, $desk);

    expect(array_column($saved['images'], 'file', 'reference'))->toBe(['desk-custom:v2' => 'aaa.tar.gz', 'pgvector/pgvector:pg16' => 'bbb.tar.gz'])
        ->and($saved['lines'][1])->toContain('2 images are saved as files on the server');

    Process::assertRan(fn ($process) => str_contains((string) $process->input, "docker save 'desk-custom:v2' | gzip -1 > /home/forge/.vito-migrator/docker/images/aaa.tar.gz.part")
        && str_contains((string) $process->input, '= "sha256:aaa" ] || { echo "changed"'));

    Process::fake(fn () => Process::result('no-space free=1000'));
    expect(fn () => app(DockerApps::class)->saveImages($forge, $desk))->toThrow(StepBlocked::class, 'too little free disk space');

    Process::fake(fn () => Process::result('changed'));
    expect(fn () => app(DockerApps::class)->saveImages($forge, $desk))->toThrow(StepBlocked::class, 'not the one the inventory knows');
});

test('docker comes back on the rebuilt server with its volumes and images, and a volume is put back only once', function () {
    $vito = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Vito]);
    $docker = ServerProbe::parse(probeOutput())['docker'];

    Process::fake(fn () => Process::result("DOCKER 29.2.0 compose 5.9.0\nVOLUME desk_pgdata files=1200 kept=0\nVOLUME desk_storage files=40 kept=0\nIMAGE aaa.tar.gz\nIMAGE bbb.tar.gz"));

    expect(app(DockerApps::class)->restoreServer($vito, $docker))->toBe([
        'Docker 29.2.0 compose 5.9.0 is installed.',
        '2 Docker volumes are in place again: desk_pgdata (1200 files), desk_storage (40 files).',
        '2 images were loaded from the volume.',
    ]);

    Process::assertRan(function ($process) {
        $script = (string) $process->input;
        $file = tempnam(sys_get_temp_dir(), 'docker-restore');
        file_put_contents($file, $script);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
        unlink($file);

        return $code === 0
            && str_contains($script, "put_back 'desk_pgdata' '--label '\\''com.docker.compose.project=desk'\\'' --label '\\''com.docker.compose.volume=pgdata'\\'''")
            && str_contains($script, 'if [ -f "/var/lib/vito-migrator/volumes/$1" ]; then')
            && str_contains($script, 'is in use by a container already')
            && str_contains($script, 'gunzip -c "$file" | docker load');
    });

    Process::fake(fn () => Process::result("DOCKER 29.2.0 compose 5.9.0\nVOLUME desk_pgdata files=1200 kept=0"));
    expect(fn () => app(DockerApps::class)->restoreServer($vito, $docker))->toThrow(RuntimeException::class, 'desk_storage was not put back');
});

test('a compose project starts in the new directory of its site, and a container that does not come up fails the step', function () {
    $vito = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Vito]);
    $desk = Site::factory()->on($vito)->create(['domain' => 'desk.example', 'site_user' => 'forge', 'forge_id' => 77]);
    (new SetupAudit)->forgeSite($desk, [], ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => [], 'host' => ServerProbe::parse(probeOutput())]);
    $projects = DockerApps::projects($desk);
    $paths = ['/home/forge/desk.example' => '/home/deskexample/desk.example'];

    Process::fake(fn () => Process::result("CONTAINER desk-web-1 running Up 20 seconds (healthy)\nCONTAINER desk-postgres-1 running Up 25 seconds"));

    expect(app(DockerApps::class)->start($vito, $desk, $projects, '/home/deskexample/desk.example', '/home/forge/desk.example', $paths))
        ->toBe(['Docker: desk runs again in /home/deskexample/desk.example/stack, 2 of 2 containers up, mounted directories with the owners they had.']);

    Process::assertRan(function ($process) {
        $script = (string) $process->input;

        return str_contains($script, 'cd /home/deskexample/desk.example/stack')
            && str_contains($script, "docker compose -p 'desk' -f 'docker-compose.yml' -f 'docker-compose.override.yml' up -d")
            // The directory a container mounts keeps the owners it had inside the container.
            && str_contains($script, "rsync -aH --numeric-ids '/mnt/vito-migrator/sites/desk.example/files/stack/data/' '/home/deskexample/desk.example/stack/data/'")
            && str_contains($script, 's#/home/forge/desk\.example([^A-Za-z0-9._-]|$)#/home/deskexample/desk.example\1#g');
    });

    Process::fake(fn () => Process::result("CONTAINER desk-web-1 running Up 7 minutes (unhealthy)\nCONTAINER desk-postgres-1 running Up 7 minutes"));

    expect(fn () => app(DockerApps::class)->start($vito, $desk, $projects, '/home/deskexample/desk.example', '/home/forge/desk.example', $paths))
        ->toThrow(RuntimeException::class, 'desk did not come up');
});

test('the vhost of a site that passes requests on is taken from forge with its rules, and its other domains answer as they did', function () {
    Storage::fake('local');
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $desk = Site::factory()->on($forge)->create(['domain' => 'desk.example', 'additional_domains' => ['help.example', 'old.example'], 'site_user' => 'forge', 'forge_id' => 77]);

    $path = ConfigBackup::path($forge);
    $source = dirname($path).'/source-'.$forge->id;
    $vhost = fn (string $conf) => "include forge-conf/77/before/*;\nserver {\n    listen 443 ssl;\n    include {$conf};\n}\n";
    $files = [
        'etc/nginx/sites-available/desk.example' => $vhost('forge-conf/77/site.conf'),
        'etc/nginx/sites-available/help.example' => $vhost('forge-conf/77/site.conf'),
        'etc/nginx/forge-conf/77/site.conf' => <<<'NGX'
        add_header X-Content-Type-Options "nosniff";
        index index.html index.htm;
        include forge-conf/77/server/*;
        client_max_body_size 20m;

        location / {
            proxy_pass http://127.0.0.1:3003;
            sub_filter '</body>' '<script>(function(){ fix(); })();</script></body>';
            proxy_set_header Host $host;
        }

        access_log off;
        error_log  /var/log/nginx/77-error.log error;

        location ~ /\.(?!well-known).* {
            deny all;
        }
        NGX,
    ];

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/{$name}"));
        File::put("{$source}/{$name}", $content);
    }

    exec('tar -czf '.escapeshellarg($path).' -C '.escapeshellarg($source).' .');

    $proxied = ConfigBackup::proxied($forge, $desk);

    expect($proxied['served'])->toBe(['help.example'])
        ->and($proxied['body'])->toContain('proxy_pass http://127.0.0.1:3003;')->toContain("sub_filter '</body>' '<script>(function(){ fix(); })();</script></body>';")->toContain('client_max_body_size 20m;')
        ->not->toContain('forge-conf')->not->toContain('access_log')->not->toContain('error_log')->not->toContain('well-known')->not->toContain('index index.html');

    $vhost = (fn () => $this->proxyVhost($desk, '/home/deskexample/desk.example/public', $proxied, '/etc/letsencrypt/live/desk.example'))->call(app(VitoSiteSetup::class));

    expect($vhost)->toContain('server_name desk.example help.example;')
        // A domain that redirected to the main domain still does; one that answered itself keeps its own name.
        ->toContain("server_name old.example;\n    ssl_certificate")
        ->toContain('location / { return 301 https://$host$request_uri; }')
        ->toContain('location ~ /\\.(?!well-known).* { deny all; }')
        // Taken over as it was written, also where a rule holds a string of several lines.
        ->toContain("\nlocation / {\n    proxy_pass http://127.0.0.1:3003;")
        ->and(substr_count($vhost, 'client_max_body_size'))->toBe(1);
});

test('mail a server accepted comes back with postfix: configuration, delivery programs, waiting messages', function () {
    $vito = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Vito]);
    $mail = ServerProbe::parse(probeOutput())['mail'];

    Process::fake(fn () => Process::result("PROGRAM /usr/local/bin/desk-ingress\nTABLES lmdb\nLISTENING\nWAITING 3\nHOSTNAME mx.desk.example"));

    expect(app(InboundMail::class)->restore($vito, $mail))->toBe([
        'Mail: Postfix accepts mail for desk.example again as mx.desk.example, with the configuration of the old server.',
        'Mail: /usr/local/bin/desk-ingress is in place again.',
        'Mail: 3 messages that were waiting on the old server are queued again.',
        'Mail: the lookup tables were rebuilt in the format this Postfix reads (lmdb).',
    ]);

    Process::assertRan(function ($process) {
        $script = (string) $process->input;
        $file = tempnam(sys_get_temp_dir(), 'mail-restore');
        file_put_contents($file, $script);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
        unlink($file);

        return $code === 0 && str_contains($script, 'apt-get install -y -q postfix postfix-mta-sts-resolver')
            && str_contains($script, "for program in '/usr/local/bin/desk-ingress'; do") && str_contains($script, 'postsuper -r ALL');
    });

    Process::fake(fn () => Process::result("SILENT\nWAITING 0\nHOSTNAME mx.desk.example"));
    expect(fn () => app(InboundMail::class)->restore($vito, $mail))->toThrow(RuntimeException::class, 'does not listen on port 25');
});

test('an env file of a forge site that names a file by its full path names where that file is on vito', function () {
    $commands = ReleaseDeployment::adoptForgeCommands(['.env', 'storage/'], '/home/appexample/app.example', '20261201', '/home/forge/app.example');

    expect($commands)->toContain("sed -i -E -e 's#/home/forge/app\\.example/(current|releases/[0-9A-Za-z_.-]+)\\b#/home/appexample/app.example/.deploy/current#g' -e 's#/home/forge/app\\.example/#/home/appexample/app.example/.deploy/shared/#g' /home/appexample/app.example/.deploy/shared/.env");
});
