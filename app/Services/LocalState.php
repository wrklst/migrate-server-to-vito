<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * What a Laravel application keeps in the Redis of the server it runs on: sessions, queued jobs, what Horizon
 * knows about them. A site that moves between a server and its stand-in while it is in use takes that along,
 * so nobody is signed out and no job is lost or done twice.
 *
 * Redis is never opened to another server for it. A small program reads the keys on the server the site leaves
 * and writes them out as Redis commands; they travel through SSH, by way of this machine, into the Redis of the
 * server the site goes to. That works between versions of Redis that cannot read each other's dumps.
 */
class LocalState
{
    /** Keys that describe processes of the server the site leaves; the other server has its own. */
    private const array PROCESS_KEYS = ['horizon:supervisor', 'horizon:master', 'horizon:measured', 'vito-migrator:'];

    /**
     * Where the application keeps sessions, queues and its cache, as its configuration in effect says.
     *
     * @return array{laravel: bool, maintenance: string, prefix: string, session: array<string, mixed>, queue: array<string, mixed>, horizon: array<string, mixed>|null, cache: array<string, mixed>}|null Null where no Laravel application answered.
     */
    public function facts(Server $server, Panel $panel, string $path, string $user, string $php): ?array
    {
        $code = <<<'PHP'
        $r = config('database.redis', []);
        $c = function (?string $n) use ($r) { $x = $r[$n ?? 'default'] ?? null; if (! is_array($x)) { return null; } return ['db' => (int) ($x['database'] ?? 0), 'host' => (string) ($x['host'] ?? ''), 'port' => (int) ($x['port'] ?? 6379), 'auth' => filled($x['password'] ?? null), 'prefix' => (string) ($x['options']['prefix'] ?? $r['options']['prefix'] ?? '')]; };
        $sd = (string) config('session.driver'); $ss = config('session.store'); $st = $ss ? config("cache.stores.$ss") : null;
        $sr = $st ? (($st['driver'] ?? '') === 'redis' ? $c($st['connection'] ?? 'cache') : null) : ($sd === 'redis' ? $c(config('session.connection')) : null);
        $q = config('queue.connections.'.config('queue.default'), []);
        $cs = config('cache.stores.'.config('cache.default'), []);
        echo 'STATE '.json_encode([
            'laravel' => true,
            'maintenance' => (string) config('app.maintenance.driver', 'file'),
            'prefix' => (string) ($r['options']['prefix'] ?? ''),
            'session' => ['driver' => $st['driver'] ?? $sd, 'redis' => $sr, 'prefix' => (string) (($st['prefix'] ?? null) ?: config('cache.prefix', ''))],
            'queue' => ['driver' => (string) ($q['driver'] ?? ''), 'redis' => ($q['driver'] ?? '') === 'redis' ? $c($q['connection'] ?? 'default') : null],
            'horizon' => interface_exists(\Laravel\Horizon\Contracts\JobRepository::class) ? ['prefix' => (string) config('horizon.prefix', ''), 'redis' => $c(config('horizon.use', 'default'))] : null,
            'cache' => ['driver' => (string) ($cs['driver'] ?? ''), 'redis' => ($cs['driver'] ?? '') === 'redis' ? $c($cs['connection'] ?? 'cache') : null, 'prefix' => (string) config('cache.prefix', '')],
        ]);
        PHP;

        $output = Process::timeout(90)->input($this->inDirectory($panel, $path, $user, "[ -f artisan ] && {$php} artisan tinker --execute=".escapeshellarg(trim((string) preg_replace('/\s*\n\s*/', ' ', $code))).' 2> /dev/null'))
            ->run($this->ssh($server, $panel).' bash -s')->output();

        return preg_match('/STATE (\{.+\})/', $output, $found) === 1 ? json_decode($found[1], true) : null;
    }

