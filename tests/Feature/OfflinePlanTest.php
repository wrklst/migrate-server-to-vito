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
use App\Services\ConfigBackup;
use App\Services\ForgeScripts;
use App\Services\PlanBuilder;
use App\Services\ReleaseDeployment;
use App\Services\SetupAudit;
use App\Services\SiteBackup;
use App\Services\TransferScript;
use App\Services\VitoBackups;
use App\Services\VolumeTransfer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    Connection::for(Provider::SpinupWp)->fill(['credentials' => ['token' => 's']])->save();
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'One', 'token' => 'h1']]]])->save();
    Connection::for(Provider::Bunny)->fill(['credentials' => ['accounts' => [['id' => 'b1', 'name' => 'Main', 'token' => 'b']]]])->save();
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();

    Storage::fake('local');

    // The key of the machine the tool runs on, which SpinupWP knows as a key of the team.
    $this->realHome = $_SERVER['HOME'] ?? null;
    $_SERVER['HOME'] = sys_get_temp_dir().'/migrator-offline-test-home';
    File::ensureDirectoryExists($_SERVER['HOME'].'/.ssh');
    File::put($_SERVER['HOME'].'/.ssh/id_ed25519.pub', 'ssh-ed25519 AAAATESTKEY migrator-tests');

    $this->server = Server::factory()->create(['name' => 'solo', 'ip_address' => '203.0.113.9', 'spinupwp_id' => 1, 'hetzner_id' => 501, 'hetzner_project' => 'p1']);
    $this->shop = Site::factory()->on($this->server)->create(['domain' => 'shop.example', 'additional_domains' => ['www.shop.example'], 'site_user' => 'shop', 'spinupwp_id' => 10, 'is_wordpress' => true]);
    $this->blog = Site::factory()->on($this->server)->create(['domain' => 'blog.example', 'site_user' => 'blog', 'spinupwp_id' => 11, 'is_wordpress' => true]);

    // The DNS of these sites still points at the server, and stays that way.
    DnsRecord::query()->create(['provider' => 'bunny', 'zone_id' => 'z1', 'zone_domain' => 'shop.example', 'record_id' => 'r1', 'fqdn' => 'shop.example', 'type' => 'A', 'value' => '203.0.113.9', 'ttl' => 300]);

    $this->plan = (new PlanBuilder)->build(PlanStrategy::Offline, collect([$this->server]), vitoProject: ['id' => 3, 'name' => 'Clients']);
});

afterEach(function () {
    File::deleteDirectory($_SERVER['HOME']);
    $_SERVER['HOME'] = $this->realHome;
});

function offlineStep(StepType $type, ?Site $site = null): MigrationStep
{
    return MigrationStep::query()->where('type', $type)->when($site, fn ($query) => $query->where('site_id', $site->id))->orderBy('position')->firstOrFail();
}

function offlineFinish(StepType ...$types): void
{
    MigrationStep::query()->whereIn('type', $types)->get()->each(fn (MigrationStep $step) => $step->fill(['status' => StepStatus::Done, 'completed_at' => now()])->save());
}

/**
 * Put a backup of the site on this machine as the backup step leaves it.
 */
function savedBackup(Site $site, Server $server, bool $final = true, ?string $takenAt = null): void
{
    $directory = SiteBackup::directory($site, $server);

    File::ensureDirectoryExists($directory);
    File::put("{$directory}/files.tar.gz", str_repeat('f', 500));
    File::put("{$directory}/db.sql.gz", str_repeat('d', 300));
    File::put("{$directory}/manifest.json", json_encode([
        'domain' => $site->domain, 'server' => $server->name, 'remote_path' => "/sites/{$site->domain}/files", 'final' => $final,
        'taken_at' => $takenAt ?? now()->addSecond()->toIso8601String(), 'seconds' => 40,
        'files' => ['count' => 120, 'bytes' => 9000, 'archive_bytes' => 500],
        'database' => ['saved' => true, 'tables' => 12, 'archive_bytes' => 300],
    ]));
}

function configBackup(Server $server): void
{
    $path = ConfigBackup::path($server);
    $source = dirname($path).'/source-'.$server->id;

    foreach (['etc/nginx/nginx.conf', 'runtime/nginx.txt', 'sites/shop.example/wp-config.php'] as $name) {
        File::ensureDirectoryExists(dirname("{$source}/{$name}"));
        File::put("{$source}/{$name}", str_repeat('x', 2000));
    }

    exec('tar -czf '.escapeshellarg($path).' -C '.escapeshellarg($source).' .');
}

test('a server is rebuilt where it stands: settings and a rehearsal first, then offline, backup, rebuild and restore', function () {
    $types = $this->plan->steps()->get()->map(fn (MigrationStep $step) => $step->type->value)->all();

    expect($types)->toBe([
        'capture_setup', 'backup_site',
        'capture_setup', 'backup_site',
        'backup_config', 'take_offline', 'final_backup', 'snapshot', 'remove_from_panel', 'rebuild_server', 'authorize_key', 'add_to_vito', 'wait_vito_ready',
        'create_site', 'restore_site', 'configure_site', 'verify_site', 'enable_ssl',
        'create_site', 'restore_site', 'configure_site', 'verify_site', 'enable_ssl',
        'setup_backups',
    ])
        ->and($types)->not->toContain('switch_dns')->not->toContain('verify_empty')
        ->and($this->shop->refresh()->target_server_id)->toBe($this->server->id)
        ->and($this->plan->steps()->get()->pluck('round_title')->unique()->values()->all())->toBe(['Rebuild solo in place', 'Set up backups in Vito']);
});

test('one spinupwp server is enough, a parking server or a forge server is refused', function () {
    $forge = Server::factory()->create(['panel' => Panel::Forge, 'forge_id' => 5]);
    $vito = Server::factory()->onVito()->create();

    expect(fn () => (new PlanBuilder)->build(PlanStrategy::Offline, collect([$this->server]), $vito))->toThrow(InvalidArgumentException::class, 'needs no server to park')
        ->and(fn () => (new PlanBuilder)->build(PlanStrategy::Offline, collect([$forge])))->toThrow(InvalidArgumentException::class, 'only built for servers managed by SpinupWP');

    $this->post(route('plan.store'), ['strategy' => 'offline', 'servers' => [$this->server->id], 'order' => [$this->server->id => 1]])->assertSessionHasErrors('vito_project');
});

