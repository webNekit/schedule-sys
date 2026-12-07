@props(['variant' => 'default', 'sm' => false, 'tag' => 'button'])

@php
    $variantClass = match ($variant) {
        'primary' => 'btn-primary',
        'ghost' => 'btn-ghost',
        'outline' => 'btn-outline',
        default => 'btn',
    };
    $sizeClass = $sm ? 'btn-sm' : '';
@endphp

<{{ $tag }}
    {{ $attributes->merge(['class' => trim($variantClass.' '.$sizeClass)]) }}
>{{ $slot }}</{{ $tag }}>
