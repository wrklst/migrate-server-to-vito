<?php

namespace App\Console\Commands;

use App\Enums\PlanStrategy;
use App\Models\MigrationPlan;
use App\Models\Server;
use App\Services\Clients\VitoClient;
use App\Services\PlanBuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('migrator:plan:create
    {servers* : The SpinupWP or Forge servers in the order they are recycled, by name or IP address}
    {--project= : Name or ID of the Vito project the rebuilt servers are added to}
    {--strategy=in_place : in_place (every site returns to its machine), rotate (most sites move once), offline_volume (the server is rebuilt in place, its sites wait on a Hetzner volume; DNS stays untouched) or offline (the same with the sites waiting on this machine: sites are saved to this machine, the server is rebuilt, the sites are restored; DNS stays untouched)}
    {--parking= : A server already on Vito to park sites on; without it the first server is emptied onto the second. With --live: the stand-in server}
    {--live=* : With offline_volume: a site that must not go offline. It is copied to the stand-in server (--parking) while it runs, DNS points there while its server is rebuilt, and it comes back afterwards}
    {--replace : Discard the existing plan and its progress}')]
#[Description('Create the migration plan. Changes nothing on any server.')]
class PlanCreateCommand extends MigratorCommand
{
    protected function run_(): array
    {
        if (MigrationPlan::query()->exists() && ! $this->option('replace')) {
            throw new InvalidArgumentException('There is a plan already. Pass --replace to discard it together with its progress.');
        }

        $strategy = PlanStrategy::tryFrom($this->option('strategy')) ?? throw new InvalidArgumentException('The strategy is in_place, rotate, offline or offline_volume.');
        $servers = collect($this->argument('servers'))->map(fn (string $reference) => $this->server($reference));
        $parking = $this->option('parking') ? $this->server($this->option('parking')) : null;
        $project = null;

        if (! Server::query()->where('is_demo', true)->exists()) {
            $projects = collect(VitoClient::make()->projects());
            $wanted = (string) $this->option('project');

            $project = $projects->first(fn (array $candidate) => (string) $candidate['id'] === $wanted || strcasecmp($candidate['name'], $wanted) === 0)
                ?? throw new InvalidArgumentException('Pick the Vito project with --project. Projects: '.$projects->pluck('name')->implode(', '));
        }

        $live = collect($this->option('live'))->map(fn (string $domain) => $this->site($domain));

        $plan = app(PlanBuilder::class)->build($strategy, $servers, $parking, $project, $live);

        return [
            'created' => true,
            'strategy' => $strategy->value,
            'vito_project' => $plan->vito_project_name,
            'steps' => $plan->steps()->count(),
            'rounds' => $plan->steps()->get()->groupBy('round')->map(fn ($round) => $round->first()->round_title)->values()->all(),
        ];
    }
}
