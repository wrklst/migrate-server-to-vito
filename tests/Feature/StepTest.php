<?php

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\Clients\VitoClient;
use App\Services\ConfigBackup;
use App\Services\Dns;
use App\Services\ForgeScripts;
use App\Services\PlanBuilder;
use App\Services\VitoServices;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Connection::for(Provider::SpinupWp)->fill(['credentials' => ['token' => 's']])->save();
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'One', 'token' => 'h1'], ['id' => 'p2', 'name' => 'Two', 'token' => 'h2']]]])->save();
    Connection::for(Provider::Bunny)->fill(['credentials' => ['accounts' => [['id' => 'b1', 'name' => 'Main', 'token' => 'b']]]])->save();
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();

    $this->a = Server::factory()->create(['name' => 'a', 'ip_address' => '203.0.113.1', 'spinupwp_id' => 1, 'hetzner_id' => 501, 'hetzner_project' => 'p2']);
    $this->b = Server::factory()->create(['name' => 'b', 'ip_address' => '203.0.113.2', 'spinupwp_id' => 2, 'hetzner_id' => 502, 'hetzner_project' => 'p1']);
    $this->site = Site::factory()->on($this->a)->create(['domain' => 'a.example', 'additional_domains' => ['www.a.example'], 'site_user' => 'asite', 'spinupwp_id' => 10]);
    Site::factory()->on($this->b)->create(['domain' => 'b.example']);

    Storage::fake('local');
    backUp($this->a);

    // Steps that prepare a server read the public SSH key of the machine the tool runs on. The tests bring their own.
    $this->realHome = $_SERVER['HOME'] ?? null;
    $_SERVER['HOME'] = sys_get_temp_dir().'/migrator-test-home';
    File::ensureDirectoryExists($_SERVER['HOME'].'/.ssh');
    File::put($_SERVER['HOME'].'/.ssh/id_ed25519.pub', 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITESTKEY migrator-tests');

    $this->plan = (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$this->a, $this->b]), vitoProject: ['id' => 3, 'name' => 'Clients']);
});

afterEach(function () {
    File::deleteDirectory($_SERVER['HOME']);
    $_SERVER['HOME'] = $this->realHome;
});

function step(StepType $type, ?Server $target = null): MigrationStep
{
    return MigrationStep::query()
        ->where('type', $type)
        ->when($target, fn ($query) => $query->where('target_server_id', $target->id))
        ->orderBy('position')
        ->firstOrFail();
}

function finish(StepType ...$types): void
{
    foreach ($types as $type) {
        step($type)->fill(['status' => StepStatus::Done])->save();
    }
}

/**
 * Put a configuration backup of the server where the tool expects it.
 */
function backUp(Server $server, array $files = ['etc/nginx/nginx.conf' => 'x', 'runtime/nginx.txt' => 'x', 'sites/a.example/wp-config.php' => 'x']): void
{
    $path = ConfigBackup::path($server);
    $source = dirname($path).'/source-'.$server->id;

    File::deleteDirectory($source);
    File::delete($path);

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/{$name}"));
        File::put("{$source}/{$name}", str_repeat($content, 2000));
    }

    Process::run(['tar', '-czf', $path, '-C', $source, '.'])->throw();
    File::deleteDirectory($source);
}

function bunnyZone(string $ip): array
{
    return ['Items' => [['Id' => 1, 'Domain' => 'a.example', 'Records' => [
        ['Id' => 11, 'Type' => 0, 'Name' => '', 'Value' => $ip, 'Ttl' => 300],
        ['Id' => 12, 'Type' => 0, 'Name' => 'www', 'Value' => $ip, 'Ttl' => 300],
        ['Id' => 13, 'Type' => 0, 'Name' => 'mail', 'Value' => $ip, 'Ttl' => 300],
    ]]], 'HasMoreItems' => false];
}

test('a site moved in spinupwp is verified on the target and its settings are compared', function () {
    $original = ['id' => 10, 'server_id' => 1, 'domain' => 'a.example', 'status' => 'deployed', 'php_version' => '8.3', 'page_cache' => ['enabled' => true, 'duration' => 4, 'duration_unit' => 'h'], 'backups' => ['next_run_time' => '2026-12-12']];

    Http::fake([
        'api.spinupwp.app/v1/sites*' => Http::sequence()
            ->push(['data' => [$original], 'pagination' => ['next' => null]])
            ->push(['data' => [$original, [...$original, 'id' => 77, 'server_id' => 2, 'status' => 'deploying']], 'pagination' => ['next' => null]])
            ->push(['data' => [$original, [...$original, 'id' => 77, 'server_id' => 2, 'backups' => []]], 'pagination' => ['next' => null]]),
        'a.example/*' => Http::response('ok'),
    ]);

    finish(StepType::MoveInPanel);
    $step = step(StepType::VerifyMove);

    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Start "Move Site"');

    $this->post(route('steps.run', $step));
    expect($step->refresh()->status)->toBe(StepStatus::Waiting);

    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Done)->metaValue('remote_id')->toBe(77)
        ->output->toContain('Deployed on b as site #77')->toContain('! backup schedule differs: was active, is not scheduled')->not->toContain('PHP version differs');
});

