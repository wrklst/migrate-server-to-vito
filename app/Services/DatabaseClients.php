<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The applications that use a database server which is about to move: finds the settings that name its address,
 * and gives them the new one in the second the database has moved.
 *
 * A Laravel application that caches its configuration does not read its .env on a request, and PHP keeps the
 * cached file in memory. A new address therefore only counts once the cache is rebuilt and PHP reloaded, and
 * workers that run for hours hold the old one until they are restarted. Rebuilding a cache takes seconds per
 * application, so it is done beforehand, next to the live file, and only put in place when the time has come.
 */
class DatabaseClients
{
    private const string NEXT = 'bootstrap/cache/config.vito-migrator.php';

    /**
     * The sites of a server whose configuration names one of the given addresses, with the settings that do.
     *
     * @param  list<string>  $addresses  How the database server is called today: 127.0.0.1 on itself, its private address elsewhere.
     * @param  Collection<int, Site>|null  $sites  The sites to look at; those that live on the server when not given.
     * @return list<array{domain: string, env: string, app: string, user: string, php: string, keys: list<string>, cached: bool}>
     */
    public function find(Server $server, Panel $panel, array $addresses, ?Collection $sites = null): array
    {
        $sites ??= Site::query()->where('current_server_id', $server->id)->orderBy('domain')->get();

        if ($sites->isEmpty()) {
            return [];
        }

        $script = "set -u\n".$sites->map(fn (Site $site) => 'look '.implode(' ', array_map('escapeshellarg', [$site->domain, ...$this->layout($site, $panel)])))->implode("\n");
        $pattern = implode('|', array_map(fn (string $address) => preg_quote($address, '/'), $addresses));

        $output = $this->run($server, $panel, <<<BASH
        look() {
            base=\$2; env=\$base/.env; app=\$base
            [ -f "\$base/.deploy/shared/.env" ] && env=\$base/.deploy/shared/.env
            [ -e "\$base/.deploy/current" ] && app=\$base/.deploy/current
            [ ! -e "\$base/.deploy/current" ] && [ -e "\$base/current" ] && app=\$base/current
            [ -f "\$env" ] || return 0
            # Only what names the database server. Redis, memcached and the mail server are called "host" too and
            # are at 127.0.0.1 just the same; they do not move with the database.
            keys=\$(grep -E '^([A-Z0-9_]*_)?(DB|DATABASE|MYSQL|MARIADB)(_[A-Z0-9]+)*_HOST(_[A-Z0-9_]+)?=' "\$env" | sed -E "s/^([A-Z0-9_]+)=[\\"']?([^\\"']*)[\\"']?\\s*\$/\\1 \\2/" | awk '\$2 ~ /^({$pattern})\$/ {print \$1}' | tr '\\n' ',')
            # An address inside a connection string cannot be replaced like a setting of its own.
            if grep -E '^[A-Z0-9_]*(DATABASE|DB)[A-Z0-9_]*URL=' "\$env" | grep -qE '[@/]({$pattern})[:/]'; then echo "URL \$1"; fi
            [ -n "\$keys" ] || return 0
            cached=no; [ -f "\$app/bootstrap/cache/config.php" ] && cached=yes
            echo "CLIENT \$1 \$env \$app \$3 \$4 \$cached \$keys"
        }
        {$script}
        BASH);

        if (preg_match_all('/^URL (\S+)$/m', $output, $urls) > 0) {
            throw new RuntimeException("On {$server->name} ".implode(', ', $urls[1]).' name the database server inside a connection string (DATABASE_URL or the like). This tool only replaces settings that hold the address alone; nothing was changed.');
        }

        preg_match_all('/^CLIENT (\S+) (\S+) (\S+) (\S+) (\S+) (yes|no) (\S+)$/m', $output, $found, PREG_SET_ORDER);

