<?php

namespace App\Services;

use App\Enums\Panel;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Finds the database of a site that is not WordPress. SpinupWP only reports that there is one, not which.
 *
 * Applications keep their credentials wherever they like, so nothing is parsed by format. The configuration files
 * of the site are searched for values next to names that speak of a database, and every combination of them is
 * tried against the database server. Only what actually logs in counts.
 */
class DatabaseDiscovery
{
    /**
     * @return array{name: string, user: string, password: string, host: string, tables: int, file: string}|null Null when the site
     *                                                                                                           has no database on its own server.
     */
    public function find(Site $site, Server $server): ?array
    {
        $path = TransferScript::sitePath(Panel::SpinupWp, $site);
        $user = $site->site_user ?: TransferScript::loginUser(Panel::SpinupWp);
        $script = "cd {$path} || exit 3\nphp <<'DISCOVER'\n".self::script()."\nDISCOVER\n";

        $output = Process::timeout(300)->input($script)->run([
            'ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', '-o', 'StrictHostKeyChecking=accept-new', '-p', (string) $server->ssh_port, "{$user}@{$server->ip_address}", 'bash -s',
        ])->throw()->output();

        $found = json_decode(trim(strrchr("\n".trim($output), "\n")), true);

        if (! is_array($found) || ! array_key_exists('database', $found)) {
            throw new RuntimeException("The configuration of {$site->domain} could not be searched for its database on {$server->name}.");
        }

        return $found['database'];
    }

    /**
     * The PHP program that runs in the directory of the site, as the user of the site.
     */
    public static function script(): string
    {
        return <<<'PHP'
        <?php
        $skip = ['vendor', 'node_modules', '.git', 'cache', 'log', 'logs', 'storage', 'uploads', 'wp-content', 'wp-includes', 'wp-admin'];
        $files = [];
        $walk = function (string $dir, int $depth) use (&$walk, &$files, $skip) {
            foreach (@scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $path = "$dir/$entry";
                if (is_dir($path)) {
                    if ($depth < 4 && ! is_link($path) && ! in_array($entry, $skip, true)) $walk($path, $depth + 1);
                } elseif (preg_match('/(^\.env(\..+)?$|\.(php|ini|ya?ml|json|conf|cnf|xml)$)/i', $entry) && filesize($path) < 300000) {
                    $files[] = $path;
                }
            }
        };
        $walk('.', 0);
        // Files that are named like configuration come first.
        usort($files, fn ($a, $b) => (int) ! preg_match('/(conf|env|setting|database|db|local|param)/i', basename($a)) <=> (int) ! preg_match('/(conf|env|setting|database|db|local|param)/i', basename($b)));

        mysqli_report(MYSQLI_REPORT_OFF);
        $tried = 0;

        foreach ($files as $file) {
            $kinds = ['name' => [], 'user' => [], 'pass' => [], 'host' => []];
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                // A name that speaks of a database, then a value: quoted, or bare up to the end of the line.
                preg_match_all('/\b((?:DB|DATABASE|MYSQL|MARIADB|SQL)[A-Za-z0-9_]*|(?:db|database|mysql)[A-Za-z0-9_.\-]*)["\']?\s*(?:=>|=|:|,)\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|([^\s;,#\[\]()]+))/i', $line, $matches, PREG_SET_ORDER);
                foreach ($matches as $m) {
                    $value = stripslashes(($m[2] ?? '') !== '' ? $m[2] : ((($m[3] ?? '') !== '') ? $m[3] : ($m[4] ?? '')));
                    $key = strtolower($m[1]);
                    $kind = match (true) {
                        (bool) preg_match('/pass|pwd/', $key) => 'pass',
                        (bool) preg_match('/user|login/', $key) => 'user',
                        (bool) preg_match('/host|server/', $key) => 'host',
                        (bool) preg_match('/name|database|schema|_db$|^db$/', $key) => 'name',
                        default => null,
                    };
                    if ($kind && ($value !== '' || $kind === 'pass')) $kinds[$kind][$value] = true;
                }
            }
            if (! $kinds['name'] || ! $kinds['user']) continue;
            if (! $kinds['pass']) $kinds['pass'][''] = true;
            if (! $kinds['host']) $kinds['host']['localhost'] = true;

            foreach (array_keys($kinds['host']) as $host) {
                $host = (string) $host;
                // A database on another machine is not on this server and does not go away with it.
                if (! preg_match('/^(localhost|127\.0\.0\.1|::1)(:\d+)?$/', $host)) continue;
                [$hostname, $port] = array_pad(explode(':', $host), 2, '3306');
                foreach (array_keys($kinds['user']) as $user) foreach (array_keys($kinds['pass']) as $pass) foreach (array_keys($kinds['name']) as $name) {
                    if (++$tried > 400) break 4;
                    $link = @mysqli_connect($hostname === 'localhost' ? 'localhost' : $hostname, (string) $user, (string) $pass, (string) $name, (int) $port);
                    if (! $link) continue;
                    $tables = (int) (mysqli_fetch_row(mysqli_query($link, 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'))[0] ?? 0);
                    echo "\n".json_encode(['database' => ['name' => (string) $name, 'user' => (string) $user, 'password' => (string) $pass, 'host' => $host, 'tables' => $tables, 'file' => preg_replace('#^\./#', '', $file)]]);
                    exit;
                }
            }
        }

        echo "\n".json_encode(['database' => null, 'files' => count($files), 'tried' => $tried]);
        PHP;
    }
}