test('a site with setup that is not carried over is not moved to vito until that was taken on', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9, 'path' => '/home/asite/a.example'])]);
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $item = SetupItem::query()->create(['server_id' => $this->a->id, 'site_id' => $this->site->id, 'key' => 'git', 'support' => 'unsupported']);
    $step = step(StepType::CreateSite);

    $this->post(route('steps.run', $step));
    $this->post(route('steps.complete', $step));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Stopped: a.example')->toContain('Git deployment');
    Http::assertNothingSent();

    $this->post(route('setup.acknowledge', 'git'), ['item' => $item->id]);
    $this->post(route('steps.run', $step));

    expect($step->refresh()->status)->toBe(StepStatus::Done);
});

test('a server with setup that is not carried over is not wiped', function () {
    Http::fake();
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);
    SetupItem::query()->create(['server_id' => $this->a->id, 'key' => 'background_processes', 'support' => 'unsupported']);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Background processes');
    Http::assertNothingSent();
});

test('cron jobs of a site start in vito only after dns was switched', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9, 'path' => '/home/asite/a.example'])]);
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $this->site->update(['current_server_id' => $this->b->id, 'is_wordpress' => false]);
    SetupItem::query()->create(['server_id' => $this->b->id, 'site_id' => $this->site->id, 'key' => 'cron', 'support' => 'automatic', 'data' => ['jobs' => [
        ['command' => 'php {path}/artisan schedule:run', 'expression' => '* * * * *'],
    ]]]);
    $steps = MigrationStep::query()->where('site_id', $this->site->id)->where('target_server_id', $this->a->id)->orderBy('position')->get()->keyBy(fn ($step) => $step->type->value);

    $this->post(route('steps.run', $steps['create_site']));
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/cron-jobs'));

    $steps->reject(fn ($step, $type) => in_array($type, ['create_site', 'enable_ssl']))->each(fn ($step) => $step->fill(['status' => StepStatus::Done])->save());
    $this->post(route('steps.run', $steps['enable_ssl']));

    expect($steps['enable_ssl']->refresh())->status->toBe(StepStatus::Done)->output->toContain('1 scheduled command created');
    Http::assertSent(fn ($request) => $request->url() === 'https://vito.test/api/projects/3/servers/40/cron-jobs'
        && $request['command'] === 'php /home/asite/a.example/artisan schedule:run' && $request['user'] === 'asite' && $request['custom'] === '* * * * *');
});

