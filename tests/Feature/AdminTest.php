<?php

use App\Enums\Mode;
use App\Enums\Provider;
use App\Models\Connection;
use App\Services\VitoAdmin;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Run an admin command and decode its JSON answer.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function admin(string $command, array $parameters = []): array
{
    $exitCode = Artisan::call("admin:{$command}", $parameters);

    return [$exitCode, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
}

/**
 * Vito with two projects; the second has no Dashboard plugin.
 */
function fakeVito(array $extra = []): void
{
    $attention = fn (array $items, array $stats) => ['urgent' => 0, 'todo' => count($items), 'items' => $items, 'stats' => $stats, 'versions' => [['name' => 'Vito', 'installed' => '4.3.0', 'latest' => '4.3.0', 'state' => 'current']], 'not_watched' => []];

    Http::fake([
        ...$extra,
        'vito.test/api/projects/1/attention' => Http::response($attention(
            [['area' => 'WordPress', 'level' => 'todo', 'title' => 'shop.example: 1 update', 'detail' => 'Akismet 5.4', 'server_id' => 10, 'server' => 'web-1', 'since' => null, 'url' => 'https://vito.test/servers?wordpress-overview=1']],
            [
                'Backups' => [['text' => 'All 2 sites backed up', 'what' => 'sites backed up', 'good' => 2, 'total' => 2, 'ok' => true, 'note' => '']],
                'Vito' => [['text' => 'All 7 plugins up to date', 'what' => 'plugins up to date', 'good' => 7, 'total' => 7, 'ok' => true, 'note' => '']],
            ],
        )),
        'vito.test/api/projects/2/attention' => Http::response(['message' => 'Not found'], 404),
        'vito.test/api/projects/1/servers/10/sites*' => Http::response(['data' => [
            ['id' => 51, 'domain' => 'shop.example', 'type' => 'laravel', 'user' => 'shop', 'path' => '/home/shop/shop.example', 'repository' => 'org/shop', 'branch' => 'main'],
            ['id' => 52, 'domain' => 'blog.example', 'type' => 'wordpress', 'user' => 'blog', 'path' => '/home/blog/blog.example'],
        ], 'links' => ['next' => null]]),
        'vito.test/api/projects/2/servers/20/sites*' => Http::response(['data' => [['id' => 61, 'domain' => 'other.example', 'type' => 'php-blank', 'user' => 'other']], 'links' => ['next' => null]]),
        'vito.test/api/projects/1/servers*' => Http::response(['data' => [['id' => 10, 'name' => 'web-1', 'ip' => '203.0.113.10']], 'links' => ['next' => null]]),
        'vito.test/api/projects/2/servers*' => Http::response(['data' => [['id' => 20, 'name' => 'web-2', 'ip' => '203.0.113.20']], 'links' => ['next' => null]]),
        'vito.test/api/projects*' => Http::response([['id' => 1, 'name' => 'Clients'], ['id' => 2, 'name' => 'Internal']]),
    ]);
}

beforeEach(function () {
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v']])->save();
    Cache::flush();
});

test('a new installation starts in migration mode, and the start page is the inventory there', function () {
    expect(Mode::current())->toBe(Mode::Migration);

    $this->get('/')->assertRedirect(route('inventory'));
    $this->get(route('inventory'))->assertOk()->assertSee('Inventory')->assertSee('Switch to admin mode');
});

test('switching to admin mode puts the migration behind the menu and makes the dashboard the start page', function () {
    fakeVito();

    $this->post(route('mode'), ['mode' => 'admin'])->assertRedirect(route('dashboard'));

    expect(Mode::current())->toBe(Mode::Admin);
    $this->get('/')->assertOk()
        ->assertSee('Needs attention')->assertSee('shop.example: 1 update')->assertSee('Akismet 5.4')
        ->assertSee('All 2 sites backed up')->assertSee('All 7 plugins up to date')
        ->assertSee('Not watched: Internal')
        ->assertSee('Ask the assistant')->assertSee('Move a site to another server')
        ->assertSee('web-2')->assertSee('203.0.113.20')
        ->assertSee('Switch to migration mode')->assertSee(route('plan.show'));

    // The overview is kept, so Vito is not asked on every visit; "Check again" asks anew.
    $this->get('/')->assertOk();
    Http::assertSentCount(7);
    $this->post(route('dashboard.refresh'))->assertRedirect(route('dashboard'));
    Http::assertSentCount(14);
});

test('the dashboard says when vito does not answer, and keeps no such answer', function () {
    Mode::Admin->activate();
    Http::fake(['vito.test/*' => Http::response('Bad Gateway', 502)]);

    $this->get('/')->assertOk()->assertSee('Vito does not answer (502)')->assertSee('Ask the assistant');
    expect(Cache::has(VitoAdmin::CACHE_KEY))->toBeFalse();
    // Asked three times before giving up.
    Http::assertSentCount(3);
});

test('a connection that failed for a moment is tried again', function () {
    fakeVito([
        'vito.test/api/projects?page=1' => Http::sequence()->push('Gateway Timeout', 504)->push([['id' => 1, 'name' => 'Clients'], ['id' => 2, 'name' => 'Internal']]),
    ]);

    [$exitCode, $answer] = admin('status');

    expect($exitCode)->toBe(0)->and($answer)->not->toHaveKey('error')->and($answer['counts']['projects'])->toBe(2);
});

test('the same figure of several projects is added up and written as the plugin writes it', function () {
    Http::fake([
        'vito.test/api/projects/*/servers*' => Http::response(['data' => [], 'links' => ['next' => null]]),
        'vito.test/api/projects/1/attention' => Http::response(['items' => [], 'stats' => ['Backups' => [['text' => '1 site backed up', 'what' => 'site backed up', 'good' => 1, 'total' => 1, 'ok' => true, 'note' => '']], 'Sites' => [['text' => 'All 3 online', 'what' => 'online', 'good' => 3, 'total' => 3, 'ok' => true, 'note' => '']], 'Vito' => [['text' => 'All 7 plugins up to date', 'what' => 'plugins up to date', 'good' => 7, 'total' => 7, 'ok' => true, 'note' => '']]]]),
        'vito.test/api/projects/2/attention' => Http::response(['items' => [], 'stats' => ['Backups' => [['text' => '15 of 16 sites backed up', 'what' => 'sites backed up', 'good' => 15, 'total' => 16, 'ok' => false, 'note' => '']], 'Sites' => [['text' => '1 online', 'what' => 'online', 'good' => 1, 'total' => 1, 'ok' => true, 'note' => '']], 'Vito' => [['text' => 'All 7 plugins up to date', 'what' => 'plugins up to date', 'good' => 7, 'total' => 7, 'ok' => true, 'note' => '']]]]),
        'vito.test/api/projects*' => Http::response([['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']]),
    ]);

    $stats = app(VitoAdmin::class)->overview()['stats'];

    expect(array_column($stats['Backups'], 'text'))->toBe(['16 of 17 sites backed up'])
        ->and(array_column($stats['Sites'], 'text'))->toBe(['All 4 online'])
        // Vito and its plugins are the same in every project.
        ->and(array_column($stats['Vito'], 'text'))->toBe(['All 7 plugins up to date']);
});

test('admin:status tells what needs attention, and admin:sites finds a site with its cron jobs and workers', function () {
    fakeVito([
        'vito.test/api/projects/1/servers/10/cron-jobs*' => Http::response(['data' => [['id' => 5, 'user' => 'shop', 'frequency' => '* * * * *', 'command' => 'php8.5 /home/shop/shop.example/artisan schedule:run', 'status' => 'ready'], ['id' => 6, 'user' => 'blog', 'frequency' => '0 3 * * *', 'command' => 'wp cron', 'status' => 'ready']], 'links' => ['next' => null]]),
        'vito.test/api/projects/1/servers/10/workers*' => Http::response(['data' => [['id' => 7, 'name' => 'horizon', 'user' => 'shop', 'site_id' => 51, 'command' => 'php8.5 artisan horizon', 'numprocs' => 1, 'status' => 'running']], 'links' => ['next' => null]]),
    ]);

    [$exitCode, $answer] = admin('status');

    expect($exitCode)->toBe(0)
        ->and($answer['counts'])->toBe(['projects' => 2, 'servers' => 2, 'sites' => 3])
        ->and($answer['needs_attention'][0]['title'])->toBe('shop.example: 1 update')
        ->and($answer['projects_without_dashboard_plugin'])->toBe(['Internal']);

    [$exitCode, $answer] = admin('sites', ['domain' => 'Shop.example']);

    expect($exitCode)->toBe(0)
        ->and($answer)->server->toBe('web-1')->ip->toBe('203.0.113.10')
        ->and($answer['site'])->user->toBe('shop')->repository->toBe('org/shop')
        ->and(array_column($answer['cron_jobs'], 'id'))->toBe([5])
        ->and(array_column($answer['workers'], 'name'))->toBe(['horizon']);

    [$exitCode, $answer] = admin('sites', ['domain' => 'nope.example']);

    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('Vito has no site "nope.example"')->toContain('blog.example, other.example, shop.example');
});

test('admin:cron adds a cron job as the user of the site, once', function () {
    $jobs = [];
    fakeVito([
        'vito.test/api/projects/1/servers/10/cron-jobs*' => function ($request) use (&$jobs) {
            if ($request->method() === 'POST') {
                $jobs[] = ['id' => 9, ...$request->data(), 'status' => 'creating'];

                return Http::response(end($jobs), 201);
            }

            return Http::response(['data' => $jobs, 'links' => ['next' => null]]);
        },
    ]);

    [$exitCode, $answer] = admin('cron', ['domain' => 'shop.example', '--add' => 'php8.5 /home/shop/shop.example/artisan schedule:run']);

    expect($exitCode)->toBe(0)->and($answer['added'])->toMatchArray(['user' => 'shop', 'frequency' => '* * * * *']);

    // Asked twice, it is not added twice.
    [, $answer] = admin('cron', ['domain' => 'shop.example', '--add' => 'php8.5 /home/shop/shop.example/artisan schedule:run']);

    expect($answer)->toHaveKey('already_there')->and($jobs)->toHaveCount(1);

    [$exitCode, $answer] = admin('cron', ['domain' => 'shop.example', '--add' => 'x', '--every' => 'hourly']);

    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('five fields');
});

test('admin:worker adds a worker for the site that supervisor keeps running', function () {
    fakeVito([
        'vito.test/api/projects/1/servers/10/workers/51' => Http::response(['id' => 12, 'name' => 'shop-work', 'user' => 'shop', 'command' => 'php8.5 artisan queue:work', 'numprocs' => 2, 'status' => 'creating'], 201),
        'vito.test/api/projects/1/servers/10/workers*' => Http::response(['data' => [], 'links' => ['next' => null]]),
    ]);

    [$exitCode, $answer] = admin('worker', ['domain' => 'shop.example', '--add' => 'php8.5 artisan queue:work', '--processes' => 2]);

    expect($exitCode)->toBe(0)->and($answer['added'])->toMatchArray(['user' => 'shop', 'numprocs' => 2]);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), 'workers/51')
        && $request['user'] === 'shop' && $request['numprocs'] === 2 && $request['auto_restart'] === true);
});

