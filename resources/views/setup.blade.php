<x-layouts.app title="Setup">
    <h1 class="text-2xl font-semibold tracking-tight">Setup</h1>
    <p class="mt-1 max-w-3xl text-sm text-stone-600">
        Everything the sites and servers are set up with on their old panel, read during sync. What the migration cannot recreate in Vito yet
        stops the move of that site, or the rebuild of that server, until support for it was added here or you take it on by hand.
    </p>

    @if ($unsupported->isEmpty() && $automatic->isEmpty())
        <div class="mt-8 rounded-xl border border-dashed border-stone-300 bg-white px-6 py-12 text-center">
            <h2 class="text-base font-semibold">Nothing inspected yet</h2>
            <p class="mx-auto mt-2 max-w-md text-sm text-stone-600">The setup of every site is read from SpinupWP and Forge when the inventory is synced.</p>
            <div class="mt-6"><x-button variant="primary" :href="route('dashboard')">Go to the inventory</x-button></div>
        </div>
    @else
        <section aria-labelledby="unsupported-heading" class="mt-8">
            <div class="flex flex-wrap items-baseline gap-3">
                <h2 id="unsupported-heading" class="text-lg font-semibold tracking-tight">Not carried over yet</h2>
                <span class="text-sm text-stone-500">
                    {{ $openCount === 0 ? 'Nothing is stopping the migration.' : "{$openCount} open, each stops its site or server." }}
                </span>
            </div>

            @if ($unsupported->isEmpty())
                <p class="mt-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">Everything that was found is carried over by the migration.</p>
            @endif

            <div class="mt-3 space-y-4">
                @foreach ($unsupported as $group)
                    <div id="{{ $group['key'] }}" class="rounded-xl border border-stone-200 bg-white">
                        <div class="flex flex-wrap items-start gap-x-4 gap-y-2 p-4">
                            <div class="min-w-0 flex-1">
                                <h3 class="font-semibold">
                                    {{ $group['label'] }}
                                    <span class="ml-1 text-sm font-normal text-stone-500">{{ $group['items']->count() }} {{ Str::plural('use', $group['items']->count()) }}</span>
                                </h3>
                                <p class="mt-1 max-w-2xl text-sm text-stone-600">{{ $group['outcome'] }}</p>
                            </div>

                            @if ($group['open'] > 0)
                                <x-badge color="red">{{ $group['open'] }} open</x-badge>
                                <form method="POST" action="{{ route('setup.acknowledge', $group['key']) }}">
                                    @csrf
                                    <x-button onclick="return confirm('Take this on by hand for all {{ $group['open'] }} open uses? The migration will no longer stop for it.')">Take on by hand for all</x-button>
                                </form>
                            @else
                                <x-badge color="zinc">Taken on by hand</x-badge>
                            @endif
                        </div>

                        <ul class="divide-y divide-stone-100 border-t border-stone-100 text-sm">
                            @foreach ($group['items'] as $item)
                                <li class="flex flex-wrap items-start gap-x-4 gap-y-1 px-4 py-2.5">
                                    <div class="min-w-0 flex-1">
                                        <p class="font-medium">
                                            {{ $item->site?->domain ?? $item->server->name }}
                                            <span class="font-normal text-stone-500">{{ $item->site ? "on {$item->server->name}" : 'server' }}</span>
                                        </p>
                                        @if ($item->detail)
                                            <p class="mt-0.5 font-mono text-xs break-words whitespace-pre-line text-stone-600">{{ $item->detail }}</p>
                                        @endif
                                    </div>

                                    <form method="POST" action="{{ route($item->isBlocking() ? 'setup.acknowledge' : 'setup.reopen', $item->key) }}">
                                        @csrf
                                        <input type="hidden" name="item" value="{{ $item->id }}">
                                        @if ($item->isBlocking())
                                            <x-button variant="ghost" aria-label="Take {{ $group['label'] }} of {{ $item->site?->domain ?? $item->server->name }} on by hand">Take on by hand</x-button>
                                        @else
                                            <span class="mr-2 text-xs text-stone-500">By hand</span>
                                            <x-button variant="ghost" aria-label="Stop the migration again for {{ $group['label'] }} of {{ $item->site?->domain ?? $item->server->name }}">Undo</x-button>
                                        @endif
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </section>

        <section aria-labelledby="automatic-heading" class="mt-10">
            <h2 id="automatic-heading" class="text-lg font-semibold tracking-tight">Carried over, or a step of the plan</h2>

            <div class="mt-3 overflow-hidden rounded-xl border border-stone-200 bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-stone-200 bg-stone-50 text-xs text-stone-500">
                        <tr>
                            <th scope="col" class="px-4 py-2 font-medium">Setup</th>
                            <th scope="col" class="px-4 py-2 font-medium">What the migration does</th>
                            <th scope="col" class="px-4 py-2 text-right font-medium">Uses</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-100">
                        @foreach ($automatic as $group)
                            <tr class="align-top">
                                <th scope="row" class="px-4 py-2.5 font-medium whitespace-nowrap">{{ $group['label'] }}</th>
                                <td class="px-4 py-2.5 text-stone-600">
                                    {{ $group['outcome'] }}
                                    <span class="mt-0.5 block text-xs text-stone-500">{{ $group['items']->pluck('detail')->filter()->countBy()->sortDesc()->take(4)->map(fn ($count, $detail) => Str::limit(Str::before($detail, "\n"), 50)." ×{$count}")->implode(' · ') }}</span>
                                </td>
                                <td class="px-4 py-2.5 text-right tabular-nums">{{ $group['items']->count() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</x-layouts.app>
