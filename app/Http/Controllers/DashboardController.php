<?php

namespace App\Http\Controllers;

use App\Enums\Mode;
use App\Services\Tasks;
use App\Services\VitoAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * The start page. In admin mode: what needs attention in Vito and what the assistant can do. In migration mode
 * the inventory, where a migration starts.
 */
class DashboardController extends Controller
{
    public function __invoke(VitoAdmin $admin): View|RedirectResponse
    {
        if (Mode::current() === Mode::Migration) {
            return to_route('inventory');
        }

        try {
            $overview = $admin->overview();
        } catch (Throwable $exception) {
            // Vito not connected yet: the page says so instead of failing.
            $overview = null;
            $error = $exception->getMessage();
        }

        return view('dashboard', [
            'overview' => $overview,
            'error' => $overview['error'] ?? $error ?? null,
            'tasks' => Tasks::all(),
        ]);
    }

    public function refresh(VitoAdmin $admin): RedirectResponse
    {
        try {
            $admin->overview(fresh: true);
        } catch (Throwable) {
            // The page shows what went wrong.
        }

        return to_route('dashboard');
    }

    public function mode(Request $request): RedirectResponse
    {
        $mode = Mode::from($request->validate(['mode' => 'required|in:admin,migration'])['mode']);
        $mode->activate();

        return to_route($mode === Mode::Admin ? 'dashboard' : 'inventory')->with('success', "{$mode->label()} mode.");
    }
}
