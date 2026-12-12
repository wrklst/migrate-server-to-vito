<x-layouts.app title="Plan">
    <h1 class="text-2xl font-semibold tracking-tight">Create the migration plan</h1>
    <p class="mt-1 max-w-2xl text-sm text-stone-600">
        Rebuilding a machine needs a place for its sites in the meantime. Either the first server is emptied onto the second one on
        their old panel, or the sites are parked on a server that is already on Vito. Creating the plan changes nothing on your servers.
    </p>

    @if ($servers->count() < ($vitoServers->isEmpty() ? 2 : 1))
        <div class="mt-8 rounded-xl border border-dashed border-stone-300 bg-white px-6 py-12 text-center">
            <h2 class="text-base font-semibold">At least two SpinupWP or Forge servers are needed</h2>
            <p class="mx-auto mt-2 max-w-md text-sm text-stone-600">Sync the inventory first, so there is one server to empty and one to take its sites.</p>
            <div class="mt-6"><x-button variant="primary" :href="route('dashboard')">Go to the inventory</x-button></div>
        </div>
    @else
        <form method="POST" action="{{ route('plan.store') }}" class="mt-8 space-y-8">
            @csrf

            @if ($errors->any())
                <div role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">{{ $errors->first() }}</div>
            @endif

            <fieldset>
                <legend class="font-semibold">Where should the sites end up?</legend>
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    @foreach (\App\Enums\PlanStrategy::cases() as $strategy)
                        <label class="flex cursor-pointer gap-3 rounded-xl border border-stone-200 bg-white p-4 has-checked:border-stone-900 has-checked:bg-stone-100">
                            <input type="radio" name="strategy" value="{{ $strategy->value }}" class="mt-1 accent-stone-900" @checked(old('strategy', 'in_place') === $strategy->value)>
                            <span>
                                <span class="block text-sm font-medium">{{ $strategy->label() }}</span>
                                <span class="mt-1 block text-sm text-stone-600">{{ $strategy->description() }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <div>
                <label for="vito_project" class="font-semibold">Which Vito project do the servers go to?</label>
                <p class="mt-1 max-w-2xl text-sm text-stone-600">Rebuilt servers are added to this project. Create one plan per project, with the servers that belong to it.</p>

                @if ($projectsError)
                    <p class="mt-3 max-w-2xl rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        The projects could not be loaded from Vito: {{ $projectsError }}
                        <a href="{{ route('settings.edit') }}#vito" class="font-medium underline underline-offset-2">Open the Vito settings</a>
                    </p>
                @else
                    <select id="vito_project" name="vito_project" class="mt-3 block w-full max-w-md rounded-md border border-stone-300 bg-white px-3 py-2 text-sm focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900">
                        <option value="">Pick a project…</option>
                        @foreach ($projects as $project)
                            <option value="{{ $project['id'] }}" @selected((int) old('vito_project') === $project['id'])>{{ $project['name'] }}</option>
                        @endforeach
                    </select>
                @endif

                @error('vito_project')
                    <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="parking" class="font-semibold">Where are sites parked first?</label>
                <p class="mt-1 max-w-2xl text-sm text-stone-600">
                    Once a server is on Vito it can take the sites of the next one directly. That is the way to go for Forge servers
                    after the first SpinupWP servers were migrated, because sites cannot be staged on a Forge server from here.
                </p>
                <select id="parking" name="parking" class="mt-3 block w-full max-w-md rounded-md border border-stone-300 bg-white px-3 py-2 text-sm focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900">
                    <option value="">On server number 2, on its old panel</option>
                    @foreach ($vitoServers as $vitoServer)
                        <option value="{{ $vitoServer->id }}" @selected((int) old('parking') === $vitoServer->id)>On {{ $vitoServer->name }} (Vito, {{ $vitoServer->sites_count }} sites, {{ bytes($vitoServer->disk_total ? $vitoServer->disk_total - $vitoServer->disk_used : null) }} free)</option>
                    @endforeach
                </select>
            </div>

            <fieldset>
                <legend class="font-semibold">Order of the servers</legend>
                <p class="mt-1 max-w-2xl text-sm text-stone-600">
                    Number 1 is emptied first, onto number 2 or the parking server, which needs enough free disk space for both.
                    The suggestion starts with the server that uses the least disk space.
                </p>

                <div class="mt-3 overflow-hidden rounded-xl border border-stone-200 bg-white">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-stone-200 bg-stone-50 text-xs text-stone-500">
                            <tr>
                                <th scope="col" class="px-4 py-2 font-medium">Include</th>
                                <th scope="col" class="px-4 py-2 font-medium">Order</th>
                                <th scope="col" class="px-4 py-2 font-medium">Server</th>
                                <th scope="col" class="px-4 py-2 text-right font-medium">Sites</th>
                                <th scope="col" class="px-4 py-2 text-right font-medium">Disk used</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            @foreach ($servers as $index => $server)
                                <tr>
                                    <td class="px-4 py-2">
                                        <input type="checkbox" name="servers[]" value="{{ $server->id }}" aria-label="Include {{ $server->name }}" class="size-4 accent-stone-900" @checked(in_array($server->id, old('servers', $servers->pluck('id')->all())))>
                                    </td>
                                    <td class="px-4 py-2">
                                        <input type="number" name="order[{{ $server->id }}]" value="{{ old("order.{$server->id}", $index + 1) }}" min="1" max="999" aria-label="Position of {{ $server->name }}" class="w-16 rounded-md border border-stone-300 bg-white px-2 py-1 text-sm tabular-nums focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900">
                                    </td>
                                    <td class="px-4 py-2">
                                        <span class="font-medium">{{ $server->name }}</span>
                                        <x-badge :color="$server->panel->color()" class="ml-1">{{ $server->panel->label() }}</x-badge>
                                        <span class="block text-xs text-stone-500">{{ $server->ip_address }}@if ($server->size) · {{ $server->size }}@endif</span>
                                    </td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ $server->sites_count }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ bytes($server->disk_used) }} <span class="text-stone-400">of {{ bytes($server->disk_total) }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </fieldset>

            <x-button variant="primary">Create plan</x-button>
        </form>
    @endif
</x-layouts.app>
