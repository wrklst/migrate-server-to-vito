<?php

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\SetupSupport;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Exceptions\StepBlocked;
use App\Models\Connection;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\ConfigBackup;
use App\Services\DockerApps;
use App\Services\HostExtras;
use App\Services\InboundMail;
use App\Services\PlanBuilder;
use App\Services\ReleaseDeployment;
use App\Services\ServerProbe;
use App\Services\SetupAudit;
use App\Services\VitoSiteSetup;
use App\Services\VolumeTransfer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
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
        ->not->toContain('forge-conf')->toContain('access_log off;')->not->toContain('access_log /')->not->toContain('error_log')->not->toContain('well-known')->not->toContain('index index.html');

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

/**
 * A Forge server with one site in Docker and a mail server, with a plan, its site recorded and its images saved.
 *
 * @return array{0: Server, 1: Site}
 */
function dockerPlan(): array
{
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'One', 'token' => 'h1']]]])->save();
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();
    Storage::fake('local');

    $forge = Server::factory()->create(['name' => 'forge-one', 'ip_address' => '203.0.113.30', 'panel' => Panel::Forge, 'forge_id' => 31, 'hetzner_id' => 601, 'hetzner_project' => 'p1']);
    $desk = Site::factory()->on($forge)->create(['domain' => 'desk.example', 'site_user' => 'forge', 'forge_id' => 77, 'is_wordpress' => false, 'database_name' => null]);
    $host = ServerProbe::parse(probeOutput());
    (new SetupAudit)->forgeSite($desk, [], ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => [], 'host' => $host]);
    (new SetupAudit)->forgeServer($forge, [], ['processes' => [], 'jobs' => [], 'host' => $host]);

    (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$forge]), vitoProject: ['id' => 3, 'name' => 'Clients']);

    MigrationStep::query()->firstWhere('type', StepType::CaptureSetup)->fill(['status' => StepStatus::Done, 'completed_at' => now(), 'meta' => [
        'measured' => ['files' => 3, 'bytes' => 1000, 'tables' => 0],
        'docker' => ['projects' => DockerApps::projects($desk), 'images' => [
            ['reference' => 'desk-custom:v2', 'id' => 'sha256:aaa', 'file' => 'aaa.tar.gz', 'bytes' => 2_500_000_000],
            ['reference' => 'pgvector/pgvector:pg16', 'id' => 'sha256:bbb', 'file' => 'bbb.tar.gz', 'bytes' => 150_000_000],
        ]],
    ]])->save();

    return [$forge, $desk];
}

function dockerStep(StepType $type): MigrationStep
{
    return MigrationStep::query()->where('type', $type)->orderBy('position')->firstOrFail();
}

/**
 * What the server tells when it is asked now.
 */
function serverTells(?string $output): void
{
    app()->bind(ServerProbe::class, fn () => new class($output) extends ServerProbe
    {
        public function __construct(private ?string $output) {}

        public function read(Server $server): ?array
        {
            return $this->output === null ? null : self::parse($this->output);
        }
    });
}

test('nothing is stopped when the containers no longer run from the images that were saved', function () {
    [$forge] = dockerPlan();
    dockerStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();
    Process::fake(fn () => Process::result('stopped'));
    $step = dockerStep(StepType::TakeOffline);

    // The application was updated since: its container runs from another image.
    serverTells(probeOutput(['Image' => 'sha256:ccc', 'Config' => ['Image' => 'desk-custom:v3']]));
    $this->post(route('steps.run', $step), ['confirmation' => 'forge-one']);

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('not the ones that were recorded')->toContain('Nothing was stopped');
    Process::assertNothingRan();

    // A server that does not answer is not taken offline blindly either.
    serverTells(null);
    $this->post(route('steps.run', $step), ['confirmation' => 'forge-one']);

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('did not tell which containers run');
    Process::assertNothingRan();

    serverTells(probeOutput());
    $this->post(route('steps.run', $step), ['confirmation' => 'forge-one']);

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('None of them starts by itself again');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "docker stop -t 60 'desk-web-1'"));
});

