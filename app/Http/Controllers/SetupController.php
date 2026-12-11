<?php

namespace App\Http\Controllers;

use App\Enums\SetupSupport;
use App\Models\SetupItem;
use App\Services\SetupAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class SetupController extends Controller
{
    public function index(): View
    {
        $items = SetupItem::query()->with(['site', 'server'])->get()
            ->sortBy(fn (SetupItem $item) => [$item->site?->domain ?? '', $item->server->name])
            ->groupBy('key');

        $describe = fn (Collection $group, string $key) => [
            'key' => $key,
            ...(SetupAudit::CATALOG[$key] ?? ['label' => $key, 'outcome' => '']),
            'items' => $group,
            'open' => $group->filter->isBlocking()->count(),
        ];

        [$unsupported, $automatic] = $items->map($describe)->values()
            ->partition(fn (array $group) => $group['items']->first()->support === SetupSupport::Unsupported);

        return view('setup', [
            'unsupported' => $unsupported->sortByDesc('open')->values(),
            'automatic' => $automatic->sortBy('label')->values(),
            'openCount' => SetupItem::query()->blocking()->count(),
        ]);
    }

    /**
     * Take setup on by hand, for one site or server or for all of them, so it no longer stops the migration.
     */
    public function acknowledge(Request $request, string $key): RedirectResponse
    {
        $this->items($request, $key)->blocking()->update(['acknowledged_at' => now()]);

        return redirect()->to(route('setup.index').'#'.$key);
    }

    public function reopen(Request $request, string $key): RedirectResponse
    {
        $this->items($request, $key)->update(['acknowledged_at' => null]);

        return redirect()->to(route('setup.index').'#'.$key);
    }

    /**
     * @return Builder<SetupItem>
     */
    private function items(Request $request, string $key)
    {
        $validated = $request->validate(['item' => ['nullable', 'integer']]);

        return SetupItem::query()
            ->where('key', $key)
            ->where('support', SetupSupport::Unsupported)
            ->when($validated['item'] ?? null, fn ($query, $id) => $query->whereKey($id));
    }
}