test('the settings of a running site are recorded on this machine before anything else', function () {
    Http::fake(['api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => [['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY someone@elsewhere']]]), 'api.spinupwp.app/v1/sites/10' => Http::response(['data' => ['user_auth' => 'publickey', 'ssh_keys' => [['id' => 7, 'name' => 'This machine']], 'id' => 10, 'domain' => 'shop.example', 'page_cache' => ['enabled' => true, 'duration' => 4, 'duration_unit' => 'h'], 'cron' => ['enabled' => true, 'interval' => 5]]])]);
    Process::fake(fn () => Process::result(json_encode(['ini' => ['memory_limit' => '512M'], 'pm' => 'static', 'children' => 20, 'modules' => ['imagick', 'redis']])."\n---CRONTAB---\n*/5 * * * * cd /sites/shop.example/files/ && wp cron event run"));

    $this->post(route('steps.run', $step = offlineStep(StepType::CaptureSetup, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('Nginx page cache')->toContain('memory_limit=512M')->toContain('pm=static with 20 processes')->toContain('Cron entries of the site user: 1.')
        ->and($step->metaValue('probe'))->toMatchArray(['pm' => 'static', 'children' => 20]);

    $recorded = json_decode(File::get(SiteBackup::directory($this->shop, $this->server).'/setup.json'), true);

    expect($recorded['spinupwp']['page_cache']['duration'])->toBe(4)
        ->and($recorded['running']['modules'])->toBe(['imagick', 'redis'])
        ->and(collect($recorded['setup'])->pluck('key'))->toContain('page_cache', 'cron');
});

test('a site with setup that is not carried over stops the server before anything goes offline', function () {
    Http::fake(['api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => [['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY someone@elsewhere']]]), 'api.spinupwp.app/v1/sites/10' => Http::response(['data' => ['user_auth' => 'publickey', 'ssh_keys' => [['id' => 7, 'name' => 'This machine']], 'id' => 10, 'domain' => 'shop.example', 'disabled_at' => '2026-11-01T00:00:00Z']])]);
    Process::fake();

    $this->post(route('steps.run', $capture = offlineStep(StepType::CaptureSetup, $this->shop)));

    expect($capture->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Stopped: shop.example')->toContain('Disabled site');

    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::BackupConfig);

    $this->post(route('steps.run', $offline = offlineStep(StepType::TakeOffline)), ['confirmation' => 'solo']);

    expect($offline->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Stopped: solo')->toContain('shop.example: Disabled site');
    Process::assertNothingRan();
});

test('sites only go offline with the server name typed in and after every site was recorded and rehearsed', function () {
    Process::fake(fn () => Process::result('offline'));
    offlineFinish(StepType::BackupConfig);

    $this->post(route('steps.run', $step = offlineStep(StepType::TakeOffline)), ['confirmation' => 'wrong']);
    expect($step->refresh())->status->toBe(StepStatus::Pending);

    $this->post(route('steps.run', $step), ['confirmation' => 'solo']);
    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Record the settings and rehearse the backup of every site first')->toContain('blog.example');
    Process::assertNothingRan();

    offlineFinish(StepType::CaptureSetup, StepType::BackupSite);

    $this->post(route('steps.run', $step), ['confirmation' => 'solo']);

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('shop.example answers with "briefly unavailable');
    // The note never expires, unlike the one WordPress writes for its own updates.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, '$upgrading = time();') && str_contains((string) $process->command, 'shop@203.0.113.9'));
});

test('a site is saved as one archive of its files and one dump of its database, and both are checked', function () {
    Process::fake(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], str_repeat('z', str_contains($found[1], 'db.sql') ? 300 : 500));
        }

        return match (true) {
            str_contains((string) $process->input, 'kilobytes=') => Process::result('files=120 kilobytes=9 tables=12'),
            str_contains($command, 'grep -c "^CREATE TABLE"') => Process::result('12'),
            str_contains($command, 'tail -c 300') => Process::result('-- Dump completed on 2026-12-11'),
            str_contains($command, 'tar -tzf') => Process::result('120'),
            default => Process::result(''),
        };
    });
    offlineFinish(StepType::CaptureSetup);

    $this->post(route('steps.run', $step = offlineStep(StepType::BackupSite, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('shop.example: 120 files')->toContain('database with 12 tables')->toContain('offline at least this long');

    $manifest = SiteBackup::manifest($this->shop, $this->server);

    expect($manifest)->final->toBeFalse()->files->toMatchArray(['count' => 120, 'archive_bytes' => 500])->database->toMatchArray(['saved' => true, 'tables' => 12])
        ->and(SiteBackup::isFinal($this->shop, $this->server, now()->subHour()))->toBeFalse();

    Process::assertRan(fn ($process) => is_array($process->command) && str_contains((string) $process->input, 'wp db export - --single-transaction') && str_contains(implode(' ', $process->command), 'shop@203.0.113.9'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'tar -C /sites/shop.example -cf - files'));
});

test('a dump that is cut off or misses tables is not accepted as a backup', function () {
    Process::fake(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], 'z');
        }

        return match (true) {
            str_contains((string) $process->input, 'kilobytes=') => Process::result('files=120 kilobytes=9 tables=12'),
            str_contains($command, 'grep -c "^CREATE TABLE"') => Process::result('7'),
            default => Process::result(''),
        };
    });
    offlineFinish(StepType::CaptureSetup);

    $this->post(route('steps.run', $step = offlineStep(StepType::BackupSite, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('7 of 12 tables')
        ->and(SiteBackup::manifest($this->shop, $this->server))->toBeNull();
});

test('a wordpress site whose database cannot be read is not saved as a site without database', function () {
    Process::fake(fn ($process) => str_contains((string) $process->input, 'kilobytes=') ? Process::result('files=120 kilobytes=9 tables=0') : Process::result(''));
    offlineFinish(StepType::CaptureSetup);

    $this->post(route('steps.run', $step = offlineStep(StepType::BackupSite, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('The database of shop.example could not be read')
        ->and(SiteBackup::manifest($this->shop, $this->server))->toBeNull();
});

test('the last backup is taken site by site after the sites went offline', function () {
    Process::fake(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], str_repeat('z', str_contains($found[1], 'db.sql') ? 300 : 500));
        }

        return match (true) {
            str_contains((string) $process->input, 'kilobytes=') => Process::result('files=120 kilobytes=9 tables=12'),
            str_contains($command, 'grep -c "^CREATE TABLE"') => Process::result('12'),
            str_contains($command, 'tail -c 300') => Process::result('-- Dump completed'),
            str_contains($command, 'tar -tzf') => Process::result('120'),
            default => Process::result(''),
        };
    });
    // A rehearsal from before does not count.
    savedBackup($this->blog, $this->server, final: false);
    savedBackup($this->shop, $this->server, final: true, takenAt: now()->subDay()->toIso8601String());
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::BackupConfig, StepType::TakeOffline);

    $this->post(route('steps.run', $step = offlineStep(StepType::FinalBackup)));
    expect($step->refresh())->status->toBe(StepStatus::Waiting)->output->toContain('1 of 2 sites are saved');

    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('Every site is saved in its last state')
        ->and(SiteBackup::manifest($this->blog, $this->server)['final'])->toBeTrue();
});

test('a server is never wiped without a complete backup of every site taken after it went offline', function () {
    Sleep::fake();
    Http::fake(['api.hetzner.cloud/*' => Http::response(['action' => ['id' => 1], 'root_password' => 'pw'])]);
    configBackup($this->server);
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::BackupConfig, StepType::TakeOffline, StepType::FinalBackup, StepType::Snapshot, StepType::RemoveFromPanel);
    MigrationStep::query()->where('type', StepType::CaptureSetup)->get()->each(fn ($step) => $step->fill(['meta' => ['probe' => ['ini' => [], 'pm' => 'dynamic', 'children' => 5, 'modules' => [], 'crontab' => '']]])->save());

    $rebuild = offlineStep(StepType::RebuildServer);
    $run = fn () => $this->post(route('steps.run', $rebuild), ['confirmation' => 'solo']);

    // No backups at all.
    $run();
    expect($rebuild->refresh())->status->toBe(StepStatus::Pending)->output->toContain('no complete backup taken after the sites went offline for blog.example, shop.example');

    // One site saved, the other only rehearsed before it went offline.
    savedBackup($this->shop, $this->server);
    savedBackup($this->blog, $this->server, final: false);
    $run();
    expect($rebuild->refresh())->status->toBe(StepStatus::Pending)->output->toContain('blog.example')->not->toContain('shop.example');

    // Saved, but the archive on this machine is not what the manifest describes.
    savedBackup($this->blog, $this->server);
    File::put(SiteBackup::directory($this->blog, $this->server).'/files.tar.gz', 'cut off');
    $run();
    expect($rebuild->refresh())->status->toBe(StepStatus::Pending);

    Http::assertNothingSent();

    // Everything is there: the server is rebuilt although its sites and DNS still point at it.
    savedBackup($this->blog, $this->server);
    $run();

    expect($rebuild->refresh())->status->toBe(StepStatus::Done)->and($this->server->refresh()->panel)->toBe(Panel::Wiped);
    Http::assertSent(fn ($request) => $request->url() === 'https://api.hetzner.cloud/v1/servers/501/actions/rebuild');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/actions/change_protection') && $request['rebuild'] === true && $request['delete'] === true);
});

test('a server whose site settings were not recorded is not wiped', function () {
    Http::fake();
    configBackup($this->server);
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::BackupConfig, StepType::TakeOffline, StepType::FinalBackup, StepType::Snapshot, StepType::RemoveFromPanel);
    savedBackup($this->shop, $this->server);
    savedBackup($this->blog, $this->server);

    $this->post(route('steps.run', $rebuild = offlineStep(StepType::RebuildServer)), ['confirmation' => 'solo']);

    expect($rebuild->refresh())->status->toBe(StepStatus::Pending)->output->toContain('the settings of')->toContain('were not recorded');
    Http::assertNothingSent();
});

test('a site is restored from this machine with the database credentials of the new server', function () {
    Http::fake(['vito.test/*' => Http::sequence()->push(['data' => [['id' => 9, 'status' => 'installing']]])->push(['data' => [['id' => 9, 'status' => 'ready']]])]);
    Process::fake(fn ($process) => str_contains((string) $process->input, 'information_schema') ? Process::result('files=121 tables=12') : Process::result(''));
    savedBackup($this->shop, $this->server);
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3, 'spinupwp_id' => null]);
    offlineStep(StepType::CreateSite, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'path' => '/home/shop/shop.example', 'user' => 'shop', 'database' => 'shop', 'database_password' => 'secretpw']])->save();

    // Vito is still creating the user and the directory of the site: nothing is uploaded yet.
    $this->post(route('steps.run', $step = offlineStep(StepType::RestoreSite, $this->shop)));
    expect($step->refresh())->status->toBe(StepStatus::Waiting)->output->toContain('Vito is still installing the site');
    Process::assertNothingRan();

    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('Restored 121 files and 12 database tables to /home/shop/shop.example')
        ->and($this->shop->refresh())->vito_id->toBe(9)->spinupwp_id->toBeNull()->current_server_id->toBe($this->server->id);

    Process::assertRan(fn ($process) => is_array($process->command) && str_contains(implode(' ', $process->command), 'cat > migrate-restore/shop.example/files.tar.gz') && str_contains(implode(' ', $process->command), 'vito@203.0.113.9'));
    Process::assertRan(fn ($process) => collect(['FILES_FROM=$S/unpacked/files', 'rsync -a --delete $FILES_FROM/ /home/shop/shop.example/', 'mysql shop', "'secretpw'", 'chown -R shop:shop /home/shop/shop.example', 'chmod -R g+rX /home/shop/shop.example', "grep -l 'Vito migrator'"])
        ->every(fn ($needle) => str_contains((string) $process->input, $needle)));
});