test('the copy of a server with docker and mail is only accepted with every volume and image, and the server stays in the rescue system', function () {
    [$forge] = dockerPlan();
    MigrationStep::query()->whereIn('type', [StepType::TakeOffline])->get()->each(fn (MigrationStep $step) => $step->fill(['status' => StepStatus::Done, 'completed_at' => now()])->save());
    dockerStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();
    dockerStep(StepType::DumpDatabases)->fill(['status' => StepStatus::Done, 'meta' => ['dumps' => ['desk.example' => null]]])->save();
    dockerStep(StepType::CopyToVolume)->fill(['meta' => ['copy' => 'copying']])->save();

    Http::fake(['api.hetzner.cloud/*' => Http::response(['server' => ['id' => 601], 'action' => ['id' => 1]])]);

    $log = "SITE desk.example files=3 source=3 dump=0\nVOLUME desk_pgdata files=1200 source=1277\nVOLUME desk_storage files=40 source=40\nIMAGE aaa.tar.gz bytes=2500000000\nIMAGE bbb.tar.gz bytes=150000000\nMAIL waiting=2\nCOPIED\n";
    Process::fake(function ($process) use (&$log) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], str_repeat('archive', 40));
        }

        return match (true) {
            str_contains($command, 'vito-copy.state') => Process::result("done\n---LOG---\n{$log}"),
            str_contains($command, 'tar -tzf') || (is_array($process->command) && $process->command[0] === 'tar') => Process::result("./etc/nginx/nginx.conf\n"),
            default => Process::result(''),
        };
    });

    $step = dockerStep(StepType::CopyToVolume);
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('holds 1200 files of the Docker volume desk_pgdata, the disk of the server 1277');

    $log = str_replace('files=1200 source=1277', 'files=1277 source=1277', str_replace('bbb.tar.gz bytes=150000000', 'bbb.tar.gz bytes=9', $log));
    $step->fill(['status' => StepStatus::Waiting, 'meta' => [...$step->meta, 'copy' => 'copying']])->save();
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('pgvector/pgvector:pg16 did not arrive on the volume as it was saved');

    $log = str_replace('bbb.tar.gz bytes=9', 'bbb.tar.gz bytes=150000000', $log);
    $step->fill(['status' => StepStatus::Waiting, 'meta' => [...$step->meta, 'copy' => 'copying']])->save();
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('Docker: 2 volumes (1,317 files) and 2 images')->toContain('Mail: the configuration of Postfix and 2 waiting messages')->toContain('stays in the rescue system until it is rebuilt')
        // What the rebuilt server is restored from is kept with the step, whatever the inventory says later.
        ->and($step->metaValue('docker')['volumes'])->toHaveCount(2)
        ->and($step->metaValue('mail')['domains'])->toBe(['desk.example']);

    // Its own system would accept mail again and lose it with the rebuild.
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/actions/reboot'));
});

test('on the rebuilt server docker and the mail server come back before the sites, and port 25 is opened through vito', function () {
    [$forge] = dockerPlan();
    $host = ServerProbe::parse(probeOutput());
    dockerStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();
    dockerStep(StepType::CopyToVolume)->fill(['status' => StepStatus::Done, 'meta' => ['copy' => 'done', 'copied' => ['desk.example' => ['files' => 3, 'source' => 3, 'dump' => 0]], 'docker' => $host['docker'], 'mail' => $host['mail']]])->save();
    MigrationStep::query()->whereIn('type', [StepType::TakeOffline, StepType::DumpDatabases, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer, StepType::AuthorizeKey, StepType::AddToVito, StepType::WaitVitoReady])
        ->get()->each(fn (MigrationStep $step) => $step->fill(['status' => StepStatus::Done, 'completed_at' => now()])->save());
    // The inventory has forgotten what ran on the old server by now.
    SetupItem::query()->delete();
    $forge->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);

    Http::fake([
        'api.hetzner.cloud/v1/volumes/77*' => Http::response(['volume' => ['id' => 77, 'server' => 601]]),
        'vito.test/*' => Http::response(['id' => 1]),
    ]);
    Process::fake(fn ($process) => match (true) {
        str_contains((string) $process->input, 'docker volume create') => Process::result("DOCKER 29.2.0 compose 5.9.0\nVOLUME desk_pgdata files=1277 kept=0\nVOLUME desk_storage files=40 kept=0\nIMAGE aaa.tar.gz\nIMAGE bbb.tar.gz"),
        str_contains((string) $process->input, 'postfix check') => Process::result("LISTENING\nWAITING 2\nHOSTNAME mx.desk.example"),
        str_contains((string) $process->input, 'from-old-server') => Process::result('copied 2'),
        default => Process::result(''),
    });

    $this->post(route('steps.run', $step = dockerStep(StepType::MountVolume)));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('2 Docker volumes are in place again')->toContain('2 images were loaded from the volume')
        ->toContain('Postfix accepts mail for desk.example again')->toContain('port 25 is open in the firewall, as a rule in Vito')
        ->toContain('/home/vito/from-old-server');

    Http::assertSent(fn ($request) => $request->url() === 'https://vito.test/api/projects/3/servers/40/firewall-rules' && $request['port'] === '25' && $request['type'] === 'allow' && $request['protocol'] === 'tcp');
    // The directories of the sites are named where they are on Vito.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'from-old-server') && str_contains((string) $process->input, '#/home/deskexample/desk.example\1#g'));
});

