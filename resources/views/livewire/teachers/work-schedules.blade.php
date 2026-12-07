@php
    $hex = [
        'indigo' => '#6366f1', 'emerald' => '#10b981', 'amber' => '#f59e0b', 'sky' => '#0ea5e9',
        'rose' => '#f43f5e', 'violet' => '#8b5cf6', 'teal' => '#14b8a6', 'orange' => '#f97316',
        'lime' => '#84cc16', 'fuchsia' => '#d946ef', 'cyan' => '#06b6d4', 'pink' => '#ec4899',
    ];
    $pairs = range(1, $maxPair);
    // Все преподаватели — для окна «Добавить преподавателей» и общего поиска.
    $allTeachers = [];
    foreach ($schedules as $s) {
        foreach ($s['teachers'] as $t) {
            $allTeachers[] = $t + ['schedule_id' => $s['id'], 'schedule' => $s['name'], 'color' => $hex[$s['color']] ?? '#6366f1'];
        }
    }
    foreach ($free as $t) {
        $allTeachers[] = $t + ['schedule_id' => 0, 'schedule' => 'Без ограничений', 'color' => '#9ca3af'];
    }
    usort($allTeachers, fn ($a, $b) => strcmp($a['search'], $b['search']));
    $scheduleList = array_map(fn ($s) => [
        'id' => $s['id'], 'name' => $s['name'], 'color' => $hex[$s['color']] ?? '#6366f1', 'count' => count($s['teachers']),
        'pattern' => (object) $s['pattern'], 'auto_name' => $s['auto_name'],
    ], $schedules);
@endphp

