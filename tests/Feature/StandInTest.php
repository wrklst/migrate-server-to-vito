<?php

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Models\Connection;
use App\Models\MigrationPlan;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\Site;
use App\Services\AwsCli;
use App\Services\ForgeScripts;
use App\Services\LiveCopy;
use App\Services\PlanBuilder;
use App\Services\VitoBackups;
use App\Services\VitoSiteSetup;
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
    $this->standIn = Server::factory()->create(['name' => 'stand-in', 'panel' => Panel::Wiped, 'ip_address' => '203.0.113.9', 'hetzner_id' => 509, 'hetzner_project' => 'p1', 'ubuntu_version' => '26.04']);
    $this->img = Site::factory()->on($this->forge)->create(['domain' => 'img.example', 'site_user' => 'forge', 'forge_id' => 77, 'is_wordpress' => false, 'database_name' => null]);
    $this->shop = Site::factory()->on($this->forge)->create(['domain' => 'shop.example', 'site_user' => 'forge', 'forge_id' => 78, 'is_wordpress' => false]);
});

function standInPlan(): void
{
    (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([test()->forge]), test()->standIn, ['id' => 3, 'name' => 'Clients'], collect([test()->img]));
}

function standInStep(StepType $type, string $group): MigrationStep
{
    return MigrationStep::query()->where('type', $type)->where('group_title', 'like', "%{$group}%")->orderBy('position')->firstOrFail();
}

test('a site that has to stay reachable goes to a stand-in before its server is rebuilt and comes back afterwards', function () {
    standInPlan();

    $groups = MigrationStep::query()->orderBy('position')->get()->groupBy('group_title')->map(fn ($steps) => $steps->map->type->all());
    $out = MigrationStep::query()->where('group_title', 'img.example: stand in on stand-in')->get();
    $back = MigrationStep::query()->where('group_title', 'like', 'img.example: restore on forge-one and come back%')->get();

    expect(MigrationStep::query()->orderBy('position')->pluck('round_title')->unique()->values()->all())
        ->toBe(['Stand in on stand-in for what has to stay reachable on forge-one', 'Rebuild forge-one in place', 'Set up backups in Vito'])
        // The fresh server becomes a server of Vito first, with the services of the one it stands in for.
        ->and($groups['Make stand-in a Vito server'])->toBe([StepType::AuthorizeKey, StepType::AddToVito, StepType::WaitVitoReady])
        ->and(standInStep(StepType::AddToVito, 'Make stand-in')->metaValue('services'))->toContain('memory_database:redis')->toContain('php:php')
        ->and($groups['img.example: stand in on stand-in'])->toBe([StepType::CopyLive, StepType::CreateSite, StepType::RestoreSite, StepType::ConfigureSite, StepType::VerifySite, StepType::SwitchDns, StepType::HandOverState, StepType::EnableSsl])
        ->and($out->pluck('source_server_id')->unique()->all())->toBe([$this->forge->id])
        ->and($out->pluck('target_server_id')->unique()->all())->toBe([$this->standIn->id])
        // The site is on the volume and restored like the others; DNS comes back from the stand-in after a look at it.
        ->and($back->map->type->all())->toBe([StepType::CreateSite, StepType::RestoreSite, StepType::ConfigureSite, StepType::SyncBack, StepType::VerifySite, StepType::SwitchDns, StepType::HandOverState, StepType::EnableSsl])
        ->and($back->firstWhere('type', StepType::SwitchDns))->source_server_id->toBe($this->standIn->id)->target_server_id->toBe($this->forge->id)
        ->and($back->firstWhere('type', StepType::RestoreSite))->source_server_id->toBe($this->forge->id)
        ->and($groups['shop.example: restore on forge-one'])->not->toContain(StepType::SwitchDns)
        ->and(MigrationStep::query()->where('type', StepType::CaptureSetup)->count())->toBe(2)
        // Its home stays its own server.
        ->and($this->img->refresh()->target_server_id)->toBe($this->forge->id);
});

