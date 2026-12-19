@php
    $vito = rtrim((string) \App\Models\Connection::for(\App\Enums\Provider::Vito)->value('url'), '/');
    $items = collect($overview['items'] ?? []);
    $open = $items->whereIn('level', ['urgent', 'todo']);
    $dot = fn (string $level): string => match ($level) {
        'urgent' => 'bg-red-500',
        'todo' => 'bg-amber-500',
        default => 'bg-stone-300',
    };
@endphp

<x-layouts.app title="Dashboard">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-[28px] leading-tight font-medium">Vito</h1>
            <p class="mt-1 text-sm text-stone-600">
                @if ($overview && ! $error)
                    <span class="tabular-nums">{{ $overview['counts']['servers'] }}</span> {{ Str::plural('server', $overview['counts']['servers']) }},
                    <span class="tabular-nums">{{ $overview['counts']['sites'] }}</span> {{ Str::plural('site', $overview['counts']['sites']) }} in
                    <span class="tabular-nums">{{ $overview['counts']['projects'] }}</span> {{ Str::plural('project', $overview['counts']['projects']) }}
                    <span class="text-stone-500">· checked {{ \Illuminate\Support\Carbon::parse($overview['checked_at'])->diffForHumans() }}</span>
                @else
                    What needs attention on your servers, and what the assistant can do for you
                @endif
            </p>
        </div>

        <div class="flex items-center gap-2">
            @if ($vito)
                <x-button :href="$vito" target="_blank" rel="noopener">Open Vito</x-button>
            @endif
            <form method="POST" action="{{ route('dashboard.refresh') }}">
                @csrf
                <x-button variant="primary">Check again</x-button>
            </form>
        </div>
    </div>

    @if ($error)
        <div role="alert" class="mt-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
            {{ $error }}
            @unless ($overview)
                <a href="{{ route('settings.edit') }}#vito" class="ml-1 font-medium underline underline-offset-2">Settings</a>
            @endunless
        </div>
    @endif

    @if ($overview && ! $error)
        <div class="mt-8 grid items-start gap-6 lg:grid-cols-3">
            <section aria-labelledby="attention-heading" class="rounded-2xl border border-stone-900/8 bg-white lg:col-span-2">
                <div class="flex items-baseline justify-between gap-4 px-5 pt-5 pb-3">
                    <h2 id="attention-heading" class="text-base font-medium">Needs attention</h2>
                    <p class="text-sm text-stone-500 tabular-nums">
                        @if ($open->isEmpty())
                            Nothing open
                        @else
                            {{ collect(['urgent' => $open->where('level', 'urgent')->count(), 'to do' => $open->where('level', 'todo')->count()])->filter()->map(fn ($n, $what) => "{$n} {$what}")->implode(' · ') }}
                        @endif
                    </p>
                </div>

                @if ($items->isEmpty())
                    <p class="flex items-center gap-2.5 px-5 pb-5 text-sm text-stone-600">
                        <span class="size-2 rounded-full bg-emerald-500"></span>
                        Every server, site, backup and update in Vito is as it should be
                    </p>
                @else
                    <ul class="divide-y divide-stone-900/6 border-t border-stone-900/6">
                        @foreach ($items as $item)
                            <li class="grid grid-cols-[8px_1fr_auto] items-start gap-x-3 px-5 py-3">
                                <span class="mt-1.5 size-2 rounded-full {{ $dot($item['level']) }}" title="{{ ucfirst($item['level']) }}"></span>
                                <div class="min-w-0">
                                    <p class="text-sm text-stone-900">{{ $item['title'] }}</p>
                                    @if ($item['detail'])
                                        <p class="mt-0.5 truncate text-sm text-stone-600" title="{{ $item['detail'] }}">{{ $item['detail'] }}</p>
                                    @endif
                                    <p class="mt-1 font-mono text-xs text-stone-500">{{ $item['area'] }}@if ($item['server']) · {{ $item['server'] }}@endif</p>
                                </div>
                                @if ($item['url'])
                                    <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="text-sm text-stone-600 underline-offset-2 hover:text-stone-900 hover:underline">Open</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($overview['without_plugin'])
                    <p class="border-t border-stone-900/6 px-5 py-3 text-sm text-stone-600">
                        Not watched: {{ implode(', ', $overview['without_plugin']) }}. These projects need the Dashboard plugin in Vito.
                    </p>
                @endif
            </section>

            <section aria-labelledby="order-heading" class="rounded-2xl border border-stone-900/8 bg-white p-5">
                <h2 id="order-heading" class="text-base font-medium">In order</h2>
                <dl class="mt-3 space-y-4">
                    @foreach ($overview['stats'] as $area => $stats)
                        <div>
                            <dt class="text-xs text-stone-500">{{ $area }}</dt>
                            @foreach ($stats as $stat)
                                <dd class="mt-1.5 flex items-center gap-2.5 text-sm tabular-nums">
                                    <span class="size-2 shrink-0 rounded-full {{ $stat['ok'] ? 'bg-emerald-500' : 'bg-amber-500' }}"></span>
                                    <span class="{{ $stat['ok'] ? 'text-stone-700' : 'text-stone-900' }}">{{ $stat['text'] }}</span>
                                </dd>
                            @endforeach
                        </div>
                    @endforeach
                    @foreach ($overview['not_watched'] as $area => $plugin)
                        <div>
                            <dt class="text-xs text-stone-500">{{ $area }}</dt>
                            <dd class="mt-1.5 flex items-center gap-2.5 text-sm text-stone-600">
                                <span class="size-2 shrink-0 rounded-full bg-stone-300"></span>Not watched, needs {{ $plugin }}
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        </div>
    @endif

    <section aria-labelledby="tasks-heading" class="mt-12">
        <div class="max-w-3xl">
            <h2 id="tasks-heading" class="text-base font-medium">Ask the assistant</h2>
            <p class="mt-1 text-sm text-stone-600">
                Say what you want in your own words, in the <a href="{{ route('assistant.index') }}" class="underline underline-offset-2">assistant</a>
                or in Claude Code in this project. It works through Vito and on the servers, and stops to ask before it changes DNS or deletes anything.
            </p>
        </div>

        <ul class="mt-5 grid gap-4 md:grid-cols-2">
            @foreach ($tasks as $task)
                <li class="flex flex-col rounded-2xl border border-stone-900/8 bg-white p-5">
                    <h3 class="text-sm font-medium">{{ $task['title'] }}</h3>
                    <p class="mt-1 text-sm text-stone-600">{{ $task['summary'] }}</p>
                    <div class="mt-4 flex items-center gap-2 rounded-lg bg-stone-100 py-1.5 pr-1.5 pl-3">
                        <code class="min-w-0 flex-1 truncate font-mono text-xs text-stone-800">{{ $task['prompt'] }}</code>
                        <a href="{{ route('assistant.index', ['prompt' => $task['prompt']]) }}" class="shrink-0 rounded-md bg-white px-2 py-1 text-xs font-medium text-stone-800 ring-1 ring-stone-900/8 transition-colors hover:bg-stone-50">Ask</a>
                    </div>
                    <p class="mt-3 font-mono text-xs text-stone-500">{{ $task['uses'] }}@if ($task['asks']) · asks {{ $task['asks'] }}@endif</p>
                </li>
            @endforeach
        </ul>
    </section>

    @if ($overview && ! $error)
        <section aria-labelledby="servers-heading" class="mt-12">
            <h2 id="servers-heading" class="text-base font-medium">Servers</h2>
            <div class="mt-4 overflow-x-auto rounded-2xl border border-stone-900/8 bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-stone-500">
                        <tr class="border-b border-stone-900/6">
                            <th scope="col" class="px-5 py-2.5 font-normal">Server</th>
                            <th scope="col" class="px-5 py-2.5 font-normal">Project</th>
                            <th scope="col" class="px-5 py-2.5 font-normal">Address</th>
                            <th scope="col" class="px-5 py-2.5 text-right font-normal">Sites</th>
                            <th scope="col" class="px-5 py-2.5 font-normal"><span class="sr-only">Domains</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-900/6">
                        @foreach ($overview['projects'] as $project)
                            @foreach ($project['servers'] as $server)
                                <tr class="hover:bg-stone-50">
                                    <td class="px-5 py-2.5 whitespace-nowrap">
                                        <a href="{{ $vito }}/servers/{{ $server['id'] }}" target="_blank" rel="noopener" class="font-medium text-stone-900 hover:underline">{{ $server['name'] }}</a>
                                    </td>
                                    <td class="px-5 py-2.5 whitespace-nowrap text-stone-600">{{ $project['name'] }}</td>
                                    <td class="px-5 py-2.5 font-mono text-xs whitespace-nowrap text-stone-600">{{ $server['ip'] }}</td>
                                    <td class="px-5 py-2.5 text-right tabular-nums text-stone-700">{{ $server['sites'] }}</td>
                                    <td class="max-w-md truncate px-5 py-2.5 text-stone-500" title="{{ implode(', ', $server['domains']) }}">{{ implode(', ', $server['domains']) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</x-layouts.app>
