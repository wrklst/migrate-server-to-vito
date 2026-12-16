<?php

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Enums\StepType;
use App\Exceptions\StepBlocked;
use App\Models\Connection;
use App\Models\MigrationPlan;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Models\Site;
use App\Services\Clients\VitoClient;
use App\Services\DatabaseClients;
use App\Services\DatabaseMove;
use App\Services\PlanBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Connection::for(Provider::Forge)->fill(['credentials' => ['token' => 'f', 'ssh_user' => 'forge']])->save();
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'v', 'ssh_user' => 'vito']])->save();
    $this->old = Server::factory()->create(['name' => 'old', 'panel' => Panel::Forge, 'ip_address' => '203.0.113.1']);
    $this->new = Server::factory()->create(['name' => 'new', 'panel' => Panel::Vito, 'ip_address' => '203.0.113.9']);
});

/**
 * What the two servers answer, by what they are asked.
 *
 * @param  array<string, string>  $overrides  Facts of the source.
 */
function mysqlServers(array $overrides = [], string $onTarget = '0'): void
{
    $facts = ['version' => '8.4.13', 'log_bin' => '1', 'server_id' => '1', 'bytes' => (string) (15 * 1024 ** 3), 'databases' => '147', 'other_engines' => '0', 'clone' => '0', ...$overrides];

    Process::fake(function ($process) use ($facts, $onTarget) {
        $input = (string) $process->input;

        return Process::result(match (true) {
            str_contains($input, 'FACT version') => "ACCOUNT ok\n".collect($facts)->map(fn ($value, $name) => "FACT {$name} {$value}")->implode("\n"),
            str_contains($input, 'CRED $(') => "ACCOUNT ok\nCRED ".base64_encode('forge').' '.base64_encode('s3cretPass'),
            str_contains($input, 'count(distinct table_schema)') => $onTarget,
            str_contains($input, 'SHOW REPLICA STATUS') && str_contains($input, 'grep -c') => '0',
            str_contains($input, 'clone_valid_donor_list') => 'VERSION 8.4.13-0ubuntu0.26.04.1',
            str_contains($input, 'performance_schema.clone_status') => 'Completed mysql-bin.000002 95850',
            str_contains($input, 'SET GLOBAL super_read_only = ON; SHOW BINARY LOG STATUS') => "ACCOUNT ok\nmysql-bin.000002\t256112",
            str_contains($input, 'SOURCE_POS_WAIT') => "3\n",
            default => "ACCOUNT ok\n",
        });
    });
}

test('where the binary log is off the owner is told what to run, and nothing is copied', function () {
    mysqlServers(['log_bin' => '0']);

    expect(fn () => (new DatabaseMove)->start($this->old, Panel::Forge, '10.0.0.5', $this->new, '10.0.0.9', ['/home/forge/app.example/.env']))
        ->toThrow(StepBlocked::class, 'restarts MySQL');

    expect(DatabaseMove::enableBinaryLog())->toContain('skip-log-bin')->toContain('log_bin = mysql-bin')->toContain('systemctl restart mysql');
    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, 'CLONE INSTANCE'));
});

test('a target that holds databases is never overwritten, and tables a clone would empty stop the move', function () {
    mysqlServers(onTarget: '3');
    expect(fn () => (new DatabaseMove)->start($this->old, Panel::Forge, '10.0.0.5', $this->new, '10.0.0.9', ['/home/forge/app.example/.env']))
        ->toThrow(StepBlocked::class, 'holds 3 databases already');
    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, 'CLONE INSTANCE'));

    mysqlServers(['other_engines' => '4']);
    expect(fn () => (new DatabaseMove)->start($this->old, Panel::Forge, '10.0.0.5', $this->new, '10.0.0.9', ['/home/forge/app.example/.env']))
        ->toThrow(StepBlocked::class, 'not InnoDB');
});

