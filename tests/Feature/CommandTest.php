<?php

use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Models\Connection;
use App\Models\MigrationPlan;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use App\Services\PlanBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/**
 * Run a migrator command and decode its JSON answer.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function migrator(string $command, array $parameters = []): array
{
    $exitCode = Artisan::call("migrator:{$command}", $parameters);

    return [$exitCode, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
}

beforeEach(function () {
    $this->a = Server::factory()->create(['name' => 'a']);
    $this->b = Server::factory()->create(['name' => 'b']);
    $this->site = Site::factory()->on($this->a)->create(['domain' => 'a.example']);
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();
});

test('a plan is created from the command line with servers and project given by name', function () {
    Http::fake(['vito.test/api/projects*' => Http::response([['id' => 3, 'name' => 'Clients'], ['id' => 4, 'name' => 'Internal']])]);

    [$exitCode, $answer] = migrator('plan:create', ['servers' => ['b', 'a'], '--project' => 'internal', '--strategy' => 'rotate']);

    expect($exitCode)->toBe(0)
        ->and($answer)->vito_project->toBe('Internal')->rounds->toBe(['Free up b', 'Move everything on a to Vito', 'Move the sites parked on b to a', 'Set up backups in Vito'])
        ->and(MigrationPlan::query()->sole())->vito_project_id->toBe(4)->strategy->toBe(PlanStrategy::Rotate);

    [$exitCode, $answer] = migrator('plan:create', ['servers' => ['a', 'b'], '--project' => 'Clients']);

    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('--replace');
});

test('creating a plan without a known project lists the projects to pick from', function () {
    Http::fake(['vito.test/api/projects*' => Http::response([['id' => 3, 'name' => 'Clients']])]);

    [$exitCode, $answer] = migrator('plan:create', ['servers' => ['a', 'b']]);

    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('Projects: Clients');
});

test('the plan lists what can be worked on next, with commands for steps done by hand', function () {
    (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$this->a, $this->b]));

    [, $answer] = migrator('plan', ['--next' => true]);

    expect(array_column($answer['next'], 'label'))->toBe([
        'Move the site with "Move Site" in SpinupWP',
        'Back up the server configuration',
        'Create site and database on the target',
        'Back up the server configuration',
        'Set up daily backups of every site in Vito',
    ]);

    $backup = MigrationStep::query()->where('type', StepType::BackupConfig)->first();
    [, $answer] = migrator('step', ['id' => $backup->id]);

    expect($answer)->how->toContain('by hand')->commands->toContain('sudo bash config-backup.sh');
});

test('a destructive step does not run from the command line without the exact confirmation', function () {
    Http::fake();
    (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$this->a, $this->b]));
    $rebuild = MigrationStep::query()->where('type', StepType::RebuildServer)->where('target_server_id', $this->a->id)->first();

    [$exitCode, $answer] = migrator('step', ['id' => $rebuild->id, '--run' => true, '--confirm' => 'yes']);

    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('--confirm="a"')
        ->and($rebuild->refresh()->status)->toBe(StepStatus::Pending);
    Http::assertNothingSent();
});

test('open setup is listed and taken on from the command line', function () {
    SetupItem::query()->create(['server_id' => $this->a->id, 'site_id' => $this->site->id, 'key' => 'page_cache', 'support' => 'unsupported', 'detail' => 'Cached for 1d']);
    SetupItem::query()->create(['server_id' => $this->a->id, 'site_id' => $this->site->id, 'key' => 'php', 'support' => 'automatic']);

    [, $answer] = migrator('setup');
    expect($answer)->open->toBe(1)->and(array_keys($answer['kinds']))->toBe(['page_cache']);

    [$exitCode, $answer] = migrator('setup', ['--take-on' => true]);
    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('--site, --server or --kind');

    [, $answer] = migrator('setup', ['--site' => 'a.example', '--kind' => 'page_cache', '--take-on' => true]);
    expect($answer)->changed->toBe(1)->open->toBe(0)
        ->and($answer['kinds']['page_cache']['uses'][0]['state'])->toBe('taken on by hand');
});

test('settings are changed and accounts renamed from the command line without printing secrets', function () {
    Http::fake(['api.hetzner.cloud/*' => Http::response(['servers' => [], 'meta' => ['pagination' => ['total_entries' => 2]]])]);
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'Default', 'token' => 'secret-token']]]])->save();

    [$exitCode, $answer] = migrator('connect', ['provider' => 'hetzner', '--set' => ['image=ubuntu-26.04'], '--rename-account' => 'Default=Clients']);

    expect($exitCode)->toBe(0)
        ->and($answer)->status->toBe('ok')->accounts->toBe(['Clients'])
        ->and($answer['settings']['image'])->toBe('ubuntu-26.04')
        ->and(json_encode($answer))->not->toContain('secret-token')
        ->and(Connection::for(Provider::Hetzner)->accounts()[0]['token'])->toBe('secret-token');
});

test('status and inventory answer in json', function () {
    [$exitCode, $status] = migrator('status');
    [, $inventory] = migrator('inventory', ['--server' => 'a']);

    expect($exitCode)->toBe(0)
        ->and($status['inventory']['sites'])->toBe(1)
        ->and($inventory['servers'][0])->name->toBe('a')
        ->and($inventory['servers'][0]['sites'][0]['domain'])->toBe('a.example');
});