test('admin:deploy starts a deployment and waits until it is through', function () {
    $polls = 0;
    fakeVito([
        'vito.test/api/projects/1/servers/10/sites/51/deployments/42' => function () use (&$polls) {
            return Http::response(['id' => 42, 'status' => ++$polls < 2 ? 'deploying' : 'finished', 'commit_id' => 'abcdef1234567']);
        },
        'vito.test/api/projects/1/servers/10/sites/51/deployments' => Http::response(['id' => 42, 'status' => 'deploying', 'commit_id' => 'abcdef1234567'], 201),
    ]);

    [$exitCode, $answer] = admin('deploy', ['domain' => 'shop.example']);

    expect($exitCode)->toBe(0)->and($answer)->toMatchArray(['deployment' => 42, 'status' => 'finished', 'commit' => 'abcdef1']);

    // A site without a repository has nothing to deploy.
    [$exitCode, $answer] = admin('deploy', ['domain' => 'blog.example']);

    expect($exitCode)->toBe(1)->and($answer['error'])->toContain('no repository');
});

test('admin:mode switches the mode', function () {
    [, $answer] = admin('mode', ['mode' => 'admin']);
    expect($answer['mode'])->toBe('admin')->and(Mode::current())->toBe(Mode::Admin);

    [$exitCode] = admin('mode', ['mode' => 'other']);
    expect($exitCode)->toBe(1);
});
