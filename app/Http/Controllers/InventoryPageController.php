<?php

namespace App\Http\Controllers;

use App\Enums\Provider;
use App\Enums\StepStatus;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\MigrationPlan;
use App\Models\Server;
use App\Models\SetupItem;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class InventoryPageController extends Controller
{
    public function __invoke(): View
    {
        $plan = MigrationPlan::query()->latest('id')->first();
        $known = DnsRecord::query()->pluck('fqdn')->flip();

        return view('inventory', [
            'syncRunningSince' => Cache::get(InventoryController::RUNNING),
            'syncResult' => Cache::get(InventoryController::RESULT),
            'connections' => collect(Provider::cases())->map(fn (Provider $provider) => Connection::for($provider)),
            'servers' => Server::query()
                ->with(['sites' => fn ($query) => $query->orderBy('domain'), 'sites.targetServer', 'sites.originServer'])
                ->withCount('originalSites')
                ->orderBy('name')
                ->get(),
            'siteCount' => Site::query()->count(),
            'blocked' => SetupItem::query()->blocking()->whereNotNull('site_id')->selectRaw('site_id, count(*) as open')->groupBy('site_id')->pluck('open', 'site_id'),
            'sitesWithoutDns' => DnsRecord::query()->exists()
                ? Site::query()->orderBy('domain')->pluck('domain')->reject(fn (string $domain) => $known->has($domain))->values()
                : collect(),
            'plan' => $plan,
            'stepCount' => $plan?->steps()->count() ?? 0,
            'finishedStepCount' => $plan?->steps()->whereIn('status', [StepStatus::Done, StepStatus::Skipped])->count() ?? 0,
        ]);
    }
}