test('a stand-in is only planned where it can work', function (Closure $build, string $message) {
    expect(fn () => $build($this))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'without a stand-in server' => [fn ($test) => (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$test->forge]), null, null, collect([$test->img])), 'Name the stand-in server'],
    'with the server itself' => [fn ($test) => (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$test->forge]), $test->forge, null, collect([$test->img])), 'Name the stand-in server'],
    'without a volume' => [fn ($test) => (new PlanBuilder)->build(PlanStrategy::Offline, collect([$test->forge]), $test->standIn, null, collect([$test->img])), 'with a volume'],
    'a parking server without a site for it' => [fn ($test) => (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$test->forge]), $test->standIn, null, collect()), 'needs no server to park sites on'],
    'a site of another server' => [fn ($test) => (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$test->forge]), $test->standIn, null, collect([Site::factory()->on($test->standIn)->create(['domain' => 'far.example'])])), 'far.example'],
]);

test('the copy to the stand-in only reads the old server and lays the site out like the volume', function () {
    $script = (new LiveCopy)->script(collect([$this->img]), collect([$this->img, $this->shop]), $this->standIn, 'forge');

    expect($script)
        ->toContain('T=vito@203.0.113.9')->toContain('M=/mnt/vito-migrator')
        // Only the live release travels, into the place the restore reads from.
        ->toContain('FILTER=(--include="/releases/$LIVE/***" --exclude=\'/releases/*\' --exclude=/current)')
        ->toContain('push "${FILTER[@]}" "$SRC/" "$T:$M/sites/$domain/files/"')
        ->toContain('for domain in img.example; do')
        // The home directory without any site of the server, the browsers of Puppeteer with it.
        ->toContain('--exclude=/img.example --exclude=/shop.example')->toContain("--include='/.cache/puppeteer/***'")
        ->toContain('push /usr/local/share/fonts/ "$T:$M/fonts/"')
        ->toContain('certificate/fullchain.pem')
        // The program is read from standard input, so no command on the other server may read from it.
        ->toContain('remote() { $SSH $T "$@" < /dev/null; }')->not->toMatch('/^\s*\$SSH \$T /m')
        // Nothing on the old server is stopped, changed or removed, but the archive in the home directory.
        ->not->toContain('artisan')->not->toContain('systemctl')->not->toContain('sudo rm')->not->toContain('--remove-source-files');
});

test('a site with a database on its server gets no stand-in', function () {
    standInPlan();
    $this->standIn->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_status' => 'ready']);
    MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', $this->img->id)->first()
        ->fill(['status' => StepStatus::Done, 'meta' => ['database' => ['name' => 'img', 'user' => 'img', 'password' => 'x'], 'release' => ['forge_release' => '100']]])->save();
    Process::fake();

    $this->post(route('steps.run', $step = standInStep(StepType::CopyLive, 'stand in')));

    expect($step->refresh())->status->not->toBe(StepStatus::Done)->output->toContain('keeps its database on forge-one');
    Process::assertNothingRan();
});

test('the site is copied while it runs, and a deployment in between is noticed', function () {
    standInPlan();
    $this->standIn->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_status' => 'ready']);
    $capture = MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', $this->img->id)->first();
    $capture->fill(['status' => StepStatus::Done, 'meta' => ['release' => ['forge_release' => '100', 'shared' => ['.env', 'storage/']]]])->save();

    Process::fake(fn ($process) => Process::result(match (true) {
        is_string($process->command) && str_contains($process->command, 'ssh -A') => "SITE img.example files=1200 release=101\nCERTIFICATE img.example\nCOPIED\n",
        default => 'archive',
    }));

    $this->post(route('steps.run', $step = standInStep(StepType::CopyLive, 'stand in')));
    expect($step->refresh())->status->not->toBe(StepStatus::Done)->output->toContain('release 101 is live, 100 was recorded');

    $capture->fill(['meta' => ['release' => ['forge_release' => '101', 'shared' => ['.env', 'storage/']]]])->save();
    $this->post(route('steps.run', $step));

    expect($step->refresh())->status->toBe(StepStatus::Done)->metaValue('copied')->toBe(['img.example' => ['files' => 1200]])
        ->and($step->output)->toContain('1,200 files of img.example')->toContain('forge-one was only read')->toContain('The certificate of the site came along');

    // The copy runs on the old server as its user, with the key of this machine lent through the agent.
    Process::assertRan(fn ($process) => is_string($process->command) && str_contains($process->command, 'ssh -A') && str_contains($process->command, 'forge@203.0.113.1') && str_contains((string) $process->input, 'T=vito@203.0.113.9'));
});

