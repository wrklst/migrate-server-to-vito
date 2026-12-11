<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Throwable;

class ForgeClient extends ApiClient
{
    public static function provider(): Provider
    {
        return Provider::Forge;
    }

    public function test(): string
    {
        $organizations = array_column($this->organizations(), 'name');

        return 'Connected. Organizations: '.(implode(', ', $organizations) ?: 'none').'.';
    }

    /**
     * @return list<array{slug: string, name: string}>
     */
    public function organizations(): array
    {
        return array_map(
            fn (array $organization) => ['slug' => $organization['slug'], 'name' => $organization['name']],
            $this->paginate('orgs'),
        );
    }

    /**
     * The servers of every organization the token can see, each tagged with its organization slug.
     *
     * @return list<array<string, mixed>>
     */
    public function servers(): array
    {
        $servers = [];

        foreach ($this->organizations() as $organization) {
            foreach ($this->paginate("orgs/{$organization['slug']}/servers") as $server) {
                $servers[] = [...$server, 'organization' => $organization['slug']];
            }
        }

        return $servers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sites(string $organization, int $serverId): array
    {
        return $this->paginate("orgs/{$organization}/servers/{$serverId}/sites");
    }

    /**
     * A list that belongs to a server or site, or null when Forge did not let us read it.
     *
     * @return list<array<string, mixed>>|null
     */
    public function optional(string $organization, int $serverId, string $path): ?array
    {
        try {
            return $this->paginate("orgs/{$organization}/servers/{$serverId}/{$path}");
        } catch (RequestException) {
            return null;
        }
    }

    /**
     * Archive a server: Forge lets go of it, the machine and its data stay at the provider.
     *
     * Deleting a server in Forge would destroy the machine at the provider, so this is never done.
     */
    public function archiveServer(string $organization, int $serverId): void
    {
        $this->request()->post("orgs/{$organization}/servers/archives", ['server_id' => $serverId]);
    }

    /**
     * Fetch all pages of a list and flatten each resource to its attributes plus its ID.
     *
     * @return list<array<string, mixed>>
     */
    private function paginate(string $path): array
    {
        $items = [];
        $cursor = null;
        $pages = 0;

        do {
            $response = $this->request()->get($path, array_filter(['page[size]' => 100, 'page[cursor]' => $cursor]));

            foreach ($response->json('data', []) as $resource) {
                $items[] = [...($resource['attributes'] ?? []), 'id' => $resource['id']];
            }

            $cursor = $response->json('meta.next_cursor');
        } while ($cursor !== null && ++$pages < 100);

        return $items;
    }

    private function request(): PendingRequest
    {
        // Forge limits requests per minute. Reading a whole account takes more than that, so wait and go on.
        return $this->http('https://forge.laravel.com/api')
            ->withToken($this->connection->value('token'))
            ->retry(
                6,
                fn (int $attempt, Throwable $exception) => $exception instanceof RequestException
                    ? min(60, max(1, (int) $exception->response->header('Retry-After') ?: 15)) * 1000
                    : 1000,
                fn (Throwable $exception) => $exception instanceof RequestException && $exception->response->status() === 429,
            );
    }
}
