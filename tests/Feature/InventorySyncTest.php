<?php

use App\Enums\Panel;
use App\Enums\Provider;
use App\Http\Controllers\InventoryController;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\InventorySync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Connection::for(Provider::SpinupWp)->fill(['credentials' => ['token' => 's']])->save();
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'One', 'token' => 'h1'], ['id' => 'p2', 'name' => 'Two', 'token' => 'h2']]]])->save();
    Connection::for(Provider::Bunny)->fill(['credentials' => ['accounts' => [['id' => 'b1', 'name' => 'Main', 'token' => 'b']]]])->save();
});

test('syncing reads servers, sites and dns records and matches them by ip address', function () {
    Http::fake([
        'api.spinupwp.app/v1/servers*' => Http::response([
            'data' => [['id' => 7, 'name' => 'web-1', 'ip_address' => '203.0.113.5', 'ssh_port' => 22, 'ubuntu_version' => '20.04', 'disk_space' => ['total' => 100, 'used' => 40]]],
            'pagination' => ['next' => null],
        ]),
        'api.spinupwp.app/v1/sites*' => Http::response([
            'data' => [[
                'id' => 70, 'server_id' => 7, 'domain' => 'Example.com', 'site_user' => 'example', 'php_version' => '8.3',
                'is_wordpress' => true, 'https' => ['enabled' => true], 'additional_domains' => [['domain' => 'www.example.com']],
            ]],
            'pagination' => ['next' => null],
        ]),
        'api.hetzner.cloud/*' => fn ($request) => Http::response([
            'servers' => $request->hasHeader('Authorization', 'Bearer h2') ? [[
                'id' => 900, 'public_net' => ['ipv4' => ['ip' => '203.0.113.5'], 'ipv6' => ['ip' => '2001:db8:1::/64']],
                'server_type' => ['name' => 'cx32'], 'datacenter' => ['location' => ['name' => 'fsn1']],
            ]] : [],
            'meta' => ['pagination' => ['next_page' => null]],
        ]),
        'api.bunny.net/*' => Http::response([
            'Items' => [['Id' => 1, 'Domain' => 'example.com', 'Records' => [
                ['Id' => 11, 'Type' => 0, 'Name' => '', 'Value' => '203.0.113.5', 'Ttl' => 300],
                ['Id' => 12, 'Type' => 0, 'Name' => 'www', 'Value' => '203.0.113.5', 'Ttl' => 300],
                ['Id' => 13, 'Type' => 3, 'Name' => '', 'Value' => 'v=spf1 -all', 'Ttl' => 300],
            ]]],
            'HasMoreItems' => false,
        ]),
    ]);

    $this->post(route('inventory.sync'))->assertRedirect(route('inventory'));
    expect(Cache::get(InventoryController::RESULT))->ok->toBeTrue()->and(Cache::has(InventoryController::RUNNING))->toBeFalse();

    $server = Server::query()->sole();
    $site = Site::query()->sole();

    expect($server)
        ->name->toBe('web-1')
        ->panel->toBe(Panel::SpinupWp)
        ->spinupwp_id->toBe(7)
        ->hetzner_id->toBe(900)
        ->hetzner_project->toBe('p2')
        ->ipv6Address()->toBe('2001:db8:1::1')
        ->and($site)
        ->domain->toBe('example.com')
        ->current_server_id->toBe($server->id)
        ->hostnames()->toBe(['example.com', 'www.example.com'])
        ->and(DnsRecord::query()->pluck('fqdn')->all())->toBe(['example.com', 'www.example.com']);
});

