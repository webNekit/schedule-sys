@props(['color' => 'brand'])

@php
    $border = match ($color) {
        'ok' => 'border-ok-fg',
        'warn' => 'border-warn-fg',
        'bad' => 'border-bad-fg',
        'info' => 'border-info-fg',
        default => 'border-brand-500',
    };
@endphp

<div {{ $attributes->merge(['class' => 'stat-card '.$border]) }}>{{ $slot }}</div>