test('a wordpress site from spinupwp gets its page cache, rules, php settings and certificate on vito', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9])]);
    Process::fake(function ($process) {
        $input = (string) $process->input;

        return match (true) {
            str_contains($input, '---CRONTAB---') => Process::result(json_encode(['ini' => ['memory_limit' => '512M', 'post_max_size' => '64M'], 'pm' => 'static', 'children' => 20, 'modules' => ['imagick']])."\n---CRONTAB---\n*/5 * * * * cd /sites/a.example/files/ && wp cron event run"),
            str_contains($input, 'fullchain.pem ] && echo yes') => Process::result('yes'),
            default => Process::result(''),
        };
    });
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $this->site->update(['current_server_id' => $this->b->id]);
    SetupItem::query()->create(['server_id' => $this->b->id, 'site_id' => $this->site->id, 'key' => 'page_cache', 'support' => 'automatic', 'data' => ['duration' => 4, 'duration_unit' => 'h', 'path_exclusions' => '/cart/|/checkout/', 'cookie_exclusions' => 'wordpress_logged_in', 'ignored_query_params' => 'fbclid|utm_[a-z]+']]);
    SetupItem::query()->create(['server_id' => $this->b->id, 'site_id' => $this->site->id, 'key' => 'nginx_rules', 'support' => 'automatic', 'data' => ['xmlrpc_protected' => true]]);
    $steps = MigrationStep::query()->where('site_id', $this->site->id)->where('target_server_id', $this->a->id)->orderBy('position')->get()->keyBy(fn ($step) => $step->type->value);
    $steps['create_site']->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'path' => '/home/asite/a.example']])->save();
    $steps['copy_data']->fill(['status' => StepStatus::Done])->save();

    $this->post(route('steps.run', $steps['configure_site']));

    expect($steps['configure_site']->refresh())->status->toBe(StepStatus::Done)->output->toContain('Page cache: 4h')->toContain('XML-RPC blocked')->toContain('pm=static with up to 20 processes');

    // Paths the database still holds of the old server are rewritten to the new directory.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "search-replace '/sites/a.example/files' '/home/asite/a.example' --all-tables-with-prefix")
        && str_contains((string) $process->input, 'transient delete dirsize_cache'));

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sites/9/vhost-generation') && $request['vhost_generation_enabled'] === false);
    $ran = fn (string ...$needles) => Process::assertRan(fn ($process) => collect($needles)->every(fn ($needle) => str_contains((string) $process->input, $needle)));
    $ran('"~*(/cart/|/checkout/)" 1;', '(?:fbclid|utm_[a-z]+)', 'php_value[memory_limit] = 512M', 'pm.max_children = 20', 'php8.5-imagick');
    $ran('*/5 * * * * cd /home/asite/a.example/ && wp cron event run');
    $ran('location = /xmlrpc.php { deny all; }', 'fastcgi_cache_key "$scheme$request_method$host$asite_cache_uri";', 'client_max_body_size 64m;');
});

test('a rebuilt server gets the vito key, its timezone and its name without anything done by hand', function () {
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v', 'public_key' => 'ssh-rsa VITOKEY vito']])->save();
    Process::fake(['*' => Process::result('web-1')]);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer);
    SetupItem::query()->create(['server_id' => $this->a->id, 'key' => 'timezone', 'support' => 'automatic', 'data' => ['timezone' => 'Europe/Berlin']]);

    $this->post(route('steps.run', $step = step(StepType::AuthorizeKey, $this->a)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('timezone Europe/Berlin');

    Process::assertRan(fn ($process) => is_array($process->command) && str_contains(end($process->command), 'ssh-rsa VITOKEY vito')
        && str_contains(end($process->command), 'timedatectl set-timezone Europe/Berlin') && str_contains(end($process->command), 'hostnamectl set-hostname a'));
});

test('a rebuilt server that locks us out is opened through the hetzner rescue system', function () {
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v', 'public_key' => 'ssh-rsa VITOKEY vito']])->save();
    Http::fake(['api.hetzner.cloud/v1/ssh_keys*' => Http::response(['ssh_keys' => [], 'ssh_key' => ['id' => 5]]), 'api.hetzner.cloud/*' => Http::response(['action' => ['id' => 1]])]);
    Process::fake(['*' => Process::result(errorOutput: 'Permission denied', exitCode: 255)]);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer);

    $this->post(route('steps.run', $step = step(StepType::AuthorizeKey, $this->a)));

    expect($step->refresh())->status->toBe(StepStatus::Waiting)->metaValue('rescue')->toBe('booting');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/servers/501/actions/enable_rescue') && $request['ssh_keys'] === [5]);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/servers/501/actions/reset'));
});

test('steps of a block have to be finished in order', function () {
    Http::fake();

    $this->post(route('steps.run', $step = step(StepType::SwitchDns)));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Move the site');
    Http::assertNothingSent();
});

test('switching dns repoints only the records of the site and moves the site', function () {
    Http::fake([
        'api.bunny.net/dnszone?*' => Http::response(bunnyZone('203.0.113.1')),
        'api.bunny.net/dnszone/*' => Http::response(null, 204),
    ]);

    finish(StepType::MoveInPanel);
    step(StepType::VerifyMove)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 77]])->save();

    $this->post(route('steps.run', $step = step(StepType::SwitchDns)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('A www.a.example: 203.0.113.1 → 203.0.113.2')
        ->and($this->site->refresh())->current_server_id->toBe($this->b->id)->spinupwp_id->toBe(77);

    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/dnszone/1/records/12') && $request['Value'] === '203.0.113.2');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/records/13'));
});