test('forge servers and sites of every organization are read', function () {
    Connection::query()->delete();
    Connection::for(Provider::Forge)->fill(['credentials' => ['token' => 'f']])->save();

    Http::fake([
        'forge.laravel.com/api/orgs?*' => Http::response(['data' => [['id' => '1', 'attributes' => ['name' => 'Acme', 'slug' => 'acme']]], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers?*' => Http::response(['data' => [[
            'id' => 31, 'attributes' => ['name' => 'forge-1', 'ip_address' => '203.0.113.9', 'ssh_port' => 22, 'php_version' => 'php84', 'ubuntu_version' => '22.04', 'size' => 'cx32', 'region' => 'fsn1'],
        ], [
            // Forge keeps listing servers it has archived.
            'id' => 12, 'attributes' => ['name' => 'old-revoked', 'ip_address' => '203.0.113.50', 'revoked' => true],
        ], [
            'id' => 13, 'attributes' => ['name' => 'old-archived', 'ip_address' => '203.0.113.51', 'revoked' => false],
        ]], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/archives?*' => Http::response(['data' => [['id' => 13, 'attributes' => ['name' => 'old-archived']]], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/31/sites?*' => Http::response(['data' => [[
            'id' => '77', 'attributes' => [
                // As Forge answers since its API is organised by organisation: no aliases, the full path, "PHP 8.4".
                'name' => 'app.example', 'aliases' => null, 'user' => 'forge', 'https' => true, 'web_directory' => '/home/forge/app.example/current/public', 'php_version' => 'PHP 8.4',
                'database' => 'app_db', 'app_type' => 'Laravel', 'repository' => ['provider' => 'GitHub', 'url' => 'https://github.com/acme/app', 'branch' => 'main'],
                'deployment_script' => "\$CREATE_RELEASE()\ncd \$FORGE_RELEASE_DIRECTORY\n\$FORGE_COMPOSER install --no-dev\n\$FORGE_PHP artisan migrate --force\n\$ACTIVATE_RELEASE()\n\$RESTART_QUEUES()",
                'zero_downtime_deployments' => true, 'deployment_retention' => 4, 'quick_deploy' => true,
            ],
        ]], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/31/sites/77/domains?*' => Http::response(['data' => [
            ['id' => '1', 'attributes' => ['name' => 'app.example', 'type' => 'primary', 'www_redirect_type' => 'none', 'allow_wildcard_subdomains' => false]],
            ['id' => '2', 'attributes' => ['name' => 'www.app.example', 'type' => 'alias', 'www_redirect_type' => 'none', 'allow_wildcard_subdomains' => false]],
        ], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/31/sites/77/scheduled-jobs?*' => Http::response(['data' => [
            ['id' => '5', 'attributes' => ['command' => 'php /home/forge/app.example/artisan schedule:run', 'user' => 'forge', 'cron' => '* * * * *']],
        ], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/31/sites/77/redirect-rules?*' => Http::response(['data' => [], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/31/sites/77/security-rules?*' => Http::response(['message' => 'Forbidden'], 403),
        'forge.laravel.com/api/orgs/acme/servers/31/scheduled-jobs?*' => Http::response(['data' => [
            ['id' => '5', 'attributes' => ['command' => 'php /home/forge/app.example/artisan schedule:run', 'user' => 'forge', 'cron' => '* * * * *']],
            ['id' => '6', 'attributes' => ['command' => '/usr/local/bin/composer self-update', 'user' => 'root', 'cron' => '0 0 * * *']],
            ['id' => '7', 'attributes' => ['command' => '/root/cleanup.sh', 'user' => 'root', 'cron' => '0 3 * * *']],
            ['id' => '8', 'attributes' => ['command' => 'apt-get autoremove && apt-get autoclean', 'user' => 'root', 'cron' => '0 0 * * 0']],
            ['id' => '10', 'attributes' => ['command' => 'php8.4 /home/forge/app.example/artisan horizon:snapshot', 'user' => 'forge', 'cron' => '*/5 * * * *']],
        ], 'meta' => ['next_cursor' => null]]),
        'forge.laravel.com/api/orgs/acme/servers/31/background-processes?*' => Http::response(['data' => [
            ['id' => '9', 'attributes' => ['command' => 'php8.4 artisan horizon', 'user' => 'forge', 'directory' => '/home/forge/app.example/current', 'processes' => 2]],
            ['id' => '11', 'attributes' => ['command' => '/home/forge/.npm-packages/bin/laravel-echo-server start --dir=/home/forge/elsewhere.example', 'user' => 'forge', 'directory' => null]],
        ], 'meta' => ['next_cursor' => null]]),
    ]);

    // An archived server that an earlier sync still took for a live one, with a site and its recorded setup.
    $archived = Server::factory()->create(['name' => 'old-archived', 'ip_address' => '203.0.113.51', 'panel' => Panel::Forge, 'forge_id' => 13]);
    $orphan = Site::factory()->on($archived)->create(['domain' => 'gone.example']);
    SetupItem::query()->create(['server_id' => $archived->id, 'site_id' => $orphan->id, 'key' => 'git', 'support' => 'unsupported']);

    $this->post(route('inventory.sync'))->assertRedirect(route('inventory'));
    expect(Cache::get(InventoryController::RESULT))->ok->toBeTrue()->and(Cache::has(InventoryController::RUNNING))->toBeFalse();

    // Only the live server is left; archived ones are not read and no longer known.
    expect(Server::query()->sole())
        ->panel->toBe(Panel::Forge)->forge_id->toBe(31)->forge_organization->toBe('acme')
        ->and(Site::query()->sole())
        ->domain->toBe('app.example')->forge_id->toBe(77)->php_version->toBe('8.4')
        ->database_name->toBe('app_db')->is_wordpress->toBeFalse()->hostnames()->toBe(['app.example', 'www.app.example'])
        ->public_folder->toBe('/public');

    $setup = fn (bool $forSite) => SetupItem::query()->when($forSite, fn ($query) => $query->whereNotNull('site_id'), fn ($query) => $query->whereNull('site_id'))
        ->get()->mapWithKeys(fn (SetupItem $item) => [$item->key => $item->support->value])->all();

    expect($setup(forSite: true))->toBe([
        'domains' => 'automatic', 'php' => 'automatic', 'https' => 'automatic', 'database' => 'automatic',
        'cron' => 'automatic', 'git' => 'automatic', 'zero_downtime' => 'automatic', 'workers' => 'automatic', 'unreadable' => 'unsupported',
    ])->and($setup(forSite: false))->toBe(['background_processes' => 'unsupported', 'inspected' => 'automatic', 'server_cron' => 'unsupported'])
        // A process in the directory of the site belongs to the site; one that points elsewhere stays with the server.
        ->and(SetupItem::query()->firstWhere('key', 'workers')->data['processes'])->toBe([['command' => 'php8.4 artisan horizon', 'directory' => '/home/forge/app.example/current', 'processes' => 2]])
        ->and(SetupItem::query()->firstWhere('key', 'background_processes')->detail)->toContain('laravel-echo-server')->not->toContain('horizon')
        ->and(SetupItem::query()->firstWhere('key', 'git')->data)->toMatchArray(['repo' => 'https://github.com/acme/app', 'branch' => 'main', 'push_enabled' => true, 'forge' => true, 'laravel' => true])
        ->and(SetupItem::query()->firstWhere('key', 'cron')->data['jobs'])->toBe([
            ['command' => 'php {path}/artisan schedule:run', 'expression' => '* * * * *'],
            ['command' => 'php8.4 {path}/artisan horizon:snapshot', 'expression' => '*/5 * * * *'],
        ])
        ->and(SetupItem::query()->firstWhere('key', 'server_cron')->detail)->toBe('0 3 * * *  root: /root/cleanup.sh');
});