test('the old server is not taken offline before the stand-in answers, and dns to a stand-in leaves the site at home', function () {
    standInPlan();
    $this->standIn->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_status' => 'ready']);
    MigrationStep::query()->where('type', StepType::CaptureSetup)->update(['status' => StepStatus::Done]);
    MigrationStep::query()->where('type', StepType::CreateVolume)->update(['status' => StepStatus::Done]);
    $busy = true;
    Process::fake(function ($process) use (&$busy) {
        return Process::result(str_contains((string) $process->input, 'countPending') ? ($busy ? 'PENDING 2' : 'PENDING 0') : "offline\nHANDED 3\n");
    });

    $this->post(route('steps.run', $offline = MigrationStep::query()->where('type', StepType::TakeOffline)->first()), ['confirmation' => 'forge-one']);
    expect($offline->refresh())->status->toBe(StepStatus::Pending)->output->toContain('img.example (on stand-in)');
    Process::assertNothingRan();

    // DNS only moves after somebody looked at the site on the stand-in.
    $this->post(route('steps.run', $switch = standInStep(StepType::SwitchDns, 'stand in')));
    expect($switch->refresh())->status->toBe(StepStatus::Pending)->output->toContain('Finish');

    MigrationStep::query()->where('group_key', $switch->group_key)->where('position', '<', $switch->position)->update(['status' => StepStatus::Done]);
    standInStep(StepType::CreateSite, 'stand in')->fill(['meta' => ['remote_id' => 90, 'user' => 'imgexample', 'path' => '/home/imgexample/img.example']])->save();
    Http::fake([
        'api.bunny.net/dnszone?*' => Http::response(['Items' => [['Id' => 1, 'Domain' => 'img.example', 'Records' => [['Id' => 11, 'Type' => 0, 'Name' => '', 'Value' => '203.0.113.1', 'Ttl' => 1]]]], 'HasMoreItems' => false]),
        'api.bunny.net/dnszone/*' => Http::response(null, 204),
    ]);

    // While a job is being worked on, DNS stays where it is.
    $this->post(route('steps.run', $switch));
    expect($switch->refresh())->status->toBe(StepStatus::Waiting)->output->toContain('2 jobs of img.example are waiting or being worked on on forge-one')->toContain('DNS was not touched');
    Http::assertNothingSent();

    $busy = false;
    $this->post(route('steps.run', $switch));

    expect($switch->refresh())->status->toBe(StepStatus::Done)->output->toContain('A img.example: 203.0.113.1 → 203.0.113.9')->toContain('handed over: 3 files')
        // The site is a guest on the stand-in: for the rebuild it still belongs to its server and to Forge.
        ->and($this->img->refresh())->current_server_id->toBe($this->forge->id)->forge_id->toBe(77);

    // What the site wrote last is pushed by the old server, added to what the stand-in has, never over it.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, '--update') && str_contains((string) $process->input, 'END=$((SECONDS + 180))') && str_contains((string) $process->input, '/home/forge/img.example/storage/app/ vito@203.0.113.9:/home/imgexample/img.example/storage/app/'));
});