    /**
     * Which keys of the Redis of the server belong to an application, given what the other applications of the
     * server use. An application that puts a prefix of its own in front of every key owns those keys; one that
     * does not owns whatever no other application marked as its own. A database that only holds the cache is
     * left where it is: a cache that was copied would be stale.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<array<string, mixed>>  $others  The same facts for the other applications of the server.
     * @return list<array{db: int, include: list<string>, exclude: list<string>, sessions: bool}>
     */
    public static function selection(array $facts, array $others): array
    {
        $local = fn (?array $redis): bool => $redis !== null && in_array($redis['host'], ['127.0.0.1', 'localhost', '::1'], true);
        $own = array_values(array_filter([$facts['prefix'] ?? '', $facts['horizon']['prefix'] ?? '']));
        $theirs = collect($others)->flatMap(fn (array $other) => [$other['prefix'] ?? '', $other['horizon']['prefix'] ?? ''])->filter()->unique()->values()->all();
        $session = $local($facts['session']['redis'] ?? null) ? $facts['session']['redis']['db'] : null;
        $cache = $local($facts['cache']['redis'] ?? null) ? $facts['cache']['redis']['db'] : null;
        $databases = collect([$session, $local($facts['queue']['redis'] ?? null) ? $facts['queue']['redis']['db'] : null, $local($facts['horizon']['redis'] ?? null) ? $facts['horizon']['redis']['db'] : null])
            ->filter(fn (?int $db) => $db !== null)->unique()->sort()->values();

        return $databases->map(function (int $db) use ($facts, $own, $theirs, $session, $cache): array {
            $exclude = array_values(array_diff($theirs, $own));

            // The cache shares this database with jobs: it is told apart by its prefix, where it has one.
            if ($db === $cache && $db !== $session && ($facts['cache']['prefix'] ?? '') !== '') {
                $exclude[] = ($facts['prefix'] ?? '').$facts['cache']['prefix'];
            }

            return ['db' => $db, 'include' => ($facts['prefix'] ?? '') === '' ? [] : $own, 'exclude' => $exclude, 'sessions' => $db === $session];
        })->reject(fn (array $part) => $part['db'] === $cache && $part['db'] !== $session && ($facts['cache']['prefix'] ?? '') === '')->values()->all();
    }

    /**
     * The password of the local Redis as the application has it, or null. Never shown.
     */
    public function password(Server $server, Panel $panel, string $path, string $user, string $php): ?string
    {
        $code = 'echo "AUTH ".base64_encode((string) config("database.redis.default.password"));';
        $output = Process::timeout(90)->input($this->inDirectory($panel, $path, $user, "{$php} artisan tinker --execute=".escapeshellarg($code).' 2> /dev/null'))->run($this->ssh($server, $panel).' bash -s')->output();

        return preg_match('/AUTH (\S+)/', $output, $found) === 1 ? ((string) base64_decode($found[1]) ?: null) : null;
    }

