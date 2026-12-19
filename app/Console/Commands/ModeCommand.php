<?php

namespace App\Console\Commands;

use App\Enums\Mode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('admin:mode {mode? : admin or migration}')]
#[Description('The mode the tool runs in: migration (bring servers to Vito) or admin (look after them in Vito)')]
class ModeCommand extends MigratorCommand
{
    protected function run_(): array
    {
        if ($wanted = $this->argument('mode')) {
            (Mode::tryFrom($wanted) ?? throw new InvalidArgumentException('The mode is "admin" or "migration".'))->activate();
        }

        return ['mode' => Mode::current()->value];
    }
}
