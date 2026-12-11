<?php

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\StepType;
use App\Models\Connection;
use App\Models\MigrationPlan;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\Site;
use App\Services\PlanBuilder;
use Illuminate\Support\Facades\Http;

/**
 * Three SpinupWP servers a, b and c with one site each.
 *
 * @return array{0: Server, 1: Server, 2: Server}
 */
function threeServers(): array
{
    return collect(['a', 'b', 'c'])->map(function (string $name) {
        $server = Server::factory()->create(['name' => $name]);
        Site::factory()->on($server)->create(['domain' => "{$name}.example"]);

        return $server;
    })->all();
}

/**
 * The site moves of a plan as "domain: from>to" in plan order.
 *
 * @return list<string>
 */
function moves(MigrationPlan $plan): array
{
    return $plan->steps()->whereNotNull('site_id')->with(['site', 'sourceServer', 'targetServer'])->get()->unique('group_key')
        ->map(fn (MigrationStep $step) => "{$step->site->domain}: {$step->sourceServer->name}>{$step->targetServer->name}")
        ->values()
        ->all();
}

test('restoring in place brings every site back to its own machine', function () {
    [$a, $b, $c] = threeServers();

    $plan = (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$a, $b, $c]));

    expect(moves($plan))->toBe([
        'a.example: a>b',
        'a.example: b>a',
        'b.example: b>a',
        'b.example: a>b',
        'c.example: c>b',
        'c.example: b>c',
    ]);

    Site::query()->each(fn (Site $site) => expect($site->target_server_id)->toBe($site->origin_server_id));
});

test('rotating moves most sites once and shifts them to the machine freed before', function () {
    [$a, $b, $c] = threeServers();

    $plan = (new PlanBuilder)->build(PlanStrategy::Rotate, collect([$a, $b, $c]));

    expect(moves($plan))->toBe([
        'a.example: a>b',
        'a.example: b>a',
        'b.example: b>a',
        'c.example: c>b',
        'b.example: a>c',
    ]);

    expect(Site::query()->orderBy('domain')->get()->map(fn (Site $site) => $site->targetServer->name)->all())->toBe(['a', 'c', 'b']);
});

test('between two spinupwp servers the panel moves the site, and vito sites are created from here', function () {
    [$a, $b] = threeServers();

    $plan = (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$a, $b]));
    $types = fn (string $group) => $plan->steps->where('group_title', $group)->pluck('type')->all();

    expect($types('a.example: a → b'))->toBe([StepType::MoveInPanel, StepType::VerifyMove, StepType::SwitchDns])
        ->and($types('a.example: b → a'))->toBe([StepType::CreateSite, StepType::CopyData, StepType::ConfigureSite, StepType::VerifySite, StepType::SwitchDns, StepType::EnableSsl]);
});

test('a server is only recycled after its sites were moved away, and sites reach it only afterwards', function () {
    [$a, $b] = threeServers();

    $plan = (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$a, $b]));
    $steps = $plan->steps;

    $rebuildOfA = $steps->firstWhere(fn (MigrationStep $step) => $step->type === StepType::RebuildServer && $step->target_server_id === $a->id);
    $lastMoveAway = $steps->last(fn (MigrationStep $step) => $step->source_server_id === $a->id && $step->source_panel === Panel::SpinupWp);
    $firstMoveBack = $steps->firstWhere(fn (MigrationStep $step) => $step->site_id !== null && $step->target_server_id === $a->id);

    expect($lastMoveAway->position)->toBeLessThan($rebuildOfA->position)
        ->and($firstMoveBack->position)->toBeGreaterThan($rebuildOfA->position)
        ->and($firstMoveBack->target_panel)->toBe(Panel::Vito);
});

test('the old copy is only removed when its server stays in use', function () {
    [$a, $b] = threeServers();

    $plan = (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$a, $b]));

    $removals = $plan->steps->where('type', StepType::RemoveOldSite);

    expect($removals)->toHaveCount(1)
        ->and($removals->first()->sourceServer->name)->toBe('a')
        ->and($removals->first()->source_panel)->toBe(Panel::Vito);
});

test('the form suggests emptying the least used server onto the one with the most free space', function () {
    [$a, $b, $c] = threeServers();
    $a->update(['disk_used' => 30_000_000_000]);
    $b->update(['disk_used' => 10_000_000_000]);
    $c->update(['disk_used' => 20_000_000_000, 'disk_total' => 160_000_000_000]);

    $this->get(route('plan.show'))
        ->assertOk()
        ->assertViewHas('servers', fn ($servers) => $servers->pluck('name')->all() === ['b', 'c', 'a']);
});

