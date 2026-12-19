<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use App\Exceptions\StepBlocked;
use App\Models\Connection;
use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;

class VitoClient extends ApiClient
{
    public static function provider(): Provider
    {
        return Provider::Vito;
    }

    public function test(): string
    {
        $projects = array_column($this->projects(), 'name');

        return 'Connected. Projects: '.(implode(', ', $projects) ?: 'none').'.';
    }

    /**
     * The projects the API key can access.
     *
     * @return list<array{id: int, name: string}>
     */
    public function projects(): array
    {
        return array_map(
            fn (array $project) => ['id' => (int) $project['id'], 'name' => (string) $project['name']],
            $this->paginate($this->request(), 'projects'),
        );
    }

    public function publicKey(): ?string
    {
        return $this->connection->value('public_key');
    }

    /**
     * The servers of every project, each tagged with the ID of its project.
     *
     * @return list<array<string, mixed>>
     */
    public function servers(): array
    {
        $servers = [];

        foreach ($this->projects() as $project) {
            foreach ($this->paginate($this->project($project['id']), 'servers') as $server) {
                $servers[] = [...$server, 'project_id' => $project['id']];
            }
        }

        return $servers;
    }

    /**
     * @return array<string, mixed>
     */
    public function server(Server $server): array
    {
        return $this->unwrap($this->forServer($server)->get(''));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createServer(int $projectId, array $payload): array
    {
        return $this->unwrap($this->project($projectId)->post('servers', $payload));
    }

    /**
     * Remove a server from Vito. The machine itself is never deleted at its provider.
     */
    public function deleteServer(Server $server): void
    {
        $this->forServer($server)->delete('', ['delete_from_provider' => false]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sites(Server $server): array
    {
        return $this->paginate($this->forServer($server), 'sites');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createSite(Server $server, array $payload): array
    {
        return $this->unwrap($this->forServer($server)->post('sites', $payload));
    }

    /**
     * The source controls (GitHub, GitLab …) sites of the project can be created from.
     *
     * @return list<array<string, mixed>>
     */
    public function sourceControls(int $projectId): array
    {
        return $this->paginate($this->project($projectId), 'source-controls');
    }

    /**
     * The storage providers backups of the project can go to.
     *
     * @return list<array<string, mixed>>
     */
    public function storageProviders(int $projectId): array
    {
        return $this->paginate($this->project($projectId), 'storage-providers');
    }

    /**
     * The backups of a server with their retention, as the plugin "Backup Policies" reports them. Null when the
     * plugin is not installed in Vito, whose own API has nothing for backups.
     *
     * @return list<array<string, mixed>>|null
     */
    public function backups(Server $server): ?array
    {
        try {
            return $this->forServer($server)->get('backup-policies')->throw()->json('data', []);
        } catch (RequestException $exception) {
            return $exception->response->status() === 404 ? null : throw $exception;
        }
    }

    /**
     * The sites of a server with the backups the plugin "Backup Policies" takes of them itself: one archive per
     * site and night with its files and its databases. Null when the plugin is missing or older than 0.2.0.
     *
     * @return list<array<string, mixed>>|null
     */
    public function siteBackups(Server $server): ?array
    {
        try {
            return $this->forServer($server)->get('site-backups')->throw()->json('data', []);
        } catch (RequestException $exception) {
            return $exception->response->status() === 404 ? null : throw $exception;
        }
    }

    /**
     * Have a site backed up by the plugin, or change how.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function planSiteBackup(Server $server, int $siteId, array $payload): array
    {
        return $this->forServer($server)->put("site-backups/sites/{$siteId}", $payload)->throw()->json();
    }

    /**
     * Take a backup of the site now.
     *
     * @return array<string, mixed>
     */
    public function runSiteBackup(Server $server, int $siteId): array
    {
        return $this->forServer($server)->post("site-backups/sites/{$siteId}/run")->throw()->json();
    }

    /**
     * Give a site a daily backup of its files and of its database, kept by the policy of the plugin.
     *
     * @param  array<string, mixed>  $payload
     * @return array{backups: list<array<string, mixed>>, notes: list<string>}
     */
    public function backUpSite(Server $server, int $siteId, array $payload): array
    {
        return $this->forServer($server)->post("backup-policies/sites/{$siteId}", $payload)->throw()->json();
    }

    /**
     * Take a backup now. Needs the plugin "Backup Policies" from version 0.1.1 on.
     */
    public function runBackup(Server $server, int $backupId): void
    {
        try {
            $this->forServer($server)->post("backup-policies/backups/{$backupId}/run")->throw();
        } catch (RequestException $exception) {
            throw $exception->response->status() === 404
                ? new StepBlocked('The plugin "Backup Policies" in Vito is older than 0.1.1 and cannot start a backup. Update it under Admin → Plugins, then run this again.')
                : $exception;
        }
    }

    /**
     * Delete one of Vito's own backups with its files in the storage. Needs the plugin "Backup Policies" from 0.2.1 on.
     *
     * @return array<string, mixed>
     */
    public function deleteBackup(Server $server, int $backupId): array
    {
        try {
            return $this->forServer($server)->delete("backup-policies/backups/{$backupId}")->throw()->json();
        } catch (RequestException $exception) {
            throw in_array($exception->response->status(), [404, 405], true)
                ? new StepBlocked('The plugin "Backup Policies" in Vito is older than 0.2.1 and cannot delete Vito\'s own backups. Update it under Admin → Plugins, then run this again.')
                : $exception;
        }
    }

    /**
     * Switch on the deployment of a site with every push. Vito has no endpoint for it; the plugin "Backup Policies"
     * adds one from 0.2.1 on. False when that endpoint is not there.
     */
    public function enableAutoDeployment(Server $server, int $siteId): bool
    {
        try {
            return (bool) $this->forServer($server)->put("sites/{$siteId}/auto-deployment", ['enabled' => true])->throw()->json('auto_deploy');
        } catch (RequestException $exception) {
            return in_array($exception->response->status(), [404, 405], true) ? false : throw $exception;
        }
    }

    /**
     * Create a worker (a process kept running by Supervisor) for a site.
     *
     * @param  array{name: string, command: string, user: string, numprocs: int}  $worker
     */
    public function createWorker(Server $server, int $siteId, array $worker): void
    {
        $this->forServer($server)->post("workers/{$siteId}", [...$worker, 'auto_start' => true, 'auto_restart' => true])->throw();
    }

    public function updateDeploymentScript(Server $server, int $siteId, string $script): void
    {
        $this->forServer($server)->put("sites/{$siteId}/deployment-script", ['script' => $script])->throw();
    }

    /**
     * Create a database together with a user that owns it.
     *
     * @return array<string, mixed>
     */
    public function createDatabase(Server $server, string $name, string $username, string $password): array
    {
        return $this->unwrap($this->forServer($server)->post('databases', [
            'name' => $name,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'username' => $username,
            'password' => $password,
        ]));
    }

    public function createCronJob(Server $server, string $user, string $command, string $expression): void
    {
        $this->forServer($server)->post('cron-jobs', [
            'command' => $command,
            'user' => $user,
            'frequency' => 'custom',
            'custom' => $expression,
        ]);
    }

    /**
     * Let the key of this machine log in as the given user of the server.
     *
     * Vito keeps keys with the account and deploys them to servers. The key is created there once and its ID kept
     * with the Vito connection; every further server gets that same key, and a server that has it is left alone.
     * Without this every server, and every repeated run of a step, added another copy of the key to the account.
     *
     * @return string "present", "reused" or "created"
     */
    public function deployKey(Server $server, string $name, string $publicKey, string $user): string
    {
        $connection = Connection::for(Provider::Vito);
        $known = $connection->credentials['migrator_key_id'] ?? null;

        if ($known !== null) {
            if (collect($this->forServer($server)->get('ssh-keys')->json('data', []))->contains('id', (int) $known)) {
                return 'present';
            }

            // Should the key have been deleted in Vito, it is created again below.
            if ($this->forServer($server)->post('ssh-keys', ['key_id' => (int) $known, 'user' => $user])->successful()) {
                return 'reused';
            }
        }

        $created = $this->forServer($server)->post('ssh-keys', ['name' => $name, 'public_key' => trim($publicKey), 'user' => $user])->throw()->json();

        if (isset($created['id'])) {
            $connection->fill(['credentials' => [...($connection->credentials ?? []), 'migrator_key_id' => (int) $created['id']]])->save();
        }

        return 'created';
    }

    /**
     * Stop Vito from rewriting the vhost of a site, for sites whose vhost is written by the migrator.
     */
    /**
     * Open a port for everybody, as a firewall rule Vito knows and shows.
     */
    public function allowPort(Server $server, string $name, int $port, string $protocol = 'tcp'): void
    {
        $this->forServer($server)->post('firewall-rules', ['name' => $name, 'type' => 'allow', 'protocol' => $protocol, 'port' => (string) $port, 'source_any' => true])->throw();
    }

    /**
     * Open a port for one address only, such as the database for a server of the same private network.
     */
    public function allowPortFrom(Server $server, string $name, int $port, string $address, string $protocol = 'tcp'): void
    {
        $this->forServer($server)->post('firewall-rules', ['name' => substr($name, 0, 18), 'type' => 'allow', 'protocol' => $protocol, 'port' => (string) $port, 'source_any' => false, 'source' => $address, 'mask' => '32'])->throw();
    }

    public function disableVhostGeneration(Server $server, int $siteId): void
    {
        $this->forServer($server)->put("sites/{$siteId}/vhost-generation", ['vhost_generation_enabled' => false]);
    }

    public function enableSsl(Server $server, int $siteId): void
    {
        $this->forServer($server)->post("sites/{$siteId}/enable-ssl");
    }

    public function deleteSite(Server $server, int $siteId): void
    {
        $this->forServer($server)->delete("sites/{$siteId}");
    }

    /*
     * Admin mode works on what Vito knows now, by the IDs Vito gives, and not on the inventory of the migration.
     */

    /**
     * What needs attention in a project, as the Dashboard plugin of Vito sees it. Null where that plugin is not
     * installed.
     *
     * @return array<string, mixed>|null
     */
    public function attention(int $projectId): ?array
    {
        try {
            return $this->project($projectId)->get('attention')->json();
        } catch (RequestException $exception) {
            if ($exception->response->status() === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function projectServers(int $projectId): array
    {
        return $this->paginate($this->project($projectId), 'servers');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function serverSites(int $projectId, int $serverId): array
    {
        return $this->paginate($this->onServer($projectId, $serverId), 'sites');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function serverCronJobs(int $projectId, int $serverId): array
    {
        return $this->paginate($this->onServer($projectId, $serverId), 'cron-jobs');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function serverWorkers(int $projectId, int $serverId): array
    {
        return $this->paginate($this->onServer($projectId, $serverId), 'workers');
    }

    /**
     * @return array<string, mixed>
     */
    public function addCronJob(int $projectId, int $serverId, string $user, string $command, string $expression): array
    {
        return $this->unwrap($this->onServer($projectId, $serverId)->post('cron-jobs', ['command' => $command, 'user' => $user, 'frequency' => $expression])->throw());
    }

    /**
     * A process Supervisor keeps running, started now and again after it stops.
     *
     * @return array<string, mixed>
     */
    public function addWorker(int $projectId, int $serverId, int $siteId, string $name, string $user, string $command, int $processes = 1): array
    {
        return $this->unwrap($this->onServer($projectId, $serverId)->post("workers/{$siteId}", [
            'name' => $name, 'command' => $command, 'user' => $user, 'numprocs' => $processes, 'auto_start' => true, 'auto_restart' => true,
        ])->throw());
    }

    /**
     * @return array<string, mixed>
     */
    public function deploy(int $projectId, int $serverId, int $siteId): array
    {
        return $this->unwrap($this->onServer($projectId, $serverId)->post("sites/{$siteId}/deployments")->throw());
    }

    /**
     * @return array<string, mixed>
     */
    public function deployment(int $projectId, int $serverId, int $siteId, int $deploymentId): array
    {
        return $this->unwrap($this->onServer($projectId, $serverId)->get("sites/{$siteId}/deployments/{$deploymentId}")->throw());
    }

    private function onServer(int $projectId, int $serverId): PendingRequest
    {
        return $this->request("projects/{$projectId}/servers/{$serverId}");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paginate(PendingRequest $request, string $path): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $request->get($path, ['page' => $page++]);
            $body = $response->json() ?? [];

            // Some Vito lists are paginated under "data", others are returned as a plain list.
            if (array_is_list($body)) {
                return $body;
            }

            $items = [...$items, ...($body['data'] ?? [])];
        } while (($body['links']['next'] ?? null) !== null && $page <= 50);

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(Response $response): array
    {
        return $response->json('data') ?? $response->json() ?? [];
    }

    private function forServer(Server $server): PendingRequest
    {
        if ($server->vito_id === null || $server->vito_project_id === null) {
            throw new RuntimeException("{$server->name} is not known in Vito. Sync the inventory first.");
        }

        return $this->request("projects/{$server->vito_project_id}/servers/{$server->vito_id}");
    }

    private function project(int $projectId): PendingRequest
    {
        return $this->request("projects/{$projectId}");
    }

    private function request(string $path = ''): PendingRequest
    {
        $url = rtrim($this->connection->value('url'), '/');

        return $this->http(rtrim("{$url}/api/{$path}", '/'))->withToken($this->connection->value('token'));
    }
}
