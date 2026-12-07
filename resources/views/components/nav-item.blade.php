@props(['active' => false, 'href' => '#'])

@php
    $class = $active ? 'nav-item nav-item-active' : 'nav-item';
@endphp

<a href="{{ $href }}" {{ $attributes->merge(['class' => $class]) }}>{{ $slot }}</a>
