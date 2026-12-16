<?php

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\SetupSupport;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Exceptions\StepBlocked;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\ConfigBackup;
use App\Services\Dns;
use App\Services\LocalState;
use App\Services\PlanBuilder;
use App\Services\ReleaseDeployment;
use App\Services\ServerProbe;
use App\Services\StepRunner;
use App\Services\VitoSiteSetup;
use App\Services\VolumeTransfer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Connection::for(Provider::Forge)->fill(['credentials' => ['token' => 'f', 'ssh_user' => 'forge']])->save();
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v', 'ssh_user' => 'vito']])->save();
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'One', 'token' => 'h1']]]])->save();
    Connection::for(Provider::Bunny)->fill(['credentials' => ['accounts' => [['id' => 'b1', 'name' => 'Main', 'token' => 'b']]]])->save();

    $this->forge = Server::factory()->create(['name' => 'forge-one', 'panel' => Panel::Forge, 'ip_address' => '203.0.113.1', 'hetzner_id' => 501, 'hetzner_project' => 'p1', 'has_redis' => true]);
    $this->standIn = Server::factory()->create(['name' => 'stand-in', 'panel' => Panel::Vito, 'vito_id' => 40, 'vito_status' => 'ready', 'ip_address' => '203.0.113.9', 'hetzner_id' => 509, 'hetzner_project' => 'p1']);
    $this->app_ = Site::factory()->on($this->forge)->create(['domain' => 'app.example', 'additional_domains' => ['ws.app.example'], 'site_user' => 'forge', 'forge_id' => 80, 'is_wordpress' => false, 'database_name' => null, 'public_folder' => '/public', 'php_version' => '8.4']);
    $this->mail = Site::factory()->on($this->forge)->create(['domain' => 'mail.example', 'site_user' => 'forge', 'forge_id' => 81, 'is_wordpress' => false, 'database_name' => null, 'public_folder' => '/public']);
    SetupItem::query()->create(['site_id' => $this->app_->id, 'server_id' => $this->forge->id, 'key' => 'wildcards', 'support' => SetupSupport::Automatic, 'detail' => '*.app.example']);
});

final class StateLog
{
    public static array $copies = [];

    public static int $reserved = 0;

    public static bool $marked = false;
}

function configArchive(Server $server, array $files): void
{
    $path = ConfigBackup::path($server);
    $source = dirname($path).'/source-'.$server->id;

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/{$name}"));
        File::put("{$source}/{$name}", $content);
    }

    exec('tar -czf '.escapeshellarg($path).' -C '.escapeshellarg($source).' .');
}