test('forge making us wait does not fail the sync', function () {
    Sleep::fake();
    Connection::query()->delete();
    Connection::for(Provider::Forge)->fill(['credentials' => ['token' => 'f']])->save();

    Http::fake(['forge.laravel.com/api/orgs?*' => Http::sequence()
        ->push(['message' => 'Too many attempts.'], 429, ['Retry-After' => '20'])
        ->push(['data' => [], 'meta' => ['next_cursor' => null]])]);

    $this->post(route('inventory.sync'));

    expect(Connection::for(Provider::Forge)->status)->toBe('ok');
    Sleep::assertSleptTimes(1);
});

test('the setup of a spinupwp site is recorded with what is and is not carried over', function () {
    Http::fake([
        'api.spinupwp.app/v1/servers*' => Http::response(['data' => [['id' => 7, 'name' => 'web-1', 'ip_address' => '203.0.113.5', 'database' => ['server' => 'mysql-8.0']]], 'pagination' => ['next' => null]]),
        'api.spinupwp.app/v1/sites*' => Http::response(['data' => [[
            'id' => 70, 'server_id' => 7, 'domain' => 'example.com', 'site_user' => 'example', 'php_version' => '8.3', 'is_wordpress' => true,
            'https' => ['enabled' => true], 'page_cache' => ['enabled' => true, 'duration' => 1, 'duration_unit' => 'd'],
            'cron' => ['enabled' => true, 'interval' => 5], 'basic_auth' => ['enabled' => false], 'git' => ['repo' => null],
            'backups' => ['files' => true, 'database' => true, 'retention_period' => 30, 'storage_provider' => ['bucket' => 'bkp']],
            'nginx' => ['uploads_directory_protected' => true, 'xmlrpc_protected' => false], 'disabled_at' => '2026-11-01T00:00:00Z',
        ]], 'pagination' => ['next' => null]]),
        'api.hetzner.cloud/*' => Http::response(['servers' => [], 'meta' => ['pagination' => ['next_page' => null]]]),
        'api.bunny.net/*' => Http::response(['Items' => [], 'HasMoreItems' => false]),
    ]);

    $this->post(route('inventory.sync'));

    // Backups cannot be created through Vito's API; they become a step of the plan instead of holding the site back.
    expect(SetupItem::query()->whereNotNull('site_id')->blocking()->pluck('key')->all())->toBe(['disabled'])
        ->and(SetupItem::query()->firstWhere('key', 'backups')->support->value)->toBe('automatic')
        ->and(SetupItem::query()->firstWhere('key', 'cron')->data['jobs'][0]['expression'])->toBe('*/5 * * * *')
        ->and(SetupItem::query()->firstWhere('key', 'database_server')->detail)->toBe('mysql-8.0 → mysql 8.4 on Vito');

    // What was taken on by hand stays that way when the inventory is synced again.
    $this->post(route('setup.acknowledge', 'disabled'));
    $this->post(route('inventory.sync'));

    expect(SetupItem::query()->blocking()->count())->toBe(0);

    $this->get(route('setup.index'))->assertOk()->assertSee('Nginx page cache')->assertSee('Taken on by hand')->assertSee('Scheduled backups')->assertSee('7 daily, 4 weekly and 12 monthly');
});

