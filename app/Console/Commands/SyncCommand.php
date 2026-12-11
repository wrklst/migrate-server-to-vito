<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\InventorySync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

#[Signature('migrator:sync')]
#[Description('Read servers, sites, their setup and DNS records from all connected providers (read-only; Forge takes minutes)')]
class SyncCommand extends MigratorCommand
{
    protected function run_(): array
    {
        if (Server::query()->where('is_demo', true)->exists()) {
            throw new InvalidArgumentException('Demo data is loaded. Remove it in the web interface before syncing.');
        }

        return ['results' => app(InventorySync::class)->sync()];
    }
}
