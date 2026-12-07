@props(['size' => 'md', 'class' => ''])

@php
    $sizeClass = match ($size) {
        'sm' => 'h-8 w-8 text-xs',
        'lg' => 'h-12 w-12 text-sm',
        'xl' => 'h-16 w-16 text-lg',
        default => 'h-10 w-10 text-sm',
    };
@endphp

<span {{ $attributes->merge(['class' => 'avatar '.$sizeClass.' '.$class]) }}>{{ $slot }}</span>