test('a site user finds the npm packages installed for everybody, and imagick gets its codecs', function () {
    $restore = (string) file_get_contents(app_path('Services/SiteBackup.php'));
    $setup = (string) file_get_contents(app_path('Services/VitoSiteSetup.php'));

    // Vito's own Node.js of the site user comes first in the path of its workers; without this Puppeteer is not found.
    expect($restore)->toContain('echo "prefix=\$(/usr/bin/npm config get prefix 2>/dev/null || echo /usr/local)" >> \$H/.npmrc')
        ->and($setup)->toContain('libheif-plugin-libde265')->toContain("'^libmagickcore-[0-9.]+q16-[0-9]+-extra\\$'");
});

test('what the web server serves straight from the storage of a forge site stays readable for it', function () {
    $vito = Server::factory()->create(['name' => 'rebuilt', 'panel' => Panel::Vito, 'ip_address' => '203.0.113.7']);
    $keep = new ReflectionMethod(VitoSiteSetup::class, 'keepReadable');

    Process::fake(fn () => Process::result("READABLE /home/imgexample/img.example/.deploy/shared/storage/app/downloads\n"));
    $line = $keep->invoke(app(VitoSiteSetup::class), $this->img, $vito, '/home/imgexample/img.example/.deploy/current/public');

    expect($line)->toContain('.deploy/shared/storage/app/downloads')->toContain('opened for the web server as it appears');
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'find /home/imgexample/img.example/.deploy/current/public -maxdepth 1 -type l')
        // The program starts at the first column of its file, and watches what is made, moved in or changed.
        && str_contains((string) $process->input, "\n#!/bin/bash\n") && str_contains((string) $process->input, 'inotifywait -m -r -q -e create -e moved_to -e attrib')
        && str_contains((string) $process->input, 'vito-web-readable-img.example.service'));

    // A site without such a link gets no service, and one that did not start is said.
    Process::fake(fn () => Process::result("READABLE none\n"));
    expect($keep->invoke(app(VitoSiteSetup::class), $this->img, $vito, '/x'))->toBeNull();
    Process::fake(fn () => Process::result("READABLE failed\n"));
    expect($keep->invoke(app(VitoSiteSetup::class), $this->img, $vito, '/x'))->toStartWith('! ');
});

test('what the web server cannot read below a web root is found and said', function () {
    $vito = Server::factory()->create(['name' => 'rebuilt', 'panel' => Panel::Vito, 'ip_address' => '203.0.113.7']);
    Site::factory()->on($vito)->create(['domain' => 'docs.example', 'is_wordpress' => false, 'public_folder' => '/public']);
    Process::fake(fn () => Process::result("UNREADABLE /downloads/a1\nUNREADABLE /downloads/a2\n"));

    $this->artisan('migrator:readable', ['server' => 'rebuilt'])->assertSuccessful()
        ->expectsOutputToContain('"sites_with_unreadable_paths": 1')->expectsOutputToContain('/downloads/a1');

    // The web server is asked as the user it runs as, links are followed, PHP sources and hidden files do not count.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'sudo -u "$WEB" find -L "$R"') && str_contains((string) $process->input, "! -name '*.php'") && str_contains((string) $process->input, '.deploy/current'));

    expect(VitoSiteSetup::unreadableLine(['/downloads/a1']))->toStartWith('! The web server cannot read 1 path')->toContain('chmod g+rX')
        ->and(VitoSiteSetup::unreadableLine([]))->toBeNull();
});

test('a deploy script that names the site from the home directory names it where it is on vito', function () {
    $parts = ForgeScripts::release($this->img, implode("\n", [
        '$CREATE_RELEASE()', 'cd $FORGE_RELEASE_DIRECTORY', 'npm run build', '$ACTIVATE_RELEASE()',
        'cd ~/img.example/current/public && rm -f downloads && ln -s ../storage/app/downloads ./downloads',
        'cd $HOME/img.example/current && php artisan about', 'cp ~/other.example/file ~/.npmrc.bak', '$RESTART_QUEUES()',
    ]));

    // The link the web server needs is made in the release that is live, not in a directory that is not there.
    expect($parts['after'])->toContain('cd "$BASE/current"/public && rm -f downloads && ln -s ../storage/app/downloads ./downloads')
        ->toContain('cd "$BASE/current" && ')
        // What is not the directory of this site stays as it is.
        ->toContain('cp ~/other.example/file ~/.npmrc.bak')
        ->not->toContain('~/img.example');
});