function wholeBlocks(): string
{
    return <<<'NGX'
    include forge-conf/80/before/*;
    # written by hand: three servers in one file
    server {
        http2 on;
        listen 443 ssl;
        server_name old.app.example;
        ssl_certificate /etc/nginx/ssl/domains/1/2/server.crt;
        return 301 https://new.app.example$request_uri;
    }
    server {
        listen 443 ssl;
        server_name ws.app.example;
        ssl_certificate /etc/nginx/ssl/domains/1/2/server.crt;
        location / {
            proxy_pass http://127.0.0.1:8084;   # the socket server
            proxy_set_header Upgrade $http_upgrade;
        }
    }
    server {
        http2 on;
        listen 443 ssl;
        listen [::]:443 ssl;
        server_name .app.example;
        server_tokens off;
        root /home/forge/app.example/current/public;
        ssl_certificate /etc/nginx/ssl/domains/1/2/server.crt;
        ssl_certificate_key /etc/nginx/ssl/domains/1/2/server.key;
        include forge-conf/80/server/*;
        location /downloads {
            root /home/forge/app.example/storage/app;
            access_log off;
        }
        location / {
            try_files $uri $uri/ /index.php?$query_string;
        }
        access_log off;
        location ~ \.php$ {
            fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
            include fastcgi_params;
            include forge_fastcgi_defaults;
        }
    }
    NGX;
}

test('a file of whole server blocks becomes the vhost of the site and servers beside it, for every name below the domain', function () {
    configArchive($this->forge, [
        'etc/nginx/sites-available/app.example' => "include forge-conf/80/site.conf;\n",
        'etc/nginx/forge-conf/80/site.conf' => wholeBlocks(),
        'etc/nginx/forge-conf/80/server/cloudflare.conf' => "include /etc/nginx/cloudflare-realip.conf;\nif (\$block_direct) { return 444; }\n",
    ]);

    $custom = ConfigBackup::custom($this->forge, $this->app_, '/run/php/php8.5-fpm-appexample.sock', [
        '/home/forge/app.example/current' => '/home/appexample/app.example/.deploy/current',
        '/home/forge/app.example/' => '/home/appexample/app.example/.deploy/shared/',
    ]);

    expect($custom['body'])
        // Only what the server block says for itself is left to the new vhost; a location keeps its directory and its log.
        ->not->toContain('listen')->not->toContain('server_name')->not->toContain('ssl_certificate')->not->toContain('server_tokens')->not->toContain('forge-conf')
        ->toContain("location /downloads {\n        root /home/appexample/app.example/.deploy/shared/storage/app;\n        access_log off;")
        // What Forge read into the server block from a directory of the site is said outright.
        ->toContain("include /etc/nginx/cloudflare-realip.conf;\nif (\$block_direct) { return 444; }")
        ->toContain('fastcgi_pass unix:/run/php/php8.5-fpm-appexample.sock;')->toContain('fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;')
        // Requests were not written down on the old server, so they are not here.
        ->toContain("        access_log off;\n    }\n    location / {")->toMatch('/^    access_log off;$/m')
        ->and(array_column($custom['extra'], 'names'))->toBe([['old.app.example'], ['ws.app.example']])
        ->and($custom['extra'][0]['body'])->toBe('return 301 https://new.app.example$request_uri;')
        ->and($custom['extra'][1]['body'])->toContain('proxy_pass http://127.0.0.1:8084;')->not->toContain('the socket server')
        ->and($custom['sockets'])->toBe([]);

    $vhost = (fn () => $this->proxyVhost(test()->app_, '/home/appexample/app.example/.deploy/current/public', $custom, '/etc/ssl/vito-migrator/app.example'))->call(app(VitoSiteSetup::class));

    expect($vhost)
        // Port 80 and the site answer for every name below the domain; the name with a server of its own is not redirected.
        ->toContain("listen 80;\n    listen [::]:80;\n    server_name .app.example;")
        ->toContain("server_name .app.example;\n    root /home/appexample/app.example/.deploy/current/public;")
        ->toContain("server_name ws.app.example;\n    ssl_certificate /etc/ssl/vito-migrator/app.example/fullchain.pem;")
        ->toContain("server_name old.app.example;\n")
        ->not->toContain('return 301 https://app.example$request_uri;')
        ->and(substr_count($vhost, 'server {'))->toBe(4);
});

test('a location that answers from the directory of another site runs the php of that site, and a pool of its own keeps its socket', function () {
    configArchive($this->forge, [
        'etc/nginx/sites-available/mail.example' => "server {\n    listen 443 ssl;\n    server_name mail.example;\n    root /home/forge/mail.example/public;\n    include forge-conf/81/site.conf;\n}\n",
        'etc/nginx/forge-conf/81/site.conf' => <<<'NGX'
        location ^~ /c/ {
            root /home/forge/app.example/current/app/Edge;   # resolved per request
            include fastcgi_params;
            fastcgi_param SCRIPT_FILENAME $realpath_root/door.php;
            fastcgi_pass unix:/run/php/php-edge.sock;
        }
        location ^~ /nl/ {
            root /home/forge/app.example/current/public;
            include fastcgi_params;
            include forge_fastcgi_defaults;
            fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
            fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        }
        location ~ \.php$ {
            fastcgi_pass unix:/run/php/php8.4-fpm.sock;
            include fastcgi_params;
        }
        location / { return 404; }
        NGX,
        'etc/php/8.4/fpm/pool.d/www.conf' => "[www]\nuser = forge\nlisten = /run/php/php8.4-fpm.sock\n",
        'etc/php/8.4/fpm/pool.d/edge.conf' => "[edge]\nuser = forge\ngroup = forge\nlisten = /var/run/php/php-edge.sock\nlisten.owner = forge\nlisten.group = forge\nlisten.mode = 0660\npm = static\npm.max_children = 20\nenv[SPOOL] = /home/forge/app.example/storage/spool\n",
    ]);

    $neighbours = [['directory' => '/home/forge/app.example', 'paths' => ['/home/forge/app.example/current' => '/home/appexample/app.example/.deploy/current', '/home/forge/app.example/' => '/home/appexample/app.example/.deploy/shared/'], 'socket' => '/run/php/php8.5-fpm-appexample.sock', 'user' => 'appexample']];
    $custom = ConfigBackup::custom($this->forge, $this->mail, '/run/php/php8.5-fpm-mailexample.sock', ['/home/forge/mail.example/' => '/home/mailexample/mail.example/', ...$neighbours[0]['paths']], [], ['/home/forge/app.example' => '/run/php/php8.5-fpm-appexample.sock']);

    expect($custom['body'])
        ->toContain("root /home/appexample/app.example/.deploy/current/app/Edge;   # resolved per request\n    include fastcgi_params;\n    fastcgi_param DOCUMENT_ROOT \$realpath_root;\n    fastcgi_param HTTP_PROXY \"\";\n    fastcgi_param SCRIPT_FILENAME \$realpath_root/door.php;\n    fastcgi_pass unix:/run/php/php-edge.sock;")
        // The application of the other site answers here: its pool, not the one of this site. It names its script itself.
        ->toContain("fastcgi_buffers 32 32k;\n    fastcgi_buffer_size 64k;\n    fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;\n    fastcgi_pass unix:/run/php/php8.5-fpm-appexample.sock;")
        ->toContain("location ~ \\.php\$ {\n    fastcgi_pass unix:/run/php/php8.5-fpm-mailexample.sock;\n    include fastcgi_params;\n    fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;")
        ->and(substr_count($custom['body'], 'SCRIPT_FILENAME'))->toBe(3)
        ->and($custom['sockets'])->toBe(['/run/php/php-edge.sock' => '/home/appexample/app.example/.deploy/current/app/Edge']);

    expect(ConfigBackup::pool($this->forge, '/run/php/php-edge.sock'))->name->toBe('edge')
        ->and(ConfigBackup::pool($this->forge, '/run/php/php-none.sock'))->toBeNull();

    // On Vito the pool runs as the user that owns the code, and the web server of that machine may talk to it.
    // The archive on this machine is really read; what goes to the server is not sent.
    Process::fake(fn ($process) => Process::result(is_array($process->command) && $process->command[0] === 'tar' ? (string) shell_exec(implode(' ', array_map('escapeshellarg', $process->command))) : "ok\n"));
    $line = (fn () => $this->carryPool(test()->forge, test()->standIn, '/run/php/php-edge.sock', '/home/appexample/app.example/.deploy/current/app/Edge', $neighbours[0]['paths'], $neighbours, 'mailexample', '8.5'))->call(app(VitoSiteSetup::class));

    expect($line)->toContain('the pool "edge"')->toContain('runs as appexample');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "user = appexample\ngroup = appexample\n")
        && str_contains((string) $process->input, 'listen.owner = __WEB__') && str_contains((string) $process->input, 'env[SPOOL] = /home/appexample/app.example/.deploy/shared/storage/spool')
        && str_contains((string) $process->input, '/etc/php/8.5/fpm/pool.d/edge.conf') && str_contains((string) $process->input, 'php-fpm8.5 -t'));

    // Without its file the site is not set up, and the owner is told the one command that makes it readable.
    File::delete(ConfigBackup::path($this->forge));
    configArchive($this->forge, ['etc/php/8.4/fpm/pool.d/edge.conf' => "[edge]\nlisten = /run/php/other.sock\n"]);
    expect(fn () => (fn () => $this->carryPool(test()->forge, test()->standIn, '/run/php/php-edge.sock', null, [], [], 'mailexample', '8.5'))->call(app(VitoSiteSetup::class)))
        ->toThrow(StepBlocked::class, 'sudo sh -c');
});

test('the server tells which vhosts use a pool of their own and what lies beside the configuration of the web server', function () {
    $body = base64_encode("location ^~ /c/ { fastcgi_pass unix:/run/php/php-edge.sock; }\nlocation ~ \\.php\$ { fastcgi_pass unix:/var/run/php/php8.4-fpm.sock; }\n");
    $host = ServerProbe::parse("---VHOSTS---\n81 {$body}\n---WEBFILES---\ncf-enforce.map\nconf.d/newsletter.conf\n---CATCHALL---\n/etc/nginx/sites-enabled/000-catch-all\n---PROXIES---\n---END---\n");

    expect($host['vhosts']['81']['sockets'])->toBe(['/run/php/php-edge.sock'])
        ->and($host['web'])->toBe(['files' => ['cf-enforce.map', 'conf.d/newsletter.conf'], 'catch_all' => true])
        ->and(ServerProbe::script())->toContain('section WEBFILES')->toContain('section CATCHALL');

    // On the new server: the files first, because files in conf.d read them, and one server for unknown names.
    $script = (string) file_get_contents(app_path('Services/VolumeTransfer.php'));
    expect(strpos($script, 'echo "beside \$name"'))->toBeLessThan(strpos($script, 'conf.d/*.conf; do'))
        ->and($script)->toContain('ssl_reject_handshake on;')->toContain("! grep -rsqE 'listen[^;]*443[^;]*default_server' /etc/nginx/sites-enabled");
});

test('a certificate for every name below a domain covers the names of the site and is never asked for over http', function () {
    $directory = storage_path('framework/testing/certificate-'.uniqid());
    File::ensureDirectoryExists($directory);
    exec('openssl req -x509 -newkey rsa:2048 -nodes -keyout '.escapeshellarg("{$directory}/key.pem").' -out '.escapeshellarg("{$directory}/cert.pem").' -days 30 -subj /CN=app.example -addext "subjectAltName=DNS:*.app.example,DNS:app.example" 2> /dev/null');
    [$certificate, $private] = [File::get("{$directory}/cert.pem"), File::get("{$directory}/key.pem")];
    File::deleteDirectory($directory);
    configArchive($this->forge, ['sites/app.example/certificate/fullchain.pem' => $certificate, 'sites/app.example/certificate/privkey.pem' => $private, 'etc/nginx/nginx.conf' => '']);

    $setup = app(VitoSiteSetup::class);

    expect($setup->certificateNames($this->app_, $this->standIn))->toBe(['app.example', '*.app.example'])
        // ws.app.example is not named by the certificate, but every name below app.example is.
        ->and(ConfigBackup::certificate($this->forge, $this->app_))->not->toBeNull()
        ->and(ConfigBackup::certificate($this->forge, $this->app_, ['app.example', '*.app.example']))->not->toBeNull()
        ->and(ConfigBackup::certificate($this->forge, $this->app_, ['app.example', 'deep.below.app.example']))->toBeNull();

    Process::fake(fn () => Process::result("Mar  8 12:00:00 2027 GMT\n"));
    $line = (fn () => $this->replaceCarriedOverCertificate(test()->app_, test()->standIn, '/x'))->call($setup);

    expect($line)->toContain('valid until Mar 8, 2027')->toContain('migrator:certificate app.example');
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'certbot'));
});

test('a challenge that is handed to somebody else stops a certificate through dns until the owner says so', function () {
    $this->app_->update(['current_server_id' => $this->standIn->id]);
    Http::fake([
        'api.bunny.net/dnszone?*' => Http::response(['Items' => [['Id' => 1, 'Domain' => 'app.example', 'Records' => [['Id' => 12, 'Type' => 2, 'Name' => '_acme-challenge', 'Value' => 'verify.ssl.on-forge.com', 'Ttl' => 60]]]], 'HasMoreItems' => false]),
    ]);
    Process::fake();

    $this->artisan('migrator:certificate', ['domain' => 'app.example'])->expectsOutputToContain('_acme-challenge.app.example is a CNAME to verify.ssl.on-forge.com')->expectsOutputToContain('--drop-delegation');
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'certbot'));
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
});

test('an application owns the keys with its prefix, or whatever no other application marked as its own', function () {
    $redis = fn (int $db, string $host = '127.0.0.1') => ['db' => $db, 'host' => $host, 'port' => 6379, 'auth' => false, 'prefix' => ''];
    $app = ['prefix' => '', 'session' => ['driver' => 'redis', 'redis' => $redis(4), 'prefix' => 'app_cache_'], 'queue' => ['driver' => 'redis', 'redis' => $redis(0)], 'horizon' => ['prefix' => 'app_horizon:', 'redis' => $redis(0)], 'cache' => ['driver' => 'redis', 'redis' => $redis(1), 'prefix' => 'app_cache_']];
    $news = ['prefix' => 'news_database_', 'session' => ['driver' => 'database', 'redis' => null, 'prefix' => ''], 'queue' => ['driver' => 'redis', 'redis' => $redis(0)], 'horizon' => ['prefix' => 'news_horizon:', 'redis' => $redis(0)], 'cache' => ['driver' => 'database', 'redis' => null, 'prefix' => '']];

    expect(LocalState::selection($app, [$news]))->toBe([
        ['db' => 0, 'include' => [], 'exclude' => ['news_database_', 'news_horizon:'], 'sessions' => false],
        // The database of the cache is left where it is; the one of the sessions goes as a whole.
        ['db' => 4, 'include' => [], 'exclude' => ['news_database_', 'news_horizon:'], 'sessions' => true],
    ])
        ->and(LocalState::selection($news, [$app]))->toBe([['db' => 0, 'include' => ['news_database_', 'news_horizon:'], 'exclude' => ['app_horizon:'], 'sessions' => false]])
        // Redis on another server is no state of this one, and neither is a queue in the database.
        ->and(LocalState::selection([...$app, 'session' => ['driver' => 'redis', 'redis' => $redis(4, '10.0.0.9'), 'prefix' => ''], 'queue' => ['driver' => 'database', 'redis' => null], 'horizon' => null], []))->toBe([]);

    // The program that reads Redis on the old server is plain PHP without any extension.
    File::put($file = storage_path('framework/testing/state-program.php'), LocalState::program());
    expect(exec('php -l '.escapeshellarg($file)))->toContain('No syntax errors')
        ->and(LocalState::program())->toStartWith('<?php')->toContain("'RENAME'")->not->toContain('new Redis');
});

function liveStatePlan(): void
{
    (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([test()->forge]), test()->standIn, ['id' => 3, 'name' => 'Clients'], collect([test()->app_, test()->mail]));
    $redis = fn (int $db) => ['db' => $db, 'host' => '127.0.0.1', 'port' => 6379, 'auth' => false, 'prefix' => ''];
    MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', test()->app_->id)->first()->fill(['status' => StepStatus::Done, 'meta' => ['state' => [
        'laravel' => true, 'maintenance' => 'file', 'prefix' => '', 'session' => ['driver' => 'redis', 'redis' => $redis(4), 'prefix' => 'c_'], 'queue' => ['driver' => 'redis', 'redis' => $redis(0)],
        'horizon' => ['prefix' => 'app_horizon:', 'redis' => $redis(0)], 'cache' => ['driver' => 'redis', 'redis' => $redis(1), 'prefix' => 'c_'],
    ]]])->save();
    MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', test()->mail->id)->update(['status' => StepStatus::Done]);
}

test('dns of a busy application does not wait for its jobs: sessions go ahead, and every record below the domain follows', function () {
    liveStatePlan();
    $switch = MigrationStep::query()->where('type', StepType::SwitchDns)->where('site_id', $this->app_->id)->where('target_server_id', $this->standIn->id)->firstOrFail();
    MigrationStep::query()->where('group_key', $switch->group_key)->where('position', '<', $switch->position)->update(['status' => StepStatus::Done]);
    MigrationStep::query()->where('group_key', $switch->group_key)->where('type', StepType::CreateSite)->first()->fill(['meta' => ['remote_id' => 90, 'user' => 'appexample', 'path' => '/home/appexample/app.example']])->save();
    Site::factory()->on($this->forge)->create(['domain' => 'other.app.example', 'forge_id' => 82]);

    $record = fn (int $id, int $type, string $name, string $value) => ['Id' => $id, 'Type' => $type, 'Name' => $name, 'Value' => $value, 'Ttl' => 1];
    Http::fake([
        'api.bunny.net/dnszone?*' => Http::response(['Items' => [['Id' => 1, 'Domain' => 'app.example', 'Records' => [
            $record(11, 0, '', '203.0.113.1'), $record(12, 0, '*', '203.0.113.1'), $record(13, 0, 'oauth', '203.0.113.1'), $record(14, 0, 'ws', '203.0.113.1'),
            $record(15, 0, 'other', '203.0.113.1'), $record(16, 0, 'elsewhere', '198.51.100.7'), $record(17, 2, 'www', 'app.example'),
        ]]], 'HasMoreItems' => false]),
        'api.bunny.net/dnszone/*' => Http::response(null, 204),
    ]);
    Process::fake(fn ($process) => Process::result(str_contains((string) $process->command, 'redis-cli --pipe') ? "errors: 0, replies: 705\n" : "HANDED 2\n"));
    // What the program on the old server tells goes to a file of this machine; here it is said by the fake.
    app()->bind(LocalState::class, fn () => new class extends LocalState
    {
        public array $calls = [];

        public function copy(Server $from, Panel $fromPanel, Server $to, array $selection, bool $everything, bool $keep, ?string $password = null): array
        {
            StateLog::$copies[] = ['from' => $from->name, 'to' => $to->name, 'dbs' => array_column($selection, 'db'), 'everything' => $everything, 'keep' => $keep];

            return ['keys' => 703, 'skipped' => 0, 'errors' => 0];
        }
    });
    StateLog::$copies = [];

    $this->post(route('steps.run', $switch));

    expect($switch->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('703 sessions and other short-lived entries of the site went ahead to stand-in')
        ->toContain('A app.example: 203.0.113.1 → 203.0.113.9')->toContain('A *.app.example: 203.0.113.1 → 203.0.113.9')
        ->toContain('A oauth.app.example: 203.0.113.1 → 203.0.113.9')->toContain('A ws.app.example: 203.0.113.1 → 203.0.113.9')
        // The record of another site, one that leads elsewhere and one that is no address stay.
        ->not->toContain('other.app.example')->not->toContain('elsewhere.app.example')->not->toContain('www.app.example')
        ->toContain('The next step stops it there')
        // Only the sessions, first as they are, then without replacing what the stand-in has by then.
        ->and(StateLog::$copies)->toBe([
            ['from' => 'forge-one', 'to' => 'stand-in', 'dbs' => [4], 'everything' => false, 'keep' => false],
            ['from' => 'forge-one', 'to' => 'stand-in', 'dbs' => [4], 'everything' => false, 'keep' => true],
        ]);
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'countPending'));
});

test('the site is stopped where it left, its jobs follow once none is worked on, and nothing is handed over twice', function () {
    liveStatePlan();
    $hand = MigrationStep::query()->where('type', StepType::HandOverState)->where('site_id', $this->app_->id)->where('target_server_id', $this->standIn->id)->firstOrFail();
    MigrationStep::query()->where('group_key', $hand->group_key)->where('position', '<', $hand->position)->update(['status' => StepStatus::Done]);
    MigrationStep::query()->where('group_key', $hand->group_key)->where('type', StepType::CreateSite)->first()->fill(['meta' => ['remote_id' => 90, 'user' => 'appexample', 'path' => '/home/appexample/app.example']])->save();
    SetupItem::query()->create(['site_id' => $this->app_->id, 'server_id' => $this->forge->id, 'key' => 'zero_downtime', 'support' => SetupSupport::Automatic]);
    SetupItem::query()->create(['site_id' => $this->app_->id, 'server_id' => $this->forge->id, 'key' => 'workers', 'support' => SetupSupport::Automatic, 'data' => ['processes' => [['command' => 'php8.4 artisan reverb:start --port=8084']]]]);

    StateLog::$reserved = 2;
    StateLog::$marked = false;
    StateLog::$copies = [];
    app()->bind(LocalState::class, fn () => new class extends LocalState
    {
        public function reserved(Server $server, Panel $panel, array $selection, ?string $password = null): int
        {
            return StateLog::$reserved;
        }

        public function handedOver(Server $server, Panel $panel, array $selection, string $name, ?string $password = null): bool
        {
            return StateLog::$marked;
        }

        public function mark(Server $server, Panel $panel, array $selection, string $name, ?string $password = null): int
        {
            StateLog::$marked = true;

            return 5;
        }

        public function copy(Server $from, Panel $fromPanel, Server $to, array $selection, bool $everything, bool $keep, ?string $password = null): array
        {
            StateLog::$copies[] = [array_column($selection, 'db'), $everything, $keep];

            return ['keys' => 1200, 'skipped' => 1, 'errors' => 0];
        }
    });
    Process::fake(fn ($process) => Process::result(str_contains((string) $process->input, 'artisan down') ? "RELOADED\nDOWN\nSOCKETS\n" : "HANDED 4\n"));

    // While a job is worked on, the site is stopped already and nothing is copied.
    $this->post(route('steps.run', $hand));
    expect($hand->refresh())->status->toBe(StepStatus::Waiting)->output->toContain('app.example is stopped on forge-one')->toContain('2 jobs are still being worked on there')
        ->and(StateLog::$copies)->toBe([]);
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'sudo -n service nginx reload') && str_contains((string) $process->input, 'cd /home/forge/app.example/current')
        && str_contains((string) $process->input, 'php8.4 artisan down --retry=10') && str_contains((string) $process->input, 'artisan reverb:restart'));

    StateLog::$reserved = 0;
    Process::fake(fn () => Process::result("HANDED 4\n"));
    $this->post(route('steps.run', $hand));

    expect($hand->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('1,200 keys of the site came over from the Redis of forge-one (databases 0, 4)')->toContain('Its 5 queues there were put aside')->toContain('followed: 4 files')
        // Everything this time, and what the stand-in has by now is not replaced.
        ->and(StateLog::$copies)->toBe([[[0, 4], true, true]]);
    // It was stopped once; the second run did not stop it again.
    Process::assertRanTimes(fn ($process) => str_contains((string) $process->input, 'artisan down'), 1);
});

test('an application whose maintenance mode both servers share is not stopped from here, and a site without an application has nothing to stop', function () {
    liveStatePlan();
    $capture = MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', $this->app_->id)->first();
    $capture->fill(['meta' => ['state' => [...$capture->metaValue('state'), 'maintenance' => 'cache']]])->save();
    Process::fake(fn () => Process::result("HANDED 0\n"));

    foreach ([$this->app_, $this->mail] as $site) {
        $hand = MigrationStep::query()->where('type', StepType::HandOverState)->where('site_id', $site->id)->where('target_server_id', $this->standIn->id)->firstOrFail();
        MigrationStep::query()->where('group_key', $hand->group_key)->where('position', '<', $hand->position)->update(['status' => StepStatus::Done]);
        $this->post(route('steps.run', $hand));
        $steps[$site->domain] = $hand->refresh();
    }

    expect($steps['app.example'])->status->toBe(StepStatus::Pending)->output->toContain('keeps its maintenance mode in "cache"')
        ->and($steps['mail.example'])->status->toBe(StepStatus::Done)->output->toContain('mail.example is no Laravel application');
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'artisan down'));
});

test('a site gets as many php processes as its pool was allowed, not as many as ran when it was asked', function () {
    $probe = ['ini' => ['memory_limit' => '768M'], 'pm' => 'dynamic', 'children' => 22, 'modules' => [], 'crontab' => '',
        'pool' => ['pm.max_children' => 100, 'pm.start_servers' => 20, 'pm.min_spare_servers' => 10, 'pm.max_spare_servers' => 30, 'request_terminate_timeout' => 180]];
    $script = (fn () => $this->baseScript(test()->app_, 'appexample', '/home/appexample/app.example', '8.5', $probe, null))->call(app(VitoSiteSetup::class));

    expect($script)->toContain('s/^pm.max_children = .*/pm.max_children = 100/; s/^pm.start_servers = .*/pm.start_servers = 20/; s/^pm.min_spare_servers = .*/pm.min_spare_servers = 10/; s/^pm.max_spare_servers = .*/pm.max_spare_servers = 30/')
        ->toContain("echo 'request_terminate_timeout = 180' >> \$POOL");

    // A probe from before the sizes were read still sets what it knows.
    $script = (fn () => $this->baseScript(test()->app_, 'appexample', '/home/appexample/app.example', '8.5', [...$probe, 'pool' => []], null))->call(app(VitoSiteSetup::class));
    expect($script)->toContain("s/^pm.max_children = .*/pm.max_children = 22/' \$POOL")->toContain('if [ 0 -gt 0 ]');

    // The program that asks the running site reads the pool it runs in from the configuration of PHP-FPM.
    expect((string) file_get_contents(app_path('Services/VitoSiteSetup.php')))->toContain('parse_ini_file($f, true, INI_SCANNER_RAW)')->toContain('"pm.max_children"');
});