test('a restore that puts back fewer files or tables than were saved fails', function () {
    Http::fake(['vito.test/*' => Http::response(['data' => [['id' => 9, 'status' => 'ready']]])]);
    Process::fake(fn ($process) => str_contains((string) $process->input, 'information_schema') ? Process::result('files=80 tables=12') : Process::result(''));
    savedBackup($this->shop, $this->server);
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    offlineStep(StepType::CreateSite, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'path' => '/home/shop/shop.example', 'user' => 'shop', 'database' => 'shop', 'database_password' => 'pw']])->save();

    $this->post(route('steps.run', $step = offlineStep(StepType::RestoreSite, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('80 of 120 files')
        ->and($this->shop->refresh()->vito_id)->toBeNull();
});

test('the restored site is set up from the recorded settings and gets its certificate over http', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9])]);
    Process::fake(fn ($process) => str_contains((string) $process->input, 'certbot certonly --webroot') ? Process::result('issued') : Process::result(''));
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    SetupItem::query()->create(['server_id' => $this->server->id, 'site_id' => $this->shop->id, 'key' => 'page_cache', 'support' => 'automatic', 'data' => ['duration' => 4, 'duration_unit' => 'h']]);
    offlineStep(StepType::CaptureSetup, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['probe' => ['ini' => ['memory_limit' => '512M', 'post_max_size' => '64M'], 'pm' => 'static', 'children' => 20, 'modules' => ['imagick'], 'crontab' => '*/5 * * * * cd /sites/shop.example/files/ && wp cron event run']]])->save();
    offlineStep(StepType::CreateSite, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'path' => '/home/shop/shop.example']])->save();
    offlineStep(StepType::RestoreSite, $this->shop)->fill(['status' => StepStatus::Done])->save();

    $this->post(route('steps.run', $configure = offlineStep(StepType::ConfigureSite, $this->shop)));

    expect($configure->refresh())->status->toBe(StepStatus::Done)->output->toContain('pm=static with up to 20 processes')->toContain('issued over HTTP')->toContain('Page cache: 4h');

    // The old server is gone: nothing is read from it, and no DNS record is touched for the certificate.
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, '---CRONTAB---'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'certbot certonly --webroot -w /home/shop/shop.example -d shop.example -d www.shop.example'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'php_value[memory_limit] = 512M') && ! str_contains((string) $process->input, "\nmemory_limit = 512M") && str_contains((string) $process->input, '*/5 * * * * cd /home/shop/shop.example/ && wp cron event run'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'bunny'));

    offlineStep(StepType::VerifySite, $this->shop)->fill(['status' => StepStatus::Done])->save();
    $this->post(route('steps.run', $finish = offlineStep(StepType::EnableSsl, $this->shop)));

    expect($finish->refresh())->status->toBe(StepStatus::Done)->output->toContain('Cron entries of the site user are installed');
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, '--force-renewal'));
});

/**
 * A certificate with its key as SpinupWP's server would have it, put into the configuration backup of the server.
 */
function backedUpCertificate(Server $server, array $names, int $days = 60): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $config = tempnam(sys_get_temp_dir(), 'cnf');
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=".implode(',', array_map(fn ($name) => "DNS:{$name}", $names))."\n");
    $csr = openssl_csr_new(['commonName' => $names[0]], $key, ['config' => $config]);
    $certificate = openssl_csr_sign($csr, null, $key, $days, ['config' => $config, 'x509_extensions' => 'ext']);
    openssl_x509_export($certificate, $fullchain);
    openssl_pkey_export($key, $privkey);
    unlink($config);

    $path = ConfigBackup::path($server);
    $source = dirname($path).'/cert-source-'.$server->id;

    foreach (['etc/nginx/nginx.conf' => 'x', "sites/{$names[0]}/certificate/fullchain.pem" => $fullchain, "sites/{$names[0]}/certificate/privkey.pem" => $privkey] as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/{$name}"));
        File::put("{$source}/{$name}", $content);
    }

    exec('tar -czf '.escapeshellarg($path).' -C '.escapeshellarg($source).' .');
}

/**
 * Answers for the commands of the setup on the target; reading the backup on this machine really runs.
 */
function certificateProcesses(string $targetState, bool $issues): Closure
{
    return function ($process) use ($targetState, $issues) {
        $input = (string) $process->input;

        if (is_array($process->command) && $process->command[0] === 'tar') {
            exec(implode(' ', array_map('escapeshellarg', $process->command)).' 2>/dev/null', $lines);

            return Process::result(implode("\n", $lines));
        }

        return match (true) {
            str_contains($input, 'echo own; elif') => Process::result($targetState),
            str_contains($input, 'echo carried || echo own') => Process::result('carried'),
            str_contains($input, 'certbot certonly --webroot') && str_contains($input, 'sed -i') => Process::result($issues ? 'replaced' : 'failed'),
            default => Process::result(''),
        };
    };
}

function readyToConfigure(Server $server, Site $site): MigrationStep
{
    $server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    offlineStep(StepType::CaptureSetup, $site)->fill(['status' => StepStatus::Done, 'meta' => ['probe' => ['ini' => ['post_max_size' => '64M'], 'pm' => 'dynamic', 'children' => 5, 'modules' => [], 'crontab' => '']]])->save();
    offlineStep(StepType::CreateSite, $site)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'path' => '/home/shop/shop.example']])->save();
    offlineStep(StepType::RestoreSite, $site)->fill(['status' => StepStatus::Done])->save();

    return offlineStep(StepType::ConfigureSite, $site);
}

test('a restored site answers with the certificate it had on spinupwp, which is then replaced by a new one', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9])]);
    backedUpCertificate($this->server, ['shop.example', 'www.shop.example']);
    Process::fake(certificateProcesses('none', issues: true));

    $this->post(route('steps.run', $step = readyToConfigure($this->server, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('The certificate the site had on its old server is in place, valid until')->toContain('A new certificate was issued over HTTP and replaced it');

    // The vhost goes live with the old certificate first; only then Let's Encrypt is asked.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'cat > /etc/ssl/vito-migrator/shop.example/privkey.pem') && str_contains((string) $process->input, 'PRIVATE KEY'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'ssl_certificate /etc/ssl/vito-migrator/shop.example/fullchain.pem;'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "sed -i 's#/etc/ssl/vito-migrator/shop.example/#/etc/letsencrypt/live/shop.example/#g'"));
});

test('when no new certificate is issued the site keeps the old one and the last step asks again', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9])]);
    backedUpCertificate($this->server, ['shop.example', 'www.shop.example']);
    Process::fake(certificateProcesses('none', issues: false));

    $this->post(route('steps.run', $step = readyToConfigure($this->server, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('! A new certificate could not be issued yet');

    offlineStep(StepType::VerifySite, $this->shop)->fill(['status' => StepStatus::Done])->save();
    $this->post(route('steps.run', $finish = offlineStep(StepType::EnableSsl, $this->shop)));

    expect($finish->refresh())->status->toBe(StepStatus::Failed)->output->toContain('which does not renew');
});

test('a certificate that expires soon or misses a hostname of the site is not carried over', function (array $names, int $days) {
    backedUpCertificate($this->server, $names, $days);

    expect(ConfigBackup::certificate($this->server, $this->shop))->toBeNull();
})->with([
    'misses www' => [['shop.example'], 60],
    'expires tomorrow' => [['shop.example', 'www.shop.example'], 1],
]);

/**
 * A plan for a server with one site that is not WordPress: a PHP application deployed from GitHub with its own database.
 */
function applicationPlan(Server $server): Site
{
    $app = Site::factory()->on($server)->create(['domain' => 'app.example', 'site_user' => 'appuser', 'spinupwp_id' => 12, 'is_wordpress' => false, 'php_version' => '8.3']);
    SetupItem::query()->create(['server_id' => $server->id, 'site_id' => $app->id, 'key' => 'git', 'support' => 'automatic', 'data' => ['repo' => 'git@github.com:acme/callmonitor.git', 'branch' => 'main', 'push_enabled' => true, 'deploy_script' => "composer install\nnpm install"]]);
    SetupItem::query()->create(['server_id' => $server->id, 'site_id' => $app->id, 'key' => 'backups', 'support' => 'manual', 'data' => ['files' => true, 'database' => true, 'paths_to_exclude' => "node_modules\n/files/vendor", 'storage_provider' => ['bucket' => 'old-bucket'], 'schedule' => ['daily' => ['retention_period' => 3], 'monthly' => ['retention_period' => 120]]]]);

    (new PlanBuilder)->build(PlanStrategy::Offline, collect([$server]), vitoProject: ['id' => 3, 'name' => 'Clients']);

    return $app;
}

test('sites that are not wordpress are set up like the others, and a step for backups ends the plan', function () {
    $app = applicationPlan($this->server);

    expect(MigrationStep::query()->where('site_id', $app->id)->orderBy('position')->get()->map(fn ($step) => $step->type->value)->all())
        ->toBe(['capture_setup', 'backup_site', 'create_site', 'restore_site', 'configure_site', 'verify_site', 'enable_ssl']);

    $last = MigrationStep::query()->orderByDesc('position')->first();

    expect($last)->type->toBe(StepType::SetupBackups)->round_title->toBe('Set up backups in Vito')
        ->and($last->type->isManual())->toBeFalse();

    $this->get(route('plan.show'))->assertOk();
});

test('every site of a server is backed up through the plugin, files and database in one archive, with the database it was created with', function () {
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    offlineStep(StepType::CreateSite, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'database' => 'shop_db']])->save();
    Process::fake(['*' => Process::result('installed')]);
    Http::fake([
        'vito.test/api/projects/3/storage-providers*' => Http::response(['data' => [['id' => 4, 'provider' => 's3', 'profile' => 'offsite']]]),
        'vito.test/api/projects/3/servers/40/site-backups/sites/*' => Http::response(['plan' => ['keeps' => '7 daily, 4 weekly, 12 monthly, one of every year'], 'run' => ['status' => 'pending']]),
        // blog.example is backed up already.
        'vito.test/api/projects/3/servers/40/site-backups' => Http::response(['data' => [['site' => 9, 'domain' => 'shop.example', 'plan' => null], ['site' => 10, 'domain' => 'blog.example', 'plan' => ['enabled' => true]]]]),
        'vito.test/api/projects/3/servers/40/sites*' => Http::response(['data' => [['id' => 9, 'domain' => 'shop.example'], ['id' => 10, 'domain' => 'blog.example']]]),
    ]);

    $this->post(route('steps.run', $step = offlineStep(StepType::SetupBackups)));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('shop.example: is backed up every night from now on, the first backup is in line. Files and the database shop_db in one archive.')
        ->toContain('blog.example: was backed up already. Files and the database the plugin finds in one archive.')
        ->toContain('Keeps 7 daily, 4 weekly, 12 monthly, one of every year.')->toContain('Storage provider: #4 offsite');

    // The upload tool is on the server before the first backup starts.
    expect($step->output)->toContain('The AWS CLI was installed on the server');
    Process::assertRan(fn ($process) => is_array($process->command) && in_array('vito@203.0.113.9', $process->command) && str_contains((string) $process->input, 'awscli-exe-linux'));

    Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/site-backups/sites/9') && $request['storage'] === 4 && $request['databases'] === ['shop_db'] && $request['run'] === true && $request['daily'] === 7 && $request['weekly'] === 4 && $request['monthly'] === 12 && ! isset($request['yearly']));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/site-backups/sites/10') && ! isset($request['databases']) && ! isset($request['run']));
});