test('switching dns also repoints records hosted at cloudflare', function () {
    Connection::for(Provider::Bunny)->delete();
    Connection::for(Provider::Cloudflare)->fill(['credentials' => ['accounts' => [['id' => 'c1', 'name' => 'One', 'token' => 'c1'], ['id' => 'c2', 'name' => 'Two', 'token' => 'c2']]]])->save();

    Http::fake([
        'api.cloudflare.com/client/v4/zones?*' => fn ($request) => Http::response([
            'result' => $request->hasHeader('Authorization', 'Bearer c2') ? [['id' => 'z1', 'name' => 'a.example']] : [],
            'result_info' => ['total_pages' => 1],
        ]),
        'api.cloudflare.com/client/v4/zones/z1/dns_records?*' => Http::response(['result' => [
            ['id' => 'r1', 'type' => 'A', 'name' => 'a.example', 'content' => '203.0.113.1', 'ttl' => 1],
            ['id' => 'r2', 'type' => 'MX', 'name' => 'a.example', 'content' => 'mail.a.example', 'ttl' => 1],
        ], 'result_info' => ['total_pages' => 1]]),
        'api.cloudflare.com/client/v4/zones/z1/dns_records/*' => Http::response(['success' => true]),
    ]);

    finish(StepType::MoveInPanel);
    step(StepType::VerifyMove)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 77]])->save();

    $this->post(route('steps.run', $step = step(StepType::SwitchDns)));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('A a.example: 203.0.113.1 → 203.0.113.2')
        ->output->toContain('! www.a.example has no A, AAAA or CNAME record');

    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/zones/z1/dns_records/r1') && $request['content'] === '203.0.113.2'
        && $request->hasHeader('Authorization', 'Bearer c2'));
});

test('a destructive step needs the server name typed in', function () {
    Http::fake();
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'b'])
        ->assertSessionHasErrors("confirmation_{$step->id}");

    Http::assertNothingSent();
    expect($step->refresh()->status)->toBe(StepStatus::Pending);
});

test('a server that still serves a site is never rebuilt', function () {
    Http::fake();
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('a still serves: a.example');
    Http::assertNothingSent();
});

test('a server that dns records still point at is never rebuilt', function () {
    Http::fake();
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);
    DnsRecord::query()->create(['provider' => 'bunny', 'account' => 'b1', 'zone_id' => 1, 'zone_domain' => 'a.example', 'record_id' => 13, 'type' => 'A', 'name' => 'mail', 'fqdn' => 'mail.a.example', 'value' => '203.0.113.1']);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('A mail.a.example');
    Http::assertNothingSent();
});

test('the configuration backup is only ticked off once the archive is on this machine', function () {
    unlink(ConfigBackup::path($this->a));
    $step = step(StepType::BackupConfig, $this->a);

    $this->get(route('plan.show'))->assertSee('nginx -T', false)->assertSee('SHOW GLOBAL VARIABLES', false)->assertSee('a.example:/sites/a.example/files', false);

    $this->post(route('steps.complete', $step));
    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('is not on this machine yet');

    backUp($this->a, ['notes.txt' => 'x']);
    $this->post(route('steps.complete', $step));
    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('holds no configuration files');

    backUp($this->a);
    $this->post(route('steps.complete', $step));
    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('1 configuration files, 1 reports of settings in effect, 1 sites');
});

test('a server is never rebuilt without its configuration backup', function () {
    Http::fake();
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);
    unlink(ConfigBackup::path($this->a));

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('configuration backup of a is not on this machine');
    Http::assertNothingSent();
});

test('records in a zone that moved to another dns provider do not hold a server back', function () {
    Sleep::fake();
    Http::fake(['api.hetzner.cloud/*' => Http::response(['action' => ['id' => 1]])]);
    Dns::$nameserverLookup = fn (string $zone) => ['kiki.bunny.net', 'coco.bunny.net'];
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);
    DnsRecord::query()->create(['provider' => 'cloudflare', 'account' => 'c1', 'zone_id' => 'z', 'zone_domain' => 'a.example', 'record_id' => 'r', 'type' => 'A', 'name' => '', 'fqdn' => 'a.example', 'value' => '203.0.113.1']);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);
    expect($step->refresh()->status)->toBe(StepStatus::Done);
});

test('an emptied server is rebuilt with the configured image', function () {
    Sleep::fake();
    Http::fake(['api.hetzner.cloud/*' => Http::response(['action' => ['id' => 1], 'root_password' => 'pw'])]);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);

    expect($step->refresh())->status->toBe(StepStatus::Done)->metaValue('root_password')->toBe('pw')
        ->and($this->a->refresh())->panel->toBe(Panel::Wiped)->ubuntu_version->toBe('24.04');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/servers/501/actions/change_protection') && $request['rebuild'] === true && $request['delete'] === true);
    Http::assertSent(fn ($request) => $request->url() === 'https://api.hetzner.cloud/v1/servers/501/actions/rebuild'
        && $request->hasHeader('Authorization', 'Bearer h2') && $request['image'] === 'ubuntu-24.04');
});