test('the hidden directory a scheduled job of the old user runs its scripts in comes along, and they name the new home', function () {
    Process::fake(fn () => Process::result("copied 3\nhidden .backups\n"));

    $lines = app(VolumeTransfer::class)->restoreHome($this->standIn, [], [
        ['expression' => '0 2 * * *', 'command' => '/home/forge/.backups/backup-wrapper.sh >> /home/forge/.backups/backup-cron.log 2>&1'],
        ['expression' => '0 3 * * *', 'command' => 'rclone --config /home/forge/.config/rclone/rclone.conf sync /home/forge/.ssh/x remote:'],
    ]);

    expect($lines[0])->toContain('With it .backups');
    // Only what a job names, never keys or the settings of tools; the scripts are told where they are now.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "rsync -a --include='/.backups/***' --exclude='/.*' /mnt/vito-migrator/home/ /home/vito/from-old-server/")
        && ! str_contains((string) $process->input, '/.ssh/***') && ! str_contains((string) $process->input, '/.config/***')
        && str_contains((string) $process->input, 's#/home/forge/#/home/vito/from-old-server/#g'));
});

test('redis the panel does not tell of is known from the server itself, so a stand-in gets it too', function () {
    $host = ServerProbe::parse("---SERVICES---\nmemcached\nredis\nredis-appendonly\n---END---\n");

    expect($host['software'])->toMatchArray(['memcached' => true, 'redis' => true, 'redis_appendonly' => true])
        ->and(ServerProbe::script())->toContain('systemctl is-active --quiet redis-server')
        // The sync does not take back what the server told before, and takes it from the probe.
        ->and((string) file_get_contents(app_path('Services/InventorySync.php')))->toContain('|| (bool) $server->has_redis')->toContain("\$host['software']['redis'] ?? false");
});

