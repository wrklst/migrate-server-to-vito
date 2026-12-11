<x-layouts.app title="Settings">
    <h1 class="text-2xl font-semibold tracking-tight">Settings</h1>
    <p class="mt-1 max-w-2xl text-sm text-stone-600">
        API keys are stored encrypted in the local database and are never shown again after saving. Saving a connection tests it right away.
    </p>

    <div class="mt-8 space-y-6">
        @foreach ($connections as $connection)
            @php $provider = $connection->provider; @endphp

            <section id="{{ $provider->value }}" aria-labelledby="{{ $provider->value }}-heading" class="grid gap-x-8 gap-y-4 rounded-xl border border-stone-200 bg-white p-5 md:grid-cols-3">
                <div>
                    <h2 id="{{ $provider->value }}-heading" class="font-semibold">{{ $provider->label() }}</h2>
                    <p class="mt-1 text-sm text-stone-600">{{ $provider->description() }}</p>

                    <p class="mt-3">
                        @if (! $connection->isConfigured())
                            <x-badge>Not connected</x-badge>
                        @elseif ($connection->status === 'ok')
                            <x-badge color="emerald">Connected</x-badge>
                        @elseif ($connection->status === 'failed')
                            <x-badge color="red">Failed</x-badge>
                        @else
                            <x-badge>Not tested</x-badge>
                        @endif
                    </p>
                    @if ($connection->status_message)
                        <p class="mt-2 text-xs break-words text-stone-500">{{ $connection->status_message }}</p>
                    @endif
                </div>

                <div class="md:col-span-2">
                    @if ($provider->hasAccounts())
                        @include('settings.accounts')
                    @endif

                    <form method="POST" action="{{ route('settings.update', $provider) }}" @class(['space-y-4', 'hidden' => $provider->fields() === []])>
                        @csrf
                        @method('PUT')

                        @foreach ($provider->fields() as $field)
                            @php
                                $id = "{$provider->value}-{$field['key']}";
                                $isSecret = $field['secret'] ?? false;
                                $saved = $connection->value($field['key']);
                                $value = $isSecret ? '' : old($field['key'], $saved);
                                $hasError = $errors->has($field['key']) && old('_provider') === $provider->value;
                                $inputClasses = 'mt-1 block w-full rounded-md border border-stone-300 bg-white px-3 py-2 text-sm placeholder:text-stone-400 focus:border-stone-900 focus:outline-2 focus:-outline-offset-1 focus:outline-stone-900';
                            @endphp

                            <div>
                                <label for="{{ $id }}" class="block text-sm font-medium">{{ $field['label'] }}</label>

                                @if ($field['type'] === 'textarea')
                                    <textarea id="{{ $id }}" name="{{ $field['key'] }}" rows="3" class="{{ $inputClasses }} font-mono text-xs" spellcheck="false">{{ $value }}</textarea>
                                @elseif ($field['type'] === 'select')
                                    <select id="{{ $id }}" name="{{ $field['key'] }}" class="{{ $inputClasses }}">
                                        @foreach ($field['options'] as $optionValue => $optionLabel)
                                            <option value="{{ $optionValue }}" @selected($value === $optionValue)>{{ $optionLabel }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input
                                        id="{{ $id }}"
                                        name="{{ $field['key'] }}"
                                        type="{{ $field['type'] }}"
                                        value="{{ $value }}"
                                        autocomplete="off"
                                        @if ($isSecret && $saved) placeholder="Saved · ends in {{ Str::substr($saved, -4) }} · leave empty to keep" @endif
                                        class="{{ $inputClasses }} {{ $isSecret ? 'font-mono' : '' }}"
                                    >
                                @endif

                                @if ($hasError)
                                    <p class="mt-1 text-sm text-red-700">{{ $errors->first($field['key']) }}</p>
                                @elseif (isset($field['help']))
                                    <p class="mt-1 text-xs text-stone-500">{{ $field['help'] }}</p>
                                @endif
                            </div>
                        @endforeach

                        <input type="hidden" name="_provider" value="{{ $provider->value }}">

                        <div class="flex gap-2">
                            <x-button :variant="$provider->hasAccounts() ? 'secondary' : 'primary'">Save and test</x-button>
                        </div>
                    </form>
                </div>
            </section>
        @endforeach
    </div>
</x-layouts.app>