test('databases in containers are dumped into the directory of their project, where the backup of the site finds them', function () {
    $vito = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Vito]);
    Process::fake(fn () => Process::result("dumped desk-postgres-1 4096\n"));

    expect(app(DockerApps::class)->installDumps($vito))->toContain('First dumps: desk-postgres-1 (4 KB)');

    Process::assertRan(function ($process) {
        $script = (string) $process->input;
        $file = tempnam(sys_get_temp_dir(), 'docker-dumps');
        file_put_contents($file, $script);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
        unlink($file);

        return $code === 0 && str_contains($script, 'cat > /usr/local/bin/vito-docker-dumps')
            && str_contains($script, 'file="$dir/.dumps/$name.sql.gz"') && str_contains($script, 'chown -R --reference="$dir" "$dir/.dumps"');
    });
});

test('what somebody set up by hand is read from the server: jobs of the panel user, zones of the web server, tools', function () {
    $read = ServerProbe::parse(implode("\n", [
        '---DOCKER---', '---MAIL---',
        '---CRON---', '0 2 * * 0 /usr/bin/rclone copy a:x b:y --config /home/forge/.config/rclone/rclone.conf', '*/5 * * * * /home/forge/desk.example/router/probe.sh >/dev/null 2>&1', 'MAILTO=nobody', '@reboot /bin/true',
        '---ZONES---', "\tproxy_cache_path /var/cache/nginx/pictures levels=1:2 keys_zone=pictures:200m max_size=50g inactive=30d use_temp_path=off;", '    limit_req_zone $binary_remote_addr zone=api:10m rate=5r/s;', '    proxy_cache_path /x; } server { listen 1',
        '---CACHES---', '/var/cache/nginx/pictures 31425033954',
        '---TOOLS---',
        'Commandline: apt install rclone',
        'Commandline: apt install -o Dpkg::Options::=--force-confold nginx',
        'Commandline: apt-get -y -q install jq sqlite3=3.45 php8.4-cli docker-ce',
        '---PROXIES---', '---END---',
    ]));

    expect($read['cron'])->toBe([
        ['expression' => '0 2 * * 0', 'command' => '/usr/bin/rclone copy a:x b:y --config /home/forge/.config/rclone/rclone.conf'],
        ['expression' => '*/5 * * * *', 'command' => '/home/forge/desk.example/router/probe.sh >/dev/null 2>&1'],
    ])
        // Only whole single directives are taken; they are written into the configuration of the new server.
        ->and(array_column($read['zones'], 'line'))->toBe([
            'proxy_cache_path /var/cache/nginx/pictures levels=1:2 keys_zone=pictures:200m max_size=50g inactive=30d use_temp_path=off;',
            'limit_req_zone $binary_remote_addr zone=api:10m rate=5r/s;',
        ])
        ->and($read['zones'][0])->cache->toBe('/var/cache/nginx/pictures')->bytes->toBe(31425033954)
        // What a panel or the migration installs itself is not a tool somebody added.
        ->and($read['tools'])->toBe(['jq', 'rclone', 'sqlite3']);
});

test('jobs of the old user become cron jobs: as root for what runs in a site, with every path where it is now', function () {
    $jobs = HostExtras::schedule([
        ['expression' => '0 2 * * 0', 'command' => '/usr/bin/rclone copy a:x b:y --config /home/forge/.config/rclone/rclone.conf'],
        ['expression' => '*/5 * * * *', 'command' => '/home/forge/desk.example/router/probe.sh >/dev/null 2>&1'],
        ['expression' => '0 4 * * *', 'command' => '/home/forge/cleanup.sh /home/forge/desk.example-staging'],
    ], ['/home/forge/desk.example' => '/home/deskexample/desk.example'], '/home/forge');

    expect($jobs)->toBe([
        ['expression' => '0 2 * * 0', 'command' => '/usr/bin/rclone copy a:x b:y --config /home/vito/.config/rclone/rclone.conf', 'user' => 'vito', 'site' => null],
        ['expression' => '*/5 * * * *', 'command' => '/home/deskexample/desk.example/router/probe.sh >/dev/null 2>&1', 'user' => 'root', 'site' => '/home/forge/desk.example'],
        // Another directory whose name only starts like the site is not the site.
        ['expression' => '0 4 * * *', 'command' => '/home/vito/from-old-server/cleanup.sh /home/vito/from-old-server/desk.example-staging', 'user' => 'vito', 'site' => null],
    ]);
});

