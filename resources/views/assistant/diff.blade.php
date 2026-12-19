@php
    /*
     * A change to a file the way an editor shows it: removed lines red, added lines green. For Edit (old_string to
     * new_string), MultiEdit (several of them) and Write (a whole file). Code is never run or rendered, only shown.
     */
    $input = $input ?? [];
    $edits = match (true) {
        isset($input['edits']) && is_array($input['edits']) => $input['edits'],
        array_key_exists('old_string', $input) => [$input],
        array_key_exists('content', $input) => [['old_string' => '', 'new_string' => (string) $input['content']]],
        default => [],
    };
    $lines = fn (string $text): array => $text === '' ? [] : explode("\n", rtrim($text, "\n"));
    $limit = 400;
    $shown = 0;
@endphp

@if ($edits !== [])
    <div class="overflow-hidden rounded-lg ring-1 ring-stone-900/8">
        <p class="truncate bg-stone-50 px-3 py-1.5 font-mono text-xs text-stone-600" title="{{ $input['file_path'] ?? '' }}">{{ Str::after($input['file_path'] ?? '', base_path().'/') }}@if (array_key_exists('content', $input) && ! isset($input['old_string'])) · whole file @endif</p>
        <div class="max-h-96 overflow-auto bg-white font-mono text-xs leading-5">
            @foreach ($edits as $index => $edit)
                @if ($index > 0)
                    <div class="border-t border-dashed border-stone-900/10"></div>
                @endif
                @foreach ($lines((string) ($edit['old_string'] ?? '')) as $line)
                    @if ($shown++ < $limit)
                        <div class="bg-red-50 px-3 whitespace-pre text-red-900"><span class="mr-2 text-red-400 select-none">-</span>{{ $line }}</div>
                    @endif
                @endforeach
                @foreach ($lines((string) ($edit['new_string'] ?? '')) as $line)
                    @if ($shown++ < $limit)
                        <div class="bg-emerald-50 px-3 whitespace-pre text-emerald-900"><span class="mr-2 text-emerald-500 select-none">+</span>{{ $line }}</div>
                    @endif
                @endforeach
            @endforeach
            @if ($shown > $limit)
                <div class="px-3 py-1 text-stone-500">… {{ $shown - $limit }} more lines</div>
            @endif
        </div>
    </div>
@endif
