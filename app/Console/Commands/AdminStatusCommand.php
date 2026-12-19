<?php

namespace App\Console\Commands;

use App\Enums\Mode;
use App\Services\VitoAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('admin:status {--fresh : Ask Vito again instead of using the last answer of the past minutes}')]
#[Description('What needs attention on the servers in Vito, and what is in order. Start here in admin mode.')]
class AdminStatusCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $overview = app(VitoAdmin::class)->overview((bool) $this->option('fresh'));

        return array_filter([
            'mode' => Mode::current()->value,
            'checked_at' => $overview['checked_at'],
            'error' => $overview['error'],
            'counts' => $overview['counts'],
            'needs_attention' => $overview['items'],
            'in_order' => array_map(fn (array $stats) => array_column($stats, 'text'), $overview['stats']),
            'versions' => array_map(fn (array $v) => array_intersect_key($v, array_flip(['name', 'installed', 'latest', 'state'])), $overview['versions']),
            'not_watched' => $overview['not_watched'] ?: null,
            'projects_without_dashboard_plugin' => $overview['without_plugin'] ?: null,
        ], fn (mixed $value) => $value !== null);
    }
}