<div class="ws space-y-5"
    x-data="workSchedules({ maxPair: {{ $maxPair }}, days: @js($days) })"
    @keydown.escape.window="closeAll()"
    @mouseup.window="painting = false"
    @click.window="if (!$event.target.closest('.ws-menu') && !$event.target.closest('.ws-chip') && !$event.target.closest('.ws-selbar')) menu.open = false">

    {{-- Данные для Alpine: перерисовываются при каждом ответе сервера. --}}
    <script type="application/json" x-ref="data">@json(['teachers' => $allTeachers, 'schedules' => $scheduleList])</script>

    <style>
        /* Цвета — как на странице учебных планов (палитра gray проекта). */
        .ws { --ws-card:#fff; --ws-border:var(--color-gray-200, #d4d4d8); --ws-muted:var(--color-gray-400, #71717a); --ws-cell-off:#fff;
              --ws-text:var(--color-gray-900, #0f0f11); --ws-hover:var(--color-gray-100, #e4e4e7); --ws-head:var(--color-gray-50, #f4f4f5); --ws-head-hover:var(--color-gray-100, #e4e4e7);
              --ws-input:var(--color-gray-50, #f4f4f5); --ws-input-border:var(--color-gray-300, #a1a1aa); }
        .dark .ws { --ws-card:var(--color-gray-800, #18181b); --ws-border:var(--color-gray-700, #27272a); --ws-muted:var(--color-gray-400, #71717a); --ws-cell-off:var(--color-gray-900, #0f0f11);
              --ws-text:#fff; --ws-hover:var(--color-gray-700, #27272a); --ws-head:color-mix(in srgb, var(--color-gray-700, #27272a) 50%, transparent); --ws-head-hover:var(--color-gray-700, #27272a);
              --ws-input:var(--color-gray-700, #27272a); --ws-input-border:var(--color-gray-600, #3f3f46); }
        .ws-panel { background:var(--ws-card); border:1px solid var(--ws-border); border-radius:12px; overflow:hidden; box-shadow:0 1px 2px rgba(0,0,0,.05); }
        .ws-panel-top { padding:16px; border-bottom:1px solid var(--ws-border); display:flex; flex-direction:column; gap:10px; }
        .ws-list { padding:16px; display:flex; flex-direction:column; gap:8px; }
        .ws-card { background:var(--ws-card); border:1px solid var(--ws-border); border-radius:8px; overflow:hidden; transition:box-shadow .2s, border-color .2s; }
        .ws-card.is-drop { border-color:var(--c); box-shadow:0 0 0 3px color-mix(in srgb, var(--c) 35%, transparent); }
        .ws-card.is-hl { border-color:var(--c); box-shadow:0 0 0 2px color-mix(in srgb, var(--c) 40%, transparent); }
        .ws-header { background:var(--ws-head); cursor:pointer; transition:background .15s; }
        .ws-header:hover { background:var(--ws-head-hover); }
        .ws-head-row { display:flex; align-items:center; gap:12px; padding:12px 16px; }
        .ws-chevron { width:16px; height:16px; flex-shrink:0; color:var(--ws-muted); transition:transform .2s; }
        .ws-card.is-open .ws-chevron { transform:rotate(90deg); }
        .ws-avatar { width:32px; height:32px; flex-shrink:0; border-radius:8px; display:flex; align-items:center; justify-content:center; background:color-mix(in srgb, var(--c) 15%, transparent); color:var(--c); }
        .ws-title { flex:1 1 auto; min-width:0; }
        .ws-title-line { display:flex; align-items:center; gap:8px; min-width:0; }
        .ws-title h3 { font-size:16px; font-weight:500; color:var(--ws-text); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .ws-rename { width:24px; height:24px; opacity:.5; }
        .ws-header:hover .ws-rename { opacity:1; }
        .ws-count { flex-shrink:0; font-size:12px; padding:2px 8px; border-radius:999px; background:color-mix(in srgb, var(--c) 15%, transparent); color:var(--c); }
        .ws-sub { font-size:12px; color:var(--ws-muted); margin-top:1px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .ws-actions { display:flex; align-items:center; flex-wrap:wrap; justify-content:flex-end; gap:6px; flex-shrink:0; cursor:default; }
        .ws-week { padding:0 16px 14px 60px; }
        .ws-week-grid { width:100%; table-layout:fixed; border-collapse:separate; border-spacing:4px; cursor:pointer; border-radius:8px; transition:background .15s; }
        .ws-week-grid:hover { background:color-mix(in srgb, var(--c) 6%, transparent); }
        .ws-week-grid th { font-size:11px; font-weight:500; color:var(--ws-muted); text-align:center; padding:0 0 2px; }
        .ws-week-grid th.day { width:58px; text-align:left; padding:0 4px 0 2px; font-size:12px; white-space:nowrap; }
        .ws-week-grid td { height:20px; border-radius:5px; background:var(--ws-cell-off); border:1px solid var(--ws-border); }
        .ws-week-grid td.on { background:var(--c); border-color:var(--c); }
        .ws-week-grid th.off { opacity:.55; }
        .ws-week-grid th:not(.day) { font-size:12px; }
        .ws-body { border-top:1px solid var(--ws-border); padding:14px 16px 16px; background:var(--ws-card); }
        .ws-chips { display:flex; flex-wrap:wrap; gap:6px; min-height:34px; }
        .ws-empty { font-size:14px; color:var(--ws-muted); font-style:italic; padding:6px 0; }
        .ws-chip { display:inline-flex; align-items:center; gap:6px; padding:4px 10px 4px 8px; border-radius:999px; border:1px solid var(--ws-border); background:var(--ws-card); font-size:13px; color:var(--ws-text); cursor:grab; user-select:none; transition:background .15s, border-color .15s, opacity .15s; }
        .ws-chip:hover { background:var(--ws-hover); }
        .ws-chip .dot { width:8px; height:8px; border-radius:999px; background:var(--c); flex-shrink:0; }
        .ws-chip .dept { font-size:11px; color:var(--ws-muted); max-width:150px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .ws-chip.is-sel { border-color:var(--c); background:color-mix(in srgb, var(--c) 14%, var(--ws-card)); }
        .ws-chip.is-match { border-color:#f59e0b; background:color-mix(in srgb, #f59e0b 18%, var(--ws-card)); }
        .ws-chip.is-dim { opacity:.35; }
        .ws-chip.is-drag { opacity:.4; }
        .ws-grid { border-collapse:separate; border-spacing:4px; user-select:none; }
        .ws-grid th { font-size:12px; font-weight:600; color:var(--ws-muted); padding:2px 4px; cursor:pointer; border-radius:6px; }
        .ws-grid th:hover { background:var(--ws-hover); color:var(--ws-text); }
        .ws-grid td { width:52px; height:30px; border-radius:7px; background:var(--ws-cell-off); border:1px solid var(--ws-border); cursor:pointer; text-align:center; font-size:11px; color:var(--ws-muted); transition:background .08s; }
        .ws-grid td:hover { border-color:var(--c); }
        .ws-grid td.on { background:var(--c); border-color:var(--c); color:#fff; font-weight:600; }
        .ws-btn { display:inline-flex; align-items:center; gap:6px; padding:6px 12px; border-radius:9px; font-size:13px; font-weight:500; border:1px solid var(--ws-border); background:var(--ws-card); color:var(--ws-text); cursor:pointer; transition:background .15s; }
        .ws-btn:hover { background:var(--ws-hover); }
        .ws-btn.primary { background:#059669; border-color:#059669; color:#fff; }
        .ws-btn.primary:hover { background:#047857; }
        .ws-btn.primary:disabled { opacity:.5; cursor:not-allowed; }
        .ws-btn.danger { color:#dc2626; }
        .ws-btn.sm { padding:3px 8px; font-size:12px; }
        .ws-icon { width:28px; height:28px; display:inline-flex; align-items:center; justify-content:center; border-radius:8px; color:var(--ws-muted); cursor:pointer; }
        .ws-icon:hover { background:var(--ws-hover); color:var(--ws-text); }
        .ws-input { width:100%; border-radius:8px; border:1px solid var(--ws-input-border); background:var(--ws-input); color:var(--ws-text); padding:7px 11px; font-size:14px; }
        .ws-input:focus { outline:none; border-color:#10b981; box-shadow:0 0 0 1px #10b981; }
        .ws-menu { position:fixed; z-index:60; min-width:240px; max-height:340px; overflow:auto; background:var(--ws-card); border:1px solid var(--ws-border); border-radius:12px; box-shadow:0 12px 32px rgba(0,0,0,.25); padding:6px; }
        .ws-menu button { display:flex; width:100%; align-items:center; gap:8px; text-align:left; padding:7px 10px; border-radius:8px; font-size:13px; color:var(--ws-text); }
        .ws-menu button:hover { background:var(--ws-hover); }
        .ws-menu button:disabled { opacity:.4; cursor:default; }
        .ws-modal-bg { position:fixed; inset:0; z-index:50; background:rgba(0,0,0,.5); display:flex; align-items:center; justify-content:center; padding:16px; }
        .ws-modal { background:var(--ws-card); color:var(--ws-text); border:1px solid var(--ws-border); border-radius:16px; width:100%; max-height:calc(100vh - 32px); display:flex; flex-direction:column; box-shadow:0 24px 60px rgba(0,0,0,.35); }
        .ws-row { display:flex; align-items:center; gap:10px; padding:7px 10px; border-radius:9px; cursor:pointer; font-size:14px; }
        .ws-row:hover { background:var(--ws-hover); }
        .ws-tag { display:inline-flex; align-items:center; gap:5px; font-size:11px; color:var(--ws-muted); white-space:nowrap; }
        .ws-tag .dot { width:7px; height:7px; border-radius:999px; }
        .ws-head { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:12px; }
        .ws-filters { display:flex; flex-wrap:wrap; gap:8px; }
        .ws-grow { position:relative; flex:1 1 240px; min-width:0; }
        .ws-search-icon { position:absolute; left:11px; top:50%; transform:translateY(-50%); width:16px; height:16px; color:var(--ws-muted); pointer-events:none; }
        .ws-filters .ws-dept { flex:0 0 260px; width:260px; max-width:100%; }
        .ws-found { display:flex; flex-wrap:wrap; align-items:center; gap:6px 12px; font-size:13px; color:var(--ws-muted); }
        .ws-found-item { padding:3px 8px; border-radius:999px; border:1px solid var(--ws-border); font-size:12px; cursor:pointer; color:var(--ws-text); }
        .ws-found-item:hover { background:var(--ws-hover); }
        .ws-selbar { position:sticky; bottom:12px; z-index:40; }
    </style>

    {{-- Заголовок --}}
    <div class="ws-head">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Рабочий график</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Одинаковые дни и пары — один график. Сетка графика меняется сразу у всех его преподавателей.<br>
                Преподавателя можно перетащить на другой график или нажать на него; Ctrl/⌘ + клик — выбрать нескольких.
            </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <button type="button" class="ws-btn" @click="openAdd(null)">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
                Распределить преподавателей
            </button>
            <button type="button" class="ws-btn primary" @click="openEditor(null)">+ Новый график</button>
        </div>
    </div>

    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300 flex items-start justify-between gap-3" wire:key="notice-{{ md5($notice) }}">
            <span>✓ {{ $notice }}</span>
            <button type="button" wire:click="$set('notice', null)" class="opacity-60 hover:opacity-100">✕</button>
        </div>
    @endif
    @if ($error)
        <div class="p-3 bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 rounded-lg text-sm text-red-700 dark:text-red-300 flex items-start justify-between gap-3">
            <span>{{ $error }}</span>
            <button type="button" wire:click="$set('error', null)" class="opacity-60 hover:opacity-100">✕</button>
        </div>
    @endif

    <div class="ws-panel">
        {{-- Поиск и фильтр --}}
        <div class="ws-panel-top">
            <div class="ws-filters">
                <div class="ws-grow">
                    <svg class="ws-search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
                    <input type="search" x-model="q" placeholder="Найти преподавателя — подсветится его график" class="ws-input" style="padding-left:34px">
                </div>
                <select wire:model.live="departmentId" class="ws-input ws-dept">
                    <option value="">Все кафедры</option>
                    @foreach ($departments as $department)
                        <option value="{{ $department->id }}">{{ $department->name }}</option>
                    @endforeach
                </select>
            </div>
            <div x-show="q.trim()" x-cloak class="ws-found" wire:ignore>
                <span x-text="matches().length ? 'Найдено:' : 'Никого не найдено'"></span>
                <template x-for="t in matches().slice(0, 8)" :key="t.id">
                    <button type="button" class="ws-tag ws-found-item" @click="scrollTo(t.schedule_id)">
                        <span class="dot" :style="`background:${t.color}`"></span><span x-text="`${t.name} — ${t.schedule}`"></span>
                    </button>
                </template>
            </div>
        </div>

        {{-- Графики: аккордеоны --}}
        <div class="ws-list">
            @foreach ($schedules as $i => $schedule)
                @php
                    $c = $hex[$schedule['color']] ?? '#6366f1';
                    $sid = $schedule['id'];
                    $visible = $departmentId === '' ? $schedule['teachers'] : array_values(array_filter($schedule['teachers'], fn ($t) => (string) $t['dept_id'] === $departmentId));
                @endphp
                <div class="ws-card" wire:key="ws-{{ $sid }}" id="ws-{{ $sid }}" style="--c: {{ $c }}"
                    :class="{ 'is-drop': dropId === {{ $sid }}, 'is-hl': hl === {{ $sid }} || hasMatch({{ $sid }}), 'is-open': isOpen({{ $sid }}) }"
                    @dragover.prevent="dropId = {{ $sid }}"
                    @dragleave="if (!$el.contains($event.relatedTarget)) dropId = null"
                    @drop.prevent="drop({{ $sid }})">

                    <div class="ws-header" @click="toggle({{ $sid }})">
                        {{-- Шапка, блок 1: текст слева, кнопки справа --}}
                        <div class="ws-head-row">
                            <svg class="ws-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                            <div class="ws-avatar"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg></div>
                            <div class="ws-title" x-data="{ edit: false, name: @js($schedule['name']) }">
                                <div class="ws-title-line" x-show="!edit">
                                    <h3>{{ $schedule['name'] }}</h3>
                                    <span class="ws-icon ws-rename" title="Переименовать" @click.stop="edit = true; $nextTick(() => $refs.n.select())">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536M4 20h4l10.5-10.5a2.5 2.5 0 10-3.536-3.536L4 16.5V20z"/></svg>
                                    </span>
                                    <span class="ws-count">{{ $departmentId === '' ? count($schedule['teachers']) : count($visible).' из '.count($schedule['teachers']) }}</span>
                                </div>
                                <input x-show="edit" x-cloak x-ref="n" x-model="name" class="ws-input" style="padding:4px 9px; max-width:420px" @click.stop
                                    @keydown.enter="edit = false; $wire.rename({{ $sid }}, name)"
                                    @keydown.escape.stop="edit = false; name = @js($schedule['name'])"
                                    @blur="if (edit) { edit = false; if (name !== @js($schedule['name'])) $wire.rename({{ $sid }}, name) }"
                                    placeholder="Пусто — название по сетке">
                                @php
                                    $dayCount = count($schedule['pattern']);
                                    $pairCount = array_sum(array_map('count', $schedule['pattern']));
                                @endphp
                                <p class="ws-sub">
                                    @if (! $schedule['auto_name'])
                                        {{ $schedule['summary'] }} •
                                    @endif
                                    {{ $dayCount }} {{ trans_choice('день|дня|дней', $dayCount, [], 'ru') }} • {{ $pairCount }} {{ trans_choice('пара|пары|пар', $pairCount, [], 'ru') }} в неделю
                                </p>
                            </div>
                            <div class="ws-actions" @click.stop>
                                <button type="button" class="ws-btn sm" @click="openEditor({{ $sid }})">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                                    Сетка
                                </button>
                                <button type="button" class="ws-btn sm" @click="openAdd({{ $sid }})">+ Добавить</button>
                                <button type="button" class="ws-btn sm danger" @click="openDelete({{ $sid }})">Удалить</button>
                                <span class="ws-icon" title="Выше" @click="$wire.moveUp({{ $sid }}, -1)" @if ($i === 0) style="visibility:hidden" @endif>
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19V5m-6 6l6-6 6 6"/></svg>
                                </span>
                                <span class="ws-icon" title="Ниже" @click="$wire.moveUp({{ $sid }}, 1)" @if ($loop->last) style="visibility:hidden" @endif>
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 5v14m6-6l-6 6-6-6"/></svg>
                                </span>
                            </div>
                        </div>

                        {{-- Шапка, блок 2: сетка недели на всю ширину (дни — строки, пары — столбцы) --}}
                        <div class="ws-week">
                            <table class="ws-week-grid" title="Нажмите, чтобы изменить сетку" @click.stop="openEditor({{ $sid }})">
                                <tr>
                                    <th class="day"></th>
                                    @foreach ($days as $d => $label)
                                        <th class="{{ empty($schedule['pattern'][$d]) ? 'off' : '' }}">{{ $label }}</th>
                                    @endforeach
                                </tr>
                                @foreach ($pairs as $p)
                                    <tr>
                                        <th class="day">{{ $p }} пара</th>
                                        @foreach ($days as $d => $label)
                                            <td class="{{ in_array($p, $schedule['pattern'][$d] ?? [], true) ? 'on' : '' }}"></td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </table>
                        </div>
                    </div>

                    {{-- Тело: преподаватели --}}
                    <div class="ws-body" x-show="isOpen({{ $sid }})" x-cloak>
                        <div class="ws-chips">
                            @forelse ($visible as $t)
                                @include('livewire.teachers.partials.work-schedule-chip', ['t' => $t, 'c' => $c])
                            @empty
                                <p class="ws-empty">
                                    {{ count($schedule['teachers']) ? 'Нет преподавателей выбранной кафедры' : 'Пусто — перетащите сюда преподавателей или нажмите «Добавить»' }}
                                </p>
                            @endforelse
                        </div>
                    </div>
                </div>
            @endforeach

            {{-- Без ограничений --}}
            @php $freeVisible = $departmentId === '' ? $free : array_values(array_filter($free, fn ($t) => (string) $t['dept_id'] === $departmentId)); @endphp
            <div class="ws-card" wire:key="ws-free" id="ws-0" style="--c: #71717a"
                :class="{ 'is-drop': dropId === 0, 'is-hl': hl === 0 || hasMatch(0), 'is-open': isOpen(0) }"
                @dragover.prevent="dropId = 0"
                @dragleave="if (!$el.contains($event.relatedTarget)) dropId = null"
                @drop.prevent="drop(0)">
                <div class="ws-header" @click="toggle(0)">
                    <div class="ws-head-row">
                        <svg class="ws-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                        <div class="ws-avatar"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg></div>
                        <div class="ws-title">
                            <div class="ws-title-line">
                                <h3>Без ограничений</h3>
                                <span class="ws-count">{{ $departmentId === '' ? count($free) : count($freeVisible).' из '.count($free) }}</span>
                            </div>
                            <p class="ws-sub">Дни и пары не заданы — генератор ставит в любые дни и пары смены группы</p>
                        </div>
                        <div class="ws-actions" @click.stop>
                            <button type="button" class="ws-btn sm" @click="openAdd(0)">+ Добавить</button>
                        </div>
                    </div>
                </div>
                <div class="ws-body" x-show="isOpen(0)" x-cloak>
                    <div class="ws-chips">
                        @forelse ($freeVisible as $t)
                            @include('livewire.teachers.partials.work-schedule-chip', ['t' => $t, 'c' => '#71717a'])
                        @empty
                            <p class="ws-empty">Нет</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Панель выбора --}}
    <div class="ws-selbar" wire:ignore x-show="selected.length" x-cloak x-transition>
        <div class="mx-auto w-fit flex items-center gap-3 px-4 py-2.5 rounded-2xl shadow-xl bg-gray-900 text-white dark:bg-white dark:text-gray-900 text-sm">
            <span>Выбрано: <b x-text="selected.length"></b></span>
            <button type="button" class="px-3 py-1 rounded-lg" style="background:rgba(127,127,127,.25)" @click="openMenuAt($event, null)">Перевести в…</button>
            <button type="button" class="opacity-70 hover:opacity-100" @click="selected = []">Снять</button>
        </div>
    </div>

    {{-- Меню «Перевести в…» --}}
    <div class="ws-menu" wire:ignore x-show="menu.open" x-cloak x-transition.opacity :style="`left:${menu.x}px; top:${menu.y}px`">
        <p class="px-2.5 pt-1 pb-2 text-xs text-gray-500 dark:text-gray-400" x-text="menuTitle()"></p>
        <template x-for="s in schedules" :key="s.id">
            <button type="button" @click="moveTo(s.id)" :disabled="menuIds().every(id => teacher(id)?.schedule_id === s.id)">
                <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="`background:${s.color}`"></span>
                <span class="flex-1 truncate" x-text="s.name"></span>
                <span class="text-xs opacity-60" x-text="s.count"></span>
            </button>
        </template>
        <button type="button" @click="moveTo(0)" :disabled="menuIds().every(id => teacher(id)?.schedule_id === 0)">
            <span class="w-2.5 h-2.5 rounded-full shrink-0 bg-gray-400"></span><span class="flex-1">Без ограничений</span>
        </button>
        <template x-if="menu.teacherId">
            <a :href="`{{ url('/teachers') }}/${menu.teacherId}`" class="block mt-1 pt-2 px-2.5 pb-1 text-xs text-indigo-500 hover:underline border-t border-gray-200 dark:border-gray-700">Открыть карточку преподавателя →</a>
        </template>
    </div>

    {{-- Редактор сетки --}}
    <template x-teleport="body" wire:ignore>
        <div class="ws ws-modal-bg" x-show="editor.open" x-cloak x-transition.opacity @mousedown.self="editor.open = false">
            <div class="ws-modal" :style="`max-width:640px; --c:${editor.color}`">
                <div class="p-5 pb-3 flex items-start gap-3">
                    <div class="flex-1">
                        <h2 class="text-lg font-semibold" x-text="editor.id ? 'Сетка графика' : 'Новый график'"></h2>
                        <p class="text-sm" style="color:var(--ws-muted)">Нажмите или протяните по ячейкам. Клик по дню или номеру пары — весь столбец или строка.</p>
                    </div>
                    <span class="ws-icon" @click="editor.open = false">✕</span>
                </div>
                <div class="px-5 overflow-auto">
                    <label class="block text-xs font-medium mb-1" style="color:var(--ws-muted)">Название</label>
                    <input x-model="editor.name" class="ws-input" :placeholder="describe(editor.pattern) || 'По сетке'">

                    <div class="flex flex-wrap gap-1.5 mt-4">
                        <span class="text-xs self-center mr-1" style="color:var(--ws-muted)">Шаблоны:</span>
                        <button type="button" class="ws-btn sm" @click="preset('s1')">1 смена · Пн–Пт 1–5</button>
                        <button type="button" class="ws-btn sm" @click="preset('s2')">2 смена · Вт–Пт 3–7, Сб 1–5</button>
                        <button type="button" class="ws-btn sm" @click="preset('both')">Обе смены · Пн–Пт</button>
                        <button type="button" class="ws-btn sm" @click="preset('week')">Вся неделя</button>
                        <button type="button" class="ws-btn sm" @click="preset('clear')">Очистить</button>
                    </div>

                    <div class="overflow-x-auto mt-3">
                        <table class="ws-grid mx-auto">
                            <thead>
                                <tr>
                                    <th style="cursor:default"></th>
                                    <template x-for="(label, d) in days" :key="d">
                                        <th @click="toggleDay(+d)" x-text="label" title="Весь день"></th>
                                    </template>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="p in pairList()" :key="p">
                                    <tr>
                                        <th @click="togglePair(p)" title="Эта пара во все дни" x-text="`${p} пара`" style="white-space:nowrap; text-align:right"></th>
                                        <template x-for="(label, d) in days" :key="d">
                                            <td :class="{ on: isOn(+d, p) }" @mousedown.prevent="startPaint(+d, p)" @mouseenter="paint(+d, p)" x-text="isOn(+d, p) ? p : ''"></td>
                                        </template>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-sm mt-3 text-center font-medium" x-text="describe(editor.pattern) || 'Ничего не выбрано'"></p>
                </div>
                <div class="p-5 pt-4 flex items-center gap-3">
                    <p class="flex-1 text-xs" style="color:var(--ws-muted)" x-text="editorHint()"></p>
                    <button type="button" class="ws-btn" @click="editor.open = false">Отмена</button>
                    <button type="button" class="ws-btn primary" :disabled="!hasCells()" @click="saveEditor()" x-text="editor.id ? 'Сохранить' : 'Создать'"></button>
                </div>
            </div>
        </div>
    </template>

    {{-- Добавить / распределить преподавателей --}}
    <template x-teleport="body" wire:ignore>
        <div class="ws ws-modal-bg" x-show="add.open" x-cloak x-transition.opacity @mousedown.self="add.open = false">
            <div class="ws-modal" style="max-width:720px; height:min(720px, calc(100vh - 32px))">
                <div class="p-5 pb-3 flex items-start gap-3">
                    <div class="flex-1">
                        <h2 class="text-lg font-semibold">Перевести преподавателей</h2>
                        <p class="text-sm" style="color:var(--ws-muted)">Отметьте преподавателей и выберите график, куда их перевести.</p>
                    </div>
                    <span class="ws-icon" @click="add.open = false">✕</span>
                </div>
                <div class="px-5 ws-filters">
                    <input type="search" x-model="add.q" x-ref="addSearch" placeholder="Поиск по фамилии…" class="ws-input" style="flex:1 1 220px; width:auto">
                    <select x-model="add.dept" class="ws-input" style="flex:0 1 200px; width:auto">
                        <option value="">Все кафедры</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}">{{ $department->short_name ?: $department->name }}</option>
                        @endforeach
                    </select>
                    <select x-model="add.from" class="ws-input" style="flex:0 1 200px; width:auto">
                        <option value="">Из любого графика</option>
                        <template x-for="s in schedules" :key="s.id"><option :value="s.id" x-text="s.name"></option></template>
                        <option value="0">Без ограничений</option>
                    </select>
                </div>
                <div class="px-5 pt-2 flex items-center gap-3 text-xs" style="color:var(--ws-muted)">
                    <span x-text="`Показано: ${addList().length}`"></span>
                    <button type="button" class="text-indigo-500 hover:underline" @click="addList().forEach(t => add.ids.includes(t.id) || add.ids.push(t.id))">Отметить всех показанных</button>
                    <button type="button" class="hover:underline" x-show="add.ids.length" @click="add.ids = []">Снять отметки</button>
                </div>
                <div class="px-3 py-2 overflow-auto flex-1 min-h-0">
                    <template x-for="t in addList()" :key="t.id">
                        <label class="ws-row">
                            <input type="checkbox" :value="t.id" :checked="add.ids.includes(t.id)" @change="toggleAdd(t.id)" class="rounded border-gray-300 dark:border-gray-600">
                            <span class="flex-1 min-w-0 truncate" x-text="t.name"></span>
                            <span class="text-xs shrink-0" style="color:var(--ws-muted)" x-text="t.dept"></span>
                            <span class="ws-tag shrink-0" style="width:190px; justify-content:flex-end"><span class="dot" :style="`background:${t.color}`"></span><span class="truncate" x-text="t.schedule"></span></span>
                        </label>
                    </template>
                    <p x-show="!addList().length" class="text-center text-sm py-10" style="color:var(--ws-muted)">Никого не найдено</p>
                </div>
                <div class="p-5 pt-3 ws-filters" style="align-items:center; border-top:1px solid var(--ws-border)">
                    <div class="flex items-center gap-2" style="flex:1 1 260px; min-width:0">
                        <span class="text-sm shrink-0">В график:</span>
                        <select x-model.number="add.target" class="ws-input">
                            <template x-for="s in schedules" :key="s.id"><option :value="s.id" x-text="s.name" :selected="s.id === add.target"></option></template>
                            <option value="0" :selected="add.target === 0">Без ограничений</option>
                        </select>
                    </div>
                    <button type="button" class="ws-btn primary justify-center" :disabled="!add.ids.length" @click="submitAdd()"
                        x-text="add.ids.length ? `Перевести (${add.ids.length})` : 'Перевести'"></button>
                </div>
            </div>
        </div>
    </template>

    {{-- Удаление графика --}}
    <template x-teleport="body" wire:ignore>
        <div class="ws ws-modal-bg" x-show="del.open" x-cloak x-transition.opacity @mousedown.self="del.open = false">
            <div class="ws-modal p-5" style="max-width:460px">
                <h2 class="text-lg font-semibold">Удалить график «<span x-text="schedule(del.id)?.name"></span>»?</h2>
                <template x-if="schedule(del.id)?.count">
                    <div class="mt-3">
                        <p class="text-sm" style="color:var(--ws-muted)">В графике преподавателей: <b x-text="schedule(del.id)?.count"></b>. Куда их перевести?</p>
                        <select x-model.number="del.moveTo" class="ws-input mt-2">
                            <template x-for="s in schedules.filter(s => s.id !== del.id)" :key="s.id"><option :value="s.id" x-text="s.name"></option></template>
                            <option value="0">Без ограничений</option>
                        </select>
                    </div>
                </template>
                <div class="flex justify-end gap-2 mt-5">
                    <button type="button" class="ws-btn" @click="del.open = false">Отмена</button>
                    <button type="button" class="ws-btn primary" style="background:#dc2626; border-color:#dc2626" @click="$wire.deleteSchedule(del.id, del.moveTo || 0); del.open = false">Удалить</button>
                </div>
            </div>
        </div>
    </template>
</div>

@script
<script>
    Alpine.data('workSchedules', (cfg) => ({
        q: '',
        selected: [],
        dragIds: [],
        dropId: null,
        hl: null,
        painting: false,
        paintValue: true,
        menu: { open: false, x: 0, y: 0, teacherId: null },
        editor: { open: false, id: null, name: '', pattern: {}, color: '#6366f1', count: 0 },
        add: { open: false, q: '', dept: '', from: '', ids: [], target: 0 },
        del: { open: false, id: null, moveTo: 0 },
        days: cfg.days,
        rev: 0,
        openIds: (() => { try { return JSON.parse(localStorage.getItem('ws.open') || '[]'); } catch (e) { return []; } })(),
        _raw: null,
        _data: { teachers: [], schedules: [] },
        get data() {
            this.rev;
            const raw = this.$refs.data?.textContent ?? '';
            if (raw !== this._raw) { this._raw = raw; try { this._data = JSON.parse(raw); } catch (e) {} }
            return this._data;
        },
        get teachersList() { return this.data.teachers; },
        get schedules() { return this.data.schedules; },

        init() {
            this.$wire.$watch('highlightId', v => this.scrollTo(v));
            // После перерисовки сервером — перечитать данные (они в <script type=application/json>).
            this._unhook = Livewire.hook('morphed', ({ component }) => { if (component.id === this.$wire.id) this.rev++; });
            this.$nextTick(() => this.scrollTo(this.$wire.highlightId));
        },

        // ---- аккордеоны (открытые запоминаются в браузере)
        isOpen(id) { return this.openIds.includes(id) || this.hasMatch(id); },
        setOpen(id, on) {
            this.openIds = on ? [...new Set([...this.openIds, id])] : this.openIds.filter(x => x !== id);
            try { localStorage.setItem('ws.open', JSON.stringify(this.openIds)); } catch (e) {}
        },
        toggle(id) { this.setOpen(id, !this.openIds.includes(id)); },

        // ---- поиск
        norm(s) { return (s || '').toLowerCase().replace(/ё/g, 'е').trim(); },
        isMatch(search) { const q = this.norm(this.q); return q !== '' && this.norm(search).includes(q); },
        matches() { return this.q.trim() ? this.teachersList.filter(t => this.isMatch(t.search)) : []; },
        hasMatch(id) { return this.q.trim() !== '' && this.teachersList.some(t => t.schedule_id === id && this.isMatch(t.search)); },
        teacher(id) { return this.teachersList.find(t => t.id === id); },
        schedule(id) { return this.schedules.find(s => s.id === id); },
        scrollTo(id) {
            if (id === null || id === undefined) return;
            this.hl = id;
            this.setOpen(id, true);
            this.$nextTick(() => document.getElementById('ws-' + id)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }));
            setTimeout(() => { if (this.hl === id) this.hl = null; }, 2500);
        },

        // ---- выбор и перетаскивание
        chipClick(e, id) {
            if (e.ctrlKey || e.metaKey || e.shiftKey) {
                this.selected = this.selected.includes(id) ? this.selected.filter(x => x !== id) : [...this.selected, id];
                return;
            }
            this.openMenuAt(e, id);
        },
        dragStart(e, id) {
            this.dragIds = this.selected.includes(id) ? [...this.selected] : [id];
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', this.dragIds.join(','));
            this.menu.open = false;
        },
        dragEnd() { this.dragIds = []; this.dropId = null; },
        drop(scheduleId) {
            const ids = this.dragIds.filter(id => this.teacher(id)?.schedule_id !== scheduleId);
            this.dropId = null;
            this.dragIds = [];
            if (!ids.length) return;
            this.selected = [];
            this.setOpen(scheduleId, true);
            this.$wire.moveTeachers(ids, scheduleId);
        },

        // ---- меню «Перевести в…»
        openMenuAt(e, teacherId) {
            const r = e.currentTarget.getBoundingClientRect();
            const w = 260, h = Math.min(340, 60 + (this.schedules.length + 1) * 34);
            this.menu = {
                open: true,
                teacherId,
                x: Math.max(8, Math.min(r.left, window.innerWidth - w - 8)),
                y: r.bottom + h + 8 > window.innerHeight ? Math.max(8, r.top - h - 6) : r.bottom + 6,
            };
        },
        menuIds() { return this.menu.teacherId && !this.selected.includes(this.menu.teacherId) ? [this.menu.teacherId] : this.selected; },
        menuTitle() {
            const ids = this.menuIds();
            return ids.length === 1 ? `Перевести ${this.teacher(ids[0])?.name ?? ''} в…` : `Перевести выбранных (${ids.length}) в…`;
        },
        moveTo(scheduleId) {
            const ids = this.menuIds().filter(id => this.teacher(id)?.schedule_id !== scheduleId);
            this.menu.open = false;
            if (!ids.length) return;
            this.selected = [];
            this.setOpen(scheduleId, true);
            this.$wire.moveTeachers(ids, scheduleId);
        },

        // ---- редактор сетки
        openEditor(id) {
            const s = id ? this.schedules.find(x => x.id === id) : null;
            this.editor = {
                open: true,
                id,
                name: s ? s.name : '',
                pattern: s ? JSON.parse(JSON.stringify(s.pattern || {})) : {},
                color: s ? s.color : '#6366f1',
                count: s ? s.count : 0,
                autoName: s ? !!s.auto_name : true,
            };
            this.menu.open = false;
        },
        pairList() { return Array.from({ length: cfg.maxPair }, (_, i) => i + 1); },
        isOn(d, p) { return (this.editor.pattern[d] || []).includes(p); },
        set(d, p, on) {
            const cur = new Set(this.editor.pattern[d] || []);
            on ? cur.add(p) : cur.delete(p);
            const next = { ...this.editor.pattern };
            if (cur.size) next[d] = [...cur].sort((a, b) => a - b); else delete next[d];
            this.editor.pattern = next;
        },
        startPaint(d, p) { this.painting = true; this.paintValue = !this.isOn(d, p); this.set(d, p, this.paintValue); },
        paint(d, p) { if (this.painting) this.set(d, p, this.paintValue); },
        toggleDay(d) { const on = !this.pairList().every(p => this.isOn(d, p)); this.pairList().forEach(p => this.set(d, p, on)); },
        togglePair(p) { const ds = Object.keys(this.days).map(Number); const on = !ds.every(d => this.isOn(d, p)); ds.forEach(d => this.set(d, p, on)); },
        preset(kind) {
            const range = (a, b) => Array.from({ length: b - a + 1 }, (_, i) => a + i);
            const max = cfg.maxPair;
            const map = {
                s1: { 1: range(1, 5), 2: range(1, 5), 3: range(1, 5), 4: range(1, 5), 5: range(1, 5) },
                s2: { 2: range(3, Math.min(7, max)), 3: range(3, Math.min(7, max)), 4: range(3, Math.min(7, max)), 5: range(3, Math.min(7, max)), 6: range(1, 5) },
                both: { 1: range(1, max), 2: range(1, max), 3: range(1, max), 4: range(1, max), 5: range(1, max) },
                week: { 1: range(1, max), 2: range(1, max), 3: range(1, max), 4: range(1, max), 5: range(1, max), 6: range(1, max) },
                clear: {},
            };
            this.editor.pattern = map[kind];
        },
        hasCells() { return Object.values(this.editor.pattern).some(a => a.length); },
        editorHint() {
            if (!this.editor.id) return 'После создания добавьте преподавателей или перетащите их на карточку.';
            return this.editor.count ? `Изменится у всех преподавателей графика: ${this.editor.count}` : 'В графике пока нет преподавателей';
        },
        saveEditor() {
            const name = (this.editor.name || '').trim();
            const autoNameUnchanged = this.editor.id && this.editor.autoName && name === (this.schedule(this.editor.id)?.name ?? '');
            if (this.editor.id) {
                this.$wire.savePattern(this.editor.id, this.editor.pattern, autoNameUnchanged ? null : name);
            } else {
                this.$wire.createSchedule(this.editor.pattern, name);
            }
            this.editor.open = false;
        },

        // ---- «1, 2, 3, 5» → «1–3, 5»; одинаковые дни вместе — как название на сервере
        ranges(values, label) {
            values = [...new Set(values)].sort((a, b) => a - b);
            const out = [];
            let start = null, prev = null;
            for (const v of [...values, Infinity]) {
                if (start === null) { start = prev = v; continue; }
                if (v === prev + 1) { prev = v; continue; }
                out.push(start === prev ? label(start) : (prev === start + 1 ? `${label(start)}, ${label(prev)}` : `${label(start)}–${label(prev)}`));
                start = prev = v;
            }
            return out.join(', ');
        },
        describe(pattern) {
            const groups = {};
            Object.keys(pattern).map(Number).sort((a, b) => a - b).forEach(d => {
                if (!pattern[d]?.length) return;
                const k = pattern[d].join(',');
                (groups[k] ||= []).push(d);
            });
            const parts = Object.entries(groups)
                .map(([k, ds]) => [ds[0], this.ranges(ds, d => this.days[d]), this.ranges(k.split(',').map(Number), p => String(p))])
                .sort((a, b) => a[0] - b[0]);
            if (!parts.length) return '';
            if (parts.length === 1) return `${parts[0][1]} · ${parts[0][2]}`;
            return parts.map(p => `${p[1]} ${p[2]}`).join(', ');
        },

        // ---- окно «Перевести преподавателей»
        openAdd(target) {
            this.add = { open: true, q: '', dept: '', from: '', ids: [...this.selected], target: target ?? (this.schedules[0]?.id ?? 0) };
            this.$nextTick(() => this.$refs.addSearch?.focus());
        },
        addList() {
            const q = this.norm(this.add.q);
            return this.teachersList.filter(t =>
                (!q || this.norm(t.search).includes(q)) &&
                (this.add.dept === '' || String(t.dept_id) === String(this.add.dept)) &&
                (this.add.from === '' || String(t.schedule_id) === String(this.add.from)));
        },
        toggleAdd(id) { this.add.ids = this.add.ids.includes(id) ? this.add.ids.filter(x => x !== id) : [...this.add.ids, id]; },
        submitAdd() {
            const target = Number(this.add.target);
            const ids = this.add.ids.filter(id => this.teacher(id)?.schedule_id !== target);
            this.add.open = false;
            this.selected = [];
            if (ids.length) { this.setOpen(target, true); this.$wire.moveTeachers(ids, target); }
        },

        // ---- удаление
        openDelete(id) {
            const others = this.schedules.filter(s => s.id !== id);
            this.del = { open: true, id, moveTo: others[0]?.id ?? 0 };
        },

        destroy() { this._unhook?.(); },

        closeAll() { this.menu.open = false; this.editor.open = false; this.add.open = false; this.del.open = false; },
    }));
</script>
@endscript