test('the mark of the font cache is no font that is missing', function () {
    $script = (string) file_get_contents(app_path('Services/HostExtras.php'));

    expect(substr_count($script, '-type f ! -name .uuid | wc -l'))->toBe(2);
});

test('what lies beside the releases of a forge site comes to its place or is kept, never dropped', function () {
    $path = sys_get_temp_dir().'/vm-adopt-'.uniqid();
    $staged = "{$path}/.deploy/forge";
    File::ensureDirectoryExists("{$staged}/releases/101/public");
    File::ensureDirectoryExists("{$staged}/videos");
    File::ensureDirectoryExists("{$staged}/storage");
    File::put("{$staged}/releases/101/artisan", 'x');
    File::put("{$staged}/videos/a.mp4", 'film');
    File::put("{$staged}/.env", 'A=1');
    File::put("{$staged}/.env.before", 'A=0');

    exec('bash -c '.escapeshellarg("set -euo pipefail\n".ReleaseDeployment::adoptForgeCommands(['.env', 'public/videos/', 'storage/'], $path, '101', null, ['public/videos' => 'videos'])).' 2>&1', $output, $code);

    expect($code)->toBe(0)
        // The link in the release has another name than the directory beside the releases.
        ->and(File::get("{$path}/.deploy/current/public/videos/a.mp4"))->toBe('film')
        ->and(is_link("{$path}/.deploy/releases/initial/public/videos"))->toBeTrue()
        ->and(File::get("{$path}/.deploy/shared/videos/a.mp4"))->toBe('film')
        ->and(File::get("{$path}/.deploy/shared/.env"))->toBe('A=1')
        ->and(File::get("{$path}/.deploy/from-old-server/.env.before"))->toBe('A=0')
        ->and(is_dir($staged))->toBeFalse();
    File::deleteDirectory($path);
});