test('the target is filled from the source, gets its root back for vito and follows without taking writes', function () {
    mysqlServers();

    $lines = (new DatabaseMove)->start($this->old, Panel::Forge, '10.0.0.5', $this->new, '10.0.0.9', ['/home/forge/app.example/.env']);

    expect(implode("\n", $lines))->toContain('The clone plugin was loaded on old; MySQL was not restarted')
        ->toContain('147 databases (15 GB) of old were copied to new')->toContain('Nothing was stopped on old')
        ->toContain('follows old from mysql-bin.000002:95850')
        // The password is in no line a person reads.
        ->not->toContain('s3cretPass');

    // On the source: as the account of an application, found on the server by what it may do.
    Process::assertRan(fn ($process) => str_contains($process->command, 'forge@203.0.113.1') && str_contains((string) $process->input, "'/home/forge/app.example/.env'") && str_contains((string) $process->input, 'BACKUP_ADMIN') && str_contains((string) $process->input, 'INSTALL PLUGIN clone'));
    // On the target: an ID of its own, only this donor, the copy, root through the socket, then following read-only.
    Process::assertRan(fn ($process) => str_contains($process->command, 'vito@203.0.113.9') && str_contains((string) $process->input, 'server_id = '.(1000 + $this->new->id)) && str_contains((string) $process->input, "clone_valid_donor_list = '10.0.0.5:3306'"));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "CLONE INSTANCE FROM 'forge'@'10.0.0.5':3306 IDENTIFIED BY 's3cretPass';"));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket;") && str_contains((string) $process->input, 'rm -f /etc/mysql/mysql.conf.d/zz-vito-migrator-init.cnf'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'SET GLOBAL super_read_only = ON; CHANGE REPLICATION SOURCE TO') && str_contains((string) $process->input, "SOURCE_LOG_FILE='mysql-bin.000002', SOURCE_LOG_POS=95850") && str_contains((string) $process->input, 'START REPLICA;'));
});

test('taking over freezes the source for accounts with SUPER too, waits for the target and only then makes it writable', function () {
    mysqlServers();

    expect((new DatabaseMove)->takeOver($this->old, Panel::Forge, $this->new, ['/home/forge/app.example/.env']))->toBeFloat();

    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'SET GLOBAL super_read_only = ON; SHOW BINARY LOG STATUS'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "SOURCE_POS_WAIT('mysql-bin.000002', 256112, 60)"));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, 'STOP REPLICA; RESET REPLICA ALL; SET GLOBAL super_read_only = OFF; SET GLOBAL read_only = OFF;'));
});

test('a target that does not catch up does not take over, and the source takes writes again', function () {
    $ran = [];
    Process::fake(function ($process) use (&$ran) {
        $input = (string) $process->input;
        $ran[] = $input;

        return Process::result(match (true) {
            str_contains($input, 'SHOW BINARY LOG STATUS') => "ACCOUNT ok\nmysql-bin.000002\t256112",
            str_contains($input, 'SOURCE_POS_WAIT') => '-1',
            default => "ACCOUNT ok\n",
        });
    });

    expect(fn () => (new DatabaseMove)->takeOver($this->old, Panel::Forge, $this->new, ['/home/forge/app.example/.env']))
        ->toThrow(RuntimeException::class, 'old takes writes again; the move did not happen');

    expect(collect($ran)->contains(fn (string $input) => str_contains($input, 'STOP REPLICA')))->toBeFalse()
        ->and(collect($ran)->last())->toContain('SET GLOBAL super_read_only = OFF; SET GLOBAL read_only = OFF');
});

test('every address that talks to the database is known before it moves', function () {
    Process::fake(fn () => Process::result("ACCOUNT ok\nCLIENT 127.0.0.1 482668\nCLIENT localhost 298\nCLIENT 10.0.0.4 121\nCLIENT 10.0.0.6 1\n"));

    // The server itself does not count; another server that reads and writes here does.
    expect((new DatabaseMove)->clients($this->old, Panel::Forge, ['/home/forge/app.example/.env']))->toBe(['10.0.0.4' => 121, '10.0.0.6' => 1]);
});

