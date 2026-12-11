<?php

namespace App\Console\Commands;

use App\Services\Clients\VitoClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:vito-projects')]
#[Description('The projects of the Vito instance, to pick one for a plan')]
class VitoProjectsCommand extends MigratorCommand
{
    protected function run_(): array
    {
        return ['projects' => VitoClient::make()->projects()];
    }
}