test('recording a forge site tells where a shared link leads when it has another name', function () {
    Process::fake(fn () => Process::result("release=101\ncommit=".str_repeat('a', 40)."\n---LINKS---\n.env file .env\npublic/videos dir videos\nstorage dir storage\n---LOCK---\n{}\n"));

    expect(app(ReleaseDeployment::class)->inspectForge($this->forge, $this->app_))
        ->toMatchArray(['shared' => ['.env', 'public/videos/', 'storage/'], 'sources' => ['public/videos' => 'videos'], 'forge_release' => '101']);
});

test('an application that signs with the certificate of its domain gets a copy its user can read', function () {
    Process::fake(fn () => Process::result("shared\n"));
    $share = fn () => (fn () => $this->shareCertificate(test()->app_, test()->standIn, 'appexample', '/home/appexample/app.example/.deploy/current/public'))->call(app(VitoSiteSetup::class));

    expect($share())->toContain('~appexample/certificate');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, '/etc/letsencrypt/renewal-hooks/deploy/share-certificate-app.example.sh')
        // The program starts at the first column, and the key is for the user of the site alone.
        && str_contains((string) $process->input, "\n#!/bin/bash\n") && str_contains((string) $process->input, 'install -m 600 -o appexample -g appexample "$KEY"')
        && str_contains((string) $process->input, '/privkey.pem#g'));

    Process::fake(fn () => Process::result("none\n"));
    expect($share())->toBeNull();
    Process::fake(fn () => Process::result("failed\n"));
    expect($share())->toStartWith('! ');

    // A certificate issued through DNS later reaches the copy as well.
    expect((string) file_get_contents(app_path('Services/VitoSiteSetup.php')))->toContain("'[ -x '.self::shareHook(\$site).' ] && '.self::shareHook(\$site)");
});

