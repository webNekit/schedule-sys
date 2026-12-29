<!DOCTYPE html>
<html lang="ru" class="h-full dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? 'Вход — Educational System Pro' }}</title>
    <x-favicon />
    @vite('resources/css/app.css')
    @livewireStyles
    <style>
        @font-face { font-family: 'system'; src: local('-apple-system'); }
        .grid-bg {
            background-image:
                linear-gradient(rgba(39,39,42,0.5) 1px, transparent 1px),
                linear-gradient(90deg, rgba(39,39,42,0.5) 1px, transparent 1px);
            background-size: 48px 48px;
            mask-image: radial-gradient(ellipse 80% 60% at 50% 40%, black 30%, transparent 75%);
            -webkit-mask-image: radial-gradient(ellipse 80% 60% at 50% 40%, black 30%, transparent 75%);
        }
    </style>
</head>
<body class="min-h-full text-zinc-100 antialiased bg-zinc-950 relative overflow-x-hidden">
    {{-- Фоновая сетка и свечение --}}
    <div class="absolute inset-0 grid-bg pointer-events-none"></div>
    <div class="absolute top-1/4 left-1/2 -translate-x-1/2 w-[600px] h-[300px] bg-emerald-600/10 blur-[120px] rounded-full pointer-events-none"></div>

    <div class="relative min-h-screen">
        {{ $slot }}
    </div>

    @livewireScripts
    @vite('resources/js/app.js')
</body>
</html>