test('applications that name the database server are found by any setting that holds its address', function () {
    $site = Site::factory()->on($this->old)->create(['domain' => 'app.example', 'site_user' => 'forge', 'php_version' => '8.4']);
    Process::fake(fn () => Process::result("CLIENT app.example /home/forge/app.example/.env /home/forge/app.example/current forge php8.4 yes DB_HOST,DB_HOST_PULSE,\n"));

    $clients = (new DatabaseClients)->find($this->old, Panel::Forge, ['127.0.0.1', 'localhost', '10.0.0.5']);

    expect($clients)->toHaveCount(1)->and($clients[0])->toMatchArray(['domain' => 'app.example', 'app' => '/home/forge/app.example/current', 'php' => 'php8.4', 'keys' => ['DB_HOST', 'DB_HOST_PULSE'], 'cached' => true]);
    // Only settings that name the database server: REDIS_HOST, MEMCACHED_HOST and MAIL_HOST hold 127.0.0.1 too, and
    // a rehearsal showed them being sent to the new database server along with it.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "grep -E '^([A-Z0-9_]*_)?(DB|DATABASE|MYSQL|MARIADB)(_[A-Z0-9]+)*_HOST(_[A-Z0-9_]+)?='") && str_contains((string) $process->input, '127\.0\.0\.1|localhost|10\.0\.0\.5')
        && str_contains((string) $process->input, "look 'app.example' '/home/forge/app.example' 'forge' 'php8.4'"));
});

test('the new address is built into a second configuration cache first, and put in place in one step', function () {
    $clients = [['domain' => 'app.example', 'env' => '/home/forge/app.example/.env', 'app' => '/home/forge/app.example/current', 'user' => 'forge', 'php' => 'php8.4', 'keys' => ['DB_HOST', 'DB_HOST_PULSE'], 'cached' => true]];
    $apps = new DatabaseClients;

    Process::fake(fn () => Process::result("PREPARED app.example\n"));
    $apps->prepare($this->old, Panel::Forge, $clients, '10.0.0.9');
    // The running application keeps its cache: the new one is written to another file.
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "env DB_HOST='10.0.0.9' DB_HOST_PULSE='10.0.0.9' APP_CONFIG_CACHE='/home/forge/app.example/current'/bootstrap/cache/config.vito-migrator.php php8.4 artisan config:cache")
        && ! str_contains((string) $process->input, 'sed -i'));

    Process::fake(fn () => Process::result("FAILED app.example\n"));
    expect(fn () => $apps->prepare($this->old, Panel::Forge, $clients, '10.0.0.9'))->toThrow(RuntimeException::class, 'Nothing was changed');

    Process::fake(fn () => Process::result("SWITCHED app.example\n"));
    expect($apps->switch($this->old, Panel::Forge, $clients, '10.0.0.9'))->toBe(['app.example']);
    Process::assertRan(function ($process) {
        $input = (string) $process->input;

        // .env for the next deployment, the cache for now, PHP reloaded as the panel user may, then the workers.
        return str_contains($input, "sed -i --follow-symlinks -E 's/^(DB_HOST|DB_HOST_PULSE)=.*/\\1=10.0.0.9/' '/home/forge/app.example/.env'")
            && str_contains($input, "mv -f '/home/forge/app.example/current'/bootstrap/cache/config.vito-migrator.php '/home/forge/app.example/current'/bootstrap/cache/config.php")
            && str_contains($input, 'sudo -n service php8.4-fpm reload') && str_contains($input, 'artisan horizon:terminate')
            && strpos($input, 'mv -f') < strpos($input, 'fpm reload') && strpos($input, 'fpm reload') < strpos($input, 'horizon:terminate');
    });
});

