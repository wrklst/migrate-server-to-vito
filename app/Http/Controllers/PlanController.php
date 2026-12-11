<?php

namespace App\Http\Controllers;

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Http\Requests\StorePlanRequest;
use App\Models\MigrationPlan;
use App\Models\MigrationStep;
use App\Models\Server;
use App\Services\ApiError;
use App\Services\Clients\VitoClient;
use App\Services\PlanBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

class PlanController extends Controller
{
    public function show(): View
    {
        $plan = MigrationPlan::query()->latest('id')->first();

        if ($plan === null) {
            return view('plan.create', [
                'servers' => $this->suggestedOrder(),
                ...$this->vitoProjects(),
                'vitoServers' => Server::query()->where('panel', Panel::Vito)->withCount('sites')->orderBy('name')->get(),
            ]);
        }

        $steps = $plan->steps()->with(['site', 'sourceServer', 'targetServer'])->get();

        // Within a group the steps are worked off in order; groups are independent of each other.
        $steps->groupBy('group_key')->each(function (Collection $group): void {
            $open = true;

            $group->each(function (MigrationStep $step) use (&$open): void {
                $step->setAttribute('is_actionable', $open && ! $step->status->isFinished());
                $open = $open && $step->status->isFinished();
            });
        });

        return view('plan.show', [
            'plan' => $plan,
            'rounds' => $steps->groupBy('round')->map(fn (Collection $round) => $round->groupBy('group_key')),
            'stepCount' => $steps->count(),
            'finishedStepCount' => $steps->filter(fn (MigrationStep $step) => $step->status->isFinished())->count(),
            'isDemo' => Server::query()->where('is_demo', true)->exists(),
        ]);
    }

    public function store(StorePlanRequest $request, PlanBuilder $builder): RedirectResponse
    {
        $order = $request->validated('order');

        $servers = Server::query()
            ->whereKey($request->validated('servers'))
            ->get()
            ->sortBy(fn (Server $server) => [(int) ($order[$server->id] ?? 999), $server->name])
            ->values();

        $parking = Server::query()->find($request->validated('parking'));

        $project = null;

        if ($request->filled('vito_project')) {
            $project = collect($this->vitoProjects()['projects'])->firstWhere('id', (int) $request->validated('vito_project'));

            if ($project === null) {
                throw ValidationException::withMessages(['vito_project' => 'This project was not found in Vito. Pick one from the list.']);
            }
        }

        $strategy = $request->enum('strategy', PlanStrategy::class);

        try {
            $builder->build($strategy, $servers, $parking, $project);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['servers' => $exception->getMessage()]);
        }

        if ($strategy->restoresFromBackup()) {
            $needed = $servers->sum('disk_used');
            $free = disk_free_space(storage_path('app'));

            return to_route('plan.show')->with(
                $free !== false && $needed > $free ? 'error' : 'success',
                $free !== false && $needed > $free
                    ? sprintf('Plan created, but check disk space first: the servers use %s, and this machine has %s free for their backups.', bytes($needed), bytes((int) $free))
                    : 'Plan created. Nothing has been changed on any server yet.',
            );
        }

        [$first, $second] = [$servers[0], $parking ?? $servers[1]];
        $needed = $first->disk_used + $second->disk_used;

        if ($second->disk_total && $needed > $second->disk_total * 0.85) {
            return to_route('plan.show')->with('error', sprintf(
                'Plan created, but check disk space first: %s and %s together use %s of the %s on %s.',
                $first->name, $second->name, bytes($needed), bytes($second->disk_total), $second->name,
            ));
        }

        return to_route('plan.show')->with('success', 'Plan created. Nothing has been changed on any server yet.');
    }

    public function destroy(): RedirectResponse
    {
        MigrationPlan::query()->get()->each->delete();

        return to_route('plan.show')->with('success', 'Plan discarded. Servers and sites were not touched.');
    }

    /**
     * The projects of the Vito instance, or the reason they could not be loaded.
     *
     * @return array{projects: list<array{id: int, name: string}>, projectsError: ?string}
     */
    private function vitoProjects(): array
    {
        try {
            return ['projects' => VitoClient::make()->projects(), 'projectsError' => null];
        } catch (Throwable $exception) {
            return ['projects' => [], 'projectsError' => ApiError::describe($exception)];
        }
    }

    /**
     * The servers that still have to be migrated, with the emptiest one first and the one with the most free space second.
     *
     * @return Collection<int, Server>
     */
    private function suggestedOrder(): Collection
    {
        $servers = Server::query()->whereIn('panel', Panel::sources())->withCount('sites')->orderBy('name')->get();

        $first = $servers->sortBy('disk_used')->first();
        $second = $servers->reject(fn (Server $server) => $server->is($first))
            ->sortByDesc(fn (Server $server) => $server->disk_total - $server->disk_used)
            ->first();

        return collect([$first, $second])
            ->filter()
            ->concat($servers->reject(fn (Server $server) => $server->is($first) || $server->is($second)))
            ->values();
    }
}
