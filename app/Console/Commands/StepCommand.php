<?php

namespace App\Console\Commands;

use App\Enums\StepStatus;
use App\Services\StepRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('migrator:step
    {id : The ID of the step, from migrator:plan}
    {--run : Run an automatic step against the provider APIs}
    {--done : Mark the step as done, after doing it by hand}
    {--reopen : Set a finished or failed step back to "to do"}
    {--confirm= : For steps that destroy something: the name of the server or site, exactly as the step asks for it}
    {--services= : For "add the server to Vito": the services to install, one per line as type:name:version}')]
#[Description('Show a step with its commands, or run, finish or reopen it')]
class StepCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $step = $this->step($this->argument('id'));
        $runner = app(StepRunner::class);

        if ($this->option('run')) {
            $phrase = $step->confirmationPhrase();

            if ($phrase !== null && $this->option('confirm') !== $phrase) {
                throw new InvalidArgumentException("This step destroys data. It only runs with --confirm=\"{$phrase}\", and only after the person responsible agreed to exactly this step.");
            }

            $runner->run($step, array_filter(['services' => $this->option('services')]));
        } elseif ($this->option('done')) {
            $runner->complete($step);
        } elseif ($this->option('reopen')) {
            $step->fill(['status' => StepStatus::Pending, 'completed_at' => null])->save();
        }

        return $this->describeStep($step->refresh(), withCommands: true);
    }
}