test('a forge server is archived, never deleted', function () {
    Connection::for(Provider::Forge)->fill(['credentials' => ['token' => 'f']])->save();
    Http::fake(['forge.laravel.com/*' => Http::response(null, 202)]);

    $forge = Server::factory()->create(['name' => 'f', 'panel' => Panel::Forge, 'spinupwp_id' => null, 'forge_id' => 31, 'forge_organization' => 'acme']);
    backUp($forge);
    $vito = Server::factory()->onVito()->create();
    (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$forge]), $vito);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot);

    $this->post(route('steps.run', $step = step(StepType::RemoveFromPanel, $forge)), ['confirmation' => 'f']);

    expect($step->refresh()->status)->toBe(StepStatus::Done)
        ->and($forge->refresh())->panel->toBe(Panel::Wiped)->forge_id->toBeNull();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://forge.laravel.com/api/orgs/acme/servers/archives' && $request['server_id'] === 31);
});

test('the copy commands for a forge site dump its database and update its env file', function () {
    $forge = Server::factory()->create(['name' => 'f', 'ip_address' => '203.0.113.9', 'panel' => Panel::Forge, 'forge_id' => 31]);
    $vito = Server::factory()->onVito()->create(['ip_address' => '203.0.113.20']);
    Site::factory()->on($forge)->create(['domain' => 'app.example', 'site_user' => 'forge', 'database_name' => 'app_db', 'is_wordpress' => false]);
    (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$forge]), $vito);
    step(StepType::CreateSite)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 5, 'path' => '/home/forge/app.example']])->save();

    $this->get(route('plan.show'))
        ->assertSee('app_db > ~/migrate-db.sql')
        ->assertSee("ssh forge@203.0.113.9 -A <<'REMOTE'")
        ->assertSee('/home/forge/app.example/ vito@203.0.113.20:migrate-app.example/files/', false)
        ->assertSee("ssh vito@203.0.113.20 -t 'sudo bash migrate-app.example.sh'")
        ->assertDontSee('root@', false)
        ->assertSee('s/^DB_DATABASE=.*/DB_DATABASE=appexample/', false);
});

test('a rebuilt server is added to vito with the services it ran before', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 40, 'status' => 'installing'])]);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer, StepType::AuthorizeKey);
    $this->a->update(['panel' => Panel::Wiped, 'ubuntu_version' => '24.04', 'database_server' => 'mysql-8.0', 'has_redis' => true]);

    $this->get(route('plan.show'))->assertSee('database:mysql:8.4')->assertSee('memory_database:redis:latest')->assertSee('php:php:8.5')->assertSee('fail2ban:fail2ban:latest');

    $this->post(route('steps.run', $step = step(StepType::AddToVito, $this->a)));

    expect($step->refresh()->status)->toBe(StepStatus::Done)
        ->and($this->a->refresh())->panel->toBe(Panel::Vito)->vito_id->toBe(40)->vito_project_id->toBe(3);

    Http::assertSent(fn ($request) => $request->url() === 'https://vito.test/api/projects/3/servers'
        && $request['provider'] === 'custom' && $request['os'] === 'ubuntu_24' && $request['ip'] === '203.0.113.1'
        && collect($request['services'])->contains(['type' => 'php', 'name' => 'php', 'version' => '8.5'])
        && collect($request['services'])->contains(['type' => 'database', 'name' => 'mysql', 'version' => '8.4'])
        && collect($request['services'])->contains(['type' => 'webserver', 'name' => 'nginx', 'version' => 'latest']));
});

test('the services for a server can be changed before it is added to vito', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 40, 'status' => 'installing'])]);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer, StepType::AuthorizeKey);
    $this->a->update(['panel' => Panel::Wiped, 'ubuntu_version' => '24.04', 'database_server' => 'mysql-8.0']);

    $this->post(route('steps.run', step(StepType::AddToVito, $this->a)), ['services' => "webserver:nginx:latest\ndatabase:mariadb:11.4\nphp:php:8.4"]);

    Http::assertSent(fn ($request) => $request['services'] === [
        ['type' => 'webserver', 'name' => 'nginx', 'version' => 'latest'],
        ['type' => 'database', 'name' => 'mariadb', 'version' => '11.4'],
        ['type' => 'php', 'name' => 'php', 'version' => '8.4'],
    ]);
});