test('without the plugin in vito, or with several storage providers to choose from, no backup is set up blindly', function () {
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    Http::fake(['vito.test/api/projects/3/servers/40/site-backups' => Http::response(['message' => 'The route could not be found.'], 404), 'vito.test/*' => Http::response(['data' => []])]);

    $this->post(route('steps.run', $step = offlineStep(StepType::SetupBackups)));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('The plugin "Backup Policies" is not installed in Vito or older than 0.2.0');
    Http::assertNotSent(fn ($request) => in_array($request->method(), ['POST', 'PUT'], true));
});

test('the database of an application is found in its configuration and settles what spinupwp does not tell', function () {
    $app = applicationPlan($this->server);
    Http::fake(['api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => [['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY someone@elsewhere']]]), 'api.spinupwp.app/v1/sites/12' => Http::response(['data' => ['user_auth' => 'publickey', 'ssh_keys' => [['id' => 7, 'name' => 'This machine']], 'id' => 12, 'domain' => 'app.example', 'database' => ['id' => 77], 'git' => ['repo' => 'git@github.com:acme/callmonitor.git', 'branch' => 'main']]])]);
    Process::fake(fn ($process) => match (true) {
        str_contains((string) $process->input, 'DISCOVER') => Process::result("\n".json_encode(['database' => ['name' => 'cti', 'user' => 'cti_user', 'password' => "p'w\"1", 'host' => '127.0.0.1', 'tables' => 9, 'file' => 'app/Config.php']])),
        str_contains((string) $process->input, '---OTHER---') => Process::result("commit=6172332aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n---OTHER---\napp/Config.php\ncache/users.cache\nnode_modules/\nvendor/\n---TRACKED---\napp/Utils.php\ncache/.htaccess\nlog/index.php\nindex.php\n---IGNORE---\n/app/Config.php\n/vendor\n/log/*.log\n---LOCK---\n".json_encode(['packages' => [['name' => 'lcobucci/jwt', 'version' => '5.5.0', 'require' => ['php' => '~8.2.0 || ~8.3.0 || ~8.4.0']]]])),
        default => Process::result(json_encode(['ini' => ['memory_limit' => '256M'], 'pm' => 'dynamic', 'children' => 5, 'modules' => []])."\n---CRONTAB---\n"),
    });

    $this->post(route('steps.run', $step = offlineStep(StepType::CaptureSetup, $app)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('Database cti (user cti_user, 9 tables), found in app/Config.php')
        ->output->toContain('at commit 6172332')->toContain('Kept across deployments, because Git does not track them here: app/Config.php, cache/, log/.')
        ->and($step->metaValue('release'))->toBe(['commit' => '6172332aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'shared' => ['app/Config.php', 'cache/', 'log/'], 'refused' => ['lcobucci/jwt 5.5.0 (php ~8.2.0 || ~8.3.0 || ~8.4.0)']])
        ->and($step->output)->toContain('! `composer install` will stop on PHP 8.5 because of lcobucci/jwt 5.5.0')
        ->and($step->metaValue('database'))->toMatchArray(['name' => 'cti', 'user' => 'cti_user'])
        ->and($app->refresh()->database_name)->toBe('cti')
        ->and(SetupItem::query()->where('site_id', $app->id)->blocking()->count())->toBe(0);
});

test('an application whose database is not found stays stopped', function () {
    $app = applicationPlan($this->server);
    Http::fake(['api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => [['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY someone@elsewhere']]]), 'api.spinupwp.app/v1/sites/12' => Http::response(['data' => ['user_auth' => 'publickey', 'ssh_keys' => [['id' => 7, 'name' => 'This machine']], 'id' => 12, 'domain' => 'app.example', 'database' => ['id' => 77]]])]);
    Process::fake(fn ($process) => str_contains((string) $process->input, 'DISCOVER') ? Process::result("\n".json_encode(['database' => null, 'files' => 3, 'tried' => 0])) : Process::result(''));

    $this->post(route('steps.run', $step = offlineStep(StepType::CaptureSetup, $app)));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Stopped: app.example')->toContain('Database unknown');
});

test('an application is saved with its own database login and comes back with the same name, user and password', function () {
    $app = applicationPlan($this->server);
    $credentials = ['name' => 'cti', 'user' => 'cti_user', 'password' => 'pw1', 'host' => '127.0.0.1', 'tables' => 9, 'file' => 'app/Config.php'];
    offlineStep(StepType::CaptureSetup, $app)->fill(['status' => StepStatus::Done, 'meta' => ['database' => $credentials, 'probe' => null]])->save();

    Process::fake(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], str_repeat('z', str_contains($found[1], 'db.sql') ? 300 : 500));
        }

        return match (true) {
            str_contains((string) $process->input, 'kilobytes=') => Process::result('files=40 kilobytes=9 tables=9'),
            str_contains($command, 'grep -c "^CREATE TABLE"') => Process::result('9'),
            str_contains($command, 'tail -c 300') => Process::result('-- Dump completed'),
            str_contains($command, 'tar -tzf') => Process::result('40'),
            str_contains((string) $process->input, 'information_schema') => Process::result('files=40 tables=9'),
            default => Process::result(''),
        };
    });

    $this->post(route('steps.run', $backup = offlineStep(StepType::BackupSite, $app)));

    expect($backup->refresh())->status->toBe(StepStatus::Done)->output->toContain('database with 9 tables');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "MYSQL_PWD='pw1' mysqldump --single-transaction --no-tablespaces -h '127.0.0.1' -u 'cti_user' 'cti'"));

    // On the rebuilt server.
    Http::fake([
        'vito.test/api/projects/3/source-controls*' => Http::response(['data' => [['id' => 1, 'name' => 'Acme', 'provider' => 'github-app']]]),
        'vito.test/*/sites*' => fn ($request) => $request->method() === 'GET'
            ? Http::response(['data' => [['id' => 9, 'status' => 'ready']]])
            : Http::response(['id' => 9, 'path' => '/home/appuser/app.example']),
        'vito.test/*' => Http::response(['id' => 5]),
    ]);
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);

    $this->post(route('steps.run', $create = offlineStep(StepType::CreateSite, $app)));

    expect($create->refresh())->status->toBe(StepStatus::Done)
        ->output->toContain('Database cti with the user cti_user')->toContain('connected to acme/callmonitor (main) through the source control "Acme"')->toContain('! Push-to-deploy was on before. Switch on auto deployment for the site in Vito')
        ->and($create->metaValue('git'))->toBeTrue();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/databases') && $request['name'] === 'cti' && $request['username'] === 'cti_user' && $request['password'] === 'pw1');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sites') && $request['type'] === 'php' && $request['repository'] === 'acme/callmonitor' && $request['source_control'] === 1 && $request['branch'] === 'main');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sites/9/deployment-script') && $request['script'] === "cd \$SITE_PATH\ngit pull origin \$BRANCH\ncomposer install\nnpm install");

    savedBackup($app, $this->server);
    File::put(SiteBackup::directory($app, $this->server).'/manifest.json', json_encode(['remote_path' => '/sites/app.example/files', 'final' => true, 'taken_at' => now()->toIso8601String(), 'files' => ['count' => 40, 'archive_bytes' => 500], 'database' => ['saved' => true, 'tables' => 9, 'archive_bytes' => 300]]));

    $this->post(route('steps.run', $restore = offlineStep(StepType::RestoreSite, $app)));

    expect($restore->refresh())->status->toBe(StepStatus::Done);

    Process::assertRan(fn ($process) => collect(['gunzip -c $DUMP | mysql cti', "MYSQL_PWD='pw1' mysql -h 'localhost' -u 'cti_user' 'cti' -e 'SELECT 1'", 'cp /home/appuser/app.example/.git/config $S/git-config', 'cp $S/git-config /home/appuser/app.example/.git/config'])
        ->every(fn ($needle) => str_contains((string) $process->input, $needle))
        // The configuration of the application is left alone.
        && ! str_contains((string) $process->input, 'sed -i'));
});

test('a repository without a matching source control in vito still gives a site, with a warning', function () {
    $app = applicationPlan($this->server);
    Http::fake(['vito.test/api/projects/3/source-controls*' => Http::response(['data' => [['id' => 2, 'name' => 'someone-else']]]), 'vito.test/*' => Http::response(['id' => 9])]);
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);

    $this->post(route('steps.run', $create = offlineStep(StepType::CreateSite, $app)));

    expect($create->refresh())->status->toBe(StepStatus::Done)->output->toContain('! acme/callmonitor could not be connected')->toContain('The site has no database on its server')
        ->and($create->metaValue('git'))->toBeFalse();

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sites') && $request['type'] === 'php-blank');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/databases'));
});

test('a password protected site is only set up with its password file, and asks for the password again', function () {
    Http::fake(['vito.test/*' => Http::response(['id' => 9])]);
    SetupItem::query()->create(['server_id' => $this->server->id, 'site_id' => $this->shop->id, 'key' => 'basic_auth', 'support' => 'automatic', 'data' => ['enabled' => true, 'username' => 'preview']]);
    Process::fake(certificateProcesses('own', issues: true));

    $this->post(route('steps.run', $step = readyToConfigure($this->server, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('its password file is not in the configuration backup');
    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'sites-available'));

    // The configuration backup holds the file.
    $path = ConfigBackup::path($this->server);
    $source = dirname($path).'/auth-source';
    File::ensureDirectoryExists("{$source}/sites/shop.example");
    File::ensureDirectoryExists("{$source}/etc/nginx");
    File::put("{$source}/etc/nginx/nginx.conf", 'x');
    File::put("{$source}/sites/shop.example/htpasswd", 'preview:$apr1$abc$defghijklmnop');
    exec('tar -czf '.escapeshellarg($path).' -C '.escapeshellarg($source).' .');

    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('password protection with the users it had');

    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'cat > /etc/nginx/htpasswd/shop.example') && str_contains((string) $process->input, 'preview:$apr1$abc$defghijklmnop'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'auth_basic_user_file /etc/nginx/htpasswd/shop.example;') && str_contains((string) $process->input, 'acme-challenge/ { allow all; auth_basic off;'));
});