test('a pool that may only read the releases of a site may read them where they are now', function () {
    liveStatePlan();
    SetupItem::query()->create(['site_id' => $this->app_->id, 'server_id' => $this->forge->id, 'key' => 'zero_downtime', 'support' => SetupSupport::Automatic]);
    MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', $this->app_->id)->first()->fill(['meta' => ['release' => ['forge_release' => '101', 'shared' => ['.env']]]])->save();
    MigrationStep::query()->where('type', StepType::CreateSite)->where('site_id', $this->app_->id)->where('target_server_id', $this->standIn->id)->first()->fill(['meta' => ['remote_id' => 90, 'user' => 'appexample', 'path' => '/home/appexample/app.example']])->save();
    $configure = MigrationStep::query()->where('type', StepType::ConfigureSite)->where('site_id', $this->mail->id)->where('target_server_id', $this->standIn->id)->firstOrFail();

    $neighbours = (fn () => $this->neighbours($configure))->call(app(StepRunner::class));
    $paths = $neighbours[0]['paths'];

    expect(str_replace(array_keys($paths), array_values($paths), 'open_basedir = /home/forge/app.example/releases/:/home/forge/app.example/current/x:/home/forge/app.example/storage'))
        ->toBe('open_basedir = /home/appexample/app.example/.deploy/releases/:/home/appexample/app.example/.deploy/current/x:/home/appexample/app.example/.deploy/shared/storage');
});

