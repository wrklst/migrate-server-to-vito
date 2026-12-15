<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use RuntimeException;

class HetznerClient extends ApiClient
{
    public static function provider(): Provider
    {
        return Provider::Hetzner;
    }

    public function test(): string
    {
        $lines = [];

        foreach ($this->projects() as $project) {
            $count = $this->request($project['token'])->get('servers', ['per_page' => 1])->json('meta.pagination.total_entries', 0);
            $lines[] = "{$project['name']}: {$count} servers";
        }

        return 'Connected. '.implode(', ', $lines).'.';
    }

    public function image(): string
    {
        return $this->connection->value('image');
    }

    /**
     * The Hetzner Cloud projects whose tokens are saved.
     *
     * @return list<array{id: string, name: string, token: string}>
     */
    public function projects(): array
    {
        return $this->connection->accounts();
    }

    /**
     * The servers of every project, each tagged with the project it belongs to.
     *
     * @return list<array<string, mixed>>
     */
    public function servers(): array
    {
        $servers = [];

        foreach ($this->projects() as $project) {
            $page = 1;

            do {
                $response = $this->request($project['token'])->get('servers', ['per_page' => 50, 'page' => $page]);

                foreach ($response->json('servers', []) as $server) {
                    $servers[] = [...$server, 'project' => $project];
                }

                $page = $response->json('meta.pagination.next_page');
            } while ($page !== null);
        }

        return $servers;
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(Server $server, string $description): array
    {
        return $this->forServer($server)
            ->post("servers/{$server->hetzner_id}/actions/create_image", ['type' => 'snapshot', 'description' => $description])
            ->json();
    }

    /**
     * Wipe the server and install a fresh image. The server keeps its IP addresses.
     *
     * @return array<string, mixed>
     */
    public function rebuild(Server $server): array
    {
        return $this->forServer($server)
            ->post("servers/{$server->hetzner_id}/actions/rebuild", ['image' => $this->image()])
            ->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function server(Server $server): array
    {
        return $this->forServer($server)->get("servers/{$server->hetzner_id}")->json('server', []);
    }

    public function imageStatus(Server $server, int $imageId): ?string
    {
        return $this->forServer($server)->get("images/{$imageId}")->json('image.status');
    }

    /**
     * Run an action on the server, such as "reset", and return the answer of Hetzner.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function action(Server $server, string $action, array $payload = []): array
    {
        return $this->forServer($server)->post("servers/{$server->hetzner_id}/actions/{$action}", $payload)->json() ?? [];
    }

    /**
     * Create a volume next to the server, formatted and protected against deletion, and not attached yet.
     *
     * @return array<string, mixed> The volume as Hetzner describes it.
     */
    public function createVolume(Server $server, string $name, int $gigabytes): array
    {
        // Hetzner reports the location with the server itself; older answers had it inside "datacenter".
        $data = $this->server($server);
        $location = $data['location']['name'] ?? $data['datacenter']['location']['name'] ?? throw new RuntimeException("Hetzner does not tell where {$server->name} is located.");

        $volume = $this->forServer($server)
            ->post('volumes', ['name' => $name, 'size' => $gigabytes, 'location' => $location, 'format' => 'ext4', 'automount' => false, 'labels' => ['managed-by' => 'vito-migrator']])
            ->throw()->json('volume', []);

        $this->forServer($server)->post("volumes/{$volume['id']}/actions/change_protection", ['delete' => true]);

        return $volume;
    }

    /**
     * @return array<string, mixed>
     */
    public function volume(Server $server, int $volumeId): array
    {
        return $this->forServer($server)->get("volumes/{$volumeId}")->throw()->json('volume', []);
    }

    /**
     * Run an action on a volume: "attach", "detach" or "change_protection".
     *
     * @param  array<string, mixed>  $payload
     */
    public function volumeAction(Server $server, int $volumeId, string $action, array $payload = []): void
    {
        $this->forServer($server)->post("volumes/{$volumeId}/actions/{$action}", $payload)->throw();
    }

    public function deleteVolume(Server $server, int $volumeId): void
    {
        $this->forServer($server)->delete("volumes/{$volumeId}")->throw();
    }

    public function rename(Server $server, string $name): void
    {
        $this->forServer($server)->put("servers/{$server->hetzner_id}", ['name' => $name]);
    }

    /**
     * Create a server next to the given one: same project, same location, same private networks, the image
     * rebuilt servers get. For a server that stands in for another while that one is rebuilt.
     *
     * @return array<string, mixed> The server as Hetzner describes it.
     */
    public function createNextTo(Server $server, string $name, string $type, string $publicKey, ?string $location = null): array
    {
        $existing = $this->server($server);

        // A refusal, such as "no machine of this type free here", is an answer, not a failure of the connection.
        try {
            return $this->forServer($server)->post('servers', [
                'name' => $name,
                'server_type' => $type,
                'image' => $this->image(),
                'location' => $location ?? $existing['datacenter']['location']['name'] ?? $existing['location']['name'] ?? null,
                'ssh_keys' => [$this->sshKeyId($server, $publicKey, 'vito-migrator')],
                'networks' => array_column($existing['private_net'] ?? [], 'network'),
                'labels' => ['made-by' => 'vito-migrator', 'stands-in-for' => (string) $server->hetzner_id],
            ])->json('server');
        } catch (RequestException $exception) {
            throw new InvalidArgumentException('Hetzner did not create the server: '.($exception->response->json('error.message') ?? "HTTP {$exception->response->status()}").'. Another type or, with --location, another location of the same network zone may be free.');
        }
    }

    /**
     * The address a server has in its private network; null where it is in none.
     */
    public function privateAddress(Server $server): ?string
    {
        return $this->server($server)['private_net'][0]['ip'] ?? null;
    }

    /**
     * A server by the ID Hetzner gave it, in the project of the given server.
     *
     * @return array<string, mixed>
     */
    public function serverById(Server $inProjectOf, int $id): array
    {
        return $this->forServer($inProjectOf)->get("servers/{$id}")->json('server', []);
    }

    /**
     * The ID of the given public key in the project of the server, uploading it when it is not there yet.
     */
    public function sshKeyId(Server $server, string $publicKey, string $name): int
    {
        $body = implode(' ', array_slice(explode(' ', trim($publicKey)), 0, 2));

        foreach ($this->forServer($server)->get('ssh_keys', ['per_page' => 50])->json('ssh_keys', []) as $key) {
            if (str_starts_with(trim($key['public_key']), $body)) {
                return $key['id'];
            }
        }

        return $this->forServer($server)->post('ssh_keys', ['name' => $name, 'public_key' => $body])->json('ssh_key.id');
    }

    /**
     * A request with the token of the project the server was found in.
     */
    private function forServer(Server $server): PendingRequest
    {
        $project = collect($this->projects())->firstWhere('id', $server->hetzner_project);

        if ($project === null) {
            throw new RuntimeException("The Hetzner project of {$server->name} is not connected any more. Add its token in the settings and sync again.");
        }

        return $this->request($project['token']);
    }

    private function request(string $token): PendingRequest
    {
        return $this->http('https://api.hetzner.cloud/v1')->withToken($token);
    }
}
