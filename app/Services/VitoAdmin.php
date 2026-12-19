<?php

namespace App\Services;

use App\Services\Clients\VitoClient;
use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * What Vito knows now, for admin mode: its projects, servers and sites, and what needs attention.
 *
 * Nothing here comes from the inventory of the migration. What needs attention is what the Dashboard plugin of Vito
 * reports for each project (updates, backups, deployments, Docker, versions), so the tool, the plugin and Vito's own
 * pages tell the same. Vito lets an API key make 60 requests a minute, so the overview is kept for a few minutes.
 */
class VitoAdmin
{
    public const string CACHE_KEY = 'admin.overview';

    public const int CACHE_MINUTES = 10;

    private const array LEVELS = ['urgent' => 0, 'todo' => 1, 'busy' => 2];

    public function __construct(private ?VitoClient $client = null) {}

    /**
     * @return array{checked_at: string, error: ?string, projects: list<array<string, mixed>>, counts: array{projects: int, servers: int, sites: int}, items: list<array<string, mixed>>, stats: array<string, list<array<string, mixed>>>, versions: list<array<string, mixed>>, not_watched: array<string, string>, without_plugin: list<string>}
     */
    public function overview(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        $overview = Cache::get(self::CACHE_KEY);

        if (is_array($overview)) {
            return $overview;
        }

        $overview = $this->collect();

        // A failed answer is not kept, so the next look asks again.
        if ($overview['error'] === null) {
            Cache::put(self::CACHE_KEY, $overview, now()->addMinutes(self::CACHE_MINUTES));
        }

        return $overview;
    }

    /**
     * The project, server and site of a domain, as Vito knows them now.
     *
     * @return array{project_id: int, project: string, server_id: int, server: string, ip: ?string, site: array<string, mixed>}
     */
    public function locate(string $domain): array
    {
        $domain = strtolower(trim($domain));
        $known = [];

        foreach ($this->call(fn () => $this->client()->projects()) as $project) {
            foreach ($this->call(fn () => $this->client()->projectServers($project['id'])) as $server) {
                foreach ($this->call(fn () => $this->client()->serverSites($project['id'], (int) $server['id'])) as $site) {
                    $known[] = $site['domain'];

                    if (strtolower((string) $site['domain']) === $domain) {
                        return [
                            'project_id' => $project['id'], 'project' => $project['name'],
                            'server_id' => (int) $server['id'], 'server' => (string) $server['name'], 'ip' => $server['ip'] ?? null,
                            'site' => $site,
                        ];
                    }
                }
            }
        }

        sort($known);

        throw new InvalidArgumentException("Vito has no site \"{$domain}\". Sites: ".implode(', ', $known));
    }

    public function client(): VitoClient
    {
        return $this->client ??= VitoClient::make();
    }

