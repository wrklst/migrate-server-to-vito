@props(['variant' => 'secondary', 'href' => null])

@php
    $classes = 'inline-flex items-center justify-center gap-2 rounded-lg border px-3 py-1.5 text-sm font-medium whitespace-nowrap transition-[color,background-color,border-color,transform] duration-150 active:scale-[0.98] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-stone-900 disabled:opacity-50 '.[
        'primary' => 'border-transparent bg-stone-900 text-white hover:bg-stone-700',
        'secondary' => 'border-stone-900/12 bg-white text-stone-800 hover:bg-stone-50',
        'danger' => 'border-transparent bg-red-600 text-white hover:bg-red-500',
        'ghost' => 'border-transparent text-stone-600 hover:bg-stone-100 hover:text-stone-900',
    ][$variant];
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>{{ $slot }}</a>
@else
    <button {{ $attributes->class($classes)->merge(['type' => 'submit']) }}>{{ $slot }}</button>
@endif