test('a deploy script that fills the directory beside the releases itself finds it in the shared one', function () {
    $build = "mkdir -p \"\$FORGE_SITE_ROOT/videos/posters\"\nln -s \"\$FORGE_SITE_ROOT/videos\" \"\$RELEASE/public/videos\"";
    $script = ReleaseDeployment::script($build, ['.env', 'public/videos/'], '', ['public/videos' => 'videos']);

    expect($script)->toContain('export FORGE_SITE_ROOT="$BASE/shared"')->toContain('$BASE/shared/.env')
        // Linked by the script, not before it: it copies files of the repository there first.
        ->not->toContain('"$BASE/shared/videos" "$RELEASE/public/videos"')
        ->and(ReleaseDeployment::script('true', ['public/videos/'], '', ['public/videos' => 'videos']))->toContain('ln -sfn "$BASE/shared/videos" "$RELEASE/public/videos"')->not->toContain('FORGE_SITE_ROOT');
});

test('an application that runs commands of another one does so as the user of that one, through one program', function () {
    $other = [['domain' => 'app.example', 'served' => '/home/appexample/app.example/.deploy/current', 'directory' => '/home/forge/app.example', 'paths' => [], 'socket' => 's', 'user' => 'appexample']];
    $answer = "bridged\n";
    Process::fake(function () use (&$answer) {
        return Process::result($answer);
    });
    $bridge = fn () => app(VitoSiteSetup::class)->bridge($this->mail, $this->standIn, 'mailexample', '/home/mailexample/mail.example/.deploy/current', $other);

    expect($bridge()[0])->toContain('as the user appexample');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "mailexample ALL=(appexample) NOPASSWD: /usr/local/bin/vito-artisan-app.example'")
        && str_contains((string) $process->input, "\n#!/bin/bash\n") && str_contains((string) $process->input, 'visudo -cqf') && str_contains((string) $process->input, 'exec /usr/bin/php8.5 artisan "$@"'));
    $answer = "none\n";
    expect($bridge())->toBe([]);
    $answer = "failed\n";
    expect($bridge()[0])->toStartWith('! ');
});

