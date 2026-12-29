<!DOCTYPE html>
<html lang="ru" class="h-full light" x-data="{ userMenuOpen: false, sheetOpen: false }">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover" />
    <title>{{ $title ?? 'Колледж — Расписание' }}</title>
    <x-favicon />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet" />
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
    <style>
        :root:not(.light) .z-\[9999\].bg-white {
            background-color: rgb(var(--c-surface)) !important;
        }

        :root:not(.light) .bg-white {
            background-color: rgb(var(--c-surface)) !important;
        }

        :root:not(.light) .bg-gray-50,
        :root:not(.light) .bg-gray-100 {
            background-color: rgb(var(--c-elevated)) !important;
        }

        :root:not(.light) .border-gray-100,
        :root:not(.light) .border-gray-200,
        :root:not(.light) .border-gray-300 {
            border-color: rgb(var(--c-slate-200)) !important;
        }

        :root:not(.light) .text-gray-900,
        :root:not(.light) .text-gray-800,
        :root:not(.light) .text-gray-700 {
            color: rgb(var(--c-ink)) !important;
        }

        :root:not(.light) .text-gray-600,
        :root:not(.light) .text-gray-500 {
            color: rgb(var(--c-slate-500)) !important;
        }

        :root:not(.light) input,
        :root:not(.light) select,
        :root:not(.light) textarea {
            color-scheme: dark;
        }
    </style>
    @livewireStyles