test('a server with live sites that keep their data in its mysql gets the databases moved first and back last', function () {
    $standIn = Server::factory()->create(['name' => 'stand-in', 'panel' => Panel::Vito, 'vito_id' => 40, 'ip_address' => '203.0.113.8', 'hetzner_id' => 9, 'hetzner_project' => 'p1']);
    $this->old->update(['hetzner_id' => 5, 'hetzner_project' => 'p1']);
    $app = Site::factory()->on($this->old)->create(['domain' => 'app.example', 'site_user' => 'forge', 'forge_id' => 7, 'is_wordpress' => false, 'database_name' => 'app']);

    (new PlanBuilder)->build(PlanStrategy::OfflineVolume, collect([$this->old]), $standIn, ['id' => 3, 'name' => 'Clients'], collect([$app]));
    $titles = MigrationStep::query()->orderBy('position')->pluck('group_title')->unique()->values()->all();
    $out = MigrationStep::query()->where('group_title', 'Move the databases of old to stand-in')->orderBy('position')->get();
    $back = MigrationStep::query()->where('group_title', 'Bring the databases back from stand-in to old')->orderBy('position')->get();

    expect($out->map->type->all())->toBe([StepType::ReplicateDatabase, StepType::SwitchDatabase])
        ->and($out[0])->source_server_id->toBe($this->old->id)->target_server_id->toBe($standIn->id)
        ->and($back[0])->source_server_id->toBe($standIn->id)->target_server_id->toBe($this->old->id)
        // Out before any site goes to the stand-in; back after the server is rebuilt and before the site returns.
        ->and(array_search('Move the databases of old to stand-in', $titles))->toBeLessThan(array_search('app.example: stand in on stand-in', $titles))
        ->and(array_search('Bring the databases back from stand-in to old', $titles))->toBeGreaterThan(array_search('Take old offline and rebuild it as a Vito server', $titles))
        ->and(array_search('Bring the databases back from stand-in to old', $titles))->toBeLessThan(array_search('app.example: restore on old and come back from stand-in', $titles));
});

test('only settings of the database are taken for its address, and an address inside a connection string stops the move', function () {
    $pattern = '/^([A-Z0-9_]*_)?(DB|DATABASE|MYSQL|MARIADB)(_[A-Z0-9]+)*_HOST(_[A-Z0-9_]+)?=/';

    expect(collect(['DB_HOST=', 'DB_HOST_PULSE=', 'TENANT_DB_HOST=', 'DB_READ_HOST=', 'MYSQL_HOST=', 'DATABASE_HOST='])->every(fn ($line) => preg_match($pattern, $line) === 1))->toBeTrue()
        ->and(collect(['REDIS_HOST=', 'MEMCACHED_HOST=', 'MAIL_HOST=', 'HORIZON_REDIS_HOST=', 'REVERB_HOST=', 'PUSHER_HOST=', 'SESSION_DOMAIN=', 'DBIP_HOST='])->contains(fn ($line) => preg_match($pattern, $line) === 1))->toBeFalse();

    Site::factory()->on($this->old)->create(['domain' => 'app.example', 'site_user' => 'forge', 'php_version' => '8.4']);
    Process::fake(fn () => Process::result("URL app.example\n"));

    expect(fn () => (new DatabaseClients)->find($this->old, Panel::Forge, ['127.0.0.1']))->toThrow(RuntimeException::class, 'inside a connection string');
});

test('the target runs with the settings of the source before it takes over, and is only restarted while it follows', function () {
    $answer = 'SETTINGS written';
    Process::fake(function ($process) use (&$answer) {
        return Process::result(str_contains((string) $process->input, "concat('SET '")
            ? "ACCOUNT ok\nSET max_connections=500\nSET innodb_buffer_pool_size=42949672960\nSET sql_mode=STRICT_TRANS_TABLES,NO_ZERO_DATE\nSET skip_name_resolve=ON\nSET datadir=/elsewhere\n"
            : $answer."\n");
    });
    $carry = fn () => (new DatabaseMove)->carrySettings($this->old, Panel::Forge, $this->new, ['/home/forge/app.example/.env']);

    expect($carry())->toBeTrue();
    Process::assertRan(fn ($process) => str_contains($process->command, 'vito@203.0.113.9') && str_contains((string) $process->input, "\nmax_connections = 500\n")
        && str_contains((string) $process->input, 'sql_mode = "STRICT_TRANS_TABLES,NO_ZERO_DATE"') && str_contains((string) $process->input, 'POOL=42949672960')
        // Where files lie is not taken over, a restart asks for a replica first, and read-only is said again after it.
        && ! str_contains((string) $process->input, 'datadir') && str_contains((string) $process->input, "grep -q 'Source_Host:'")
        && strrpos((string) $process->input, 'super_read_only = ON') > strpos((string) $process->input, 'systemctl restart mysql'));

    $answer = 'SETTINGS present';
    expect($carry())->toBeFalse();
    $answer = 'SETTINGS refused';
    expect($carry)->toThrow(RuntimeException::class, 'runs with its own again');
    $answer = 'SETTINGS busy';
    expect($carry)->toThrow(RuntimeException::class, 'is not restarted');

    // Without an answer of the source nothing is written.
    Process::fake(fn () => Process::result("ACCOUNT ok\n"));
    expect($carry)->toThrow(RuntimeException::class, 'could not be read');

    $runner = (string) file_get_contents(app_path('Services/StepRunner.php'));
    expect(strpos($runner, 'carrySettings('))->toBeLessThan(strpos($runner, '$move->takeOver('));
});

