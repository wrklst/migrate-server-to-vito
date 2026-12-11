<?php

namespace App\Console\Commands;

use App\Models\MigrationStep;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;

#[Signature('migrator:plan {--next : Only the steps that can be worked on right now} {--round= : Only this round}')]
#[Description('The migration plan with the ID and state of every step')]
class PlanCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $plan = $this->plan();

        $steps = $plan->steps()->with(['site', 'sourceServer', 'targetServer'])
            ->when($this->option('round'), fn ($query, $round) => $query->where('round', $round))
            ->get();

        $describe = fn (MigrationStep $step) => collect($this->describeStep($step))->only(['id', 'label', 'status', 'actionable', 'how', 'confirm', 'output'])->all();

        if ($this->option('next')) {
            return ['next' => $steps->map(fn (MigrationStep $step) => $this->describeStep($step))->where('actionable', true)->values()->all()];
        }

        return [
            'strategy' => $plan->strategy->value,
            'vito_project' => $plan->vito_project_name,
            'rounds' => $steps->groupBy('round')->map(fn (Collection $round, int $number) => [
                'round' => $number,
                'title' => $round->first()->round_title,
                'blocks' => $round->groupBy('group_key')->map(fn (Collection $block) => [
                    'title' => $block->first()->group_title,
                    'steps' => $block->map($describe)->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}
