@props(['active' => false])

@php
    $class = $active ? 'tab tab-active' : 'tab';
@endphp

<button {{ $attributes->merge(['class' => $class]) }}>{{ $slot }}</button>
