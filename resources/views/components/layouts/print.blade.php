<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? 'Расписание — Печать' }}</title>
    <x-favicon />
    @vite('resources/css/app.css')
    @livewireStyles
    <style>
        @media print {
            @page { size: A3 landscape; margin: 8mm; }
            .no-print { display: none !important; }
            body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
        body { background: #fff; }
    </style>
</head>
<body class="bg-white text-zinc-900 antialiased">
    {{ $slot }}
    @livewireScripts
    @vite('resources/js/app.js')
</body>
</html>
