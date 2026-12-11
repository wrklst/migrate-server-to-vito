@props(['title' => null])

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
        <header class="sticky top-0 z-10 border-b border-stone-200 bg-white/90 backdrop-blur">
            <div class="mx-auto flex max-w-6xl items-center gap-6 px-4 py-3 sm:px-6">
                <a href="{{ route('dashboard') }}" class="flex items-center gap-2 font-semibold tracking-tight">
                    <span class="grid size-7 place-items-center rounded-md bg-stone-900 text-xs text-white">V</span>
                    <span class="hidden sm:inline">Vito Migrator</span>
                </a>

                <nav class="flex items-center gap-1 text-sm" aria-label="Main">
                    @foreach (['dashboard' => 'Inventory', 'setup.index' => 'Setup', 'plan.show' => 'Plan', 'settings.edit' => 'Settings'] as $route => $label)
                        <a
                            href="{{ route($route) }}"
                            @if (request()->routeIs($route)) aria-current="page" @endif
                            class="rounded-md px-3 py-1.5 font-medium text-stone-600 hover:bg-stone-100 hover:text-stone-900 aria-[current=page]:bg-stone-100 aria-[current=page]:text-stone-900"
                        >{{ $label }}</a>
                    @endforeach
                </nav>

                <span class="ml-auto hidden text-xs text-stone-500 sm:inline">Local only · {{ request()->getHost() }}</span>
            </div>
        </header>

        @if (\App\Models\Server::query()->where('is_demo', true)->exists())
            <div class="border-b border-amber-200 bg-amber-50">
                <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-4 gap-y-2 px-4 py-2.5 text-sm text-amber-900 sm:px-6">
                    <p><strong class="font-semibold">Demo data.</strong> These servers and sites are made up, and no step is sent to any API.</p>
                    <form method="POST" action="{{ route('demo.destroy') }}" class="ml-auto">
                        @csrf
                        @method('DELETE')
                        <button class="font-medium underline underline-offset-2 hover:no-underline">Remove demo data</button>
                    </form>
                </div>
            </div>
        @endif

        <main class="mx-auto max-w-6xl px-4 py-8 sm:px-6">
            @foreach (['success' => 'border-emerald-200 bg-emerald-50 text-emerald-900', 'error' => 'border-red-200 bg-red-50 text-red-900'] as $type => $classes)
                @if (session($type))
                    <div role="{{ $type === 'error' ? 'alert' : 'status' }}" class="mb-6 rounded-lg border px-4 py-3 text-sm whitespace-pre-line {{ $classes }}">{{ session($type) }}</div>
                @endif
            @endforeach

            {{ $slot }}
        </main>
    </body>
</html>
