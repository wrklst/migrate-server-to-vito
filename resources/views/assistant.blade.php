<x-layouts.app title="Assistant" :wide="true">
    <div class="grid gap-6 lg:grid-cols-[240px_1fr]">
        <aside class="hidden lg:block">
            {{-- Stays in place while the conversation scrolls; scrolls by itself when it is longer than the window. --}}
            <div class="sticky top-[80px] max-h-[calc(100vh-96px)] overflow-y-auto pb-4">
            <a href="{{ route('assistant.index', ['new' => 1]) }}" class="flex h-9 items-center gap-2 rounded-lg border border-stone-900/12 bg-white px-3 text-sm font-medium text-stone-800 transition-colors hover:bg-stone-50">
                <svg class="size-4 text-stone-500" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg>
                New conversation
            </a>
            <nav class="mt-4 space-y-0.5" aria-label="Conversations">
                @foreach ($conversations as $item)
                    <a href="{{ route('assistant.show', $item) }}" @if ($conversation?->is($item)) aria-current="page" @endif
                       class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm text-stone-600 transition-colors hover:bg-stone-100 hover:text-stone-900 aria-[current=page]:bg-stone-100 aria-[current=page]:text-stone-900">
                        <span @class(['size-1.5 shrink-0 rounded-full', 'bg-amber-500' => $item->isRunning(), 'bg-stone-300' => ! $item->isRunning()])></span>
                        <span class="min-w-0 flex-1 truncate">{{ $item->title }}</span>
                        <span class="shrink-0 text-xs text-stone-400">{{ $item->updated_at->shortRelativeDiffForHumans() }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="mt-8 border-t border-stone-900/8 pt-4" data-changes-slot data-url="{{ route('assistant.changes') }}">
                <p class="text-xs text-stone-500">Changes</p>
            </div>
            </div>
        </aside>

        <section class="flex min-h-[calc(100vh-8rem)] min-w-0 flex-col" data-assistant
                 data-events-url="{{ $conversation ? route('assistant.events', $conversation) : '' }}"
                 data-stop-url="{{ $conversation ? route('assistant.stop', $conversation) : '' }}"
                 data-status="{{ $conversation?->status ?? 'idle' }}"
                 data-last="{{ $events->max('id') ?? 0 }}">
            <header class="flex items-center gap-3 border-b border-stone-900/8 pb-4">
                <span data-status-dot @class(['size-2 rounded-full', 'bg-amber-500' => $conversation?->isRunning(), 'bg-emerald-500' => $conversation && ! $conversation->isRunning(), 'bg-stone-300' => ! $conversation])></span>
                <div class="min-w-0 flex-1">
                    <h1 class="truncate text-lg font-medium">{{ $conversation?->title ?? 'New conversation' }}</h1>
                    {{-- Which program and which model answer: always in sight. --}}
                    <p class="mt-0.5 truncate font-mono text-xs text-stone-500" data-client>
                        {{ $client->name() }}@if ($version = $conversation?->client_version ?? $client->version()) {{ $version }}@endif
                        · <span data-model>{{ $conversation?->model ?? ($conversation?->requested_model ? $client->models()[$conversation->requested_model] ?? $conversation->requested_model : 'model chosen by '.$client->name()) }}</span>
                        · on this machine, with your login
                    </p>
                </div>
                <span data-status-text class="text-sm text-stone-500">{{ $conversation?->isRunning() ? 'Working' : ($conversation ? 'Ready' : '') }}</span>
                @if ($conversation)
                    <span data-cost class="font-mono text-xs text-stone-400 tabular-nums">${{ number_format($conversation->cost_usd, 2) }}</span>
                    <form method="POST" action="{{ route('assistant.destroy', $conversation) }}" onsubmit="return confirm('Delete this conversation from the list? Claude Code keeps its own copy of the session.')">
                        @csrf
                        @method('DELETE')
                        <button class="rounded-lg px-2 py-1 text-sm text-stone-500 transition-colors hover:bg-stone-100 hover:text-stone-900" aria-label="Delete conversation">Delete</button>
                    </form>
                @endif
            </header>

            <div data-transcript class="mx-auto w-full max-w-3xl flex-1 space-y-4 py-6">
                @forelse ($events as $event)
                    @include('assistant.event', ['event' => $event, 'clientName' => $client->name()])
                @empty
                    <div class="max-w-xl">
                        <p class="text-[15px] text-stone-800">{{ $client->name() }} from this machine, with your login, in this project</p>
                        <p class="mt-2 text-sm text-stone-600">
                            It reads AGENTS.md and works with the <code class="font-mono text-xs">admin:*</code> commands, the Vito API and SSH.
                            Whatever it may not do by itself it asks for here, as in the terminal: allow it once, for this conversation, or decline.
                        </p>
                        @unless ($available)
                            <p class="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
                                {{ $client->name() }} was not found on this machine. Install it, or set its program in <code class="font-mono text-xs">.env</code> (see <code class="font-mono text-xs">config/assistant.php</code>).
                            </p>
                        @endunless
                    </div>
                @endforelse
            </div>


            <form method="POST" action="{{ route('assistant.store') }}" data-composer class="sticky bottom-4 mx-auto w-full max-w-3xl rounded-2xl border border-stone-900/12 bg-white p-2 shadow-[0_8px_24px_rgba(0,0,0,0.06)]">
                @csrf
                @if ($conversation)
                    <input type="hidden" name="conversation" value="{{ $conversation->id }}">
                @endif
                <label for="message" class="sr-only">Message</label>
                <textarea id="message" name="message" rows="2" required @disabled(! $available)
                          placeholder="{{ $conversation ? 'Reply' : 'What should Claude do' }}"
                          class="block max-h-64 w-full resize-none bg-transparent px-2 py-1.5 text-[15px] text-stone-900 placeholder:text-stone-400 focus:outline-none">{{ $prompt }}</textarea>
                <div class="flex items-center gap-2 px-1 pt-1">
                    {{-- How it asks: every time, or by itself for all but risky actions. --}}
                    <label for="permission_mode" class="sr-only">Permissions</label>
                    <select id="permission_mode" name="permission_mode" data-permissions @if ($conversation) data-url="{{ route('assistant.permissions', $conversation) }}" @endif
                            title="Auto allows what is not risky by itself; deleting, DNS, pushing, deploying and the like are still asked for"
                            class="h-8 rounded-lg border border-stone-900/12 bg-white pr-7 pl-2 text-sm text-stone-700 focus:outline-none">
                        <option value="ask" @selected(($conversation?->permission_mode ?? 'ask') === 'ask')>Ask every time</option>
                        <option value="auto" @selected($conversation?->permission_mode === 'auto')>Auto, ask before risky</option>
                    </select>
                    @unless ($conversation)
                        <label for="model" class="sr-only">Model</label>
                        <select id="model" name="model" class="h-8 rounded-lg border border-stone-900/12 bg-white pr-7 pl-2 text-sm text-stone-700 focus:outline-none">
                            @foreach ($client->models() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    @endunless
                    {{-- In the box itself, which stays in sight at the bottom while the conversation scrolls. --}}
                    <span data-working @class(['flex items-center gap-2 text-sm text-stone-600', 'hidden' => ! $conversation?->isRunning()])>
                        <span class="size-1.5 animate-pulse rounded-full bg-amber-500"></span>Working
                    </span>
                    <span data-hint @class(['font-mono text-xs text-stone-400', 'hidden' => $conversation?->isRunning()])><kbd class="rounded border border-stone-900/12 px-1">↵</kbd> to send · <kbd class="rounded border border-stone-900/12 px-1">⇧</kbd> <kbd class="rounded border border-stone-900/12 px-1">↵</kbd> new line</span>
                    <button type="button" data-stop @class(['ml-auto rounded-lg border border-stone-900/12 px-3 py-1.5 text-sm font-medium text-stone-700 transition-colors hover:bg-stone-50', 'hidden' => ! $conversation?->isRunning()])>Stop</button>
                    <button type="submit" data-send @disabled(! $available) @class(['rounded-lg bg-stone-900 px-3 py-1.5 text-sm font-medium text-white transition-[background-color,transform] duration-150 hover:bg-stone-700 active:scale-[0.98] disabled:opacity-40', 'ml-auto' => ! $conversation?->isRunning()])>Send</button>
                </div>
            </form>
        </section>
    </div>

    {{-- A file's diff, wide enough to read. --}}
    <dialog data-diff-dialog class="m-auto w-[min(1100px,92vw)] rounded-2xl border border-stone-900/8 bg-white p-0 shadow-[0_8px_24px_rgba(0,0,0,0.12)] backdrop:bg-stone-900/20">
        <div class="flex items-center gap-3 border-b border-stone-900/8 px-5 py-3">
            <p data-diff-title class="min-w-0 flex-1 truncate font-mono text-sm text-stone-800"></p>
            <button type="button" data-diff-close class="rounded-lg px-2 py-1 text-sm text-stone-600 transition-colors hover:bg-stone-100 hover:text-stone-900">Close</button>
        </div>
        <div data-diff-body class="max-h-[75vh] overflow-auto px-5 py-3"></div>
    </dialog>
</x-layouts.app>