test('a provider that fails does not stop the others', function () {
    Http::fake([
        'api.spinupwp.app/*' => Http::response(['message' => 'Unauthenticated.'], 401),
        'api.hetzner.cloud/*' => Http::response(['servers' => [], 'meta' => ['pagination' => ['next_page' => null]]]),
        'api.bunny.net/*' => Http::response(['Items' => [], 'HasMoreItems' => false]),
    ]);

    $this->post(route('inventory.sync'));

    expect(Connection::for(Provider::SpinupWp)->status)->toBe('failed')
        ->and(Connection::for(Provider::Bunny)->status)->toBe('ok');
});

test('a staged copy of a site on another server does not move the site', function () {
    $home = Server::factory()->create(['spinupwp_id' => 1, 'ip_address' => '203.0.113.1']);
    Server::factory()->create(['spinupwp_id' => 2, 'ip_address' => '203.0.113.2']);
    $site = Site::factory()->on($home)->create(['domain' => 'example.com', 'spinupwp_id' => 10]);

    Http::fake([
        'api.spinupwp.app/v1/servers*' => Http::response(['data' => [
            ['id' => 1, 'name' => 'a', 'ip_address' => '203.0.113.1'],
            ['id' => 2, 'name' => 'b', 'ip_address' => '203.0.113.2'],
        ], 'pagination' => ['next' => null]]),
        'api.spinupwp.app/v1/sites*' => Http::response(['data' => [
            ['id' => 99, 'server_id' => 2, 'domain' => 'example.com'],
        ], 'pagination' => ['next' => null]]),
        '*' => Http::response(['servers' => [], 'Items' => [], 'meta' => ['pagination' => ['next_page' => null]]]),
    ]);

    $this->post(route('inventory.sync'));

    expect($site->refresh())->current_server_id->toBe($home->id)->spinupwp_id->toBe(10);
});

