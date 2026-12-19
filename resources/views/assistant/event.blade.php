@php
    /** @var \App\Models\AssistantEvent $event */
    $p = $event->payload;

    // What a tool call is about, in one line: the command, the file, the search.
    $summary = function (string $tool, array $input): string {
        $value = $input['command'] ?? $input['file_path'] ?? $input['path'] ?? $input['pattern'] ?? $input['url'] ?? $input['query'] ?? $input['description'] ?? $input['prompt'] ?? null;

        return is_string($value) ? $value : json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    };
    $markdown = fn (string $text): string => Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    // Tools that change files show their change as a diff instead of their raw input.
    $changesFile = fn (string $tool): bool => in_array($tool, ['Edit', 'MultiEdit', 'Write'], true);
@endphp

<div id="event-{{ $event->id }}" data-event="{{ $event->id }}" data-kind="{{ $event->kind }}" @if (isset($p['tool_use_id'])) data-tool-use="{{ $p['tool_use_id'] }}" @endif>
    @switch($event->kind)
        @case('user')
            <div class="ml-auto max-w-[85%] rounded-2xl bg-stone-900/[0.04] px-4 py-3 text-[15px] whitespace-pre-wrap text-stone-900">{{ $p['text'] }}</div>
            @break

        @case('text')
            <div class="assistant-prose text-[15px] text-stone-800">{!! $markdown($p['text']) !!}</div>
            @break

        @case('tool_use')
            <div class="rounded-xl border border-stone-900/8 bg-white" data-tool="{{ $p['id'] }}">
                <button type="button" data-tool-toggle aria-expanded="false" class="flex w-full items-center gap-2.5 px-3 py-2 text-left">
                    <span class="size-1.5 shrink-0 rounded-full bg-stone-400" data-tool-dot></span>
                    <span class="shrink-0 text-sm font-medium text-stone-700">{{ $p['name'] }}</span>
                    <code class="min-w-0 truncate font-mono text-xs text-stone-600">{{ Str::limit($summary($p['name'], $p['input'] ?? []), 300) }}</code>
                    <svg class="ml-auto size-4 shrink-0 text-stone-400 transition-transform" data-tool-chevron viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 4 4 4-4 4"/></svg>
                </button>
                <div hidden data-tool-body class="border-t border-stone-900/6 px-3 py-2.5">
                    @if ($changesFile($p['name']))
                        @include('assistant.diff', ['input' => $p['input'] ?? []])
                    @else
                        <pre class="max-h-60 overflow-auto font-mono text-xs whitespace-pre-wrap text-stone-700">{{ json_encode($p['input'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                    @endif
                    <div data-tool-output></div>
                </div>
            </div>
            @break

        @case('tool_result')
            {{-- Moved into its tool call by the page; shown on its own only when that call is not on the page. --}}
            <pre @class(['mt-2 max-h-80 overflow-auto rounded-lg px-3 py-2 font-mono text-xs whitespace-pre-wrap', 'bg-red-50 text-red-900' => $p['is_error'], 'bg-stone-900/[0.04] text-stone-700' => ! $p['is_error']]) data-result data-error="{{ $p['is_error'] ? 1 : 0 }}">{{ $p['content'] !== '' ? $p['content'] : '(no output)' }}</pre>
            @break

        @case('permission')
            <div @class([
                'rounded-xl border px-4 py-3',
                'border-amber-300 bg-amber-50/60' => $event->status === 'pending',
                'border-stone-900/8 bg-white' => $event->status !== 'pending',
            ])>
                <div class="flex items-center gap-2.5">
                    <span @class(['size-2 shrink-0 rounded-full', 'bg-amber-500' => $event->status === 'pending', 'bg-emerald-500' => in_array($event->status, ['allowed', 'allowed_session']), 'bg-red-500' => $event->status === 'denied', 'bg-stone-300' => $event->status === 'cancelled'])></span>
                    <p class="text-sm text-stone-900">
                        @switch($event->status)
                            @case('pending') {{ $clientName ?? 'The assistant' }} wants to use <span class="font-medium">{{ $p['tool'] }}</span> @break
                            @case('allowed') {{ ($p['automatic'] ?? false) ? 'Allowed automatically' : 'Allowed once' }}: {{ $p['tool'] }} @break
                            @case('allowed_session') Allowed for this conversation: {{ $p['tool'] }} @break
                            @case('denied') Declined: {{ $p['tool'] }} @break
                            @default No longer asked: {{ $p['tool'] }}
                        @endswitch
                    </p>
                </div>
                @if ($event->status === 'pending')
                    @if ($p['risk'] ?? null)
                        <p class="mt-2 text-sm text-amber-900">Asked even in auto mode: {{ $p['risk'] }}</p>
                    @endif
                    @if ($p['description'])
                        <p class="mt-2 text-sm text-stone-600">{{ $p['description'] }}</p>
                    @endif
                    @if ($changesFile($p['tool']))
                        <div class="mt-2">@include('assistant.diff', ['input' => $p['input'] ?? []])</div>
                    @else
                        <pre class="mt-2 max-h-60 overflow-auto rounded-lg bg-white px-3 py-2 font-mono text-xs whitespace-pre-wrap text-stone-800 ring-1 ring-stone-900/8">{{ $summary($p['tool'], $p['input'] ?? []) }}</pre>
                    @endif
                    @if ($p['blocked_path'])
                        <p class="mt-2 font-mono text-xs text-stone-500">Outside the project: {{ $p['blocked_path'] }}</p>
                    @endif
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button type="button" data-answer="allowed" data-url="{{ route('assistant.answer', $event) }}" class="rounded-lg bg-stone-900 px-3 py-1.5 text-sm font-medium text-white transition-[background-color,transform] duration-150 hover:bg-stone-700 active:scale-[0.98]">Allow</button>
                        @if (collect($p['suggestions'] ?? [])->contains(fn ($s) => in_array($s['type'] ?? '', ['addRules', 'addDirectories'])))
                            <button type="button" data-answer="allowed_session" data-url="{{ route('assistant.answer', $event) }}" class="rounded-lg border border-stone-900/12 bg-white px-3 py-1.5 text-sm font-medium text-stone-800 transition-[background-color,transform] duration-150 hover:bg-stone-50 active:scale-[0.98]">Allow for this conversation</button>
                        @endif
                        <button type="button" data-answer="denied" data-url="{{ route('assistant.answer', $event) }}" class="rounded-lg px-3 py-1.5 text-sm font-medium text-stone-600 transition-colors hover:bg-stone-100 hover:text-stone-900">Decline</button>
                    </div>
                @endif
            </div>
            @break

        @case('result')
            <p class="font-mono text-xs text-stone-500">
                {{ $p['interrupted'] ? 'Stopped' : ($p['is_error'] ? 'Ended with an error' : 'Done') }}@if ($p['duration_ms']) · {{ number_format($p['duration_ms'] / 1000, 1) }} s @endif @if ($p['cost_usd']) · ${{ number_format($p['cost_usd'], 2) }} @endif
            </p>
            @break

        @case('error')
            <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm whitespace-pre-wrap text-red-900">{{ $p['message'] }}</div>
            @break
    @endswitch
</div>