test('services are derived from the database the server ran', function (?string $reported, bool $redis, array $expected) {
    $server = Server::factory()->create(['database_server' => $reported, 'has_redis' => $redis]);

    $services = collect(VitoServices::for($server))->map(fn (array $service) => "{$service['name']}:{$service['version']}")->all();

    expect(array_values(array_intersect($services, [...$expected, 'redis:latest'])))->toBe($redis ? [...$expected, 'redis:latest'] : $expected)
        ->and(collect($services)->filter(fn (string $service) => preg_match('/^(mysql|mariadb|postgresql):/', $service))->count())->toBe(count($expected));
})->with([
    'spinupwp mysql 8.0' => ['mysql-8.0', true, ['mysql:8.4']],
    'forge mysql8' => ['mysql8', false, ['mysql:8.4']],
    'forge mysql80' => ['mysql80', false, ['mysql:8.4']],
    'forge mariadb 11.4' => ['mariadb114', false, ['mariadb:11.4']],
    'mariadb 10.6' => ['mariadb-10.6', true, ['mariadb:10.11']],
    'forge postgres16' => ['postgres16', false, ['postgresql:16']],
    'no database' => [null, false, []],
]);

test('waiting for vito keeps the step open until the server is ready', function () {
    Http::fakeSequence('vito.test/*')
        ->push(['status' => 'installing', 'progress' => 40, 'progress_step' => 'installing php'])
        ->push(['status' => 'ready'])
        ->push(['id' => 1]);
    Process::fake(['*' => Process::result('password=no root=no fail2ban=active ufw=active')]);

    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer, StepType::AuthorizeKey, StepType::AddToVito);
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $step = step(StepType::WaitVitoReady, $this->a);

    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Waiting)->output->toContain('40%');

    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('root login is off');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/servers/40/ssh-keys') && $request['user'] === 'vito');

    // The key is created in Vito once and its ID kept; the next server gets that key, and a server that has it is left alone.
    expect(Connection::for(Provider::Vito)->credentials['migrator_key_id'] ?? null)->toBe(1);
    Process::assertRan(fn ($process) => is_array($process->command) && in_array('vito@203.0.113.1', $process->command) && str_contains(end($process->command), '00-vito-root-login.conf'));
});

test('a failed api call marks the step as failed with the reason', function () {
    Http::fake(['api.spinupwp.app/*' => Http::response(['message' => 'Server Error'], 500)]);
    finish(StepType::MoveInPanel);

    $this->post(route('steps.run', $step = step(StepType::VerifyMove)));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('answered 500');
});

test('manual steps are ticked off and show what to do', function () {
    $this->get(route('plan.show'))
        ->assertOk()
        ->assertSee('a → a.example → Move Site → b')
        ->assertSee("ssh spinupwp@203.0.113.1 -t 'sudo bash config-backup.sh'");

    $this->post(route('steps.complete', $step = step(StepType::MoveInPanel)));

    expect($step->refresh()->status)->toBe(StepStatus::Done);
});

test('nothing is sent to an api while demo data is loaded', function () {
    Http::fake();
    $this->a->update(['is_demo' => true]);

    $this->post(route('steps.run', $step = step(StepType::CreateSite)));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Demo data');
    Http::assertNothingSent();
});

test('a forge deploy script that builds release directories becomes one that updates the site in place', function () {
    $site = Site::factory()->make(['domain' => 'app.example']);

    $translated = ForgeScripts::deployment($site, "\$CREATE_RELEASE()\ncd \$FORGE_RELEASE_DIRECTORY\n\$FORGE_COMPOSER install --no-dev\nnpm ci || npm install\n\$FORGE_PHP artisan migrate --force\n\$ACTIVATE_RELEASE()\n\$RESTART_QUEUES()");

    expect($translated['script'])->toBe("cd \$SITE_PATH\ngit pull origin \$BRANCH\ncomposer install --no-dev\nnpm ci || npm install\nphp8.5 artisan migrate --force\nphp8.5 artisan queue:restart || true\nphp8.5 artisan horizon:terminate || true")
        ->and($translated['notes'])->toHaveCount(1)->and($translated['notes'][0])->toContain('modern deployment');

    $classic = ForgeScripts::deployment($site, "cd /home/forge/app.example\ngit pull origin master\ncomposer install --no-interaction\nphp7.4 /home/forge/app.example/artisan migrate --force\necho \"\" | sudo -S service php7.4-fpm reload");

    expect($classic['script'])->toBe("cd \$SITE_PATH\ngit pull origin \$BRANCH\ncomposer install --no-interaction\nphp8.5 \$SITE_PATH/artisan migrate --force\n# Not carried over, the site user has no sudo: echo \"\" | sudo -S service php8.5-fpm reload")
        ->and($classic['notes'][0])->toContain('needs sudo');

    expect(ForgeScripts::worker($site, 'php8.4 artisan horizon', '/home/forge/app.example/current', '/home/app/app.example'))->toBe('php8.5 /home/app/app.example/artisan horizon')
        ->and(ForgeScripts::worker($site, 'php /home/forge/app.example/artisan queue:listen --queue="default"', '/home/forge/app.example', '/home/app/app.example'))->toBe('php /home/app/app.example/artisan queue:listen --queue="default"');
});