</head>
<body class="h-full bg-canvas text-ink antialiased">
@php
    $categories = [
        'dashboard' => [
            'label' => 'Главная',
            'icon' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
            'active' => request()->routeIs('dashboard'),
            'href' => route('dashboard'),
            'items' => []
        ],
        'journal' => [
            'label' => 'Журнал',
            'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
            'active' => request()->routeIs('schedule.*') && !request()->routeIs('schedule.monitoring') && !request()->routeIs('schedule.replacements'),
            'href' => route('schedule.index'),
            'items' => [
                ['label' => 'Расписание', 'href' => route('schedule.index'), 'active' => request()->routeIs('schedule.index') || request()->routeIs('schedule.view') || request()->routeIs('schedule.generate')],
                ['label' => 'Инспектор дня', 'href' => route('schedule.inspector'), 'active' => request()->routeIs('schedule.inspector')],
                ['label' => 'Мониторинг', 'href' => route('schedule.monitoring'), 'active' => request()->routeIs('schedule.monitoring')],
                ['label' => 'Поиск замен', 'href' => route('schedule.replacements'), 'active' => request()->routeIs('schedule.replacements')],
            ]
        ],
        'directories' => [
            'label' => 'Справочники',
            'icon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z',
            'active' => request()->routeIs('groups.*') || request()->routeIs('teachers.*') || request()->routeIs('rooms.index') || request()->routeIs('admin.specialties') || request()->routeIs('admin.departments') || request()->routeIs('admin.positions') || request()->routeIs('admin.room-types') || request()->routeIs('rooms.manage') || request()->routeIs('work-schedules.*'),
            'href' => route('groups.index'),
            'items' => [
                ['label' => 'Группы', 'href' => route('groups.index'), 'active' => request()->routeIs('groups.*')],
                ['label' => 'Преподаватели', 'href' => route('teachers.index'), 'active' => request()->routeIs('teachers.*')],
                ['label' => 'Рабочий график', 'href' => route('work-schedules.index'), 'active' => request()->routeIs('work-schedules.*')],
                ['label' => 'Аудитории', 'href' => route('rooms.index'), 'active' => request()->routeIs('rooms.index')],
                ['label' => 'Специальности', 'href' => route('admin.specialties'), 'active' => request()->routeIs('admin.specialties')],
                ['label' => 'Кафедры', 'href' => route('admin.departments'), 'active' => request()->routeIs('admin.departments')],
                ['label' => 'Должности', 'href' => route('admin.positions'), 'active' => request()->routeIs('admin.positions')],
                ['label' => 'Типы аудиторий', 'href' => route('admin.room-types'), 'active' => request()->routeIs('admin.room-types')],
                ['label' => 'Корпуса', 'href' => route('rooms.manage'), 'active' => request()->routeIs('rooms.manage')],
            ]
        ],
        'curriculum' => [
            'label' => 'Учебная часть',
            'icon' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253',
            'active' => request()->routeIs('curriculum.*') || request()->routeIs('admin.foreign-language*'),
            'href' => route('curriculum.index'),
            'items' => [
                ['label' => 'Учебные планы', 'href' => route('curriculum.index'), 'active' => request()->routeIs('curriculum.index') || request()->routeIs('curriculum.show') || request()->routeIs('curriculum.import')],
                ['label' => 'Периоды', 'href' => route('curriculum.periods'), 'active' => request()->routeIs('curriculum.periods')],
            ]
        ],
        'admin' => [
            'label' => 'Управление',
            'icon' => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
            'active' => request()->routeIs('admin.roles') || request()->routeIs('admin.users') || request()->routeIs('admin.settings') || request()->routeIs('admin.scheduling-rules') || request()->routeIs('admin.custom-rules') || request()->routeIs('admin.discipline-rules') || request()->routeIs('admin.settings-journal') || request()->routeIs('admin.calendar') || request()->routeIs('admin.data*'),
            'href' => route('admin.settings'),
            'items' => [
                ['label' => 'Настройки', 'href' => route('admin.settings'), 'active' => request()->routeIs('admin.settings')],
                ['label' => 'Пользователи', 'href' => route('admin.users'), 'active' => request()->routeIs('admin.users')],
                ['label' => 'Роли', 'href' => route('admin.roles'), 'active' => request()->routeIs('admin.roles')],
                ['label' => 'Правила', 'href' => route('admin.scheduling-rules'), 'active' => request()->routeIs('admin.scheduling-rules')],
                ['label' => 'Авторские правила', 'href' => route('admin.custom-rules'), 'active' => request()->routeIs('admin.custom-rules')],
                ['label' => 'Ограничения дисциплин', 'href' => route('admin.discipline-rules'), 'active' => request()->routeIs('admin.discipline-rules')],
                ['label' => 'Календарь и звонки', 'href' => route('admin.calendar'), 'active' => request()->routeIs('admin.calendar')],
                ['label' => 'Данные: Excel и копии', 'href' => route('admin.data'), 'active' => request()->routeIs('admin.data*')],
                ['label' => 'Журнал настроек', 'href' => route('admin.settings-journal'), 'active' => request()->routeIs('admin.settings-journal')],
            ]
        ]
    ];
    $currentAcademicYear = \App\Models\AcademicYear::query()->where('is_current', true)->first() ?? \App\Models\AcademicYear::orderByDesc('year_start')->first();
    $yearLabel = '—';
    $semesterLabel = '—';
    if ($currentAcademicYear) {
        $rawYear = trim(str_replace('Учебный год', '', $currentAcademicYear->name));
        $yearLabel = $rawYear !== '' ? $rawYear : $currentAcademicYear->year_start.'-'.$currentAcademicYear->year_end;
        try {
            $today = \Illuminate\Support\Carbon::today();
            $firstStart = $currentAcademicYear->first_semester_start ? \Illuminate\Support\Carbon::parse($currentAcademicYear->first_semester_start)->startOfDay() : null;
            $firstEnd = $currentAcademicYear->first_semester_end ? \Illuminate\Support\Carbon::parse($currentAcademicYear->first_semester_end)->endOfDay() : null;
            $secondStart = $currentAcademicYear->second_semester_start ? \Illuminate\Support\Carbon::parse($currentAcademicYear->second_semester_start)->startOfDay() : null;
            $secondEnd = $currentAcademicYear->second_semester_end ? \Illuminate\Support\Carbon::parse($currentAcademicYear->second_semester_end)->endOfDay() : null;
            if ($firstStart && $firstEnd && $today->between($firstStart, $firstEnd)) {
                $semesterLabel = '1 полугодие';
            } elseif ($secondStart && $secondEnd && $today->between($secondStart, $secondEnd)) {
                $semesterLabel = '2 полугодие';
            } elseif ($secondStart && $today->gte($secondStart)) {
                $semesterLabel = '2 полугодие';
            } elseif ($firstStart && $today->lt($firstStart)) {
                $semesterLabel = '1 полугодие';
            } else {
                $semesterLabel = $today->month >= 9 || $today->month <= 1 ? '1 полугодие' : '2 полугодие';
            }
        } catch (\Throwable $e) {
            $semesterLabel = '—';
        }
    }
