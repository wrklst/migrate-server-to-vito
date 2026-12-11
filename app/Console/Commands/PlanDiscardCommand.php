<?php

namespace App\Console\Commands;

use App\Models\MigrationPlan;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:plan:discard')]
#[Description('Discard the plan and its progress. Servers and sites are not touched.')]
class PlanDiscardCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $this->plan();

        MigrationPlan::query()->get()->each->delete();

        return ['discarded' => true];
    }
}