test('zones, caches and tools come back on the rebuilt server, and a cache travels with the volume', function () {
    $vito = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Vito]);
    $extras = ['cron' => [], 'tools' => ['rclone', 'bad;name'], 'zones' => [['line' => 'proxy_cache_path /var/cache/nginx/pictures levels=1:2 keys_zone=pictures:200m;', 'cache' => '/var/cache/nginx/pictures', 'bytes' => 5]]];

    expect(HostExtras::copyCommands($extras['zones']))->toContain("rsync -aH --numeric-ids --delete '/mnt/old/var/cache/nginx/pictures'/ /mnt/volume/nginx-cache/0/")
        // Fonts installed by hand are looked for on every server; they belong to no package.
        ->and(HostExtras::copyCommands([]))->toContain('rsync -aH --numeric-ids --delete /mnt/old/usr/local/share/fonts/ /mnt/volume/fonts/')->not->toContain('nginx-cache');

    Process::fake(fn () => Process::result("TOOL rclone installed\nRCLONE\nCACHE /var/cache/nginx/pictures files=120000\nZONES ok"));

    expect(app(HostExtras::class)->restore($vito, $extras))->toBe([
        'Tools of the old server are installed: rclone.',
        'rclone: the configuration of the old user is in /home/vito/.config/rclone, for that user only.',
        'Web server: 1 cache and limit zone of the old main configuration is defined again.',
        'Web server: the cache /var/cache/nginx/pictures holds what it held, 120,000 files.',
    ]);

    Process::assertRan(function ($process) {
        $script = (string) $process->input;
        $file = tempnam(sys_get_temp_dir(), 'extras');
        file_put_contents($file, $script);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
        unlink($file);

        return $code === 0 && str_contains($script, 'for package in rclone; do') && ! str_contains($script, 'bad;name')
            && str_contains($script, "cache 0 '/var/cache/nginx/pictures'")
            && str_contains($script, "cat > /etc/nginx/conf.d/zones-from-old-server.conf <<'ZONES'")
            && str_contains($script, 'rm -f /etc/nginx/conf.d/zones-from-old-server.conf; echo "ZONES refused"');
    });
});