@endphp
<div class="flex h-full flex-col p-0 sm:p-4">
    <div class="relative flex min-h-0 flex-1 overflow-hidden border-slate-200 bg-canvas sm:rounded-shell sm:border sm:shadow-shell">

        <!-- Первый узкий сайдбар (Иконки разделов) -->
        <aside class="z-10 hidden w-16 shrink-0 flex-col items-center gap-4 border-r border-slate-200 bg-surface py-6 sm:flex">
            <a href="{{ route('dashboard') }}" aria-label="ВолгТехКол" class="mb-2 grid h-11 w-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-brand-500 font-bold text-white shadow-lg shadow-brand-500/20">В</a>
            <nav class="flex flex-1 flex-col items-center gap-2" aria-label="Разделы">
                @foreach($categories as $key => $cat)
                    <a href="{{ $cat['href'] }}" aria-label="{{ $cat['label'] }}" class="relative grid h-11 w-11 place-items-center rounded-xl transition-colors {{ $cat['active'] ? 'bg-brand-500/10 text-brand-500' : 'text-slate-500 hover:bg-slate-100 hover:text-ink dark:hover:bg-white/5' }}">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $cat['icon'] }}" /></svg>
                        @if($cat['active'])
                            <span class="absolute left-0 top-1/2 h-6 w-[3px] -translate-y-1/2 rounded-r bg-brand-500"></span>
                        @endif
                    </a>
                @endforeach
            </nav>
            <div class="mt-auto flex flex-col items-center gap-2 border-t border-slate-200 pt-4">
                <a href="{{ route('admin.settings') }}" aria-label="Настройки" class="grid h-11 w-11 place-items-center rounded-xl text-slate-500 hover:bg-slate-100 hover:text-ink dark:hover:bg-white/5 {{ request()->routeIs('admin.settings') ? 'bg-brand-500/10 text-brand-500' : '' }}">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </a>
                <a href="{{ route('logout') }}" aria-label="Выйти" class="grid h-11 w-11 place-items-center rounded-xl text-slate-500 hover:bg-bad-bg hover:text-bad-fg">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                </a>
            </div>
        </aside>

        <aside class="hidden w-56 shrink-0 flex-col border-r border-slate-200 bg-surface xl:flex">
            <a href="{{ route('dashboard') }}" class="flex h-16 shrink-0 items-center border-b border-slate-200 px-5 text-[16px] font-bold tracking-tight text-ink hover:text-brand-600">ВолгТехКол</a>
            <div class="flex-1 overflow-y-auto px-3 py-4">
                @php $activeCat = collect($categories)->firstWhere('active', true) ?? $categories['dashboard']; @endphp
                <div class="px-2 mb-3 text-[11px] font-semibold uppercase tracking-widest text-slate-400">{{ mb_strtoupper($activeCat['label']) }}</div>
                <div class="space-y-1">
                    @forelse($activeCat['items'] as $sub)
                        <a href="{{ $sub['href'] }}" class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-[14px] font-medium transition-colors {{ $sub['active'] ? 'bg-brand-500/10 text-brand-600 font-semibold' : 'text-slate-600 hover:bg-slate-100 hover:text-ink dark:hover:bg-white/5' }}">
                            {{ $sub['label'] }}
                        </a>
                    @empty
                        <p class="px-3.5 py-2.5 text-[13px] text-slate-400">Нет подразделов</p>
                        <a href="{{ $activeCat['href'] }}" class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-[13px] font-medium bg-brand-500/10 text-brand-600">Перейти в {{ $activeCat['label'] }}</a>
                    @endforelse
                </div>
            </div>
        </aside>

        <div class="flex min-w-0 flex-1 flex-col">
            <header class="header-bar flex h-16 shrink-0 items-center justify-between gap-3 px-4 sm:px-6 border-b border-slate-200/50">
                <div class="flex min-w-0 flex-1 items-center gap-4">
                    <a href="{{ route('dashboard') }}" class="sm:hidden grid h-8 w-8 place-items-center rounded-lg bg-brand-500 text-xs font-bold text-white shadow-lg shadow-brand-500/20">В</a>
                    <div class="relative w-full max-w-sm">
                        <span class="absolute inset-y-0 left-0 flex items-center pl-3.5 pointer-events-none text-slate-500">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                        </span>
                        <input type="text" placeholder="Поиск: группа, студент, преподаватель..." class="w-full bg-elevated border border-slate-200/50 rounded-xl pl-10 pr-4 py-2 text-xs text-ink placeholder-slate-500 focus:outline-none focus:border-brand-500/70 focus:ring-1 focus:ring-brand-500/70" />
                    </div>
                </div>
                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    <button type="button" data-drawer-open aria-label="Показать панель" class="detail-toggle h-10 w-10 items-center justify-center rounded-xl bg-slate-100 dark:bg-white/5 text-slate-500 hover:text-ink"><svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M9 3H5a2 2 0 00-2 2v4m6-9h10a2 2 0 012 2v4M9 21H5a2 2 0 01-2-2v-4m6 9h10a2 2 0 002-2v-4M12 8v8m-4-4h8"/></svg></button>
                    <button type="button" @click="const l=document.documentElement.classList.toggle('light'); document.documentElement.classList.toggle('dark', !l); localStorage.setItem('vtk.theme', l?'light':'dark'); localStorage.setItem('theme', l?'light':'dark')" aria-label="Сменить тему" class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 dark:bg-white/5 text-slate-500 hover:text-ink">
                        <span class="theme-icon-dark"><svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386-1.591 1.59M21 12h-2.25m-.386 6.364-1.591-1.59M12 18.75V21m-4.773-4.227-1.591 1.591M3 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0Z"/></svg></span>
                        <span class="theme-icon-light"><svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998Z"/></svg></span>
                    </button>
                    <button class="hidden sm:flex items-center gap-1.5 rounded-xl bg-elevated border border-slate-200/50 px-3 py-2 text-xs font-medium text-ink hover:bg-slate-100 dark:hover:bg-white/5" title="Текущий учебный год">
                        <svg class="h-3.5 w-3.5 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        {{ $yearLabel }}
                    </button>
                    <button class="hidden sm:flex items-center gap-1.5 rounded-xl bg-elevated border border-slate-200/50 px-3 py-2 text-xs font-medium text-ink hover:bg-slate-100 dark:hover:bg-white/5" title="Текущее полугодие">
                        {{ $semesterLabel }}
                    </button>
                    <div class="hidden h-8 w-px bg-slate-200 dark:bg-slate-200/10 md:block"></div>
                    @php
                        $words = explode(' ', auth()->user()?->name ?? 'Администратор');
                        $initials = mb_substr($words[0], 0, 1) . (isset($words[1]) ? mb_substr($words[1], 0, 1) : '');
                    @endphp
                    <div class="relative" x-data="{ open: false }" @click.outside="open=false">
                        <button @click="open=!open" class="flex items-center gap-2 rounded-full pl-1 pr-1 hover:opacity-90">
                            <span class="hidden md:block text-right leading-tight">
                                <span class="block text-xs font-semibold text-ink">{{ auth()->user()?->name ?? 'Гость' }}</span>
                                <span class="block text-[10px] text-slate-500">{{ auth()->user()?->email ?? 'Администратор' }}</span>
                            </span>
                            <span class="grid h-9 w-9 place-items-center rounded-full bg-brand-500/15 text-xs font-bold text-brand-600 border border-brand-500/20">{{ $initials }}</span>
                        </button>
                        <div x-show="open" x-transition x-cloak class="absolute right-0 mt-2 w-56 rounded-xl border border-slate-200 bg-surface shadow-card py-1 z-50">
                            <div class="px-4 py-2 border-b border-slate-200">
                                <p class="text-sm font-semibold text-ink">{{ auth()->user()?->name ?? 'Гость' }}</p>
                                <p class="text-xs text-slate-400">{{ auth()->user()?->email ?? '' }}</p>
                            </div>
                            <a href="{{ route('admin.settings') }}" class="flex px-4 py-2 text-sm text-slate-600 hover:bg-slate-100 hover:text-ink">Настройки</a>
                            <a href="{{ route('logout') }}" class="flex px-4 py-2 text-sm font-medium text-bad-fg hover:bg-bad-bg">Выйти</a>
                        </div>
                    </div>
                </div>
            </header>
            <main class="min-h-0 flex-1 overflow-y-auto bg-canvas p-4 sm:p-6 pb-24 sm:pb-6">
                {{ $slot }}
            </main>
        </div>
        <div id="detail-drawer" class="drawer">
            <div class="drawer__backdrop" data-drawer-close></div>
            <aside class="drawer__panel" role="dialog" aria-label="Панель деталей">
                <div class="drawer__head">
                    <span class="drawer__title">Статистика</span>
                    <button type="button" class="drawer__close" data-drawer-close aria-label="Закрыть"><svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg></button>
                </div>
                <div id="detail-body" class="drawer__body">
                    <div id="detail-stats">
                    @php
                        $dPending = \App\Models\ScheduleConflict::where('is_resolved', false)->count();
                        $dSchedules = \App\Models\ScheduleVersion::count();
                        $dGroups = \App\Models\Group::count();
                        $dRooms = \App\Models\Room::count();
                        $dNotif = auth()->check() ? \App\Models\Notification::where('user_id', auth()->id())->where('is_read', false)->count() : 0;
                    @endphp
                    <div class="space-y-3">
                        <div class="widget">
                            <div class="widget__label">Конфликты</div>
                            <div class="flex items-baseline gap-2"><span class="widget__value">{{ $dPending }}</span><span class="widget__unit">неразрешённых</span></div>
                            <div class="mt-2 text-xs text-slate-500">Версий расписания: {{ $dSchedules }} · Групп: {{ $dGroups }} · Аудиторий: {{ $dRooms }}</div>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-canvas p-4">
                            <div class="text-xs font-semibold uppercase tracking-widest text-slate-400">Быстрые действия</div>
                            <div class="mt-3 grid grid-cols-2 gap-2">
                                <a href="{{ route('schedule.generate') }}" class="rounded-xl bg-brand-500 px-3 py-3 text-center text-sm font-semibold text-white">Сгенерировать</a>
                                <a href="{{ route('groups.index') }}" class="rounded-xl bg-slate-100 px-3 py-3 text-center text-sm font-medium text-ink">Группы</a>
                            </div>
                        </div>
                        <div class="rounded-xl border border-slate-200 bg-canvas p-4">
                            <div class="flex items-center justify-between"><span class="text-sm font-semibold text-ink">Уведомления</span><span class="text-xs px-2 py-0.5 rounded-full bg-brand-500/15 text-brand-600">{{ $dNotif }}</span></div>
                            <p class="mt-1 text-xs text-slate-500">@if($dNotif>0) {{ $dNotif }} непрочитанных @else Нет новых уведомлений @endif</p>
                        </div>
                    </div>
                    @if(request()->routeIs('dashboard'))
                    <div class="space-y-3">
                        <div class="rounded-xl border border-slate-200 bg-canvas p-4">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold uppercase tracking-widest text-slate-400">Прогресс</span>
                                <span class="text-xs font-semibold text-brand-500">31% отличных</span>
                            </div>
                                <div class="h-16 flex items-end">
                                    <svg class="w-full h-12 text-brand-500" viewBox="0 0 100 30" preserveAspectRatio="none">
                                        <defs><linearGradient id="chart-grad" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="rgb(var(--c-brand-500))" stop-opacity="0.25"/><stop offset="100%" stop-color="rgb(var(--c-brand-500))" stop-opacity="0"/></linearGradient></defs>
                                        <path d="M0,15 C20,30 40,25 60,10 C80,-5 90,12 100,10" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                        <path d="M0,15 C20,30 40,25 60,10 C80,-5 90,12 100,10 L100,30 L0,30 Z" fill="url(#chart-grad)"/>
                                    </svg>
                                </div>
                            </div>
                            <hr class="border-slate-200/50" />
                            <div class="space-y-3">
                                <span class="text-[10px] font-semibold text-slate-500 uppercase tracking-widest block">Заведение</span>
                                @php $sCount=\App\Models\Group::sum('students_count'); $gCount=\App\Models\Group::count(); $tCount=\App\Models\Teacher::count(); $pCount=\App\Models\CurriculumPlan::count(); @endphp
                                <div class="grid grid-cols-2 gap-4">
                                    <div><span class="text-xs text-slate-500 font-medium block">Студентов</span><span class="text-lg font-bold text-ink font-mono mt-0.5 block">{{ $sCount }}</span></div>
                                    <div><span class="text-xs text-slate-500 font-medium block">Групп</span><span class="text-lg font-bold text-ink font-mono mt-0.5 block">{{ $gCount }}</span></div>
                                    <div><span class="text-xs text-slate-500 font-medium block">Преподавателей</span><span class="text-lg font-bold text-ink font-mono mt-0.5 block">{{ $tCount }}</span></div>
                                    <div><span class="text-xs text-slate-500 font-medium block">Планов</span><span class="text-lg font-bold text-ink font-mono mt-0.5 block">{{ $pCount }}</span></div>
                                </div>
                            </div>
                            <hr class="border-slate-200/50" />
                            @php $teachLoad = $tCount ? round($gCount / max(1,$tCount),1) : 0; $loadPct = min(100, $teachLoad*25); @endphp
                            <div class="space-y-2">
                                <span class="text-[10px] font-semibold text-slate-500 uppercase tracking-widest block">Нагрузка</span>
                                <span class="text-xl font-bold text-ink block leading-none">{{ $teachLoad }} гр./преп.</span>
                                <div class="w-full bg-slate-100 dark:bg-white/5 h-2 rounded-full overflow-hidden mt-1.5"><div class="bg-brand-500 h-full rounded-full" style="width: {{ $loadPct }}%"></div></div>
                                <div class="flex justify-between text-[10px] text-slate-500 font-medium mt-1"><span>{{ $tCount }} преподавателей</span><span>{{ $gCount }} групп</span></div>
                            </div>
                            <hr class="border-slate-200/50" />
                            @php $today = \Illuminate\Support\Carbon::today()->toDateString(); $todayLessons = \App\Models\ScheduleLesson::whereDate('date', $today)->get(); $hasToday = $todayLessons->isNotEmpty(); $byBuilding = $todayLessons->groupBy('building_id'); @endphp
                            <div class="space-y-3">
                                <span class="text-[10px] font-semibold text-slate-500 uppercase tracking-widest block">Нагруженность аудиторий — сегодня @if($hasToday) ({{ $todayLessons->count() }} пар) @endif</span>
                                @if($hasToday)
                                    <div class="space-y-2">
                                        @foreach($byBuilding as $bid => $lessons)
                                            @php $building = $bid ? \App\Models\Building::find($bid) : null; $bName = $building?->short_name ?? $building?->name ?? 'Без корпуса'; $totalRooms = $bid ? \App\Models\Room::where('building_id', $bid)->count() : \App\Models\Room::whereNull('building_id')->count(); $occupied = $lessons->pluck('room_id')->filter()->unique()->count(); $pct = $totalRooms ? min(100, round($occupied / $totalRooms * 100)) : 0; @endphp
                                            <div class="flex items-center gap-3 text-xs"><span class="w-20 truncate font-medium text-ink">{{ $bName }}</span><div class="flex-1 bg-slate-100 dark:bg-white/5 h-2.5 rounded-full overflow-hidden"><div class="bg-brand-500 h-full rounded-full" style="width: {{ $pct }}%"></div></div><span class="w-16 text-right font-mono text-slate-500">{{ $occupied }}/{{ $totalRooms ?: '—' }}</span></div>
                                        @endforeach
                                    </div>
                                @else
                                    <p class="text-xs text-slate-500">Сегодня пар нет — корпуса свободны.</p>
                                @endif
                            </div>
                            <hr class="border-slate-200/50" />
                            @php $recentPlans = \App\Models\CurriculumPlan::with('specialty')->latest()->take(3)->get(); @endphp
                            <div class="space-y-3">
                                <span class="text-[10px] font-semibold text-slate-500 uppercase tracking-widest block">Последние планы</span>
                                <div class="space-y-2">
                                    @forelse($recentPlans as $rp)
                                        <a href="{{ route('curriculum.show', $rp) }}" class="flex items-center gap-3 rounded-xl border border-slate-200/70 bg-canvas px-3 py-2.5 hover:border-brand-500/30 hover:bg-brand-500/5 transition-colors"><span class="w-7 h-7 rounded-lg bg-brand-500/10 grid place-items-center text-xs font-bold text-brand-600 shrink-0">П</span><span class="min-w-0 flex-1"><span class="block text-xs font-semibold text-ink truncate">{{ $rp->name }}</span><span class="block text-[10px] text-slate-400 truncate">{{ $rp->specialty?->short_name ?? '—' }}</span></span></a>
                                    @empty
                                        <p class="text-xs text-slate-400">Нет планов</p>
                                    @endforelse
                                </div>
                            </div>
                        </div>
                    @else
                        <div class="space-y-3">
                            @if(request()->routeIs('groups.*'))
                                @php
                                    $statYear = \App\Models\AcademicYear::where('is_current', true)->first() ?? \App\Models\AcademicYear::orderByDesc('year_start')->first();
                                    $statYearId = $statYear?->id;
                                    $statTotal = \App\Models\Group::active()->count();
                                    $statWithout = $statYearId ? \App\Models\Group::active()->whereNotExists(fn($q) => $q->selectRaw('1')->from('teacher_disciplines')->whereColumn('teacher_disciplines.group_id','groups.id')->where('teacher_disciplines.academic_year_id',$statYearId))->count() : 0;
                                    $statWith = $statTotal - $statWithout;
                                    $statCoverage = $statTotal ? round($statWith / $statTotal * 100) : 0;
                                    $statGroupsWithout = $statYearId ? \App\Models\Group::active()->whereNotExists(fn($q) => $q->selectRaw('1')->from('teacher_disciplines')->whereColumn('teacher_disciplines.group_id','groups.id')->where('teacher_disciplines.academic_year_id',$statYearId))->with('specialty')->orderBy('name')->limit(20)->get() : collect();
                                @endphp
                                <div class="mt-4 pt-4 border-t border-slate-200 dark:border-white/10 rounded-xl border border-slate-200 bg-canvas p-4">
                                    <div class="text-xs font-semibold uppercase tracking-widest text-slate-400">Нагрузка · {{ $statYear?->name ?? '—' }}</div>
                                    <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                                        <div class="rounded-lg bg-slate-50 dark:bg-white/5 border border-slate-200 dark:border-white/10 p-2"><div class="text-lg font-bold text-ink">{{ $statTotal }}</div><div class="text-[10px] font-semibold text-slate-400 uppercase">Всего</div></div>
                                        <div class="rounded-lg bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/20 p-2"><div class="text-lg font-bold text-emerald-600 dark:text-emerald-400">{{ $statWith }}</div><div class="text-[10px] font-semibold text-emerald-600 dark:text-emerald-400 uppercase">С нагр.</div></div>
                                        <div class="rounded-lg bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 p-2"><div class="text-lg font-bold text-amber-600 dark:text-amber-400">{{ $statWithout }}</div><div class="text-[10px] font-semibold text-amber-600 dark:text-amber-400 uppercase">Без</div></div>
                                    </div>
                                    <div class="mt-3 flex items-center justify-between text-xs"><span class="text-slate-500 dark:text-slate-400">Покрытие</span><span class="font-bold text-ink">{{ $statCoverage }}%</span></div>
                                    <div class="mt-1.5 h-2 bg-slate-100 dark:bg-white/10 rounded-full overflow-hidden"><div class="h-full bg-emerald-500 rounded-full" style="width: {{ $statCoverage }}%"></div></div>
                                </div>
                                <div class="rounded-xl border border-amber-200 dark:border-amber-500/30 bg-amber-50/40 dark:bg-amber-500/10 p-3">
                                    <div class="text-xs font-bold text-amber-900 dark:text-amber-200 flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-amber-500 animate-pulse"></span> Без нагрузки — {{ $statWithout }} групп</div>
                                    @if($statGroupsWithout->isNotEmpty())
                                        <div class="mt-2 divide-y divide-amber-100 dark:divide-white/10 max-h-64 overflow-y-auto rounded-lg border border-amber-100 dark:border-white/10 bg-white dark:bg-white/5">
                                            @foreach($statGroupsWithout as $sg)
                                                <a href="{{ route('groups.show', $sg) }}" class="flex items-center justify-between gap-2 px-3 py-2 hover:bg-amber-50 dark:hover:bg-white/5 transition-colors">
                                                    <div class="min-w-0"><div class="text-xs font-bold text-ink truncate">{{ $sg->name }}</div><div class="text-[10px] text-slate-500 dark:text-slate-400 truncate">{{ $sg->specialty?->short_name ?? '—' }} · {{ $sg->current_course }} курс</div></div>
                                                    <span class="shrink-0 text-[10px] font-bold text-amber-700 dark:text-amber-300 bg-amber-100 dark:bg-amber-500/20 px-1.5 py-0.5 rounded-full">импорт</span>
                                                </a>
                                            @endforeach
                                        </div>
                                    @else
                                        <p class="mt-2 text-xs text-emerald-700 dark:text-emerald-400 font-medium">✓ Все группы покрыты</p>
                                    @endif
                                </div>
                            @endif
                            <div class="rounded-xl border border-slate-200 bg-canvas p-4">
                                <div class="text-xs font-semibold uppercase tracking-widest text-slate-400">Быстрые действия</div>
                                <div class="mt-3 grid grid-cols-2 gap-2">
                                    <a href="{{ route('schedule.generate') }}" class="rounded-xl bg-brand-500 px-3 py-3 text-center text-sm font-semibold text-white">Сгенерировать</a>
                                    <a href="{{ route('groups.index') }}" class="rounded-xl bg-slate-100 dark:bg-white/5 px-3 py-3 text-center text-sm font-medium text-ink">Группы</a>
                                </div>
                            </div>
                            <div class="rounded-xl border border-slate-200 bg-canvas p-4">
                                <div class="text-sm font-semibold text-ink">Статистика</div>
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Выберите строку в таблице — здесь появятся детали.</p>
                            </div>
                        </div>
                    @endif
                    </div>
                </div>
            </aside>
        </div>
    </div>
