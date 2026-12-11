<?php

namespace App\Console\Commands;

use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\MigrationPlan;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('migrator:status')]
#[Description('Connections, inventory counts, open setup items and plan progress')]
class StatusCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $plan = MigrationPlan::query()->latest('id')->first();

        return [
            'connections' => collect(Provider::cases())->mapWithKeys(function (Provider $provider) {
                $connection = Connection::for($provider);

                return [$provider->value => array_filter([
                    'configured' => $connection->isConfigured(),
                    'status' => $connection->status ?? 'untested',
                    'message' => $connection->status_message,
                    'accounts' => $provider->hasAccounts() ? array_column($connection->accounts(), 'name') : null,
                    'last_synced' => $connection->last_synced_at?->toDateTimeString(),
                ], fn (mixed $value) => $value !== null)];
            })->all(),
            'inventory' => [
                'servers_by_panel' => Server::query()->selectRaw('panel, count(*) as total')->groupBy('panel')->pluck('total', 'panel')->all(),
                'servers_without_hetzner_match' => Server::query()->whereNull('hetzner_id')->orderBy('name')->pluck('name')->all(),
                'sites' => Site::query()->count(),
                'dns_records' => DnsRecord::query()->count(),
                'demo_data' => Server::query()->where('is_demo', true)->exists(),
            ],
            'setup' => [
                'open_items' => SetupItem::query()->blocking()->count(),
                'open_by_kind' => SetupItem::query()->blocking()->selectRaw('key, count(*) as total')->groupBy('key')->pluck('total', 'key')->all(),
            ],
            'plan' => $plan ? [
                'strategy' => $plan->strategy->value,
                'vito_project' => $plan->vito_project_name,
                'steps' => $plan->steps()->count(),
                'finished' => $plan->steps()->whereIn('status', [StepStatus::Done, StepStatus::Skipped])->count(),
                'failed' => $plan->steps()->where('status', StepStatus::Failed)->count(),
            ] : null,
        ];
    }
}
