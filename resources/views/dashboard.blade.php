<x-layouts.app>
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight">Inventory</h1>
            <p class="mt-1 text-sm text-stone-600">
                @if ($servers->isEmpty())
                    Nothing imported yet.
                @else
                    {{ $servers->count() }} {{ Str::plural('server', $servers->count()) }} and {{ $siteCount }} {{ Str::plural('site', $siteCount) }},
                    {{ $servers->where('panel', \App\Enums\Panel::Vito)->count() }} of the servers already on Vito.
                @endif
            </p>
        </div>

        <form method="POST" action="{{ route('inventory.sync') }}">
            @csrf
            <x-button variant="{{ $servers->isEmpty() ? 'primary' : 'secondary' }}" :disabled="(bool) $syncRunningSince">{{ $syncRunningSince ? 'Syncing…' : 'Sync inventory' }}</x-button>
        </form>
    </div>

    @if ($syncRunningSince)
        {{-- The sync runs after the page was answered; look again until it is through. --}}
        @push('head')
            <meta http-equiv="refresh" content="5">
        @endpush
        <div role="status" class="mt-4 rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900">
            Reading servers, sites and DNS records from the connected providers since
            {{ \Illuminate\Support\Carbon::parse($syncRunningSince)->diffForHumans(short: true) }}.
            This takes a few minutes and changes nothing anywhere. The page refreshes until it is done.
        </div>
    @elseif ($syncResult)
        <div role="{{ $syncResult['ok'] ? 'status' : 'alert' }}" @class(['mt-4 rounded-lg border px-4 py-3 text-sm', 'border-emerald-200 bg-emerald-50 text-emerald-900' => $syncResult['ok'], 'border-red-200 bg-red-50 text-red-900' => ! $syncResult['ok']])>
            <p class="font-medium">Last sync {{ \Illuminate\Support\Carbon::parse($syncResult['finished_at'])->diffForHumans() }}</p>
            <p class="mt-1 whitespace-pre-line">{{ $syncResult['summary'] }}</p>
        </div>
    @endif

    <section aria-labelledby="connections-heading" class="mt-6">
        <h2 id="connections-heading" class="sr-only">Connections</h2>
        <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($connections as $connection)
                <li>
                    <a href="{{ route('settings.edit') }}#{{ $connection->provider->value }}" class="flex h-full items-start gap-3 rounded-lg border border-stone-200 bg-white p-3 hover:border-stone-300">
                        <span @class([
                            'mt-1.5 size-2 shrink-0 rounded-full',
                            'bg-emerald-500' => $connection->status === 'ok',
                            'bg-red-500' => $connection->status === 'failed',
                            'bg-stone-300' => ! in_array($connection->status, ['ok', 'failed']),
                        ])></span>
                        <span class="min-w-0">
                            <span class="block text-sm font-medium">{{ $connection->provider->label() }}</span>
                            <span class="block truncate text-xs text-stone-500">
                                @if (! $connection->isConfigured())
                                    Not connected
                                @elseif ($connection->status === 'failed')
                                    Connection failed
                                @elseif ($connection->last_synced_at)
                                    Synced {{ $connection->last_synced_at->diffForHumans() }}
                                @else
                                    {{ $connection->status === 'ok' ? 'Connected' : 'Not tested' }}
                                @endif
                            </span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>

    @if ($servers->isEmpty())
        <div class="mt-8 rounded-xl border border-dashed border-stone-300 bg-white px-6 py-12 text-center">
            <h2 class="text-base font-semibold">Start by connecting your accounts</h2>
            <p class="mx-auto mt-2 max-w-xl text-sm text-stone-600">
                Add the API keys for SpinupWP, Forge, Hetzner, Vito and your DNS providers in the settings, then sync. Servers and sites are read
                from SpinupWP and Forge, matched to Hetzner by IP address, and their DNS records are looked up at bunny.net and Cloudflare.
            </p>
            <div class="mt-6 flex flex-wrap justify-center gap-3">
                <x-button variant="primary" :href="route('settings.edit')">Open settings</x-button>
                <form method="POST" action="{{ route('demo.store') }}">
                    @csrf
                    <x-button>Try it with demo data</x-button>
                </form>
            </div>
        </div>
    @else
        @if ($plan)
            <a href="{{ route('plan.show') }}" class="mt-6 flex flex-wrap items-center gap-4 rounded-lg border border-stone-200 bg-white p-4 hover:border-stone-300">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium">Migration plan · {{ $plan->strategy->label() }}</p>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-stone-100" role="progressbar" aria-label="Plan progress" aria-valuemin="0" aria-valuemax="{{ $stepCount }}" aria-valuenow="{{ $finishedStepCount }}">
                        <div class="h-full rounded-full bg-emerald-500" style="width: {{ $stepCount ? $finishedStepCount / $stepCount * 100 : 0 }}%"></div>
                    </div>
                </div>
                <p class="text-sm text-stone-600 tabular-nums">{{ $finishedStepCount }} of {{ $stepCount }} steps done</p>
            </a>
        @else
            <div class="mt-6 flex flex-wrap items-center gap-4 rounded-lg border border-stone-200 bg-white p-4">
                <p class="min-w-0 flex-1 text-sm text-stone-600">No migration plan yet. Create one to get the ordered list of steps that recycles each server.</p>
                <x-button variant="primary" :href="route('plan.show')">Create plan</x-button>
            </div>
        @endif

        @if ($sitesWithoutDns->isNotEmpty())
            <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <strong class="font-semibold">{{ $sitesWithoutDns->count() }} {{ Str::plural('site', $sitesWithoutDns->count()) }} without a record at a connected DNS provider:</strong>
                {{ $sitesWithoutDns->take(8)->implode(', ') }}{{ $sitesWithoutDns->count() > 8 ? ' and more' : '' }}.
                Their DNS has to be switched by hand.
            </div>
        @endif

        <section aria-labelledby="servers-heading" class="mt-8">
            <h2 id="servers-heading" class="text-sm font-semibold tracking-wide text-stone-500 uppercase">Servers</h2>

            <ul class="mt-3 grid gap-4 lg:grid-cols-2">
                @foreach ($servers as $server)
                    <li class="rounded-xl border border-stone-200 bg-white">
                        <div class="flex flex-wrap items-start gap-x-3 gap-y-1 p-4">
                            <div class="min-w-0 flex-1">
                                <h3 class="truncate font-semibold">{{ $server->name }}</h3>
                                <p class="mt-0.5 text-xs text-stone-500">
                                    <span class="font-mono">{{ $server->ip_address }}</span>
                                    @if ($server->size) · {{ $server->size }} @endif
                                    @if ($server->region) · {{ $server->region }} @endif
                                    @if ($server->ubuntu_version) · Ubuntu {{ $server->ubuntu_version }} @endif
                                </p>
                            </div>
                            <x-badge :color="$server->panel->color()">{{ $server->panel->label() }}</x-badge>
                            @if (! $server->hetzner_id && $server->hosted_at_hetzner)
                                <x-badge color="amber" title="The machine is at Hetzner, but in a project that is not connected. Add the token of that project in the settings, then sync; until then it cannot be snapshotted or rebuilt from here.">Hetzner project not connected</x-badge>
                            @elseif (! $server->hetzner_id && $server->hosted_at_hetzner === false)
                                <x-badge color="red" title="The address of this machine does not belong to Hetzner, so it cannot be snapshotted or rebuilt from here.">Not at Hetzner</x-badge>
                            @elseif (! $server->hetzner_id)
                                <x-badge color="zinc" title="Connect Hetzner in the settings and sync to find the machine.">Hetzner not checked</x-badge>
                            @endif
                        </div>

                        @if ($server->disk_total)
                            <div class="px-4 pb-3">
                                <div class="flex justify-between text-xs text-stone-500">
                                    <span>Disk</span>
                                    <span class="tabular-nums">{{ bytes($server->disk_used) }} of {{ bytes($server->disk_total) }}</span>
                                </div>
                                <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-stone-100">
                                    <div @class(['h-full rounded-full', 'bg-stone-400' => $server->diskUsedPercent() < 80, 'bg-red-500' => $server->diskUsedPercent() >= 80]) style="width: {{ $server->diskUsedPercent() }}%"></div>
                                </div>
                            </div>
                        @endif

                        <ul class="divide-y divide-stone-100 border-t border-stone-100 text-sm">
                            @forelse ($server->sites as $site)
                                <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2">
                                    <span class="min-w-0 flex-1 truncate">{{ $site->domain }}</span>
                                    @if ($blocked[$site->id] ?? false)
                                        <a href="{{ route('setup.index') }}"><x-badge color="red">{{ $blocked[$site->id] }} setup {{ Str::plural('item', $blocked[$site->id]) }} open</x-badge></a>
                                    @endif
                                    @if ($site->origin_server_id !== $server->id)
                                        <x-badge color="sky">from {{ $site->originServer->name }}</x-badge>
                                    @endif
                                    @if ($site->targetServer && ($site->target_server_id !== $server->id || $server->panel !== \App\Enums\Panel::Vito))
                                        <span class="text-xs text-stone-500">→ {{ $site->targetServer->name }} on Vito</span>
                                    @elseif ($site->targetServer)
                                        <span class="text-xs text-emerald-700">Migrated</span>
                                    @endif
                                    @if ($site->php_version)
                                        <span class="text-xs text-stone-400 tabular-nums">PHP {{ $site->php_version }}</span>
                                    @endif
                                </li>
                            @empty
                                <li class="px-4 py-3 text-stone-500">No sites on this server.</li>
                            @endforelse
                        </ul>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-layouts.app>