test('a server renews a certificate through dns by itself: the name of the challenge is handed to it, and taken back when the rehearsal fails', function (bool $works) {
    $this->app_->update(['current_server_id' => $this->standIn->id]);
    Connection::query()->updateOrCreate(['provider' => 'bunny'], ['credentials' => ['accounts' => [['id' => 'b1', 'name' => 'Main', 'token' => 'bunny-secret']]]]);
    DnsRecord::query()->create(['provider' => 'bunny', 'account' => 'b1', 'zone_id' => '77', 'zone_domain' => 'app.example', 'record_id' => '1', 'type' => 'A', 'name' => '', 'fqdn' => 'app.example', 'value' => '203.0.113.9']);
    Dns::$nameserverLookup = fn () => ['kiki.bunny.net'];
    $records = [];
    Http::fake(function ($request) use (&$records) {
        if ($request->method() === 'PUT') {
            $records[] = ['Id' => 5, ...$request->data()];
        }

        return $request->method() === 'DELETE' ? Http::response(status: 204) : Http::response(str_contains($request->url(), 'dnszone/77') ? ['Records' => $records] : ['Items' => [['Id' => 77, 'Domain' => 'app.example', 'Records' => []]], 'HasMoreItems' => false]);
    });
    Process::fake(fn ($process) => ! $works && str_contains((string) $process->input, 'certbot reconfigure') ? Process::result(errorOutput: 'Some challenges have failed.', exitCode: 1) : Process::result('no'));

    $command = $this->artisan('migrator:certificate', ['domain' => 'app.example', '--auto' => true]);
    $works ? $command->assertSuccessful()->run() : $command->assertFailed()->run();

    Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['Type'] === 12 && $request['Name'] === '_acme-challenge' && $request['Value'] === 'app.example');
    $works ? Http::assertNotSent(fn ($request) => $request->method() === 'DELETE') : Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), 'dnszone/77/records/5'));
    // The port is only open during a renewal, and no key of the DNS provider gets to the server.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "--pre-hook 'ufw allow to 203.0.113.9 port 53") && str_contains((string) $process->input, "--post-hook 'ufw delete allow to 203.0.113.9 port 53"));
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'bunny-secret'));
    Dns::$nameserverLookup = null;
})->with([true, false]);

test('a certificate the server renews by itself is not issued by hand', function () {
    $this->app_->update(['current_server_id' => $this->standIn->id]);
    Process::fake(['*' => Process::result("yes\n")]);

    $this->artisan('migrator:certificate', ['domain' => 'app.example'])->assertFailed()->expectsOutputToContain('by itself');
});