test('the way to the new address is open and proven before a configuration is built with it', function () {
    $answer = "REACHES\n";
    Process::fake(function () use (&$answer) {
        return Process::result($answer);
    });

    expect(app(DatabaseClients::class)->reaches($this->old, Panel::Forge, '10.0.0.9'))->toBeTrue();
    Process::assertRan(fn ($process) => str_contains($process->command, 'forge@203.0.113.1') && str_contains((string) $process->input, "/dev/tcp/''10.0.0.9''/3306"));
    $answer = '';
    expect(app(DatabaseClients::class)->reaches($this->old, Panel::Forge, '10.0.0.9'))->toBeFalse();

    // An application that asks its database when it starts could not be prepared otherwise.
    $runner = (string) file_get_contents(app_path('Services/StepRunner.php'));
    $step = substr($runner, (int) strpos($runner, 'private function switchDatabase('));
    expect(strpos($step, 'allowPortFrom('))->toBeLessThan(strpos($step, '$apps->reaches('))
        ->and(strpos($step, '$apps->reaches('))->toBeLessThan(strpos($step, '$apps->prepare('))
        ->and(strpos($step, '$apps->prepare('))->toBeLessThan(strpos($step, '$move->takeOver('));
});

test('the name of a firewall rule fits what vito accepts', function () {
    Http::fake(['vito.test/*' => Http::response([])]);
    $this->new->update(['vito_id' => 12, 'vito_project_id' => 2]);

    VitoClient::make()->allowPortFrom($this->new, 'DB 255.255.255.255 and more', 3306, '10.0.0.5');

    Http::assertSent(fn ($request) => $request['name'] === 'DB 255.255.255.255' && $request['source'] === '10.0.0.5' && $request['source_any'] === false);
});

test('after the databases moved a second run only asks the applications again, and switches nothing twice', function () {
    $plan = MigrationPlan::query()->create(['strategy' => PlanStrategy::OfflineVolume]);
    $attributes = ['migration_plan_id' => $plan->id, 'group_key' => 'db', 'group_title' => 'db', 'round' => 1, 'round_title' => 'r', 'source_server_id' => $this->old->id, 'target_server_id' => $this->new->id, 'source_panel' => Panel::Forge, 'target_panel' => Panel::Vito];
    MigrationStep::query()->create([...$attributes, 'type' => StepType::ReplicateDatabase, 'position' => 1, 'status' => StepStatus::Done, 'meta' => ['source_address' => '10.0.0.5', 'target_address' => '10.0.0.9']]);
    $client = ['domain' => 'app.example', 'env' => '/home/forge/app.example/.env', 'app' => '/home/forge/app.example/current', 'user' => 'forge', 'php' => 'php8.5', 'keys' => ['DB_HOST'], 'cached' => true];
    $step = MigrationStep::query()->create([...$attributes, 'type' => StepType::SwitchDatabase, 'position' => 2, 'status' => StepStatus::Failed, 'meta' => ['switched' => ['clients' => [$this->old->id => [$client]], 'lines' => ['new took over the databases']]]]);

    $answer = 'REACHED nothing';
    Process::fake(function () use (&$answer) {
        return Process::result("ASKED app.example {$answer}\n");
    });
    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Failed)->output->toContain('app.example on old does not reach a writable database at 10.0.0.9');

    $answer = 'REACHED 10.0.0.9 new 0';
    $this->post(route('steps.run', $step));
    expect($step->refresh())->status->toBe(StepStatus::Done)->output->toContain('Every application answered from the new address');
    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, 'super_read_only = ON') || str_contains((string) $process->input, 'horizon:terminate'));
});
