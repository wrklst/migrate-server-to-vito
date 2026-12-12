<?php

namespace App\Services;

use App\Enums\Provider;
use App\Models\Connection;
use App\Models\Server;

class VitoServices
{
    /**
     * The PHP version of every site on a Vito server, unless another one is set with the Vito connection.
     */
    public const string PHP_VERSION = '8.5';

    /**
     * The PHP version that is installed on rebuilt servers and that every site runs on there. It has to be one the
     * Vito instance offers and the package sources of the server's Ubuntu release have.
     */
    public static function phpVersion(): string
    {
        $version = (string) Connection::for(Provider::Vito)->value('php_version');

        return preg_match('/^\d+\.\d+$/', $version) === 1 ? $version : self::PHP_VERSION;
    }

    /**
     * The database versions Vito can install, newest first.
     */
    private const array DATABASE_VERSIONS = [
        'mysql' => ['9.7', '8.4'],
        'mariadb' => ['12.3', '11.8', '11.4', '10.11'],
        'postgresql' => ['18', '17', '16', '15'],
    ];

    /**
     * The services a rebuilt server needs in Vito, derived from what it ran before it was wiped:
     * its database server, Redis, and the PHP versions of every site that will be moved onto it.
     *
     * @return list<array{type: string, name: string, version: string}>
     */
    public static function for(Server $server): array
    {
        $services = [['type' => 'webserver', 'name' => 'nginx', 'version' => 'latest']];

        if ($database = self::database($server->database_server)) {
            $services[] = $database;
        }

        if ($server->has_redis) {
            $services[] = ['type' => 'memory_database', 'name' => 'redis', 'version' => 'latest'];
        }

        // Every server that comes to Vito runs one PHP version; sites on older versions are moved up to it.
        $services[] = ['type' => 'php', 'name' => 'php', 'version' => self::phpVersion()];

        return [
            ...$services,
            ['type' => 'firewall', 'name' => 'ufw', 'version' => 'latest'],
            ['type' => 'fail2ban', 'name' => 'fail2ban', 'version' => 'latest'],
            ['type' => 'process_manager', 'name' => 'supervisor', 'version' => 'latest'],
        ];
    }

    /**
     * @param  list<array{type: string, name: string, version: string}>  $services
     */
    public static function toText(array $services): string
    {
        return implode("\n", array_map(fn (array $service) => implode(':', $service), $services));
    }

    /**
     * Read services written one per line as type:name:version.
     *
     * @return list<array{type: string, name: string, version: string}>
     */
    public static function fromText(string $text): array
    {
        return str($text)
            ->explode("\n")
            ->map(fn (string $line) => array_map('trim', explode(':', $line)))
            ->filter(fn (array $parts) => count($parts) === 3 && ! in_array('', $parts, true))
            ->map(fn (array $parts) => ['type' => $parts[0], 'name' => $parts[1], 'version' => $parts[2]])
            ->values()
            ->all();
    }

    /**
     * Map what the old panel reports, such as "mysql-8.0" or "mariadb114", to a version Vito installs:
     * the same version where possible, otherwise the next newer one.
     *
     * @return array{type: string, name: string, version: string}|null
     */
    private static function database(?string $reported): ?array
    {
        if (blank($reported) || preg_match('/^(mysql|mariadb|postgres)[a-z]*[-_ ]?(\d+)?(?:\.(\d+))?/i', $reported, $matches) !== 1) {
            return null;
        }

        $name = strtolower($matches[1]) === 'postgres' ? 'postgresql' : strtolower($matches[1]);
        $major = $matches[2] ?? '0';
        $minor = $matches[3] ?? '0';

        // Forge writes versions without a dot, as in "mysql80" for 8.0 or "mariadb114" for 11.4.
        $majorDigits = $name === 'mariadb' ? 2 : 1;

        if (! isset($matches[3]) && $name !== 'postgresql' && strlen($major) > $majorDigits) {
            [$major, $minor] = [substr($major, 0, $majorDigits), substr($major, $majorDigits)];
        }

        $available = self::DATABASE_VERSIONS[$name];

        $match = collect($available)->reverse()->first(
            fn (string $candidate) => version_compare(str_contains($candidate, '.') ? $candidate : "{$candidate}.0", "{$major}.{$minor}", '>='),
        ) ?? $available[0];

        return ['type' => 'database', 'name' => $name, 'version' => $match];
    }
}
