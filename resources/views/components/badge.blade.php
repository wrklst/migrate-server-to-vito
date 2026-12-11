@props(['color' => 'zinc'])

@php
    $classes = [
        'zinc' => 'bg-stone-100 text-stone-700 border-stone-200',
        'amber' => 'bg-amber-50 text-amber-800 border-amber-200',
        'emerald' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'red' => 'bg-red-50 text-red-800 border-red-200',
        'sky' => 'bg-sky-50 text-sky-800 border-sky-200',
    ][$color];
@endphp

<span {{ $attributes->class(["inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap border {$classes}"]) }}>{{ $slot }}</span>
