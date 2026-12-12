<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use App\Exceptions\StepBlocked;
use Illuminate\Http\Client\PendingRequest;

class SpinupWpClient extends ApiClient
{
    public static function provider(): Provider
    {
        return Provider::SpinupWp;
    }

    public function test(): string
    {
        $count = $this->request()->get('servers', ['limit' => 1])->json('pagination.count', 0);

        return "Connected. {$count} servers are visible to this token.";
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function servers(): array
    {
        return $this->paginate('servers');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sites(): array
    {
        return $this->paginate('sites');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{event_id: ?int, data: array<string, mixed>}
     */
    public function createSite(array $payload): array
    {
        $response = $this->request()->asForm()->post('sites', $payload);

        return ['event_id' => $response->json('event_id'), 'data' => $response->json('data', [])];
    }

    public function addDomain(int $siteId, string $domain, string $primaryDomain): void
    {
        $this->request()->asForm()->post("sites/{$siteId}/domains", [
            'domain' => $domain,
            'redirect' => ['enabled' => 'true', 'type' => 301, 'destination' => $primaryDomain],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function site(int $siteId): array
    {
        return $this->request()->get("sites/{$siteId}")->json('data', []);
    }

    /**
     * Let the given public key log in as the user of a site, if it cannot already. The key has to be one of the
     * SSH keys of the SpinupWP team; the other keys of the site user stay as they are.
     *
     * @return string|null What was done, or null when the key was authorized already.
     */
    public function authorizeKey(int $siteId, string $publicKey): ?string
    {
        $material = fn (string $key): string => implode(' ', array_slice(preg_split('/\s+/', trim($key)) ?: [], 0, 2));
        $teamKey = collect($this->paginate('ssh-keys'))->first(fn (array $key) => $material((string) ($key['publickey'] ?? '')) === $material($publicKey));

        if ($teamKey === null) {
            throw new StepBlocked('The SSH key of this machine is not among the SSH keys of the SpinupWP team. Add it there (Team → SSH Keys), then run this step again.');
        }

        $site = $this->site($siteId);

        if (collect($site['ssh_keys'] ?? [])->contains('id', $teamKey['id'])) {
            return null;
        }

        if (($site['user_auth'] ?? null) !== 'publickey') {
            throw new StepBlocked("The user of {$site['domain']} logs in with a password, not with SSH keys. Switch the site user to SSH keys in SpinupWP, or log in yourself; this tool does not change how a site user logs in.");
        }

        $this->request()->post("sites/{$siteId}/site-user/ssh-keys", ['ssh_key_id' => $teamKey['id']])->throw();

        return "The SSH key \"{$teamKey['name']}\" of this machine was added to the user of {$site['domain']} in SpinupWP.";
    }

    /**
     * Change settings of a site, such as "page-cache", "nginx", "backup-settings" or "backup-schedule".
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateSite(int $siteId, string $section, array $payload): void
    {
        $this->request()->asForm()->put("sites/{$siteId}/{$section}", $payload);
    }

    public function enableHttps(int $siteId): ?int
    {
        return $this->request()->asForm()->post("sites/{$siteId}/https", ['type' => 'webroot'])->json('event_id');
    }

    /**
     * Delete a site and its database. Backups and DNS records are always left alone.
     */
    public function deleteSite(int $siteId): ?int
    {
        return $this->request()
            ->delete("sites/{$siteId}?".http_build_query([
                'delete_database' => 'true',
                'delete_backups' => 'false',
                'delete_dns_records' => 'false',
            ]))
            ->json('event_id');
    }

    /**
     * Remove a server from SpinupWP without deleting the machine at the provider.
     */
    public function deleteServer(int $serverId): ?int
    {
        return $this->request()
            ->delete("servers/{$serverId}?delete_server_on_provider=false")
            ->json('event_id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paginate(string $path): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->request()->get($path, ['limit' => 100, 'page' => $page++]);
            $items = [...$items, ...$response->json('data', [])];
        } while ($response->json('pagination.next') !== null && $page <= 50);

        return $items;
    }

    private function request(): PendingRequest
    {
        return $this->http('https://api.spinupwp.app/v1')->withToken($this->connection->value('token'));
    }
}
