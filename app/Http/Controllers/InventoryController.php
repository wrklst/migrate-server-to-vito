<?php

namespace App\Http\Controllers;

use App\Enums\Provider;
use App\Models\Server;
use App\Services\DemoData;
use App\Services\InventorySync;
use Illuminate\Http\RedirectResponse;

class InventoryController extends Controller
{
    public function sync(InventorySync $sync): RedirectResponse
    {
        if (Server::query()->where('is_demo', true)->exists()) {
            return back()->with('error', 'Remove the demo data before syncing your real inventory.');
        }

        // Reading every site of every panel takes a while, more so when a provider makes us wait.
        set_time_limit(900);

        $results = collect($sync->sync());

        $summary = $results
            ->map(fn (array $result, string $provider) => Provider::from($provider)->label().': '.$result['message'])
            ->implode("\n");

        return back()->with($results->contains(fn (array $result) => $result['ok']) ? 'success' : 'error', $summary);
    }

    public function loadDemo(DemoData $demo): RedirectResponse
    {
        if (Server::query()->exists()) {
            return back()->with('error', 'Demo data can only be loaded into an empty inventory.');
        }

        $demo->load();

        return back()->with('success', 'Demo data loaded. Nothing is sent to any API while it is in place.');
    }

    public function clearDemo(DemoData $demo): RedirectResponse
    {
        $demo->clear();

        return to_route('dashboard')->with('success', 'Demo data removed.');
    }
}