test('a php vhost with rules of its own is taken over, pointed at the pool of the site, without what is no longer needed', function () {
    Storage::fake('local');
    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $render = Site::factory()->on($forge)->create(['domain' => 'render.example', 'site_user' => 'forge', 'forge_id' => 77, 'public_folder' => '/public']);

    $path = ConfigBackup::path($forge);
    $source = dirname($path).'/source-'.$forge->id;
    $files = [
        'etc/nginx/sites-available/render.example' => "server {\n    listen 443 ssl;\n    include forge-conf/77/site.conf;\n}\n",
        'etc/nginx/forge-conf/77/site.conf' => <<<'NGX'
        ssl_protocols TLSv1.2 TLSv1.3;
        ssl_dhparam /etc/nginx/dhparams.pem;
        client_max_body_size 100M;
        index index.html index.htm index.php;
        include forge-conf/77/server/*;

        location /downloads {
            alias /home/forge/render.example/storage/app/downloads;
            add_header Content-Disposition 'attachment';
        }

        location / {
            try_files $uri $uri/ /index.php?$query_string;
        }

        set $no_cache 1;
        if ($request_uri ~ ^/pictures/) {
            set $no_cache 0;
        }

        location ~ ^/gone/(?<id>[^=]+)$ {
            proxy_cache gone_cache;
            if ($arg_filename != "") { set $inline "inline; filename=\"$arg_filename\""; }
            proxy_pass https://gone.example$uri;
        }

        location ~ \.php$ {
            fastcgi_cache pictures;
            fastcgi_cache_bypass $no_cache;
            fastcgi_split_path_info ^(.+\.php)(/.+)$;
            fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
            fastcgi_index index.php;
            include fastcgi_params;
            include forge_fastcgi_defaults;
        }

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

    $custom = ConfigBackup::custom($forge, $render, '/run/php/php8.5-fpm-renderexample.sock', [
        '/home/forge/render.example/current' => '/home/renderexample/render.example/.deploy/current',
        '/home/forge/render.example/' => '/home/renderexample/render.example/.deploy/shared/',
    ], ['gone.example']);

    expect($custom['omitted'])->toBe(['~ ^/gone/(?<id>[^=]+)$'])
        ->and($custom['body'])
        // The location that is no longer needed is gone as a whole, braces inside it included; the others stay.
        ->not->toContain('gone.example')->not->toContain('gone_cache')->not->toContain('$inline')
        ->toContain("location /downloads {\n    alias /home/renderexample/render.example/.deploy/shared/storage/app/downloads;")
        ->toContain("if (\$request_uri ~ ^/pictures/) {\n    set \$no_cache 0;\n}")
        ->toContain('fastcgi_cache pictures;')
        // PHP at the pool of the site, and what Forge's own files said is said here.
        ->toContain('fastcgi_pass unix:/run/php/php8.5-fpm-renderexample.sock;')
        ->toContain('fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;')->toContain('fastcgi_buffers 32 32k;')
        ->not->toContain('forge_fastcgi_defaults')->not->toContain('forge-conf')->not->toContain('ssl_dhparam')->not->toContain('php8.4-fpm.sock')
        ->and(substr_count($custom['body'], 'location '))->toBe(3);

    // Nothing is left out unless somebody said so.
    expect(ConfigBackup::custom($forge, $render, '/run/php/x.sock', [])['body'])->toContain('proxy_pass https://gone.example$uri;');
});

test('which vhosts hold rules of their own is told from their bodies, and what was decided about a location stays', function () {
    $default = "index index.html index.htm index.php;\ncharset utf-8;\nlocation / {\n    try_files \$uri \$uri/ /index.php?\$query_string;\n}\nlocation = /favicon.ico { access_log off; log_not_found off; }\nerror_page 404 /index.php;\nlocation ~ \\.php\$ {\n    fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;\n}\nlocation ~ /\\.(?!well-known).* {\n    deny all;\n}\n";
    $read = ServerProbe::parse(implode("\n", [
        '---DOCKER---', '---MAIL---',
        '---SERVICES---', 'memcached',
        '---SNAPS---', 'bare', 'chromium', 'core24', 'cups', 'gnome-46-2404', 'snapd',
        '---NPM---', 'npm 10.9.4', 'corepack 0.34.0', 'puppeteer 24.39.1', 'pm2 6.0.14', 'evil;name 1',
        '---APPARMOR---', 'puppeteer-chrome',
        '---FONTS---', '1472 622000000',
        '---BROWSERS---', '388475605',
        '---VHOSTS---', '77 '.base64_encode($default), '78 '.base64_encode($default."location /downloads {\n    add_header Content-Disposition 'attachment';\n}\n"), '79 '.base64_encode(str_replace('fastcgi_pass', "fastcgi_cache pictures;\n    fastcgi_pass", $default)),
        '---PROXIES---', '---END---',
    ]));

    expect($read['software'])->toBe(['memcached' => true, 'redis' => false, 'redis_appendonly' => false, 'snaps' => ['chromium'], 'npm' => ['puppeteer' => '24.39.1', 'pm2' => '6.0.14'], 'apparmor' => ['puppeteer-chrome'], 'browsers' => 388475605, 'fonts' => ['files' => 1472, 'bytes' => 622000000]])
        ->and(collect($read['vhosts'])->map->custom->all())->toBe([77 => false, 78 => true, 79 => true])
        ->and($read['vhosts'][78]['locations'])->toBe(['/downloads']);

    $forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge]);
    $site = Site::factory()->on($forge)->create(['domain' => 'render.example', 'site_user' => 'forge', 'forge_id' => 78, 'is_wordpress' => false, 'database_name' => null]);
    $extras = ['processes' => [], 'redirects' => [], 'security' => [], 'jobs' => [], 'host' => $read];
    (new SetupAudit)->forgeSite($site, [], $extras);
    (new SetupAudit)->forgeServer($forge, [], ['processes' => [], 'jobs' => [], 'host' => $read]);

    $this->artisan('migrator:setup', ['--site' => 'render.example', '--omit' => ['gone.example']])->assertSuccessful();
    (new SetupAudit)->forgeSite($site, [], $extras);

    expect(SetupItem::query()->where('site_id', $site->id)->firstWhere('key', 'custom_vhost'))
        ->support->toBe(SetupSupport::Automatic)->data->toBe(['locations' => ['/downloads'], 'omit' => ['gone.example']])
        ->and(SetupItem::query()->whereNull('site_id')->where('server_id', $forge->id)->firstWhere('key', 'software')->detail)
        ->toContain('memcached')->toContain('Snaps: chromium')->toContain('puppeteer 24.39.1')->toContain('puppeteer-chrome')->toContain('Fonts installed by hand: 1472 files');
});