test('a plan is created from the form in the chosen order', function () {
    [$a, $b, $c] = threeServers();

    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();
    Http::fake(['vito.test/api/projects*' => Http::response(['data' => [['id' => 3, 'name' => 'Clients'], ['id' => 4, 'name' => 'Internal']], 'links' => ['next' => null]])]);

    $this->get(route('plan.show'))->assertOk()->assertSee('Pick a project')->assertSee('Internal');

    $this->post(route('plan.store'), ['strategy' => 'in_place', 'servers' => [$a->id, $b->id], 'order' => [$a->id => 1, $b->id => 2]])
        ->assertSessionHasErrors('vito_project');

    $this->post(route('plan.store'), [
        'strategy' => 'in_place',
        'vito_project' => 4,
        'servers' => [$a->id, $b->id, $c->id],
        'order' => [$a->id => 3, $b->id => 1, $c->id => 2],
    ])->assertRedirect(route('plan.show'));

    expect(moves($plan = MigrationPlan::query()->sole())[0])->toBe('b.example: b>c')
        ->and($plan)->vito_project_id->toBe(4)->vito_project_name->toBe('Internal');

    $this->get(route('plan.show'))->assertOk()->assertSee('Free up b')->assertSee('Recycle b into a Vito server');
});

test('a plan needs at least two spinupwp servers', function () {
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();
    Http::fake(['vito.test/api/projects*' => Http::response(['data' => [['id' => 3, 'name' => 'Clients']], 'links' => ['next' => null]])]);

    $server = Server::factory()->create();
    $onVito = Server::factory()->onVito()->create();

    $this->post(route('plan.store'), ['strategy' => 'rotate', 'vito_project' => 3, 'servers' => [$server->id], 'order' => [$server->id => 1]])
        ->assertSessionHasErrors('servers');

    $this->post(route('plan.store'), ['strategy' => 'rotate', 'vito_project' => 3, 'servers' => [$server->id, $onVito->id], 'order' => [$server->id => 1, $onVito->id => 2]])
        ->assertSessionHasErrors('servers.1');

    expect(MigrationPlan::query()->count())->toBe(0);
});

test('with a vito server to park on, sites go straight to vito and no server is doubled up on its old panel', function () {
    [$a, $b] = threeServers();
    $a->update(['panel' => Panel::Forge, 'forge_id' => 5, 'forge_organization' => 'acme', 'spinupwp_id' => null]);
    $vito = Server::factory()->onVito()->create(['name' => 'v']);

    $plan = (new PlanBuilder)->build(PlanStrategy::InPlace, collect([$a, $b]), $vito);

    expect(moves($plan))->toBe([
        'a.example: a>v',
        'a.example: v>a',
        'b.example: b>a',
        'b.example: a>b',
    ]);

    expect($plan->steps->where('type', StepType::CreateSite)->pluck('target_panel')->unique()->all())->toBe([Panel::Vito])
        ->and($plan->steps->firstWhere('type', StepType::RemoveFromPanel)->source_panel)->toBe(Panel::Forge);
});

test('rotating with a parking server moves the parked sites to the last freed machine', function () {
    [$a, $b] = threeServers();
    $vito = Server::factory()->onVito()->create(['name' => 'v']);

    $plan = (new PlanBuilder)->build(PlanStrategy::Rotate, collect([$a, $b]), $vito);

    expect(moves($plan))->toBe(['a.example: a>v', 'b.example: b>a', 'a.example: v>b']);
});

test('one server is enough for a plan when a vito server is chosen to park on', function () {
    $server = Server::factory()->create(['panel' => Panel::Forge]);
    $vito = Server::factory()->onVito()->create();
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();
    Http::fake(['vito.test/api/projects*' => Http::response(['data' => [['id' => 3, 'name' => 'Clients']], 'links' => ['next' => null]])]);

    $this->post(route('plan.store'), ['strategy' => 'in_place', 'vito_project' => 3, 'parking' => $vito->id, 'servers' => [$server->id], 'order' => [$server->id => 1]])
        ->assertSessionHasNoErrors();

    expect(MigrationPlan::query()->count())->toBe(1);
});

test('discarding a plan leaves the inventory alone', function () {
    [$a, $b] = threeServers();
    (new PlanBuilder)->build(PlanStrategy::Rotate, collect([$a, $b]));

    $this->delete(route('plan.destroy'))->assertRedirect(route('plan.show'));

    expect(MigrationStep::query()->count())->toBe(0)->and(Site::query()->count())->toBe(3);
});
