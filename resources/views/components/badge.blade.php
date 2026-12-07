@props(['variant' => 'info'])

@php
    $variantClass = match ($variant) {
        'ok' => 'badge-ok',
        'warn' => 'badge-warn',
        'bad' => 'badge-bad',
        'info' => 'badge-info',
        default => 'badge-info',
    };
@endphp

<span {{ $attributes->merge(['class' => 'badge '.$variantClass]) }}>{{ $slot }}</span>