test('a forge site from a repository is created in vito from that repository and gets its workers at the end', function () {
    Http::fake([
        'vito.test/api/projects/3/source-controls*' => Http::response(['data' => [['id' => 4, 'name' => 'acme']]]),
        'vito.test/*' => Http::response(['id' => 9, 'path' => '/home/forgeapp/forge.example']),
    ]);
    $forge = Server::factory()->create(['name' => 'f', 'ip_address' => '203.0.113.7', 'panel' => Panel::Forge, 'forge_id' => 31, 'forge_organization' => 'acme']);
    $site = Site::factory()->on($forge)->create(['domain' => 'forge.example', 'site_user' => 'forge', 'forge_id' => 77, 'is_wordpress' => false, 'public_folder' => '/public', 'https_enabled' => true]);
    SetupItem::query()->create(['server_id' => $forge->id, 'site_id' => $site->id, 'key' => 'git', 'support' => 'automatic', 'data' => ['repo' => 'https://github.com/acme/app', 'branch' => 'main', 'push_enabled' => true, 'forge' => true, 'laravel' => true, 'deploy_script' => "\$CREATE_RELEASE()\ncd \$FORGE_RELEASE_DIRECTORY\n\$FORGE_COMPOSER install\n\$ACTIVATE_RELEASE()"]]);
    SetupItem::query()->create(['server_id' => $forge->id, 'site_id' => $site->id, 'key' => 'workers', 'support' => 'automatic', 'data' => ['processes' => [['command' => 'php8.4 artisan horizon', 'directory' => '/home/forge/forge.example/current', 'processes' => 2]]]]);
    $vito = Server::factory()->onVito()->create(['name' => 'v', 'vito_id' => 40, 'vito_project_id' => 3]);

    (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$forge]), $vito, ['id' => 3, 'name' => 'Clients']);
    $steps = MigrationStep::query()->where('site_id', $site->id)->where('target_server_id', $vito->id)->orderBy('position')->get()->keyBy(fn ($step) => $step->type->value);

    $this->post(route('steps.run', $steps['create_site']));

    expect($steps['create_site']->refresh())->status->toBe(StepStatus::Done)->output->toContain('connected to acme/app (main)')->toContain('deploy script of Forge')->toContain('! Forge built a new release directory');

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sites') && $request['type'] === 'laravel' && $request['repository'] === 'acme/app' && $request['web_directory'] === 'public');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/deployment-script') && $request['script'] === "cd \$SITE_PATH\ngit pull origin \$BRANCH\ncomposer install");

    foreach (['copy_data', 'verify_site', 'switch_dns'] as $type) {
        $steps[$type]->fill(['status' => StepStatus::Done])->save();
    }

    $this->post(route('steps.run', $steps['enable_ssl']));

    expect($steps['enable_ssl']->refresh())->status->toBe(StepStatus::Done)->output->toContain('1 background process created as workers');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/workers/9') && $request['command'] === 'php8.5 /home/forgeapp/forge.example/artisan horizon' && $request['numprocs'] === 2 && $request['auto_restart'] === true);
});

test('the php version of vito servers can be set with the vito connection', function () {
    expect(VitoServices::phpVersion())->toBe('8.5');

    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v', 'php_version' => '8.6']])->save();

    expect(VitoServices::phpVersion())->toBe('8.6')
        ->and(collect(VitoServices::for($this->a))->firstWhere('type', 'php')['version'])->toBe('8.6')
        ->and(ForgeScripts::worker(Site::factory()->make(['domain' => 'x.example']), 'php8.4 artisan horizon', '/home/forge/x.example', '/home/x/x.example'))->toBe('php8.6 /home/x/x.example/artisan horizon');

    // Anything that is not a version falls back instead of ending up in a shell command.
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v', 'php_version' => '8.6; rm -rf /']])->save();

    expect(VitoServices::phpVersion())->toBe('8.5');
});

