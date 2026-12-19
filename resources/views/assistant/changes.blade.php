{{-- The changes in this project's repository not committed yet, like the workspace diff of Herd Studio. --}}
<div data-changes>
    @if ($changes === null)
        <p class="text-xs text-stone-500">Not a git repository</p>
    @else
        <div class="flex items-baseline justify-between gap-2">
            <h2 class="text-xs text-stone-500">Changes</h2>
            <span class="font-mono text-xs text-stone-400">{{ $changes['branch'] }}@if ($changes['ahead']) · {{ $changes['ahead'] }} to push @endif</span>
        </div>
        @if ($changes['files'] === [])
            <p class="mt-2 text-sm text-stone-500">Nothing uncommitted</p>
        @else
            <ul class="mt-2 space-y-0.5">
                @foreach ($changes['files'] as $file)
                    <li>
                        <button type="button" data-diff-toggle aria-haspopup="dialog" class="flex w-full items-center gap-2 rounded-lg px-2.5 py-1.5 text-left text-sm transition-colors hover:bg-stone-100">
                            <span @class(['size-1.5 shrink-0 rounded-full', 'bg-emerald-500' => $file['status'] === 'added', 'bg-red-500' => $file['status'] === 'deleted', 'bg-amber-500' => in_array($file['status'], ['modified', 'renamed'])]) title="{{ ucfirst($file['status']) }}"></span>
                            <span class="min-w-0 flex-1 truncate text-xs" title="{{ $file['path'] }}"><span class="font-mono text-stone-800">{{ basename($file['path']) }}</span>@if (dirname($file['path']) !== '.') <span class="text-stone-400">{{ dirname($file['path']) }}</span>@endif</span>
                        </button>
                        <pre hidden data-diff data-path="{{ $file['path'] }}" class="font-mono text-xs leading-5">@foreach (explode("\n", $file['diff']) as $line)<span @class(['block whitespace-pre', 'bg-emerald-50 text-emerald-900' => str_starts_with($line, '+') && ! str_starts_with($line, '+++'), 'bg-red-50 text-red-900' => str_starts_with($line, '-') && ! str_starts_with($line, '---'), 'text-stone-400' => str_starts_with($line, '@@') || str_starts_with($line, 'diff ') || str_starts_with($line, 'index '), 'text-stone-700' => true])>{{ $line }}</span>@endforeach</pre>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