test('redirects to the main domain are carried over, a redirect to somewhere else is not', function () {
    $audit = app(SetupAudit::class);
    $site = Site::factory()->on($this->server)->create(['domain' => 'static.example', 'additional_domains' => ['www.static.example'], 'is_wordpress' => false]);

    $audit->spinupWpSite($site, ['additional_domains' => [['domain' => 'www.static.example', 'redirect' => ['enabled' => true, 'destination' => 'static.example']]], 'page_cache' => ['enabled' => true, 'duration' => 1, 'duration_unit' => 'd'], 'nginx' => ['xmlrpc_protected' => true]]);

    expect(SetupItem::query()->where('site_id', $site->id)->blocking()->count())->toBe(0)
        ->and(SetupItem::query()->where('site_id', $site->id)->pluck('support', 'key')->map->value->all())->toMatchArray(['domain_redirects' => 'automatic', 'page_cache' => 'automatic', 'nginx_rules' => 'automatic']);

    $audit->spinupWpSite($site, ['additional_domains' => [['domain' => 'www.static.example', 'redirect' => ['enabled' => true, 'destination' => 'https://elsewhere.example']]]]);

    expect(SetupItem::query()->where('site_id', $site->id)->blocking()->pluck('key')->all())->toBe(['domain_redirects']);
});

test('the key of this machine is added to the user of a site in spinupwp before the site is read', function () {
    Http::fake([
        'api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => [['id' => 3, 'name' => 'Somebody else', 'publickey' => 'ssh-ed25519 AAAAOTHER x'], ['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY laptop']]]),
        'api.spinupwp.app/v1/sites/10/site-user/ssh-keys' => Http::response(['event_id' => 99]),
        'api.spinupwp.app/v1/sites/10' => Http::response(['data' => ['id' => 10, 'domain' => 'shop.example', 'user_auth' => 'publickey', 'ssh_keys' => [['id' => 3, 'name' => 'Somebody else']]]]),
    ]);
    Process::fake();

    $this->post(route('steps.run', $step = offlineStep(StepType::CaptureSetup, $this->shop)));

    // SpinupWP needs a moment to put the key on the server, so nothing logs in yet.
    expect($step->refresh())->status->toBe(StepStatus::Waiting)->output->toContain('"This machine" of this machine was added to the user of shop.example');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sites/10/site-user/ssh-keys') && $request['ssh_key_id'] === 7);
    Process::assertNothingRan();
});

test('a site user that logs in with a password or a key spinupwp does not know is left alone', function (array $site, array $teamKeys, string $message) {
    Http::fake([
        'api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => $teamKeys]),
        'api.spinupwp.app/v1/sites/10' => Http::response(['data' => ['id' => 10, 'domain' => 'shop.example', ...$site]]),
    ]);
    Process::fake();

    $this->post(route('steps.run', $step = offlineStep(StepType::CaptureSetup, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain($message);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    Process::assertNothingRan();
})->with([
    'password login' => [['user_auth' => 'password', 'ssh_keys' => []], [['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY x']], 'logs in with a password'],
    'key unknown to the team' => [['user_auth' => 'publickey', 'ssh_keys' => []], [['id' => 3, 'name' => 'Somebody else', 'publickey' => 'ssh-ed25519 AAAAOTHER x']], 'is not among the SSH keys of the SpinupWP team'],
]);

/**
 * The same server and sites, planned with a Hetzner volume to park the sites on.
 */
function volumePlan(Server $server): void
{
    (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$server]), vitoProject: ['id' => 3, 'name' => 'Clients']);
}

/**
 * What Hetzner answers, with the volume attached to the given server or to none.
 */
function hetznerWithVolume(?int &$attachedTo): array
{
    return [
        'api.hetzner.cloud/v1/volumes/77*' => function () use (&$attachedTo) {
            return Http::response(['volume' => ['id' => 77, 'server' => $attachedTo, 'linux_device' => '/dev/disk/by-id/scsi-0HC_Volume_77'], 'action' => ['id' => 1]]);
        },
        'api.hetzner.cloud/v1/volumes' => Http::response(['volume' => ['id' => 77, 'server' => null], 'action' => ['id' => 1]]),
        'api.hetzner.cloud/v1/ssh_keys*' => Http::response(['ssh_keys' => [], 'ssh_key' => ['id' => 5]]),
        'api.hetzner.cloud/*' => Http::response(['server' => ['id' => 501, 'location' => ['name' => 'fsn1'], 'protection' => ['rebuild' => true]], 'action' => ['id' => 1], 'root_password' => 'pw']),
    ];
}

test('with a volume the sites are copied on the server itself and no step needs sudo or a download', function () {
    volumePlan($this->server);

    $types = MigrationStep::query()->orderBy('position')->get()->map(fn (MigrationStep $step) => $step->type->value)->all();

    expect($types)->toBe([
        'capture_setup',
        'capture_setup',
        'create_volume', 'take_offline', 'dump_databases', 'copy_to_volume', 'snapshot', 'remove_from_panel', 'rebuild_server', 'authorize_key', 'add_to_vito', 'wait_vito_ready', 'mount_volume',
        'create_site', 'restore_site', 'configure_site', 'verify_site', 'enable_ssl',
        'create_site', 'restore_site', 'configure_site', 'verify_site', 'enable_ssl',
        'remove_volume',
        'setup_backups',
    ])->and(StepType::RemoveVolume->isDestructive())->toBeTrue();

    $elsewhere = Server::factory()->create(['name' => 'elsewhere', 'hetzner_id' => null]);

    expect(fn () => (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$elsewhere])))->toThrow(InvalidArgumentException::class, 'connected Hetzner project');
});

test('the volume is created next to the server, protected against deletion, and attached while the server keeps running', function () {
    volumePlan($this->server);
    // The sites were measured on the server when their settings were recorded: 40 GB and 2 GB.
    offlineStep(StepType::CaptureSetup, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['measured' => ['files' => 120, 'bytes' => 40 * 1024 ** 3, 'tables' => 12]]])->save();
    offlineStep(StepType::CaptureSetup, $this->blog)->fill(['status' => StepStatus::Done, 'meta' => ['measured' => ['files' => 40, 'bytes' => 2 * 1024 ** 3, 'tables' => 12]]])->save();
    $attachedTo = null;
    Http::fake(hetznerWithVolume($attachedTo));

    $this->post(route('steps.run', $step = offlineStep(StepType::CreateVolume)));

    expect($step->refresh())->status->toBe(StepStatus::Waiting)->metaValue('volume_id')->toBe(77);
    Http::assertSent(fn ($request) => $request->url() === 'https://api.hetzner.cloud/v1/volumes' && $request['location'] === 'fsn1' && $request['size'] === 58 && $request['automount'] === false && $request['format'] === 'ext4');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/volumes/77/actions/change_protection') && $request['delete'] === true);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/volumes/77/actions/attach') && $request['server'] === 501 && $request['automount'] === false);

    $attachedTo = 501;
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('attached to solo, not mounted, and protected against deletion');
});

test('every site dumps its own database next to its files, and an incomplete dump stops the server', function () {
    volumePlan($this->server);
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::CreateVolume, StepType::TakeOffline);
    Process::fake(fn ($process) => str_contains((string) $process->command, 'blog@') ? Process::result('tables=12 created=9 ended=1 bytes=200') : Process::result('tables=12 created=12 ended=1 bytes=300'));

    $this->post(route('steps.run', $step = offlineStep(StepType::DumpDatabases)));

    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('blog.example is incomplete: 9 of 12 tables');

    Process::fake(fn () => Process::result('tables=12 created=12 ended=1 bytes=300'));
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('shop.example: 12 tables')
        ->and($step->metaValue('dumps'))->toHaveKeys(['shop.example', 'blog.example']);
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'wp db export - --single-transaction') && str_contains((string) $process->input, '/sites/shop.example/vito-migrator-db.sql.gz') && str_contains((string) $process->input, 'umask 077'));
});

