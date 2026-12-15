<?php

namespace App\Services;

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Enums\StepType;
use App\Models\MigrationPlan;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PlanBuilder
{
    /** @var list<array<string, mixed>> */
    private array $steps = [];

    /** @var array<int, Panel> Server ID => panel of the server at this point of the plan. */
    private array $panel = [];

    private int $round = 0;

    private string $roundTitle = '';

    /**
     * Build the plan that recycles the given SpinupWP and Forge servers into Vito servers one after another.
     *
     * Rebuilding a machine needs a place for its sites in the meantime. Without a parking server the first
     * server is emptied onto the second one, both still on their old panel. With an existing Vito server as
     * parking server that step is not needed and every site goes straight to Vito.
     *
     * @param  Collection<int, Server>  $servers  In the order they are recycled.
     * @param  array{id: int, name: string}|null  $vitoProject  The Vito project the rebuilt servers are added to.
     */
    public function build(PlanStrategy $strategy, Collection $servers, ?Server $parking = null, ?array $vitoProject = null, ?Collection $live = null): MigrationPlan
    {
        $servers = $servers->values();
        $live ??= collect();

        if ($strategy->restoresFromBackup()) {
            return $this->buildFromBackup($strategy, $servers, $parking, $vitoProject, $live);
        }

        if ($live->isNotEmpty()) {
            throw new InvalidArgumentException('Sites that stay reachable on a stand-in server belong to a rebuild in place with a volume. With the other strategies every site moves while it runs anyway.');
        }

        if ($servers->count() < ($parking ? 1 : 2)) {
            throw new InvalidArgumentException('At least two servers are needed, so one can be emptied onto the other.');
        }

        if ($servers->contains(fn (Server $server) => ! $server->panel->isSource())) {
            throw new InvalidArgumentException('Only servers that are still managed by SpinupWP or Forge can be part of the plan.');
        }

        if ($parking && $parking->panel !== Panel::Vito) {
            throw new InvalidArgumentException('Only a server that is already on Vito can be used to park sites.');
        }

        $this->steps = [];
        $this->round = 0;
        $this->panel = $servers->mapWithKeys(fn (Server $server) => [$server->id => $server->panel])->all();

        if ($parking) {
            $this->panel[$parking->id] = Panel::Vito;
        }

        $sites = Site::query()->whereIn('current_server_id', $servers->pluck('id')->all())->orderBy('domain')->get();

        /** @var Collection<int, Collection<int, Site>> $groups The sites that live together today, by server ID. */
        $groups = $servers->mapWithKeys(fn (Server $server) => [$server->id => $sites->where('current_server_id', $server->id)->values()]);

        $homes = [];

        if ($parking === null) {
            [$first, $second] = [$servers[0], $servers[1]];
            $queue = $servers->slice(2)->values();
            $homes[$first->id] = $first;

            $this->startRound("Free up {$first->name}");
            $this->moveSites($groups[$first->id], $first, $second, removeOldCopy: false);
            $this->recycle($first);

            $this->startRound("Move everything on {$second->name} to Vito");
            $this->moveSites($groups[$first->id]->concat($groups[$second->id]), $second, $first, removeOldCopy: false);
            $this->recycle($second);

            // The first machine now carries two groups; the second one is free.
            [$crowded, $extraGroup, $free] = [$first, $second, $second];
        } else {
            $first = $servers[0];
            $queue = $servers->slice(1)->values();

            $this->startRound("Migrate {$first->name}");
            $this->moveSites($groups[$first->id], $first, $parking, removeOldCopy: false);
            $this->recycle($first);

            // The parking server carries the group of the first machine, which is free now.
            [$crowded, $extraGroup, $free] = [$parking, $first, $first];
        }

        if ($strategy === PlanStrategy::InPlace) {
            if ($parking === null) {
                $this->startRound("Bring the sites of {$free->name} home");
            }

            $this->moveSites($groups[$extraGroup->id], $crowded, $free, removeOldCopy: true);
            $homes[$extraGroup->id] = $free;

            foreach ($queue as $server) {
                $this->startRound("Migrate {$server->name}");
                $this->moveSites($groups[$server->id], $server, $free, removeOldCopy: false);
                $this->recycle($server);
                $this->moveSites($groups[$server->id], $free, $server, removeOldCopy: true);

                $homes[$server->id] = $server;
                $free = $server;
            }
        } else {
            foreach ($queue as $server) {
                $this->startRound("Migrate {$server->name}");
                $this->moveSites($groups[$server->id], $server, $free, removeOldCopy: false);
                $this->recycle($server);

                $homes[$server->id] = $free;
                $free = $server;
            }

            $this->startRound("Move the sites parked on {$crowded->name} to {$free->name}");
            $this->moveSites($groups[$extraGroup->id], $crowded, $free, removeOldCopy: true);
            $homes[$extraGroup->id] = $free;
        }

        $this->backupSteps($groups, $homes);

        return $this->store($strategy, $groups, $homes, $vitoProject);
    }

    /**
     * Build the plan that rebuilds every server where it stands: its sites are saved to this machine, the server
     * is wiped and added to Vito, and the sites are restored on it.
     *
     * Nothing can be looked up on a server once it is wiped, so every site first gets its settings recorded and
     * its backup rehearsed while it is still running. The sites only go offline once all of that is there.
     *
     * A site that must not go offline gets a stand-in: it is copied to another server while it runs, looked at
     * there, and DNS is pointed at the stand-in. Its own server is rebuilt like the others, the site is restored on
     * it with everything it needs, brought up to date from the stand-in, looked at again, and DNS comes back.
     *
     * @param  Collection<int, Server>  $servers
     * @param  array{id: int, name: string}|null  $vitoProject
     * @param  Collection<int, Site>  $live  Sites that stay reachable on the stand-in server while theirs is rebuilt.
     */
    private function buildFromBackup(PlanStrategy $strategy, Collection $servers, ?Server $parking, ?array $vitoProject, Collection $live): MigrationPlan
    {
        if ($servers->isEmpty()) {
            throw new InvalidArgumentException('Select at least one server.');
        }

        if ($parking && $live->isEmpty()) {
            throw new InvalidArgumentException('Rebuilding in place needs no server to park sites on: the sites wait in the backup on this machine. Name the sites that have to stay reachable with --live to give them a stand-in there.');
        }

        if ($live->isNotEmpty()) {
            if (! $strategy->usesVolume()) {
                throw new InvalidArgumentException('A stand-in for sites that stay reachable is built for the rebuild in place with a volume.');
            }

            if ($parking === null || ! in_array($parking->panel, [Panel::Vito, Panel::Wiped], true) || $servers->contains('id', $parking->id)) {
                throw new InvalidArgumentException('Name the stand-in server with --parking: a server that is on Vito already, or a fresh one made with migrator:standin.');
            }

            if ($parking->panel === Panel::Wiped && $parking->hetzner_id === null) {
                throw new InvalidArgumentException("{$parking->name} is not on Vito yet and in no connected Hetzner project, so it cannot be prepared from here.");
            }

            if (($foreign = $live->reject(fn (Site $site) => $servers->contains('id', $site->current_server_id) && Server::query()->find($site->current_server_id)?->panel === Panel::Forge))->isNotEmpty()) {
                throw new InvalidArgumentException('A stand-in is built for sites on the Forge servers of the plan. Not among them: '.$foreign->pluck('domain')->implode(', ').'.');
            }
        }

        // Forge servers are rebuilt in place with a volume only: their sites, databases and configuration are read
        // by the rescue system, which the copy to this machine has no counterpart for.
        if ($servers->contains(fn (Server $server) => ! in_array($server->panel, $strategy->usesVolume() ? [Panel::SpinupWp, Panel::Forge] : [Panel::SpinupWp], true))) {
            throw new InvalidArgumentException($strategy->usesVolume()
                ? 'Rebuilding in place with a volume is built for servers managed by SpinupWP or Forge.'
                : 'Rebuilding in place from a local backup is only built for servers managed by SpinupWP. For Forge servers use the strategy with a volume.');
        }

        if ($strategy->usesVolume() && ($unknown = $servers->whereNull('hetzner_id'))->isNotEmpty()) {
            throw new InvalidArgumentException('A volume can only be attached to servers in a connected Hetzner project. Not found there: '.$unknown->pluck('name')->implode(', ').'.');
        }

        $this->steps = [];
        $this->round = 0;
        $this->panel = $servers->mapWithKeys(fn (Server $server) => [$server->id => $server->panel])->all();

        $sites = Site::query()->whereIn('current_server_id', $servers->pluck('id')->all())->orderBy('domain')->get();
        $groups = $servers->mapWithKeys(fn (Server $server) => [$server->id => $sites->where('current_server_id', $server->id)->values()]);

        $standInReady = $parking === null || $parking->panel === Panel::Vito;

        foreach ($servers as $server) {
            $attributes = fn (Site $site, Panel $target) => [
                'site_id' => $site->id,
                'source_server_id' => $server->id,
                'target_server_id' => $server->id,
                'source_panel' => $server->panel,
                'target_panel' => $target,
            ];
            $staying = $groups[$server->id]->filter(fn (Site $site) => $live->contains('id', $site->id))->values();

            if ($staying->isNotEmpty()) {
                $this->startRound("Stand in on {$parking->name} for what has to stay reachable on {$server->name}");

                if (! $standInReady) {
                    // It gets the services of the server it stands in for.
                    $this->addGroup("Make {$parking->name} a Vito server", [StepType::AuthorizeKey, StepType::AddToVito, StepType::WaitVitoReady], [
                        'target_server_id' => $parking->id,
                        'source_panel' => Panel::Wiped,
                        'target_panel' => Panel::Vito,
                    ], [StepType::AddToVito->value => ['meta' => ['services' => VitoServices::toText(VitoServices::for($server))]]]);
                    $standInReady = true;
                }

                // Sites that keep their data in the MySQL of the server can only be answered elsewhere once that
                // MySQL is elsewhere too. It moves first, as a whole, and every application is given its new address.
                $withDatabase = $staying->contains(fn (Site $site) => filled($site->database_name));

                if ($withDatabase) {
                    $this->addGroup("Move the databases of {$server->name} to {$parking->name}", [StepType::ReplicateDatabase, StepType::SwitchDatabase], [
                        'source_server_id' => $server->id,
                        'target_server_id' => $parking->id,
                        'source_panel' => $server->panel,
                        'target_panel' => Panel::Vito,
                    ]);
                }

                foreach ($staying as $site) {
                    $this->addGroup("{$site->domain}: record its settings", [StepType::CaptureSetup], $attributes($site, $server->panel));
                    $this->addGroup("{$site->domain}: stand in on {$parking->name}", [
                        StepType::CopyLive,
                        StepType::CreateSite,
                        StepType::RestoreSite,
                        StepType::ConfigureSite,
                        StepType::VerifySite,
                        StepType::SwitchDns,
                        StepType::HandOverState,
                        StepType::EnableSsl,
                    ], [...$attributes($site, Panel::Vito), 'target_server_id' => $parking->id]);
                }
            }

            $this->startRound("Rebuild {$server->name} in place");

            foreach ($groups[$server->id]->reject(fn (Site $site) => $staying->contains('id', $site->id)) as $site) {
                // With a volume nothing travels to this machine: the site is measured and its database read instead.
                $strategy->usesVolume()
                    ? $this->addGroup("{$site->domain}: record its settings", [StepType::CaptureSetup], $attributes($site, $server->panel))
                    : $this->addGroup("{$site->domain}: record its settings and rehearse the backup", [StepType::CaptureSetup, StepType::BackupSite], $attributes($site, $server->panel));
            }

            // With a volume the last copy is made on the server itself, by the rescue system, which also reads the
            // configuration. Without it the copy comes down to this machine, and the configuration needs sudo.
            $this->addGroup("Take {$server->name} offline and rebuild it as a Vito server", $strategy->usesVolume() ? [
                StepType::CreateVolume,
                StepType::TakeOffline,
                StepType::DumpDatabases,
                StepType::CopyToVolume,
                StepType::Snapshot,
                StepType::RemoveFromPanel,
                StepType::RebuildServer,
                StepType::AuthorizeKey,
                StepType::AddToVito,
                StepType::WaitVitoReady,
                StepType::MountVolume,
            ] : [
                StepType::BackupConfig,
                StepType::TakeOffline,
                StepType::FinalBackup,
                StepType::Snapshot,
                StepType::RemoveFromPanel,
                StepType::RebuildServer,
                StepType::AuthorizeKey,
                StepType::AddToVito,
                StepType::WaitVitoReady,
            ], [
                'source_server_id' => $server->id,
                'target_server_id' => $server->id,
                'source_panel' => $server->panel,
                'target_panel' => Panel::Vito,
            ]);

            // The databases come home before the sites do: the sites on the stand-in use them over the private
            // network for that while, as the sites on this server did the other way round.
            if ($staying->contains(fn (Site $site) => filled($site->database_name))) {
                $this->addGroup("Bring the databases back from {$parking->name} to {$server->name}", [StepType::ReplicateDatabase, StepType::SwitchDatabase], [
                    'source_server_id' => $parking->id,
                    'target_server_id' => $server->id,
                    'source_panel' => Panel::Vito,
                    'target_panel' => Panel::Vito,
                ]);
            }

            foreach ($groups[$server->id] as $site) {
                if ($staying->contains('id', $site->id)) {
                    // What the stand-in took in since it took over comes back before DNS does.
                    $fromStandIn = ['source_server_id' => $parking->id, 'source_panel' => Panel::Vito];

                    $this->addGroup("{$site->domain}: restore on {$server->name} and come back from {$parking->name}", [
                        StepType::CreateSite,
                        StepType::RestoreSite,
                        StepType::ConfigureSite,
                        StepType::SyncBack,
                        StepType::VerifySite,
                        StepType::SwitchDns,
                        StepType::HandOverState,
                        StepType::EnableSsl,
                    ], $attributes($site, Panel::Vito), [StepType::SyncBack->value => $fromStandIn, StepType::SwitchDns->value => $fromStandIn, StepType::HandOverState->value => $fromStandIn]);

                    continue;
                }

                $this->addGroup("{$site->domain}: restore on {$server->name}", [
                    StepType::CreateSite,
                    StepType::RestoreSite,
                    StepType::ConfigureSite,
                    StepType::VerifySite,
                    StepType::EnableSsl,
                ], $attributes($site, Panel::Vito));
            }

            if ($strategy->usesVolume()) {
                $this->addGroup("Remove the volume of {$server->name}", [StepType::RemoveVolume], ['source_server_id' => $server->id, 'target_server_id' => $server->id, 'source_panel' => $server->panel, 'target_panel' => Panel::Vito]);
            }
        }

        $homes = $servers->keyBy('id')->all();
        $this->backupSteps($groups, $homes);

        return $this->store($strategy, $groups, $homes, $vitoProject);
    }

    /**
     * The plan ends with one step per server that gives every site on it a daily backup of its files and its
     * database in Vito, whether it had scheduled backups on its old panel or not.
     *
     * @param  Collection<int, Collection<int, Site>>  $groups
     * @param  array<int, Server>  $homes
     */
    private function backupSteps(Collection $groups, array $homes): void
    {
        $started = false;

        foreach (collect($homes)->unique('id') as $home) {
            if ($groups->filter(fn (Collection $group, int $serverId) => $homes[$serverId]->id === $home->id)->flatten()->isEmpty()) {
                continue;
            }

            if (! $started) {
                $this->startRound('Set up backups in Vito');
                $started = true;
            }

            $this->addGroup("Backups of the sites on {$home->name}", [StepType::SetupBackups], ['target_server_id' => $home->id, 'target_panel' => Panel::Vito]);
        }
    }

    /**
     * @param  Collection<int, Collection<int, Site>>  $groups  The sites that live together today, by server ID.
     * @param  array<int, Server>  $homes  Where each of these groups ends up.
     * @param  array{id: int, name: string}|null  $vitoProject
     */
    private function store(PlanStrategy $strategy, Collection $groups, array $homes, ?array $vitoProject): MigrationPlan
    {
        return DB::transaction(function () use ($strategy, $groups, $homes, $vitoProject): MigrationPlan {
            MigrationPlan::query()->get()->each->delete();

            foreach ($groups as $serverId => $group) {
                Site::query()->whereKey($group->pluck('id')->all())->update(['target_server_id' => $homes[$serverId]->id]);
            }

            $plan = MigrationPlan::query()->create([
                'strategy' => $strategy,
                'vito_project_id' => $vitoProject['id'] ?? null,
                'vito_project_name' => $vitoProject['name'] ?? null,
            ]);

            foreach ($this->steps as $position => $step) {
                $plan->steps()->create([...$step, 'position' => $position + 1]);
            }

            return $plan;
        });
    }

    private function startRound(string $title): void
    {
        $this->round++;
        $this->roundTitle = $title;
    }

    /**
     * @param  Collection<int, Site>  $sites
     */
    private function moveSites(Collection $sites, Server $from, Server $to, bool $removeOldCopy): void
    {
        foreach ($sites as $site) {
            // Between two SpinupWP servers the panel moves the site itself, with its settings, cron entries and
            // certificate. That has no API, so it is started by hand and checked from here.
            $withinSpinupWp = $this->panel[$from->id] === Panel::SpinupWp && $this->panel[$to->id] === Panel::SpinupWp;

            $types = $withinSpinupWp
                ? [StepType::MoveInPanel, StepType::VerifyMove, StepType::SwitchDns]
                : [StepType::CreateSite, StepType::CopyData, StepType::VerifySite, StepType::SwitchDns];

            // SpinupWP gives a site a page cache, hardening rules, redirects and PHP settings that Vito does not have.
            if ($this->panel[$from->id] === Panel::SpinupWp && $this->panel[$to->id] === Panel::Vito) {
                array_splice($types, 2, 0, [StepType::ConfigureSite]);
            }

            if (! $withinSpinupWp) {
                $types[] = StepType::EnableSsl;
            }

            if ($removeOldCopy) {
                $types[] = StepType::RemoveOldSite;
            }

            $this->addGroup("{$site->domain}: {$from->name} → {$to->name}", $types, [
                'site_id' => $site->id,
                'source_server_id' => $from->id,
                'target_server_id' => $to->id,
                'source_panel' => $this->panel[$from->id],
                'target_panel' => $this->panel[$to->id],
            ]);
        }
    }

    /**
     * Turn an emptied server into a fresh Vito server.
     */
    private function recycle(Server $server): void
    {
        $this->addGroup("Recycle {$server->name} into a Vito server", [
            StepType::BackupConfig,
            StepType::VerifyEmpty,
            StepType::Snapshot,
            StepType::RemoveFromPanel,
            StepType::RebuildServer,
            StepType::AuthorizeKey,
            StepType::AddToVito,
            StepType::WaitVitoReady,
        ], [
            'target_server_id' => $server->id,
            'source_panel' => $this->panel[$server->id],
            'target_panel' => Panel::Vito,
        ]);

        $this->panel[$server->id] = Panel::Vito;
    }

    /**
     * @param  list<StepType>  $types
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array<string, mixed>>  $overrides  What single steps of the group have that the others do not, by type.
     */
    private function addGroup(string $title, array $types, array $attributes, array $overrides = []): void
    {
        $key = 'g'.(count(array_unique(array_column($this->steps, 'group_key'))) + 1);

        foreach ($types as $type) {
            $this->steps[] = [
                ...$attributes,
                ...($overrides[$type->value] ?? []),
                'round' => $this->round,
                'round_title' => $this->roundTitle,
                'group_key' => $key,
                'group_title' => $title,
                'type' => $type,
            ];
        }
    }
}