    /**
     * Copy keys from the Redis of one server into the Redis of another.
     *
     * @param  list<array{db: int, include: list<string>, exclude: list<string>, sessions: bool}>  $selection
     * @param  bool  $everything  All kinds of keys, lists and sets added to what is there. Without it only plain values with their time to live, which is what sessions are.
     * @param  bool  $keep  A plain value the other server has already stays as it is there.
     * @return array{keys: int, skipped: int, errors: int}
     */
    public function copy(Server $from, Panel $fromPanel, Server $to, array $selection, bool $everything, bool $keep, ?string $password = null): array
    {
        if ($selection === []) {
            return ['keys' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $spec = base64_encode((string) json_encode(['mode' => 'copy', 'selection' => $selection, 'everything' => $everything, 'keep' => $keep, 'auth' => $password, 'skip' => self::PROCESS_KEYS]));
        $errors = tempnam(sys_get_temp_dir(), 'state');
        // The password of the target is that of the source: both run the same application with the same settings.
        $pipe = $password !== null ? 'REDISCLI_AUTH='.escapeshellarg($password).' redis-cli --pipe' : 'redis-cli --pipe';

        try {
            $result = Process::timeout(1800)->input(self::program())->run(
                $this->ssh($from, $fromPanel).' '.escapeshellarg("SPEC={$spec} php").' 2> '.escapeshellarg($errors)
                .' | '.$this->ssh($to, Panel::Vito).' '.escapeshellarg($pipe).' 2>&1'
            );
            $told = (string) file_get_contents($errors);
        } finally {
            @unlink($errors);
        }

        if (preg_match('/^COPIED keys=(\d+) skipped=(\d+)$/m', $told, $copied) !== 1) {
            throw new RuntimeException('Redis could not be read on '.$from->name.': '.trim(substr($told, -300)));
        }

        if (preg_match('/errors: (\d+), replies: (\d+)/', $result->output(), $piped) !== 1) {
            throw new RuntimeException('Redis on '.$to->name.' did not take the keys: '.trim(substr($result->output(), -300)));
        }

        return ['keys' => (int) $copied[1], 'skipped' => (int) $copied[2], 'errors' => (int) $piped[1]];
    }

    /**
     * How many jobs are being worked on right now, on the server the site leaves.
     *
     * @param  list<array{db: int, include: list<string>, exclude: list<string>, sessions: bool}>  $selection
     */
    public function reserved(Server $server, Panel $panel, array $selection, ?string $password = null): int
    {
        return (int) $this->ask($server, $panel, ['mode' => 'reserved', 'selection' => $selection, 'auth' => $password], 'RESERVED');
    }

    /**
     * Whether the keys of the application were handed over from this server before.
     *
     * @param  list<array{db: int, include: list<string>, exclude: list<string>, sessions: bool}>  $selection
     */
    public function handedOver(Server $server, Panel $panel, array $selection, string $name, ?string $password = null): bool
    {
        return $this->ask($server, $panel, ['mode' => 'marked', 'selection' => $selection, 'auth' => $password, 'name' => $name], 'MARKED') === '1';
    }

    /**
     * Note on the server the site left that its keys were handed over, and put its queues aside there under
     * another name: workers that are started on it again find nothing to do twice.
     *
     * @param  list<array{db: int, include: list<string>, exclude: list<string>, sessions: bool}>  $selection
     */
    public function mark(Server $server, Panel $panel, array $selection, string $name, ?string $password = null): int
    {
        return (int) $this->ask($server, $panel, ['mode' => 'mark', 'selection' => $selection, 'auth' => $password, 'name' => $name, 'skip' => self::PROCESS_KEYS], 'ASIDE');
    }

    /**
     * Stop the application on the server it left: it answers "be right back", its scheduler starts nothing and
     * its workers take no new job; what they are working on they finish. Connections that were still open to the
     * web server and to the socket server are closed, so their clients come back and find the other server.
     *
     * @return list<string> What could not be done.
     */
    public function quiesce(Server $server, Panel $panel, string $path, string $user, string $php, bool $socketServer): array
    {
        $reload = $panel === Panel::Forge ? 'sudo -n service nginx reload' : 'sudo systemctl reload nginx';
        $script = "{$reload} > /dev/null 2>&1 && echo RELOADED\n"
            .$this->inDirectory($panel, $path, $user, "{$php} artisan down --retry=10 > /dev/null 2>&1; [ -f storage/framework/down ] && echo DOWN".($socketServer ? "; {$php} artisan reverb:restart > /dev/null 2>&1 && echo SOCKETS" : ''));

        $output = Process::timeout(120)->input($script)->run($this->ssh($server, $panel).' bash -s')->output();

        if (! str_contains($output, 'DOWN')) {
            throw new RuntimeException("The application could not be stopped on {$server->name}: `artisan down` left no storage/framework/down in {$path}.");
        }

        return array_values(array_filter([
            str_contains($output, 'RELOADED') ? null : 'the web server could not be reloaded there, so connections that are still open to it stay until their clients close them',
            $socketServer && ! str_contains($output, 'SOCKETS') ? 'the socket server could not be told to restart there' : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function ask(Server $server, Panel $panel, array $spec, string $word): string
    {
        $output = Process::timeout(300)->input(self::program())->run($this->ssh($server, $panel).' '.escapeshellarg('SPEC='.base64_encode((string) json_encode($spec)).' php').' 2>&1')->output();

        return preg_match('/^'.$word.' (\S+)$/m', $output, $found) === 1 ? $found[1] : throw new RuntimeException('Redis could not be asked on '.$server->name.': '.trim(substr($output, -300)));
    }

    private function inDirectory(Panel $panel, string $path, string $user, string $command): string
    {
        $run = "cd {$path} 2> /dev/null && {$command}";

        return $panel === Panel::Forge ? $run : "sudo -u {$user} bash -c ".escapeshellarg($run);
    }

    private function ssh(Server $server, Panel $panel): string
    {
        return "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 -p {$server->ssh_port} ".TransferScript::loginUser($panel)."@{$server->ip_address}";
    }

    /**
     * The program that runs on the server the site leaves. It talks to Redis itself, so it needs no extension of
     * PHP and no tool; what it writes to standard output is the Redis protocol, read by `redis-cli --pipe` on the
     * other server.
     */
    public static function program(): string
    {
        return <<<'PHP'
        <?php
        $spec = json_decode(base64_decode((string) getenv('SPEC')), true);
        $redis = @stream_socket_client('tcp://127.0.0.1:6379', $code, $message, 5);
        if (! $redis) { fwrite(STDERR, "no Redis at 127.0.0.1:6379: $message\n"); exit(3); }
        function command(array $parts): string { $out = '*'.count($parts)."\r\n"; foreach ($parts as $part) { $part = (string) $part; $out .= '$'.strlen($part)."\r\n".$part."\r\n"; } return $out; }
        function reply($redis) {
            $line = fgets($redis); if ($line === false) { throw new RuntimeException('Redis closed the connection'); }
            $value = rtrim(substr($line, 1), "\r\n");
            switch ($line[0]) {
                case '+': return $value;
                case '-': throw new RuntimeException($value);
                case ':': return (int) $value;
                case '$': $length = (int) $value; if ($length < 0) { return null; } $data = ''; while (strlen($data) < $length + 2) { $data .= fread($redis, $length + 2 - strlen($data)); } return substr($data, 0, $length);
                case '*': $count = (int) $value; if ($count < 0) { return null; } $items = []; for ($i = 0; $i < $count; $i++) { $items[] = reply($redis); } return $items;
            }
            throw new RuntimeException('unexpected answer of Redis');
        }
        function call($redis, ...$parts) { fwrite($redis, command($parts)); return reply($redis); }
        function mine(string $key, array $part, array $skip): bool {
            foreach ($skip as $needle) { if (strpos($key, $needle) !== false) { return false; } }
            foreach ($part['exclude'] as $prefix) { if (strncmp($key, $prefix, strlen($prefix)) === 0) { return false; } }
            if ($part['include'] === []) { return true; }
            foreach ($part['include'] as $prefix) { if (strncmp($key, $prefix, strlen($prefix)) === 0) { return true; } }
            return false;
        }
        function keys($redis, array $part, array $skip): Generator {
            $cursor = '0';
            do { [$cursor, $found] = call($redis, 'SCAN', $cursor, 'COUNT', 1000); foreach ($found as $key) { if (mine($key, $part, $skip)) { yield $key; } } } while ((string) $cursor !== '0');
        }
        try {
            if (! empty($spec['auth'])) { call($redis, 'AUTH', $spec['auth']); }
            $skip = $spec['skip'] ?? [];
            $mark = 'vito-migrator:handed-over:'.($spec['name'] ?? '');

            if ($spec['mode'] === 'reserved') {
                $count = 0;
                foreach ($spec['selection'] as $part) { call($redis, 'SELECT', $part['db']); foreach (keys($redis, $part, $skip) as $key) { if (substr($key, -9) === ':reserved' && strpos($key, 'queues:') !== false) { $count += (int) call($redis, 'ZCARD', $key); } } }
                echo "RESERVED $count\n"; exit(0);
            }

            if ($spec['mode'] === 'marked') {
                $marked = 0;
                foreach ($spec['selection'] as $part) { call($redis, 'SELECT', $part['db']); $marked += (int) call($redis, 'EXISTS', $mark); }
                echo 'MARKED '.($marked > 0 ? 1 : 0)."\n"; exit(0);
            }

            if ($spec['mode'] === 'mark') {
                $aside = 0;
                foreach ($spec['selection'] as $part) {
                    call($redis, 'SELECT', $part['db']);
                    $queues = []; foreach (keys($redis, $part, $skip) as $key) { if (strpos($key, 'queues:') !== false && in_array(call($redis, 'TYPE', $key), ['list', 'zset'], true)) { $queues[] = $key; } }
                    foreach ($queues as $key) { call($redis, 'RENAME', $key, $mark.':'.$key); $aside++; }
                    call($redis, 'SET', $mark, gmdate('c'));
                }
                echo "ASIDE $aside\n"; exit(0);
            }

            $copied = 0; $skipped = 0; $out = fopen('php://stdout', 'w');
            foreach ($spec['selection'] as $part) {
                call($redis, 'SELECT', $part['db']);
                fwrite($out, command(['SELECT', $part['db']]));
                foreach (keys($redis, $part, $skip) as $key) {
                    $type = call($redis, 'TYPE', $key);
                    $ttl = (int) call($redis, 'PTTL', $key);
                    if ($ttl === -2) { continue; }
                    if ($type === 'string') {
                        $value = call($redis, 'GET', $key); if ($value === null) { continue; }
                        fwrite($out, command(array_merge(['SET', $key, $value], $ttl > 0 ? ['PX', $ttl] : [], $spec['keep'] ? ['NX'] : [])));
                        $copied++; continue;
                    }
                    if (! $spec['everything']) { $skipped++; continue; }
                    if ($type === 'list') { foreach (array_chunk(call($redis, 'LRANGE', $key, 0, -1), 200) as $chunk) { fwrite($out, command(array_merge(['RPUSH', $key], $chunk))); } }
                    elseif ($type === 'set') { foreach (array_chunk(call($redis, 'SMEMBERS', $key), 200) as $chunk) { fwrite($out, command(array_merge(['SADD', $key], $chunk))); } }
                    elseif ($type === 'hash') { foreach (array_chunk(call($redis, 'HGETALL', $key), 200) as $chunk) { fwrite($out, command(array_merge(['HSET', $key], $chunk))); } }
                    elseif ($type === 'zset') { foreach (array_chunk(call($redis, 'ZRANGE', $key, 0, -1, 'WITHSCORES'), 200) as $chunk) { $pairs = []; for ($i = 0; $i + 1 < count($chunk); $i += 2) { $pairs[] = $chunk[$i + 1]; $pairs[] = $chunk[$i]; } fwrite($out, command(array_merge(['ZADD', $key], $pairs))); } }
                    else { $skipped++; continue; }
                    if ($ttl > 0) { fwrite($out, command(['PEXPIRE', $key, $ttl])); }
                    $copied++;
                }
            }
            fwrite(STDERR, "COPIED keys=$copied skipped=$skipped\n");
        } catch (Throwable $e) { fwrite(STDERR, 'FAILED '.$e->getMessage()."\n"); exit(4); }
        PHP;
    }
}