test('the rescue system copies sites and configuration to the volume and the result is checked against the disk', function () {
    volumePlan($this->server);
    $attachedTo = 501;
    Http::fake(hetznerWithVolume($attachedTo));
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::TakeOffline);
    offlineStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();
    offlineStep(StepType::DumpDatabases)->fill(['status' => StepStatus::Done, 'meta' => ['dumps' => ['shop.example' => ['tables' => 12, 'bytes' => 300], 'blog.example' => ['tables' => 12, 'bytes' => 300]]]])->save();

    $rescue = ['hostname' => 'booting', 'state' => 'running', 'log' => "SITE blog.example files=40 source=40 dump=300\n"];
    Process::fake(function ($process) use (&$rescue) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], str_repeat('archive', 40));
        }

        return match (true) {
            str_ends_with($command, ' hostname') => Process::result($rescue['hostname']),
            str_contains($command, 'vito-copy.state') && str_contains($command, 'LOG') => Process::result("{$rescue['state']}\n---LOG---\n{$rescue['log']}"),
            str_contains($command, 'tar -tzf') || (is_array($process->command) && $process->command[0] === 'tar') => Process::result("./etc/nginx/nginx.conf\n./sites/shop.example/certificate/privkey.pem\n"),
            default => Process::result('started'),
        };
    });

    $step = offlineStep(StepType::CopyToVolume);
    $run = fn () => $this->post(route('steps.run', $step)) && $step->refresh();

    // 1. Into the rescue system, with a clean shutdown and only the key of this machine.
    $run();
    expect($step)->status->toBe(StepStatus::Waiting)->output->toContain('booting into the Hetzner rescue system');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/actions/enable_rescue') && $request['ssh_keys'] === [5]);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/servers/501/actions/reboot'));

    // 2. Not there yet, then there: the copy starts and keeps running without this machine.
    $run();
    expect($step)->status->toBe(StepStatus::Waiting)->output->toContain('still booting');

    $rescue['hostname'] = 'rescue';
    $run();
    expect($step)->status->toBe(StepStatus::Waiting)->output->toContain('copying the sites and the configuration');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'VOLUME=/dev/disk/by-id/scsi-0HC_Volume_77') && str_contains((string) $process->input, 'chmod 700 /mnt/volume')
        && str_contains((string) $process->input, 'mount -o ro "$DISK" /mnt/old') && str_contains((string) $process->command, 'nohup'));

    // 3. Still copying.
    $run();
    expect($step)->status->toBe(StepStatus::Waiting)->output->toContain('1 of 2 sites are on the volume');

    // 4. Finished, but a dump on the volume is not the one the site wrote.
    $rescue = ['hostname' => 'rescue', 'state' => 'done', 'log' => "SITE blog.example files=40 source=40 dump=300\nSITE shop.example files=120 source=120 dump=17\nCOPIED\n"];
    $run();
    expect($step)->status->toBe(StepStatus::Failed)->output->toContain('database dump of shop.example on the volume has 17 bytes');

    // 5. Everything matches: the configuration archive comes to this machine and the server boots its own system again.
    $rescue['log'] = "SITE blog.example files=40 source=40 dump=300\nSITE shop.example files=120 source=120 dump=300\nCOPIED\n";
    $step->fill(['status' => StepStatus::Waiting, 'meta' => [...$step->meta, 'copy' => 'copying']])->save();
    $run();

    expect($step)->status->toBe(StepStatus::Done)->output->toContain('shop.example: 120 files, database with 12 tables')->toContain('checked against the disk of the server')
        ->and($step->metaValue('copied'))->toHaveKeys(['shop.example', 'blog.example'])
        ->and(is_file(ConfigBackup::path($this->server)))->toBeTrue();
});

test('with a volume a server is only wiped when the copy on it was checked, and nothing has to be on this machine', function () {
    Sleep::fake();
    volumePlan($this->server);
    $attachedTo = null;
    Http::fake(hetznerWithVolume($attachedTo));
    configBackup($this->server);
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::TakeOffline, StepType::DumpDatabases, StepType::Snapshot, StepType::RemoveFromPanel);
    MigrationStep::query()->where('type', StepType::CaptureSetup)->get()->each(fn ($step) => $step->fill(['meta' => ['probe' => ['ini' => [], 'pm' => 'dynamic', 'children' => 5, 'modules' => [], 'crontab' => '']]])->save());
    offlineStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();

    $rebuild = offlineStep(StepType::RebuildServer);
    $run = fn () => $this->post(route('steps.run', $rebuild), ['confirmation' => 'solo']);

    // The copy has to be through at all, and it has to hold every site.
    $run();
    expect($rebuild->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Finish "Copy sites and configuration to the volume');

    offlineStep(StepType::CopyToVolume)->fill(['status' => StepStatus::Done, 'completed_at' => now(), 'meta' => ['copied' => ['shop.example' => ['files' => 120]]]])->save();
    $run();
    expect($rebuild->refresh())->status->toBe(StepStatus::Pending)->output->toContain('no checked copy on the volume')->toContain('blog.example')->not->toContain('shop.example');

    offlineStep(StepType::CopyToVolume)->fill(['meta' => ['copied' => ['shop.example' => ['files' => 120], 'blog.example' => ['files' => 40]]]])->save();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/actions/rebuild'));
    $run();

    expect(SiteBackup::manifest($this->shop, $this->server))->toBeNull();
    expect($rebuild->refresh())->status->toBe(StepStatus::Done);
    Http::assertSent(fn ($request) => $request->url() === 'https://api.hetzner.cloud/v1/servers/501/actions/rebuild');
});

test('the volume is detached before the disk of the server is overwritten', function () {
    Sleep::fake();
    volumePlan($this->server);
    $attached = 501;
    Http::fake([
        'api.hetzner.cloud/v1/volumes/77/actions/detach' => function () use (&$attached) {
            $attached = null;

            return Http::response(['action' => ['id' => 2]]);
        },
        'api.hetzner.cloud/v1/volumes/77' => function () use (&$attached) {
            return Http::response(['volume' => ['id' => 77, 'server' => $attached]]);
        },
        'api.hetzner.cloud/*' => Http::response(['server' => ['protection' => ['rebuild' => false]], 'action' => ['id' => 1]]),
    ]);
    configBackup($this->server);
    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::TakeOffline, StepType::DumpDatabases, StepType::Snapshot, StepType::RemoveFromPanel);
    MigrationStep::query()->where('type', StepType::CaptureSetup)->get()->each(fn ($step) => $step->fill(['meta' => ['probe' => ['ini' => [], 'pm' => 'dynamic', 'children' => 5, 'modules' => [], 'crontab' => '']]])->save());
    offlineStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();
    offlineStep(StepType::CopyToVolume)->fill(['status' => StepStatus::Done, 'completed_at' => now(), 'meta' => ['copied' => ['shop.example' => ['files' => 120], 'blog.example' => ['files' => 40]]]])->save();
    savedBackup($this->shop, $this->server, final: false);
    savedBackup($this->blog, $this->server, final: false);

    $this->post(route('steps.run', $rebuild = offlineStep(StepType::RebuildServer)), ['confirmation' => 'solo']);

    expect($rebuild->refresh())->status->toBe(StepStatus::Done);

    $order = collect(Http::recorded())->map(fn (array $pair) => Str::afterLast($pair[0]->url(), '/'))->filter(fn (string $action) => in_array($action, ['detach', 'rebuild'], true))->values()->all();

    expect($order)->toBe(['detach', 'rebuild']);
});

test('a site is restored from the volume on the server, without anything travelling from this machine', function () {
    volumePlan($this->server);
    Http::fake(['vito.test/*' => Http::response(['data' => [['id' => 9, 'status' => 'ready']]])]);
    Process::fake(fn ($process) => str_contains((string) $process->input, 'information_schema') ? Process::result('files=120 tables=12') : Process::result(''));
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3, 'spinupwp_id' => null]);
    offlineStep(StepType::DumpDatabases)->fill(['status' => StepStatus::Done, 'meta' => ['dumps' => ['shop.example' => ['tables' => 12, 'bytes' => 300]]]])->save();
    offlineStep(StepType::CopyToVolume)->fill(['status' => StepStatus::Done, 'meta' => ['copied' => ['shop.example' => ['files' => 120, 'source' => 120, 'dump' => 300]]]])->save();
    offlineStep(StepType::CreateSite, $this->shop)->fill(['status' => StepStatus::Done, 'meta' => ['remote_id' => 9, 'path' => '/home/shop/shop.example', 'user' => 'shop', 'database' => 'shop', 'database_user' => 'shop', 'database_password' => 'secretpw']])->save();

    // Not before the volume is on the rebuilt server.
    $this->post(route('steps.run', $step = offlineStep(StepType::RestoreSite, $this->shop)));
    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Attach the volume to the rebuilt server first');

    offlineStep(StepType::MountVolume)->fill(['status' => StepStatus::Done])->save();
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('Restored 120 files and 12 database tables to /home/shop/shop.example from the volume')
        ->and($this->shop->refresh()->vito_id)->toBe(9);

    Process::assertRan(fn ($process) => collect(['FILES_FROM=/mnt/vito-migrator/sites/shop.example/files', 'DUMP=/mnt/vito-migrator/sites/shop.example/vito-migrator-db.sql.gz', 'rsync -a --delete $FILES_FROM/ /home/shop/shop.example/', 'gunzip -c $DUMP | mysql shop', "'secretpw'"])
        ->every(fn ($needle) => str_contains((string) $process->input, $needle)));
    Process::assertDidntRun(fn ($process) => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'files.tar.gz'));
});

test('the volume is only deleted after every site was restored and looked at, and with the server name typed in', function () {
    Sleep::fake();
    volumePlan($this->server);
    $attachedTo = null;
    Http::fake(hetznerWithVolume($attachedTo));
    Process::fake();
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40]);
    offlineStep(StepType::CreateVolume)->fill(['status' => StepStatus::Done, 'meta' => ['volume_id' => 77]])->save();

    $step = offlineStep(StepType::RemoveVolume);

    $this->post(route('steps.run', $step), ['confirmation' => 'solo']);
    expect($step->refresh())->status->toBe(StepStatus::Pending)->output->toContain('kept until every site was restored and looked at')->toContain('shop.example');
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');

    offlineFinish(StepType::RestoreSite, StepType::VerifySite);

    $this->post(route('steps.run', $step), ['confirmation' => 'wrong']);
    expect($step->refresh())->status->toBe(StepStatus::Pending);

    $this->post(route('steps.run', $step), ['confirmation' => 'solo']);

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('detached and deleted');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/volumes/77/actions/change_protection') && $request['delete'] === false);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/volumes/77'));
});