    /**
     * Ask Vito, and wait for it where it asks to slow down or where the way to it failed for a moment: a Vito behind a
     * tunnel sometimes misses one connection out of a burst (502 to 504), and the same request a moment later works.
     *
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     */
    public function call(Closure $request): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $request();
            } catch (RequestException $exception) {
                $status = $exception->response->status();
                $passing = in_array($status, [502, 503, 504], true);

                if (! ($status === 429 || $passing) || $attempt >= ($passing ? 3 : 4)) {
                    throw $exception;
                }

                sleep(app()->runningUnitTests() ? 0 : ($passing ? 2 : 15));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        $overview = [
            'checked_at' => now()->toIso8601String(), 'error' => null, 'projects' => [],
            'counts' => ['projects' => 0, 'servers' => 0, 'sites' => 0],
            'items' => [], 'stats' => [], 'versions' => [], 'not_watched' => [], 'without_plugin' => [],
        ];

        try {
            foreach ($this->call(fn () => $this->client()->projects()) as $project) {
                $servers = [];

                foreach ($this->call(fn () => $this->client()->projectServers($project['id'])) as $server) {
                    $sites = $this->call(fn () => $this->client()->serverSites($project['id'], (int) $server['id']));
                    $servers[] = [
                        'id' => (int) $server['id'], 'name' => (string) $server['name'], 'ip' => $server['ip'] ?? null,
                        'status' => $server['status'] ?? null, 'sites' => count($sites),
                        'domains' => array_values(array_map(fn (array $site): string => (string) $site['domain'], $sites)),
                    ];
                    $overview['counts']['servers']++;
                    $overview['counts']['sites'] += count($sites);
                }

                $overview['projects'][] = ['id' => $project['id'], 'name' => $project['name'], 'servers' => $servers];
                $overview['counts']['projects']++;

                $attention = $this->call(fn () => $this->client()->attention($project['id']));

                if ($attention === null) {
                    $overview['without_plugin'][] = $project['name'];

                    continue;
                }

                foreach ($attention['items'] ?? [] as $item) {
                    $overview['items'][] = [...$item, 'project' => $project['name']];
                }

                foreach ($attention['stats'] ?? [] as $area => $stats) {
                    // Vito and its plugins are the same for every project: counted once.
                    if ($area === 'Vito' && isset($overview['stats'][$area])) {
                        continue;
                    }

                    foreach ($stats as $stat) {
                        $overview['stats'][$area][] = $stat;
                    }
                }

                $overview['not_watched'] += (array) ($attention['not_watched'] ?? []);
                $overview['versions'] = $overview['versions'] ?: ($attention['versions'] ?? []);
            }
        } catch (Throwable $exception) {
            $overview['error'] = $this->explain($exception);
        }

        usort($overview['items'], fn (array $a, array $b): int => [self::LEVELS[$a['level']] ?? 9, $a['area'], $a['title']] <=> [self::LEVELS[$b['level']] ?? 9, $b['area'], $b['title']]);
        $overview['stats'] = array_map($this->mergeStats(...), $overview['stats']);

        return $overview;
    }

    /**
     * The same figure of several projects, added up: "16 of 16 sites backed up" over all projects.
     *
     * @param  list<array<string, mixed>>  $stats
     * @return list<array<string, mixed>>
     */
    private function mergeStats(array $stats): array
    {
        $merged = [];

        foreach ($stats as $stat) {
            $what = (string) ($stat['what'] ?? '');

            // A figure without a name, like the version of Vito, is the same in every project.
            if ($what === '') {
                $merged[$stat['text']] ??= $stat;

                continue;
            }

            // A project with one site says "1 site backed up", one with more "All 16 sites backed up".
            $key = implode(' ', array_map(Str::singular(...), explode(' ', $what)));

            $merged[$key] = isset($merged[$key])
                ? [...$merged[$key], 'good' => $merged[$key]['good'] + $stat['good'], 'total' => $merged[$key]['total'] + $stat['total'], 'ok' => $merged[$key]['ok'] && $stat['ok'], 'note' => trim($merged[$key]['note'].' '.$stat['note'])]
                : $stat;

            // The words as the plugin writes them for more than one, where a project had more than one.
            if ($stat['total'] !== 1) {
                $merged[$key]['what'] = $what;
            }
        }

        return array_values(array_map(function (array $stat): array {
            if ($stat['what'] === '') {
                return $stat;
            }

            $count = $stat['ok'] ? ($stat['total'] === 1 ? '1' : "All {$stat['total']}") : "{$stat['good']} of {$stat['total']}";

            return [...$stat, 'text' => "{$count} {$stat['what']}"];
        }, $merged));
    }

    private function explain(Throwable $exception): string
    {
        if ($exception instanceof RequestException) {
            return match ($exception->response->status()) {
                401, 403 => 'Vito refused the API key. Check it in the settings.',
                429 => 'Vito asks to slow down. Try again in a minute.',
                502, 503, 504 => 'Vito does not answer ('.$exception->response->status().'). Is the machine it runs on up?',
                default => 'Vito answered '.$exception->response->status().'.',
            };
        }

        return 'Vito could not be reached: '.$exception->getMessage();
    }
}
