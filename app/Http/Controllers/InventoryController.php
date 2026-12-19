<?php

namespace App\Http\Controllers;

use App\Enums\Provider;
use App\Models\Server;
use App\Services\ApiError;
use App\Services\DemoData;
use App\Services\InventorySync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

class InventoryController extends Controller
{
    public const string RUNNING = 'inventory.sync.running';

    public const string RESULT = 'inventory.sync.result';

    /**
     * Start reading the inventory. Reading every site of every panel takes minutes, more so when a provider makes
     * us wait, which is longer than a browser or the web server waits for a page. So the answer goes out at once
     * and the work is done after it; the dashboard shows that it is running and what came of it.
     */
    public function sync(InventorySync $sync): RedirectResponse
    {
        if (Server::query()->where('is_demo', true)->exists()) {
            return to_route('inventory')->with('error', 'Remove the demo data before syncing your real inventory.');
        }

        if (Cache::has(self::RUNNING)) {
            return to_route('inventory');
        }

        // Forgotten by itself after a while, so a run that died does not keep the next one from starting.
        Cache::put(self::RUNNING, now()->toIso8601String(), now()->addMinutes(20));
        Cache::forget(self::RESULT);

        defer(function () use ($sync): void {
            set_time_limit(900);
            ignore_user_abort(true);

            try {
                $results = collect($sync->sync());

                Cache::put(self::RESULT, [
                    'ok' => $results->contains(fn (array $result) => $result['ok']),
                    'summary' => $results->map(fn (array $result, string $provider) => Provider::from($provider)->label().': '.$result['message'])->implode("\n"),
                    'finished_at' => now()->toIso8601String(),
                ], now()->addDay());
            } catch (Throwable $exception) {
                report($exception);

                Cache::put(self::RESULT, ['ok' => false, 'summary' => 'The sync stopped: '.ApiError::describe($exception), 'finished_at' => now()->toIso8601String()], now()->addDay());
            } finally {
                Cache::forget(self::RUNNING);
            }
        });

        return to_route('inventory');
    }

    /**
     * The address of the sync is only posted to. A reload of the page that follows, or a bookmark, lands here.
     */
    public function show(): RedirectResponse
    {
        return to_route('inventory');
    }

    public function loadDemo(DemoData $demo): RedirectResponse
    {
        if (Server::query()->exists()) {
            return to_route('inventory')->with('error', 'Demo data can only be loaded into an empty inventory.');
        }

        $demo->load();

        return to_route('inventory')->with('success', 'Demo data loaded. Nothing is sent to any API while it is in place.');
    }

    public function clearDemo(DemoData $demo): RedirectResponse
    {
        $demo->clear();

        return to_route('inventory')->with('success', 'Demo data removed.');
    }
}
