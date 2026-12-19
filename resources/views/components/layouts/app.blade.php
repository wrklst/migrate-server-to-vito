@props(['title' => null, 'wide' => false])

@php
    $mode = \App\Enums\Mode::current();
    $main = $mode === \App\Enums\Mode::Admin
        ? ['dashboard' => 'Dashboard', 'assistant.*' => 'Assistant', 'settings.edit' => 'Settings']
        : ['inventory' => 'Inventory', 'setup.index' => 'Setup', 'plan.show' => 'Plan', 'assistant.*' => 'Assistant', 'settings.edit' => 'Settings'];
    $more = $mode === \App\Enums\Mode::Admin
        ? ['inventory' => 'Inventory', 'setup.index' => 'Setup', 'plan.show' => 'Plan']
        : ['dashboard' => 'Dashboard'];
    $other = $mode === \App\Enums\Mode::Admin ? \App\Enums\Mode::Migration : \App\Enums\Mode::Admin;
    $link = 'rounded-lg px-3 py-1.5 text-sm text-stone-600 transition-colors hover:bg-stone-100 hover:text-stone-900 aria-[current=page]:bg-stone-100 aria-[current=page]:font-medium aria-[current=page]:text-stone-900';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full scroll-pt-24 bg-stone-50">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $title ? "{$title} · " : '' }}Vito Migrator</title>
        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @stack('head')
    </head>
    <body class="min-h-full font-sans text-stone-900 antialiased">
        <header class="sticky top-0 z-20 border-b border-stone-900/8 bg-white">
            <div class="mx-auto flex h-14 max-w-7xl items-center gap-6 px-6 lg:px-8">
                <a href="{{ route('dashboard') }}" class="flex items-center gap-2 text-[15px] font-medium">
                    <span class="grid size-6 place-items-center rounded-md bg-stone-900 text-xs text-white">V</span>
                    <span>Vito Migrator</span>
                    <span class="text-sm font-normal text-stone-500">{{ $mode->label() }}</span>
                </a>

                <nav class="flex items-center gap-1" aria-label="Main">
                    @foreach ($main as $route => $label)
                        <a href="{{ route(str_replace('*', 'index', $route)) }}" @if (request()->routeIs($route)) aria-current="page" @endif class="{{ $link }}">{{ $label }}</a>
                    @endforeach

                    <div class="relative" data-menu>
                        <button type="button" data-menu-button aria-expanded="false" aria-haspopup="true" aria-label="More" @class([$link, 'px-2.5', 'bg-stone-100 text-stone-900' => collect($more)->keys()->contains(fn ($r) => request()->routeIs($r))])>
                            <svg class="size-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="8" r="1.4"/><circle cx="8" cy="8" r="1.4"/><circle cx="13" cy="8" r="1.4"/></svg>
                        </button>
                        <div hidden data-menu-panel class="absolute left-0 top-full mt-2 w-60 rounded-xl border border-stone-900/8 bg-white p-1.5 shadow-[0_8px_24px_rgba(0,0,0,0.08)]">
                            <p class="px-2.5 pt-1.5 pb-1 text-xs text-stone-500">{{ $mode === \App\Enums\Mode::Admin ? 'Migration' : 'Admin' }}</p>
                            @foreach ($more as $route => $label)
                                <a href="{{ route($route) }}" @if (request()->routeIs($route)) aria-current="page" @endif class="block rounded-lg px-2.5 py-1.5 text-sm text-stone-700 transition-colors hover:bg-stone-100 aria-[current=page]:font-medium aria-[current=page]:text-stone-900">{{ $label }}</a>
                            @endforeach
                            <div class="my-1.5 border-t border-stone-900/8"></div>
                            <form method="POST" action="{{ route('mode') }}">
                                @csrf
                                <input type="hidden" name="mode" value="{{ $other->value }}">
                                <button class="block w-full rounded-lg px-2.5 py-1.5 text-left text-sm text-stone-700 transition-colors hover:bg-stone-100">Switch to {{ strtolower($other->label()) }} mode</button>
                            </form>
                        </div>
                    </div>
                </nav>

                <span class="ml-auto hidden font-mono text-xs text-stone-500 md:inline">{{ request()->getHost() }}</span>
            </div>
        </header>

        @if (\App\Models\Server::query()->where('is_demo', true)->exists())
            <div class="border-b border-amber-200 bg-amber-50">
                <div class="mx-auto flex max-w-7xl flex-wrap items-center gap-x-4 gap-y-2 px-6 py-2.5 text-sm text-amber-900 lg:px-8">
                    <p><span class="font-medium">Demo data</span> · These servers and sites are made up, and no step is sent to any API</p>
                    <form method="POST" action="{{ route('demo.destroy') }}" class="ml-auto">
                        @csrf
                        @method('DELETE')
                        <button class="font-medium underline underline-offset-2 hover:no-underline">Remove demo data</button>
                    </form>
                </div>
            </div>
        @endif

        <main @class(["mx-auto px-6 lg:px-8", "max-w-7xl py-8" => ! $wide, "max-w-[1440px] pt-6 pb-0" => $wide])>
            @foreach (['success' => 'border-emerald-200 bg-emerald-50 text-emerald-900', 'error' => 'border-red-200 bg-red-50 text-red-900'] as $type => $classes)
                @if (session($type))
                    <div role="{{ $type === 'error' ? 'alert' : 'status' }}" class="mb-6 rounded-xl border px-4 py-3 text-sm whitespace-pre-line {{ $classes }}">{{ session($type) }}</div>
                @endif
            @endforeach

            {{ $slot }}
        </main>
    </body>
</html>
