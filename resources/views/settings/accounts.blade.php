@php
    $accounts = $connection->accounts();
    $label = $provider->accountLabel();
    $accountErrors = request('account') === $provider->value ? $errors->getBag('account') : new \Illuminate\Support\MessageBag;
    $inputClasses = 'mt-1 block w-full rounded-md border border-stone-300 bg-white px-3 py-2 text-sm placeholder:text-stone-400 focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900';
@endphp

<div @class(['border-stone-200', 'mb-6 border-b pb-6' => $provider->fields() !== []])>
    <h3 class="text-sm font-medium">{{ ucfirst(Str::plural($label)) }}</h3>

    @if ($accounts === [])
        <p class="mt-1 text-sm text-stone-600">Nothing connected yet. Add one entry per {{ $label }}, each with its own token.</p>
    @else
        <ul class="mt-2 divide-y divide-stone-100 rounded-md border border-stone-200">
            @foreach ($accounts as $account)
                <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm">
                    @php $renameErrors = $errors->getBag("rename_{$account['id']}"); @endphp
                    <form method="POST" action="{{ route('settings.accounts.update', [$provider, $account['id']]) }}" class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                        @csrf
                        @method('PATCH')
                        <label for="{{ $provider->value }}-rename-{{ $account['id'] }}" class="sr-only">Name of {{ $label }} {{ $account['name'] }}</label>
                        <input id="{{ $provider->value }}-rename-{{ $account['id'] }}" name="name" value="{{ $renameErrors->any() ? old('name') : $account['name'] }}" autocomplete="off" class="w-44 min-w-0 rounded-md border border-stone-300 bg-white px-2 py-1 text-sm font-medium focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900">
                        <x-button variant="ghost">Rename</x-button>
                        @if ($renameErrors->has('name'))
                            <p class="w-full text-sm text-red-700">{{ $renameErrors->first('name') }}</p>
                        @endif
                    </form>
                    <span class="text-xs text-stone-500 tabular-nums">
                        @if ($provider === \App\Enums\Provider::Hetzner)
                            {{ \App\Models\Server::query()->where('hetzner_project', $account['id'])->count() }} servers matched
                        @else
                            {{ \App\Models\DnsRecord::query()->where('provider', $provider)->where('account', $account['id'])->distinct()->count('zone_id') }} zones read
                        @endif
                    </span>
                    <span class="font-mono text-xs text-stone-500">ends in {{ Str::substr($account['token'], -4) }}</span>
                    <form method="POST" action="{{ route('settings.accounts.destroy', [$provider, $account['id']]) }}">
                        @csrf
                        @method('DELETE')
                        <x-button variant="ghost" aria-label="Remove {{ $label }} {{ $account['name'] }}" onclick="return confirm('Remove this {{ $label }} and its token?')">Remove</x-button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('settings.accounts.store', $provider) }}" class="mt-4 grid gap-3 sm:grid-cols-[1fr_2fr_auto] sm:items-start">
        @csrf
        <div>
            <label for="{{ $provider->value }}-account-name" class="block text-sm font-medium">{{ ucfirst($label) }} name</label>
            <input id="{{ $provider->value }}-account-name" name="name" value="{{ $accountErrors->any() ? old('name') : '' }}" autocomplete="off" placeholder="e.g. Clients" class="{{ $inputClasses }}">
            @if ($accountErrors->has('name'))
                <p class="mt-1 text-sm text-red-700">{{ $accountErrors->first('name') }}</p>
            @endif
        </div>
        <div>
            <label for="{{ $provider->value }}-account-token" class="block text-sm font-medium">API token</label>
            <input id="{{ $provider->value }}-account-token" name="token" type="password" autocomplete="off" class="{{ $inputClasses }} font-mono">
            @if ($accountErrors->has('token'))
                <p class="mt-1 text-sm text-red-700">{{ $accountErrors->first('token') }}</p>
            @else
                <p class="mt-1 text-xs text-stone-500">{{ $provider->tokenHelp() }}</p>
            @endif
        </div>
        <div class="sm:pt-6">
            <x-button variant="primary">Add {{ $label }}</x-button>
        </div>
    </form>
</div>