</div>
<style>
#detail-body:has(> div:not(#detail-stats)) #detail-stats{display:none}
#detail-body > div:not(#detail-stats){border:1px solid rgb(var(--c-slate-200));border-radius:12px;background:rgb(var(--c-surface));padding:1rem}
</style>
<script>
(function(){
  const body=document.getElementById('detail-body');
  const stats=document.getElementById('detail-stats');
  if(body&&stats){
    const sync=()=>{const h=[...body.children].some(c=>c!==stats&&c.nodeType===1);stats.style.display=h?'none':''};
    new MutationObserver(sync).observe(body,{childList:true});
    sync();
  }
  const d=document.getElementById('detail-drawer');
  if(!d) return;
  document.addEventListener('click', e=>{
    if(e.target.closest('[data-drawer-open]')){ d.classList.add('is-open'); d.classList.remove('is-collapsed'); }
    if(e.target.closest('[data-drawer-close]')){ if(window.innerWidth>=1280) d.classList.add('is-collapsed'); else d.classList.remove('is-open'); }
  });
  document.addEventListener('keydown', e=>{ if(e.key==='Escape') d.classList.remove('is-open'); });
})();
</script>
<script>
document.addEventListener('livewire:init', () => {
  Livewire.on('open-drawer', () => { document.getElementById('detail-drawer')?.classList.add('is-open'); document.getElementById('detail-drawer')?.classList.remove('is-collapsed'); });
  Livewire.on('close-drawer', () => { const d=document.getElementById('detail-drawer'); if(d){ d.classList.add('is-open'); d.classList.remove('is-collapsed'); } });
});
</script>
<nav class="fixed inset-x-0 bottom-0 z-40 flex border-t border-slate-200 bg-surface pb-safe sm:hidden" aria-label="Навигация">
    <a href="{{ route('dashboard') }}" class="flex flex-1 flex-col items-center justify-center gap-1 py-2 text-[11px] font-medium {{ request()->routeIs('dashboard') ? 'text-brand-600' : 'text-slate-500' }}"><svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>Главная</a>
    <a href="{{ route('schedule.index') }}" class="flex flex-1 flex-col items-center justify-center gap-1 py-2 text-[11px] font-medium {{ request()->routeIs('schedule.*') ? 'text-brand-600' : 'text-slate-500' }}"><svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>Расписание</a>
    <a href="{{ route('groups.index') }}" class="flex flex-1 flex-col items-center justify-center gap-1 py-2 text-[11px] font-medium {{ request()->routeIs('groups.*') ? 'text-brand-600' : 'text-slate-500' }}"><svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/></svg>Группы</a>
    <button type="button" @click="sheetOpen=!sheetOpen" class="flex flex-1 flex-col items-center justify-center gap-1 py-2 text-[11px] font-medium text-slate-500"><svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>Ещё</button>