test('a rehearsal that is a few hours old is kept instead of being downloaded again', function () {
    savedBackup($this->shop, $this->server, final: false, takenAt: now()->subHours(2)->toIso8601String());
    Process::fake();
    offlineFinish(StepType::CaptureSetup);

    $this->post(route('steps.run', $step = offlineStep(StepType::BackupSite, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('is on this machine already and was kept');
    Process::assertNothingRan();
});

test('the plan page shows what each destructive step of a volume plan does', function () {
    volumePlan($this->server);

    $this->get(route('plan.show'))->assertOk()->assertSee('Deletes the Hetzner volume with the copy of '.$this->server->name);

    offlineFinish(StepType::CaptureSetup, StepType::BackupSite, StepType::CreateVolume);

    $this->get(route('plan.show'))->assertOk()->assertSee('Puts every WordPress site on '.$this->server->name.' into maintenance mode');
});

test('wordpress in the public folder of a site is read from there, and the web server answers from there on vito', function () {
    $this->shop->update(['public_folder' => '/public/']);

    Process::fake(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (preg_match("/> '([^']+\\.part)'/", $command, $found) === 1) {
            File::put($found[1], str_repeat('z', 300));
        }

        return match (true) {
            str_contains((string) $process->input, 'kilobytes=') => Process::result('files=120 kilobytes=9 tables=12'),
            str_contains($command, 'grep -c "^CREATE TABLE"') => Process::result('12'),
            str_contains($command, 'tail -c 300') => Process::result('-- Dump completed on 2026-12-11'),
            str_contains($command, 'tar -tzf') => Process::result('120'),
            default => Process::result(''),
        };
    });
    offlineFinish(StepType::CaptureSetup);

    $this->post(route('steps.run', $step = offlineStep(StepType::BackupSite, $this->shop)));

    expect($step->refresh())->status->toBe(StepStatus::Done)
        ->and(TransferScript::webRoot(Panel::Vito, $this->shop->refresh(), '/home/shop/shop.example'))->toBe('/home/shop/shop.example/public')
        ->and(TransferScript::webRoot(Panel::Vito, $this->blog, '/home/blog/blog.example'))->toBe('/home/blog/blog.example');

    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'cd /sites/shop.example/files/public && wp db tables'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'cd /sites/shop.example/files/public && wp db export'));
    // The whole directory of the site is saved, not only the public folder.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'tar -C /sites/shop.example -cf - files'));
});

test('with a volume a site is measured and its database read while it runs, instead of a backup to this machine', function (string $facts, StepStatus $status, string $says) {
    volumePlan($this->server);
    Http::fake(['api.spinupwp.app/v1/ssh-keys*' => Http::response(['data' => [['id' => 7, 'name' => 'This machine', 'publickey' => 'ssh-ed25519 AAAATESTKEY someone@elsewhere']]]), 'api.spinupwp.app/v1/sites/10' => Http::response(['data' => ['user_auth' => 'publickey', 'ssh_keys' => [['id' => 7, 'name' => 'This machine']], 'id' => 10, 'domain' => 'shop.example']])]);
    Process::fake(fn ($process) => str_contains((string) $process->input, 'kilobytes=')
        ? Process::result($facts)
        : Process::result(json_encode(['ini' => ['memory_limit' => '512M'], 'pm' => 'static', 'children' => 20, 'modules' => []])."\n---CRONTAB---\n"));

    $this->post(route('steps.run', $step = offlineStep(StepType::CaptureSetup, $this->shop)));

    expect($step->refresh())->status->toBe($status)->output->toContain($says)
        ->and(MigrationStep::query()->where('type', StepType::BackupSite)->exists())->toBeFalse();

    if ($status === StepStatus::Done) {
        expect($step->metaValue('measured'))->toBe(['files' => 120, 'bytes' => 9 * 1024, 'tables' => 12]);
    }
})->with([
    'readable' => ['files=120 kilobytes=9 tables=12', StepStatus::Done, 'database with 12 tables that can be read'],
    'database not readable' => ['files=120 kilobytes=9 tables=0', StepStatus::Failed, 'The database of shop.example could not be read'],
]);

test('what the old vhost tried for a request is read from the configuration backup, comments aside', function () {
    $path = ConfigBackup::path($this->server);
    $source = dirname($path).'/routing-'.$this->server->id;

    $vhosts = [
        'shop.example' => "server {\n\troot /sites/shop.example/files/;\n\n\tindex index.html index.php;\n\n\t# Prevent access to hidden files\n\tlocation ~* /\\.(?!well-known\\/) {\n\t\tdeny all;\n\t}\n\n\tlocation ~ \\.(ini|log|conf|blade.php|cache)\$ {\n\t\tdeny all;\n\t}\n\tlocation ^~ /data/ { deny all; }\n\n\tlocation / {\n\t\ttry_files \$uri \$uri.html \$uri/ =404;\n        error_page 404 /404.html;\n\t}\n\n\tlocation ~ \\.php\$ {\n\t\ttry_files \$uri =404;\n\t}\n}\n",
        'blog.example' => "server {\n\tindex index.html index.php; # Managed by SpinupWP\n\tlocation / {\n\t\ttry_files \$uri \$uri/ /index.php?\$args;\n\t}\n}\n",
    ];

    foreach ($vhosts as $domain => $vhost) {
        File::ensureDirectoryExists("{$source}/etc/nginx/sites-available/{$domain}");
        File::put("{$source}/etc/nginx/sites-available/{$domain}/{$domain}", $vhost);
    }

    exec('tar -czf '.escapeshellarg($path).' -C '.escapeshellarg($source).' .');

    expect(ConfigBackup::routing($this->server, $this->shop))->toBe(['index' => 'index.html index.php', 'try_files' => '$uri $uri.html $uri/ =404', 'error_page' => '404 /404.html', 'deny' => ['~ \.(ini|log|conf|blade.php|cache)$', '^~ /data/']])
        ->and(ConfigBackup::routing($this->server, $this->blog))->toBe(['index' => 'index.html index.php', 'try_files' => '$uri $uri/ /index.php?$args', 'error_page' => null, 'deny' => []]);

    File::delete($path);

    expect(ConfigBackup::routing($this->server, $this->shop))->toBeNull();
});

test('what git does not track on a running site is shared between releases: files next to code, whole directories that only hold data', function () {
    $shared = ReleaseDeployment::shared(
        ['app/Config.php', 'app/ConfigPhone.php', 'cache/getUsersNumbers.cache', 'cache/jwks.cache', 'cache/runlog', 'log/log_15.6.2020.log', 'node_modules/', 'vendor/', 'uploads/', '.env', '../escape', 'bad;name'],
        ['app/Utils.php', 'app/.htaccess', 'cache/.htaccess', 'cache/index.php', 'log/.htaccess', 'index.php', 'tmp/.gitkeep'],
        ['/app/Config.php', '/vendor', '/node_modules', '.env', '/log/*.log', '/cache/*.cache', '/tmp/*.tmp', '*.swp', '# a comment'],
    );

    expect($shared)->toBe(['.env', 'app/Config.php', 'app/ConfigPhone.php', 'cache/', 'log/', 'tmp/', 'uploads/']);
});

test('a site from a repository comes to vito with releases: its old files are the first release, deployments build the next ones', function () {
    $app = applicationPlan($this->server);
    $credentials = ['name' => 'cti', 'user' => 'cti_user', 'password' => 'pw1', 'host' => '127.0.0.1', 'tables' => 9, 'file' => 'app/Config.php'];
    $probe = ['ini' => ['memory_limit' => '128M'], 'pm' => 'dynamic', 'children' => 1, 'modules' => [], 'crontab' => "5 8 * * * ~/.local/bin/php ./files/update.php --token=t > /dev/null 2>&1\n0 3 * * * cd /sites/app.example/files && php update_pt.php"];
    offlineStep(StepType::CaptureSetup, $app)->fill(['status' => StepStatus::Done, 'meta' => ['database' => $credentials, 'probe' => $probe, 'release' => ['commit' => str_repeat('a', 40), 'shared' => ['app/Config.php', 'cache/']]]])->save();
    offlineFinish(StepType::BackupSite);

    Process::fake(fn ($process) => str_contains((string) $process->input, 'information_schema') ? Process::result('files=40 tables=9') : Process::result('own'));
    Http::fake([
        'vito.test/api/projects/3/source-controls*' => Http::response(['data' => [['id' => 1, 'name' => 'Acme', 'provider' => 'github-app']]]),
        'vito.test/*/sites*' => fn ($request) => $request->method() === 'GET'
            ? Http::response(['data' => [['id' => 9, 'status' => 'ready']]])
            : Http::response(['id' => 9, 'path' => '/home/appuser/app.example']),
        'vito.test/*' => Http::response(['id' => 5]),
    ]);
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);

    $this->post(route('steps.run', $create = offlineStep(StepType::CreateSite, $app)));

    expect($create->refresh())->status->toBe(StepStatus::Done)->output->toContain('Deployments build a new release in .deploy/releases')->toContain('Shared between them: app/Config.php, cache/.');
    // The Vito in this test answers the endpoint of the plugin, so push-to-deploy is carried over as well.
    Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/sites/9/auto-deployment') && $request['enabled'] === true);

    // Node.js is asked for because the deploy script uses npm. The script builds beside the live release.
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sites') && $request['type'] === 'php' && $request['package_manager'] === 'node');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sites/9/deployment-script')
        && collect(['git fetch origin "$BRANCH"', 'git archive "origin/$BRANCH" | tar -x -C "$RELEASE"', "composer install\nnpm install", 'ln -sfn "$BASE/shared/app/Config.php" "$RELEASE/app/Config.php"', 'ln -sfn "$BASE/shared/cache" "$RELEASE/cache"', 'mv -Tf "$BASE/current.new" "$BASE/current"', 'head -n -5'])
            ->every(fn ($needle) => str_contains($request['script'], $needle))
        // The release only goes live after it was built.
        && strpos($request['script'], 'npm install') < strpos($request['script'], 'mv -Tf'));

    savedBackup($app, $this->server);
    File::put(SiteBackup::directory($app, $this->server).'/manifest.json', json_encode(['remote_path' => '/sites/app.example/files', 'final' => true, 'taken_at' => now()->toIso8601String(), 'files' => ['count' => 40, 'archive_bytes' => 500], 'database' => ['saved' => true, 'tables' => 9, 'archive_bytes' => 300]]));

    $this->post(route('steps.run', $restore = offlineStep(StepType::RestoreSite, $app)));

    expect($restore->refresh())->status->toBe(StepStatus::Done);

    Process::assertRan(fn ($process) => collect([
        'rsync -a --delete $FILES_FROM/ /home/appuser/app.example/.deploy/releases/initial/',
        'mv "/home/appuser/app.example/.deploy/releases/initial/app/Config.php" "/home/appuser/app.example/.deploy/shared/app/Config.php"',
        'ln -sfn "/home/appuser/app.example/.deploy/shared/cache" "/home/appuser/app.example/.deploy/releases/initial/cache"',
        'ln -sfn /home/appuser/app.example/.deploy/releases/initial /home/appuser/app.example/.deploy/current',
    ])->every(fn ($needle) => str_contains((string) $process->input, $needle))
        // The clone Vito made is not overwritten with the old files.
        && ! str_contains((string) $process->input, 'rsync -a --delete $FILES_FROM/ /home/appuser/app.example/'."\n"));

    configBackup($this->server);
    $this->post(route('steps.run', $configure = offlineStep(StepType::ConfigureSite, $app)));

    expect($configure->refresh())->status->toBe(StepStatus::Done);

    // The web server answers from the live release, and cron runs there with the PHP of the server.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'root /home/appuser/app.example/.deploy/current;')
        // Configuration and log files are closed on every site, as SpinupWP did.
        && str_contains((string) $process->input, 'location ~ \.(ini|log|conf|blade.php)$ { deny all; }'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, '5 8 * * * /usr/bin/php8.5 /home/appuser/app.example/.deploy/current/update.php --token=t')
        && str_contains((string) $process->input, 'cd /home/appuser/app.example/.deploy/current && php update_pt.php'));
});