test('a server that is ready in vito is checked for its protection at hetzner, and gets it back when it is off', function (array $before, string $says, bool $switched) {
    Sleep::fake();
    $protection = $before;
    Http::fake([
        'vito.test/*' => Http::sequence()->push(['status' => 'ready'])->push(['id' => 1]),
        'api.hetzner.cloud/v1/servers/501/actions/change_protection' => function () use (&$protection) {
            $protection = ['delete' => true, 'rebuild' => true];

            return Http::response(['action' => ['id' => 1]]);
        },
        'api.hetzner.cloud/v1/servers/501' => function () use (&$protection) {
            return Http::response(['server' => ['id' => 501, 'protection' => $protection]]);
        },
    ]);
    Process::fake(['*' => Process::result('password=no root=no fail2ban=active ufw=active')]);

    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel, StepType::RebuildServer, StepType::AuthorizeKey, StepType::AddToVito);
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);

    $this->post(route('steps.run', $step = step(StepType::WaitVitoReady, $this->a)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain($says);

    $sent = fn ($request) => str_ends_with($request->url(), '/servers/501/actions/change_protection') && $request['rebuild'] === true && $request['delete'] === true;
    $switched ? Http::assertSent($sent) : Http::assertNotSent($sent);
})->with([
    'on' => [['delete' => true, 'rebuild' => true], 'protection against deletion and rebuild is on', false],
    'off' => [['delete' => false, 'rebuild' => false], 'was off and is switched on again', true],
    'half' => [['delete' => true, 'rebuild' => false], 'was off and is switched on again', true],
]);

test('a server whose rebuild hetzner refuses does not stay without protection', function () {
    Sleep::fake();
    Http::fake([
        'api.hetzner.cloud/v1/servers/501/actions/rebuild' => Http::response(['error' => ['code' => 'locked', 'message' => 'server is locked']], 423),
        'api.hetzner.cloud/v1/servers/501' => Http::response(['server' => ['id' => 501, 'protection' => ['delete' => true, 'rebuild' => true]]]),
        'api.hetzner.cloud/*' => Http::response(['action' => ['id' => 1]]),
    ]);
    finish(StepType::BackupConfig, StepType::VerifyEmpty, StepType::Snapshot, StepType::RemoveFromPanel);
    $this->site->update(['current_server_id' => $this->b->id]);

    $this->post(route('steps.run', $step = step(StepType::RebuildServer, $this->a)), ['confirmation' => 'a']);

    expect($step->refresh())->status->toBe(StepStatus::Failed);

    $calls = Http::recorded(fn ($request) => str_ends_with($request->url(), '/servers/501/actions/change_protection'))->map(fn ($pair) => $pair[0]['rebuild'])->values()->all();

    expect($calls)->toBe([false, true]);
});

test('the key of this machine is kept in vito once and reused for every server', function () {
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $client = VitoClient::make();

    // Nothing known yet: the key is created and its ID kept with the connection.
    Http::fake(['vito.test/*/servers/40/ssh-keys' => Http::response(['id' => 7])]);
    expect($client->deployKey($this->a, 'vito-migrator x', 'ssh-ed25519 AAAA x', 'vito'))->toBe('created')
        ->and(Connection::for(Provider::Vito)->credentials['migrator_key_id'])->toBe(7);
});

test('a server gets the key vito already has instead of another copy, and a server that has it is left alone', function () {
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $connection = Connection::for(Provider::Vito);
    $connection->fill(['credentials' => [...$connection->credentials, 'migrator_key_id' => 7]])->save();
    $client = VitoClient::make();

    Http::fake(['vito.test/*/servers/40/ssh-keys' => fn ($request) => $request->method() === 'GET' ? Http::response(['data' => [['id' => 2, 'name' => 'somebody']]]) : Http::response(['id' => 7])]);
    expect($client->deployKey($this->a, 'vito-migrator x', 'ssh-ed25519 AAAA x', 'vito'))->toBe('reused');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['key_id'] === 7 && ! isset($request['public_key']));
});

test('a server that has the key of this machine is not given it again', function () {
    $this->a->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    $connection = Connection::for(Provider::Vito);
    $connection->fill(['credentials' => [...$connection->credentials, 'migrator_key_id' => 7]])->save();

    Http::fake(['vito.test/*/servers/40/ssh-keys' => Http::response(['data' => [['id' => 7, 'name' => 'vito-migrator x']]])]);
    expect(VitoClient::make()->deployKey($this->a, 'vito-migrator x', 'ssh-ed25519 AAAA x', 'vito'))->toBe('present');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});