        return array_map(fn (array $client) => [
            'domain' => $client[1], 'env' => $client[2], 'app' => $client[3], 'user' => $client[4], 'php' => $client[5],
            'keys' => array_values(array_filter(explode(',', $client[7]))), 'cached' => $client[6] === 'yes',
        ], $found);
    }

    /**
     * Whether a server gets through to MySQL at the given address, asked for up to a minute.
     */
    public function reaches(Server $server, Panel $panel, string $address): bool
    {
        $host = escapeshellarg($address);

        return str_contains($this->run($server, $panel, "for i in \$(seq 1 15); do timeout 3 bash -c 'exec 3<>/dev/tcp/'{$host}'/3306' 2> /dev/null && { echo REACHES; break; }; sleep 2; done; true"), 'REACHES');
    }

    /**
     * Build the cached configuration each application will have with the new address, next to the one in use.
     * Nothing changes for the running application.
     *
     * @param  list<array{domain: string, env: string, app: string, user: string, php: string, keys: list<string>, cached: bool}>  $clients
     */
    public function prepare(Server $server, Panel $panel, array $clients, string $address): void
    {
        $next = self::NEXT;
        $lines = [];

        foreach ($clients as $client) {
            if (! $client['cached']) {
                continue;
            }

            $values = implode(' ', array_map(fn (string $key) => $key.'='.escapeshellarg($address), $client['keys']));
            $app = escapeshellarg($client['app']);
            // The cache is written to another file; the one the application runs with is not touched.
            $build = "cd {$app} && rm -f {$next} && env {$values} APP_CONFIG_CACHE={$app}/{$next} {$client['php']} artisan config:cache > /dev/null 2>&1";
            $lines[] = ($panel === Panel::Forge ? $build : 'sudo -u '.escapeshellarg($client['user']).' bash -c '.escapeshellarg($build))
                .' && grep -q '.escapeshellarg($address)." {$app}/{$next} && echo ".escapeshellarg("PREPARED {$client['domain']}").' || echo '.escapeshellarg("FAILED {$client['domain']}");
        }

        $output = $lines === [] ? '' : $this->run($server, $panel, implode("\n", $lines));

        if (preg_match_all('/^FAILED (\S+)$/m', $output, $failed) > 0 || substr_count($output, 'PREPARED ') !== count($lines)) {
            throw new RuntimeException("The configuration with the new address could not be built beforehand on {$server->name} for ".(implode(', ', $failed[1] ?? []) ?: 'every application').'. Nothing was changed.');
        }
    }

    /**
     * Give every application the new address: in its .env, in its cached configuration, in PHP and in its workers.
     *
     * @param  list<array{domain: string, env: string, app: string, user: string, php: string, keys: list<string>, cached: bool}>  $clients
     * @return list<string> Domains that were switched.
     */
    public function switch(Server $server, Panel $panel, array $clients, string $address): array
    {
        $next = self::NEXT;
        $lines = [];
        $versions = [];

        foreach ($clients as $client) {
            $app = escapeshellarg($client['app']);
            $env = escapeshellarg($client['env']);
            $keys = implode('|', array_map(fn (string $key) => preg_quote($key, '/'), $client['keys']));
            $lines[] = "sed -i --follow-symlinks -E 's/^({$keys})=.*/\\1={$address}/' {$env}";

            if ($client['cached']) {
                // In one step, so no request finds half a file.
                $lines[] = "mv -f {$app}/{$next} {$app}/bootstrap/cache/config.php";
            }

            $versions[$client['php']] = true;
        }

        // PHP forgets the files it holds in memory, then the processes that run for hours are started again.
        foreach (array_keys($versions) as $php) {
            $lines[] = $panel === Panel::Forge ? "sudo -n service {$php}-fpm reload" : "systemctl reload {$php}-fpm";
        }

        foreach ($clients as $client) {
            $restart = 'cd '.escapeshellarg($client['app'])." && [ -f artisan ] && ({$client['php']} artisan horizon:terminate; {$client['php']} artisan queue:restart; {$client['php']} artisan reverb:restart) > /dev/null 2>&1";
            $lines[] = ($panel === Panel::Forge ? "({$restart})" : 'sudo -u '.escapeshellarg($client['user']).' bash -c '.escapeshellarg($restart)).' || true';
            $lines[] = 'echo '.escapeshellarg("SWITCHED {$client['domain']}");
        }

        $output = $this->run($server, $panel, "set -e\n".implode("\n", $lines));
        preg_match_all('/^SWITCHED (\S+)$/m', $output, $switched);

        if (count($switched[1]) !== count($clients)) {
            throw new RuntimeException("Not every application on {$server->name} got the new address of the database: ".implode(', ', array_diff(array_column($clients, 'domain'), $switched[1])).'. Look at it at once.');
        }

        return $switched[1];
    }

    /**
     * Ask every application which database server it talks to now.
     *
     * @param  list<array{domain: string, env: string, app: string, user: string, php: string, keys: list<string>, cached: bool}>  $clients
     * @return array<string, string> Domain => host name of the database server it reached, or what went wrong.
     */
    public function verify(Server $server, Panel $panel, array $clients): array
    {
        $lines = [];

        foreach ($clients as $client) {
            // The default connection of an application with a database per tenant names no database while no tenant is
            // known. Where it does not answer, the others at the same server are asked.
            $code = 'foreach (array_unique([config("database.default"), ...array_keys(config("database.connections"))]) as $n) { if (! in_array(config("database.connections.$n.driver"), ["mysql", "mariadb"], true)) { continue; } try { $r = DB::connection($n)->selectOne("select @@hostname h, @@super_read_only r"); echo "REACHED ".DB::connection($n)->getConfig("host")." ".$r->h." ".$r->r; break; } catch (Throwable $e) { if (! str_contains($e->getMessage(), "[1049]")) { break; } } }';
            $ask = 'cd '.escapeshellarg($client['app'])." && {$client['php']} artisan tinker --execute=".escapeshellarg($code)." 2>&1 | grep -m1 -o 'REACHED .*' || echo 'REACHED nothing'";
            $lines[] = 'echo '.escapeshellarg("ASKED {$client['domain']}").' $('.($panel === Panel::Forge ? $ask : 'sudo -u '.escapeshellarg($client['user']).' bash -c '.escapeshellarg($ask)).')';
        }

        preg_match_all('/^ASKED (\S+) REACHED (.*)$/m', $this->run($server, $panel, implode("\n", $lines)), $found, PREG_SET_ORDER);

        return collect($found)->mapWithKeys(fn (array $answer) => [$answer[1] => trim($answer[2])])->all();
    }

    /**
     * Where a site is on a server of the given panel, the user it runs as there, and its PHP.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function layout(Site $site, Panel $panel): array
    {
        $php = $panel === Panel::Forge && preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? "php{$site->php_version}" : 'php'.VitoServices::phpVersion();

        return [TransferScript::sitePath($panel, $site), $panel === Panel::Forge ? TransferScript::loginUser(Panel::Forge) : $site->systemUser(), $php];
    }

    private function run(Server $server, Panel $panel, string $script): string
    {
        $command = "ssh -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=accept-new -p {$server->ssh_port} ".TransferScript::loginUser($panel)."@{$server->ip_address} ".($panel === Panel::Forge ? 'bash -s' : "'sudo bash -s'");

        return Process::timeout(600)->input($script)->run($command)->throw()->output();
    }
}