test('packages that do not allow the php version of the new server are named before the move', function (string $constraint, bool $refused) {
    $lock = json_encode(['packages' => [['name' => 'acme/pkg', 'version' => '1.0.0', 'require' => ['php' => $constraint, 'ext-json' => '*']], ['name' => 'acme/free', 'version' => '2.0.0']]]);

    expect(ReleaseDeployment::refusedBy($lock, '8.5') !== [])->toBe($refused);
})->with([
    ['~8.2.0 || ~8.3.0 || ~8.4.0', true],
    ['~8.2.0 || ~8.3.0 || ~8.4.0 || ~8.5.0', false],
    ['^8.1', false],
    ['^7.4 || ^8.0', false],
    ['^7.4|^8.0', false],
    ['>=8.1', false],
    ['>=8.1 <8.5', true],
    ['>=8.1, <8.6', false],
    ['~8.2', false],
    ['8.4.*', true],
    ['^7.2', true],
    ['>=5.3.0', false],
    ['*', false],
    ['8.1 - 8.5', false],
    ['8.1 - 8.4', true],
    ['7.4 - 8', false],
    ['>= 7', false],
    ['>= 7.2, < 8.5', true],
]);

test('vito\'s own backups are removed only for sites the plugin has backed up', function () {
    $this->server->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_project_id' => 3]);
    Http::fake([
        'vito.test/api/projects/3/servers/40/site-backups' => Http::response(['data' => [
            ['site' => 9, 'domain' => 'shop.example', 'last_good' => ['id' => 1, 'databases' => [['name' => 'shop_db', 'tables' => 12, 'bytes' => 10]]]],
            ['site' => 10, 'domain' => 'blog.example', 'last_good' => null],
        ]]),
        'vito.test/api/projects/3/servers/40/backup-policies/backups/*' => Http::response(['deleted' => true, 'files' => 2]),
        'vito.test/api/projects/3/servers/40/backup-policies' => Http::response(['data' => [
            ['id' => 1, 'type' => 'file', 'path' => '/home/shop/shop.example', 'database' => null, 'site' => null],
            ['id' => 2, 'type' => 'database', 'path' => null, 'database' => 'shop_db', 'site' => null],
            ['id' => 3, 'type' => 'file', 'path' => '/home/blog/blog.example', 'database' => null, 'site' => 10],
        ]]),
        'vito.test/api/projects/3/servers/40/sites*' => Http::response(['data' => [['id' => 9, 'domain' => 'shop.example', 'path' => '/home/shop/shop.example'], ['id' => 10, 'domain' => 'blog.example', 'path' => '/home/blog/blog.example']]]),
    ]);

    $lines = app(VitoBackups::class)->removeNative($this->server);

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toContain('Backup #1 of /home/shop/shop.example is being deleted with its 2 files')
        ->and($lines[1])->toContain('Backup #2 of shop_db is being deleted')
        ->and($lines[2])->toContain('! Backup #3 of /home/blog/blog.example was kept');

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/backups/1'));
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/backups/3'));
});

test('a forge server is rebuilt with a volume: the same steps, and only with a volume', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'ip_address' => '203.0.113.30', 'panel' => Panel::Forge, 'forge_id' => 31, 'hetzner_id' => 601, 'hetzner_project' => 'p1']);
    $app = Site::factory()->on($forge)->create(['domain' => 'app.example', 'site_user' => 'forge', 'is_wordpress' => false, 'public_folder' => '/public']);

    expect(fn () => (new PlanBuilder)->build(PlanStrategy::Offline, collect([$forge]), vitoProject: ['id' => 3, 'name' => 'Clients']))->toThrow(InvalidArgumentException::class, 'use the strategy with a volume');

    (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$forge]), vitoProject: ['id' => 3, 'name' => 'Clients']);

    $steps = MigrationStep::query()->orderBy('position')->get();

    expect($steps->map(fn (MigrationStep $step) => $step->type->value)->all())->toBe([
        'capture_setup',
        'create_volume', 'take_offline', 'dump_databases', 'copy_to_volume', 'snapshot', 'remove_from_panel', 'rebuild_server', 'authorize_key', 'add_to_vito', 'wait_vito_ready', 'mount_volume',
        'create_site', 'restore_site', 'configure_site', 'verify_site', 'enable_ssl',
        'remove_volume',
        'setup_backups',
    ])->and($steps->first()->source_panel)->toBe(Panel::Forge)
        // Every site gets a user of its own on Vito, not the one user Forge ran them all as.
        ->and($app->systemUser())->toBe('appexample');
});

test('the rescue system copies a forge site with its live release only, and what else the forge user had', function () {
    $forge = Server::factory()->create(['name' => 'forge-one', 'ip_address' => '203.0.113.30', 'panel' => Panel::Forge]);
    $sites = collect([Site::factory()->on($forge)->create(['domain' => 'app.example', 'site_user' => 'forge'])]);

    $script = app(VolumeTransfer::class)->forgeCopyScript($sites, 77, 'forge');

    $file = tempnam(sys_get_temp_dir(), 'forge-copy');
    file_put_contents($file, $script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $output))
        ->and($script)->toContain('HOME_DIR=/mnt/old/home/forge')
        ->toContain('--include="/releases/$LIVE/***" --exclude=\'/releases/*\' --exclude=/current')
        ->toContain('"$HOME_DIR/.vito-migrator/$domain.sql.gz"')
        ->toContain('--exclude=/app.example --exclude=/.vito-migrator')
        ->toContain('include[[:space:]]+forge-conf/[0-9]+/site.conf');
});

test('a forge deploy script with releases builds the release before it goes live and restarts the queues after', function () {
    $site = Site::factory()->on($this->server)->create(['domain' => 'app.example', 'site_user' => 'forge']);
    $forge = "\$CREATE_RELEASE()\ncd \$FORGE_RELEASE_DIRECTORY\n\$FORGE_COMPOSER install --no-dev\nnpm ci || npm install\n\$FORGE_PHP artisan migrate --force\n\$ACTIVATE_RELEASE()\n\$RESTART_QUEUES()\nsudo -S service \$FORGE_PHP_FPM reload";

    $parts = ForgeScripts::release($site, $forge);

    expect($parts['build'])->toBe("composer install --no-dev\nnpm ci || npm install\nphp8.5 artisan migrate --force")
        ->and($parts['after'])->toContain('php8.5 artisan queue:restart || true')->toContain('php8.5 artisan horizon:terminate || true')->toContain('# Not carried over, the site user has no sudo')
        ->and($parts['notes'])->toHaveCount(1);

    $script = ReleaseDeployment::script($parts['build'], ['.env', 'storage/'], $parts['after']);

    expect(strpos($script, 'artisan migrate --force'))->toBeLessThan(strpos($script, 'mv -Tf "$BASE/current.new"'))
        ->and(strpos($script, 'artisan queue:restart'))->toBeGreaterThan(strpos($script, 'mv -Tf "$BASE/current.new"'))
        ->and($script)->toContain('ln -sfn "$BASE/shared/storage" "$RELEASE/storage"')->toContain('cd "$BASE/current"');

    // What arrives from the volume is sorted into the same layout.
    $adopt = ReleaseDeployment::adoptForgeCommands(['.env', 'storage/'], '/home/appexample/app.example', '85523342');

    expect($adopt)->toContain("mv /home/appexample/app.example/.deploy/forge/releases/'85523342' /home/appexample/app.example/.deploy/releases/initial")
        ->toContain('mv "/home/appexample/app.example/.deploy/forge/.env" "/home/appexample/app.example/.deploy/shared/.env"')
        ->toContain('ln -sfn "/home/appexample/app.example/.deploy/shared/storage" "/home/appexample/app.example/.deploy/releases/initial/storage"')
        ->toContain('ln -sfn /home/appexample/app.example/.deploy/releases/initial /home/appexample/app.example/.deploy/current');
});
