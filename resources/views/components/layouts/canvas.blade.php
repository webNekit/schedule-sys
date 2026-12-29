<!DOCTYPE html>
{{-- Полноэкранная страница без меню и шапки (полотно шаблона недели). Тема — как на остальных страницах. --}}
<html lang="ru" class="h-full light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ $title ?? 'Колледж — Расписание' }}</title>
    <x-favicon />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <script>
        (function () {
            try {
                var s = localStorage.getItem('vtk.theme') || localStorage.getItem('theme') || 'light';
                if (s === 'dark') { document.documentElement.classList.add('dark'); document.documentElement.classList.remove('light'); }
                else { document.documentElement.classList.remove('dark'); document.documentElement.classList.add('light'); }
            } catch (e) {}
        })();
    </script>
    @vite('resources/css/app.css')
    @livewireStyles
</head>
<body class="h-full bg-canvas text-ink antialiased" style="overflow:hidden">
{{ $slot }}
@livewireScripts
@vite('resources/js/app.js')
</body>
</html>