</nav>
<div x-show="sheetOpen" x-cloak class="fixed inset-0 z-50 sm:hidden">
    <div @click="sheetOpen=false" class="absolute inset-0 bg-black/40"></div>
    <div class="absolute inset-x-0 bottom-0 max-h-[80vh] overflow-y-auto rounded-t-[20px] border-t border-slate-200 bg-surface" x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full">
        <div class="mx-auto mt-2 h-1 w-9 rounded-full bg-slate-300"></div>
        <div class="flex items-center justify-between px-5 py-3"><span class="font-semibold text-ink">Все разделы</span><button @click="sheetOpen=false" class="grid h-8 w-8 place-items-center rounded-full bg-slate-100 text-slate-500"><svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button></div>
        <div class="px-3 pb-6">
            @foreach($categories as $key => $cat)
                @if(count($cat['items']) > 0)
                    <div class="mt-3 text-[11px] font-semibold uppercase tracking-widest text-slate-400 px-2">{{ $cat['label'] }}</div>
                    @foreach($cat['items'] as $sub)
                        <a href="{{ $sub['href'] }}" class="flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-medium {{ $sub['active'] ? 'bg-brand-500/10 text-brand-600' : 'text-ink active:bg-slate-100' }}">{{ $sub['label'] }}</a>
                    @endforeach
                @endif
            @endforeach
            <a href="{{ route('logout') }}" class="mt-3 flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-medium text-bad-fg">Выйти</a>
        </div>
    </div>
</div>
@if (session('message'))<div data-flash="{{ session('message') }}" data-flash-type="success" class="hidden"></div>@endif
@if (session('error'))<div data-flash="{{ session('error') }}" data-flash-type="error" class="hidden"></div>@endif
<x-toast />
@livewireScripts
@vite('resources/js/app.js')
</body>
</html>