test('syncing is refused while demo data is loaded', function () {
    Http::fake();
    $this->post(route('demo.store'));

    $this->post(route('inventory.sync'))->assertSessionHas('error');

    Http::assertNothingSent();
});

test('a server at hetzner in a project that is not connected is told apart from one that is not at hetzner', function () {
    Http::fake(['api.hetzner.cloud/*' => Http::response(['servers' => [
        ['id' => 900, 'name' => 'known', 'public_net' => ['ipv4' => ['ip' => '203.0.113.10']]],
    ], 'meta' => ['pagination' => ['next_page' => null]]])]);

    $known = Server::factory()->create(['name' => 'known', 'ip_address' => '203.0.113.10']);
    $otherProject = Server::factory()->create(['name' => 'other-project', 'ip_address' => '203.0.113.11']);
    $elsewhere = Server::factory()->create(['name' => 'elsewhere', 'ip_address' => '203.0.113.12']);
    // Matched once, but the machine has left the connected projects since.
    $left = Server::factory()->create(['name' => 'left', 'ip_address' => '203.0.113.13', 'hetzner_id' => 555, 'hetzner_project' => 'p1']);

    $sync = new class extends InventorySync
    {
        protected function reverseName(string $ipAddress): string
        {
            return match ($ipAddress) {
                '203.0.113.11', '203.0.113.13' => 'static.11.113.0.203.clients.your-server.de',
                default => '12.113.0.203.bc.googleusercontent.com',
            };
        }
    };

    $message = $sync->syncHetzner();

    expect($known->refresh())->hetzner_id->toBe(900)->hosted_at_hetzner->toBeTrue()
        ->and($otherProject->refresh())->hetzner_id->toBeNull()->hosted_at_hetzner->toBeTrue()
        ->and($elsewhere->refresh())->hetzner_id->toBeNull()->hosted_at_hetzner->toBeFalse()
        ->and($left->refresh())->hetzner_id->toBeNull()->hosted_at_hetzner->toBeTrue()
        ->and($message)->toContain('2 are at Hetzner in a project that is not connected (other-project, left)')->toContain('1 are not at Hetzner (elsewhere)');

    $this->get(route('inventory'))->assertOk()->assertSee('Hetzner project not connected')->assertSee('Not at Hetzner');
});

test('the sync answers at once and the dashboard tells while it runs and what came of it', function () {
    Http::fake(['*' => Http::response(['data' => [], 'servers' => [], 'Items' => [], 'meta' => ['pagination' => ['next_page' => null]], 'pagination' => ['next' => null]])]);

    // While it runs: no second run is started, and the dashboard says so and looks again by itself.
    Cache::put(InventoryController::RUNNING, now()->subMinute()->toIso8601String(), now()->addMinutes(20));

    $this->post(route('inventory.sync'))->assertRedirect(route('inventory'));
    Http::assertNothingSent();

    $this->get(route('inventory'))->assertOk()->assertSee('Syncing…')->assertSee('http-equiv="refresh"', false)->assertSee('changes nothing anywhere');

    // Through: the result stays on the dashboard, whichever page asks for it and however often.
    Cache::forget(InventoryController::RUNNING);
    $this->post(route('inventory.sync'))->assertRedirect(route('inventory'));

    $this->get(route('inventory'))->assertOk()->assertSee('Last sync')->assertSee('SpinupWP:')->assertDontSee('http-equiv="refresh"', false);
});

test('opening the address of the sync leads to the dashboard instead of an error', function () {
    $this->get('/inventory/sync')->assertRedirect(route('inventory'));
});

test('a sync that breaks down is reported and does not keep the next one from starting', function () {
    $this->mock(InventorySync::class)->shouldReceive('sync')->andThrow(new RuntimeException('database is locked'));

    $this->post(route('inventory.sync'))->assertRedirect(route('inventory'));

    expect(Cache::get(InventoryController::RESULT))->ok->toBeFalse()->summary->toContain('The sync stopped')
        ->and(Cache::has(InventoryController::RUNNING))->toBeFalse();
});