test('the cache of the web server in the directory of a site stays out of its backup', function () {
    MigrationStep::query()->create(['migration_plan_id' => MigrationPlan::query()->create(['strategy' => PlanStrategy::OfflineVolume])->id, 'position' => 1, 'round' => 1, 'round_title' => 'r', 'group_key' => 'g1', 'group_title' => 'g',
        'type' => StepType::CaptureSetup, 'status' => StepStatus::Done, 'site_id' => $this->img->id, 'source_server_id' => $this->forge->id, 'target_server_id' => $this->forge->id, 'source_panel' => Panel::Forge, 'target_panel' => Panel::Forge,
        'meta' => ['release' => ['forge_release' => '100'], 'probe' => ['zones' => [
            ['line' => 'fastcgi_cache_path /home/forge/img.example/storage/nginx/cache keys_zone=a:1m;', 'cache' => '/home/forge/img.example/storage/nginx/cache', 'bytes' => 1],
            ['line' => 'proxy_cache_path /var/cache/nginx/other keys_zone=b:1m;', 'cache' => '/var/cache/nginx/other', 'bytes' => 1],
        ]]]]);

    // Inside the site, where it is on Vito; a cache elsewhere on the server is no part of the site anyway.
    expect(VitoBackups::cacheDirectories($this->img))->toBe(['.deploy/shared/storage/nginx/cache'])
        ->and(VitoBackups::cacheDirectories($this->shop))->toBe([]);
});

test('the aws cli is only installed from an archive amazon signed', function () {
    $fetch = AwsCli::fetchVerified();

    // Archive and signature over HTTPS, the key of the AWS CLI team from this code, and the fingerprint of the signer.
    expect($fetch)->toContain('awscli-exe-linux-$(uname -m).zip" -o aws.zip')->toContain('.zip.sig" -o aws.zip.sig')
        ->toContain("'-----BEGIN PGP PUBLIC KEY BLOCK-----'")->toContain('VALIDSIG FB5DB77FD5C118B80511ADA8A6310ACC4672475C ')
        ->not->toContain('unzip')->not->toContain('aws/install');

    $vito = Server::factory()->create(['name' => 'rebuilt', 'panel' => Panel::Vito, 'ip_address' => '203.0.113.7']);
    $install = new ReflectionMethod(VitoBackups::class, 'installStorageTool');

    Process::fake(fn () => Process::result("unsigned\n"));
    expect($install->invoke(app(VitoBackups::class), $vito, ['provider' => 's3']))->toStartWith('! The AWS CLI was not installed')->toContain('signature');

    // Unpacking and the installer of root come only after the check, inside its "then".
    Process::assertRan(fn ($process) => preg_match('/VALIDSIG [0-9A-F]{40} "; then\s+unzip -q aws\.zip\s+sudo \.\/aws\/install/', (string) $process->input) === 1);
});

test('a site without a file of its own is copied too, one whose files did not arrive is not', function () {
    standInPlan();
    $this->standIn->update(['panel' => Panel::Vito, 'vito_id' => 40, 'vito_status' => 'ready']);
    $capture = MigrationStep::query()->where('type', StepType::CaptureSetup)->where('site_id', $this->img->id)->first();
    $capture->fill(['status' => StepStatus::Done, 'meta' => ['measured' => ['files' => 12]]])->save();
    Process::fake(fn ($process) => Process::result(is_string($process->command) && str_contains($process->command, 'ssh -A') ? "SITE img.example files=0 release=\nCERTIFICATE img.example\nCOPIED\n" : 'archive'));

    $this->post(route('steps.run', $step = standInStep(StepType::CopyLive, 'stand in')));
    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('No file of img.example arrived');

    $capture->fill(['meta' => ['measured' => ['files' => 0]]])->save();
    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Done);
});
