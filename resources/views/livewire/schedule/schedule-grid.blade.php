<style>
    :root.light .schedule-grid .bg-zinc-950,
    :root.light .schedule-grid .bg-zinc-900 { background-color: rgb(var(--c-surface)) !important; }
    :root.light .schedule-grid .bg-zinc-800 { background-color: rgb(var(--c-elevated)) !important; }
    :root.light .schedule-grid .border-zinc-800,
    :root.light .schedule-grid .border-zinc-700,
    :root.light .schedule-grid .border-zinc-600 { border-color: rgb(var(--c-slate-200)) !important; }
    :root.light .schedule-grid .text-zinc-100,
    :root.light .schedule-grid .text-zinc-200,
    :root.light .schedule-grid .text-zinc-300 { color: rgb(var(--c-ink)) !important; }
    :root.light .schedule-grid .text-zinc-400 { color: rgb(var(--c-slate-600)) !important; }
    :root.light .schedule-grid .text-zinc-500,
    :root.light .schedule-grid .text-zinc-600,
    :root.light .schedule-grid .text-zinc-700 { color: rgb(var(--c-slate-500)) !important; }
</style>
<div class="schedule-grid space-y-5" x-data="{
    // ── Подсветка мест для пары (перетаскивание или выбор кликом) — MovePlanner ──
    drag: null,          // { id, group } — пара, которую тащат
    sel: null,           // { id, group, key } — пара, выбранная кликом
    heat: {},            // 'group|date|slot' => { status, action, title, messages }
    hover: null,         // ключ ячейки под курсором
    tipX: 0, tipY: 0,
    loadingHeat: false,
    pending: null,       // ход с предупреждениями, ждёт подтверждения
    notice: null,        // { status, title, messages }
    // ── «Показать проблемы» ──
    problems: false,
    prob: { cells: {}, counts: { bad: 0, warn: 0 }, list: [] },
    showList: true,
    flashKey: null,
    onlyErrors: false,
    problemFilter: 'all',
    probIdx: -1,
    probOrder: [],       // ключи проблемных ячеек по порядку (считаются один раз)
    probItems: [],       // строки списка проблем (считаются один раз)
    probCurrent: null,   // ячейка, к которой перешли стрелками / «Перейти»
    cal: null,           // окно «Подробнее»: недельный календарь группы / преподавателя
    calLoading: false,
    _raf: null, _ev: null,
    loadingProb: false,
    get active() { return this.drag || this.sel; },
    async loadHeat(id) {
        this.heat = {};
        this.loadingHeat = true;
        try { this.heat = await $wire.$island('smart').moveHeatmap(id); } finally { this.loadingHeat = false; }
    },
    async dragStart(e, id, group) {
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', String(id));
        this.sel = null;
        this.drag = { id, group };
        await this.loadHeat(id);
    },
    dragEnd() { setTimeout(() => { if (!this.pending && this.drag) { this.drag = null; this.heat = {}; this.hover = null; } }, 50); },
    async select(id, group, key) {
        if (this.sel && this.sel.id === id) return;
        this.sel = { id, group, key };
        await this.loadHeat(id);
    },
    clearSel() { this.sel = null; this.heat = {}; this.hover = null; },
    cellClick(e, key) {
        if (!this.sel || key === this.sel.key) return;
        e.stopPropagation(); e.preventDefault();
        this.place(key, this.sel.id);
    },
    // Движение мыши — не чаще раза за кадр; стиль ячеек от мыши не зависит (иначе пересчитываются тысячи ячеек).
    over(e, key) {
        this._ev = { x: e.clientX, y: e.clientY, key };
        if (this._raf) return;
        this._raf = requestAnimationFrame(() => {
            this._raf = null;
            const ev = this._ev;
            if (this.hover !== ev.key) this.hover = ev.key;
            if (this.tip()) { this.tipX = ev.x; this.tipY = ev.y; }
        });
    },
    // Раскраска всех ячеек одним проходом (а не отдельной реактивной привязкой у каждой из
    // тысяч ячеек). Вызывается из x-effect при смене подсветки и после ответа Livewire.
    paint() {
        // Реактивные зависимости x-effect: что меняет раскраску.
        this.drag; this.sel; this.heat; this.loadingHeat; this.problems; this.prob; this.onlyErrors; this.probCurrent; this.flashKey;
        // Ячейка-превью выбранного варианта (раньше рисовалась сервером — теперь панель
        // обновляется отдельно от сетки, и превью ставится здесь).
        const pk = this.$wire.smartPreviewKey, pmode = this.$wire.smartMode;
        const pStyle = 'background-color: rgba(56,189,248,.12); box-shadow: inset 0 0 0 2px rgba(56,189,248,.9);';
        document.querySelectorAll('td[data-cell]').forEach(el => {
            const isPreview = pk && el.dataset.cell === pk;
            const css = this.cellStyle(el.dataset.cell);
            const next = css || (isPreview ? pStyle : '');
            if (el.getAttribute('style') !== next) el.setAttribute('style', next);
            const label = el.querySelector(':scope > .js-preview-label');
            if (isPreview && !label) {
                const d = document.createElement('div');
                d.className = 'js-preview-label mb-1 px-2 py-1 rounded border border-dashed border-sky-400 text-[10px] text-sky-300 text-center';
                d.setAttribute('wire:ignore', '');
                d.textContent = pmode === 'add' ? 'сюда добавится пара' : 'сюда переедет пара';
                el.prepend(d);
            } else if (!isPreview && label) {
                label.remove();
            }
        });
    },
    // Цвет ячейки — инлайн-стилем (не зависит от сборки CSS).
    cellStyle(key) {
        if (this.active) {
            const c = this.heat[key];
            if (!c) return this.loadingHeat ? 'opacity:.6' : '';
            if (c.action === 'same') return 'box-shadow: inset 0 0 0 2px rgba(56,189,248,.9);';
            const col = { ok: '16,185,129', warn: '245,158,11', bad: '239,68,68' }[c.status];
            return `background-color: rgba(${col},${c.status === 'bad' ? .10 : .18}); box-shadow: inset 0 0 0 1px rgba(${col},.9);` + (this.sel ? 'cursor:pointer;' : '');
        }
        const flash = this.flashKey === key ? 'outline: 3px solid #38bdf8; outline-offset: -3px; animation: pulse 1s ease-in-out 2;' : '';
        const p = this.probCell(key);
        if (!p) return flash;
        const col = p.status === 'bad' ? '239,68,68' : '245,158,11';
        const width = this.probCurrent === key ? 4 : 2;
        return `background-color: rgba(${col},.12); box-shadow: inset ${width}px 0 0 0 rgba(${col},.95), inset 0 0 0 1px rgba(${col},.5);` + flash;
    },
    tip() {
        if (!this.hover) return null;
        if (this.active) return this.heat[this.hover] ? { ...this.heat[this.hover], kind: 'move' } : null;
        const p = this.probCell(this.hover);
        return p ? { ...p, kind: 'problem', title: p.status === 'bad' ? 'Ошибка' : 'Предупреждение' } : null;
    },
    async drop(key) { await this.place(key, this.drag?.id); },
    async place(key, id) {
        const c = this.heat[key];
        const [group, date, slot] = key.split('|');
        if (!id || !c || c.action === 'same') { this.reset(); return; }
        if (c.status === 'bad' || c.status === 'warn') {
            this.pending = { id, date, slot: +slot, cell: c, severity: c.status };
            return;
        }
        await this.commit(id, date, +slot, false);
    },
    async commit(id, date, slot, confirmed) {
        const r = await $wire.applyPlannedMove(id, date, slot, confirmed);
        if (!r.ok) this.notice = r;
        this.pending = null;
        this.reset();
    },
    reset() { this.drag = null; this.sel = null; this.heat = {}; this.hover = null; },
    // ── Проблемы ──
    probCell(key) {
        if (!this.problems) return null;
        const p = this.prob.cells[key];
        if (!p) return null;
        if (this.problemFilter === 'bad' && p.status !== 'bad') return null;
        if (this.problemFilter === 'warn' && p.status !== 'warn') return null;
        if (this.problemFilter !== 'all' && this.problemFilter !== 'bad' && this.problemFilter !== 'warn') return p;
        if (this.onlyErrors && p.status !== 'bad') return null;
        if (!this.onlyErrors) return p;
        return { ...p, messages: p.messages.filter(m => m.level === 'bad') };
    },
    problemMatches(item) {
        if (this.problemFilter === 'all') return true;
        if (this.problemFilter === 'bad') return item.level === 'bad';
        if (this.problemFilter === 'warn') return item.level === 'warn';
        if (this.problemFilter === 'fixable') return item.entity || ['gw','tw','t0','t1','ta','tb','tB','gB','gb','gm','gx','tm','tP','dr'].includes(String(item.issue || '').split('|')[0]);
        return item.entity?.type === this.problemFilter;
    },
    setProblemFilter(filter) {
        this.problemFilter = filter;
        this.onlyErrors = filter === 'bad';
        this.rebuildProblems();
    },
    probKeys() { return this.probOrder; },
    probList() { return this.probItems; },
    // Пересчёт порядка и списка — только при загрузке и смене фильтра.
    rebuildProblems() {
        const onPage = new Set([...document.querySelectorAll('[data-cell]')].map(el => el.dataset.cell));
        const ord = k => { const [g, d, s] = k.split('|'); return d + String(s).padStart(2, '0') + String(g).padStart(6, '0'); };
        this.probItems = (this.prob.list || []).filter(i => onPage.has(i.key) && this.problemMatches(i));
        const visibleListKeys = new Set(this.probItems.map(item => item.key));
        this.probOrder = Object.keys(this.prob.cells)
            .filter(k => onPage.has(k) && (this.problemFilter === 'all' || this.problemFilter === 'bad' || this.problemFilter === 'warn' || visibleListKeys.has(k)) && (!this.onlyErrors || this.prob.cells[k].status === 'bad'))
            .sort((a, b) => ord(a).localeCompare(ord(b)));
        this.probIdx = -1;
        this.probCurrent = null;
    },
    async loadProblems() {
        this.loadingProb = true;
        try { this.prob = await $wire.$island('smart').problemMap(); } finally { this.loadingProb = false; }
        this.$nextTick(() => this.rebuildProblems());
    },
    async toggleProblems() {
        this.problems = !this.problems;
        if (this.problems) await this.loadProblems();
    },
    jump(step) {
        const keys = this.probKeys();
        if (!keys.length) return;
        this.probIdx = (this.probIdx + step + keys.length) % keys.length;
        this.probCurrent = keys[this.probIdx];
        this.goTo(keys[this.probIdx]);
    },
    // Прокрутить к ячейке и мигнуть рамкой.
    goTo(key) {
        const el = document.querySelector(`[data-cell='${key}']`);
        if (!el) return;
        el.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
        this.flashKey = key;
        setTimeout(() => { if (this.flashKey === key) this.flashKey = null; }, 2200);
    },
    // «Подробнее»: календарь на неделю того, к кому относится проблема.
    async openCal(entity) {
        if (!entity) return;
        this.cal = { title: 'Загрузка…', days: [], slots: [], cells: {}, issues: [] };
        this.calLoading = true;
        try { this.cal = await $wire.$island('smart').problemCalendar(entity.type, entity.id); } finally { this.calLoading = false; }
    },
    calCell(day, n) { return (this.cal && this.cal.cells && this.cal.cells[day.date + '|' + n]) || {}; },
    calCellStyle(c) {
        if (c.status === 'bad') return 'background:rgba(239,68,68,.12);box-shadow:inset 0 0 0 1px rgba(239,68,68,.7)';
        if (c.status === 'warn') return 'background:rgba(245,158,11,.10);box-shadow:inset 0 0 0 1px rgba(245,158,11,.6)';
        if (c.gap) return 'background:repeating-linear-gradient(135deg,rgba(245,158,11,.10) 0 6px,transparent 6px 12px);box-shadow:inset 0 0 0 1px rgba(245,158,11,.5)';
        return '';
    },
    calUrl() {
        if (!this.cal || !this.cal.type) return '#';
        const mode = { group: 'group', teacher: 'teacher', room: 'room' }[this.cal.type];
        return location.pathname + '?viewMode=' + mode + '&viewId=' + this.cal.id + '&weekStart=' + this.cal.weekStart;
    },
    msgStyle(level) { return 'color:' + ({ bad: '#f87171', warn: '#fcd34d', good: '#6ee7b7' }[level] || '#d4d4d8'); },
    scrollToHl() {
        setTimeout(() => {
            const el = document.querySelector('[data-hl=true]');
            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                el.classList.add('ring-2', 'ring-red-500');
                setTimeout(() => el.classList.remove('ring-2', 'ring-red-500'), 2000);
            }
        }, 100);
    }
}" x-effect="paint()" x-init="$wire.on('scroll-to-highlight', () => scrollToHl());
    Livewire.hook('commit', ({ succeed }) => succeed(() => requestAnimationFrame(() => { paint(); if (problems) rebuildProblems(); })));
    $wire.on('smart-closed', () => { if (sel) clearSel(); });
    $wire.on('schedule-changed', () => { reset(); if (problems) loadProblems(); });"
   @keydown.escape.window="if (sel) { clearSel(); $wire.$island('smart').closeSmart(); }">

    @php
        // Bell schedule times (fallback when DB is empty)
        $bellTimes = [
            1 => '08:15 – 09:45',
            2 => '09:55 – 11:25',
            3 => '11:35 – 13:05',
            4 => '13:15 – 14:45',
            5 => '14:55 – 16:25',
            6 => '16:35 – 18:05',
            7 => '18:15 – 19:45',
        ];
        $bellSchedules = \App\Models\BellSchedule::where('is_active', true)->orderBy('lesson_number')->get()->keyBy('lesson_number');
        if ($bellSchedules->isNotEmpty()) {
            foreach ($bellSchedules as $num => $bs) {
                $bellTimes[$num] = $bs->time_start?->format('H:i') . ' – ' . $bs->time_end?->format('H:i');
            }
        }
        $dayFullNames = ['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота'];
        $dayOffsets   = [0, 1, 2, 3, 4, 5];
        $lessonNumbers = range(1, 7);
        $gk = $viewMode === 'group' || $viewMode === 'department' ? 'group_id' : ($viewMode === 'teacher' ? 'teacher_id' : 'room_id');
        $grouped = collect($scheduleData)->groupBy($gk);

        $practiceLabels = [
            'гп' => 'Подготовка к ГИА', 'дп' => 'Сдача ГИА',
            'у'  => 'Учебная практика',  'пд' => 'Преддипломная практика',
            'п'  => 'Производственная практика', 'пп' => 'Производственная практика',
            'э'  => 'Экзаменационная сессия',
        ];
        $practiceColors = [
            'Подготовка к ГИА' => 'bg-red-500/15 text-red-400 border-red-500/30',
            'Сдача ГИА'        => 'bg-red-500/15 text-red-400 border-red-500/30',
            'Учебная практика' => 'bg-indigo-500/15 text-indigo-400 border-indigo-500/30',
            'Производственная практика' => 'bg-pink-500/15 text-pink-400 border-pink-500/30',
            'Преддипломная практика'    => 'bg-amber-500/15 text-amber-400 border-amber-500/30',
            'Экзаменационная сессия'    => 'bg-purple-500/15 text-purple-400 border-purple-500/30',
        ];
    @endphp

    @if (session('message'))
        <div class="px-4 py-2.5 bg-emerald-900/20 border border-emerald-700/40 rounded-lg text-sm text-emerald-400">{{ session('message') }}</div>
    @endif
    @if (session('error'))
        <div class="px-4 py-2.5 bg-red-900/20 border border-red-700/40 rounded-lg text-sm text-red-400">{{ session('error') }}</div>
    @endif

    {{-- ===== CONTROLS ===== --}}
    <div class="flex flex-wrap items-end justify-between gap-6">
        {{-- View mode buttons --}}
        <div>
            <p class="text-[10px] font-bold text-zinc-500 uppercase tracking-widest mb-2">Режим отображения сетки</p>
            <div class="flex items-center gap-1 bg-zinc-900 border border-zinc-800 p-1 rounded-lg">
                <button wire:click="$set('viewMode', 'group')"
                    class="flex items-center gap-1.5 px-4 py-2 rounded-md text-sm font-medium transition-all
                    {{ $viewMode === 'group' ? 'bg-zinc-700 text-white shadow-sm' : 'text-zinc-400 hover:text-zinc-200' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    По группам
                </button>
                <button wire:click="$set('viewMode', 'teacher')"
                    class="flex items-center gap-1.5 px-4 py-2 rounded-md text-sm font-medium transition-all
                    {{ $viewMode === 'teacher' ? 'bg-zinc-700 text-white shadow-sm' : 'text-zinc-400 hover:text-zinc-200' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                    По преподавателям
                </button>
                <button wire:click="$set('viewMode', 'room')"
                    class="flex items-center gap-1.5 px-4 py-2 rounded-md text-sm font-medium transition-all
                    {{ $viewMode === 'room' ? 'bg-zinc-700 text-white shadow-sm' : 'text-zinc-400 hover:text-zinc-200' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                    По аудиториям
                </button>
            </div>
        </div>

        {{-- Entity selector --}}
        <div class="flex-1 min-w-[240px] max-w-sm">
            @if ($viewMode === 'group')
                <p class="text-[10px] font-bold text-zinc-500 uppercase tracking-widest mb-2">Выберите студенческую группу</p>
                <select wire:model.live="viewId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
                    <option value="0">Все группы</option>
                    @foreach ($this->groups as $group)
                        <option value="{{ $group->id }}">{{ $group->name }} ({{ $group->students_count }} студентов)</option>
                    @endforeach
                </select>
            @elseif ($viewMode === 'teacher')
                <p class="text-[10px] font-bold text-zinc-500 uppercase tracking-widest mb-2">Выберите преподавателя</p>
                @php
                    $teacherOptions = $this->teachers->map(fn ($t) => [
                        'id' => (string) $t->id,
                        'label' => "{$t->last_name} {$t->first_name}",
                    ])->toArray();
                @endphp
                <x-searchable-select
                    model="viewId"
                    :options="$teacherOptions"
                    :dark="true"
                    none-label="Все преподаватели"
                    none-value="0"
                    placeholder="Поиск преподавателя..."
                />
            @elseif ($viewMode === 'room')
                <p class="text-[10px] font-bold text-zinc-500 uppercase tracking-widest mb-2">Выберите аудиторию</p>
                <select wire:model.live="viewId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
                    <option value="0">Все аудитории</option>
                    @foreach ($this->rooms as $room)
                        <option value="{{ $room->id }}">{{ $room->number ?? $room->name }}{{ $room->building ? ' — '.($room->building->short_name ?? $room->building->name) : '' }}</option>
                    @endforeach
                </select>
            @elseif ($viewMode === 'department')
                <p class="text-[10px] font-bold text-zinc-500 uppercase tracking-widest mb-2">Выберите кафедру</p>
                <select wire:model.live="viewId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
                    <option value="0">Все кафедры</option>
                    @foreach ($this->departments as $dept)
                        <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        {{-- Action buttons --}}
        <div class="flex items-center gap-2 shrink-0">
            @if ($versionId)
                @php $v = \App\Models\ScheduleVersion::find($versionId); @endphp
                @if ($v && $v->status === 'published')
                    <button wire:click="revertToDraft({{ $versionId }})" wire:confirm="Перевести расписание в черновик?"
                        class="px-4 py-2.5 bg-amber-600 hover:bg-amber-500 text-white rounded-lg text-sm font-medium transition">В черновик</button>
                @elseif ($v && in_array($v->status, ['draft', 'generating']))
                    <button wire:click="publish({{ $versionId }})"
                        class="px-4 py-2.5 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg text-sm font-medium transition">Опубликовать</button>
                @endif
            @endif
            <button wire:click="checkConflictsForWeek"
                class="px-4 py-2.5 bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-zinc-300 hover:text-white rounded-lg text-sm font-medium transition">
                Конфликты
            </button>
            <button wire:click="openExportModal"
                class="px-4 py-2.5 bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-zinc-300 hover:text-white rounded-lg text-sm font-medium transition">
                Экспорт расписания
            </button>
            <button wire:click="openShareModal"
                class="px-4 py-2.5 bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-zinc-300 hover:text-white rounded-lg text-sm font-medium transition">
                Ссылка
            </button>
            @if($versionId)
                <a href="{{ route('schedule.all-groups', $versionId) }}?week={{ $weekStart }}" target="_blank" title="Все группы недели на одном полотне — с перетаскиванием, вариантами и проблемами"
                    class="px-4 py-2.5 bg-indigo-600 hover:bg-indigo-500 text-white rounded-lg text-sm font-medium transition inline-flex items-center gap-1.5">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                    Смотреть полностью
                </a>
            @endif
        </div>
    </div>

    {{-- ===== WEEK NAVIGATION ===== --}}
    <div class="flex items-center justify-between gap-4">
        <button wire:click="previousWeek"
            class="flex items-center gap-1.5 px-4 py-2 bg-zinc-900 hover:bg-zinc-800 border border-zinc-800 text-zinc-400 hover:text-white rounded-lg text-sm transition">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            Пред. неделя
        </button>
        <span class="text-sm font-semibold text-zinc-200">
            {{ \Carbon\Carbon::parse($weekStart)->translatedFormat('d F Y') }}
            — {{ \Carbon\Carbon::parse($weekStart)->endOfWeek(\Carbon\Carbon::SUNDAY)->translatedFormat('d F Y') }}
        </span>
        <button wire:click="nextWeek"
            class="flex items-center gap-1.5 px-4 py-2 bg-zinc-900 hover:bg-zinc-800 border border-zinc-800 text-zinc-400 hover:text-white rounded-lg text-sm transition">
            След. неделя
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </button>
    </div>

    {{-- ===== Подсветка: «Показать проблемы» и выбор пары ===== --}}
    @if ($viewMode === 'group' || $viewMode === 'department')
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <button type="button" @click="toggleProblems()"
            class="px-4 py-2 rounded-lg border font-medium transition"
            :style="problems ? 'background:#7f1d1d;border-color:#ef4444;color:#fff' : ''"
            :class="problems ? '' : 'bg-zinc-800 hover:bg-zinc-700 border-zinc-700 text-zinc-300'">
            <span x-text="problems ? 'Скрыть проблемы' : 'Показать проблемы'">Показать проблемы</span>
        </button>
        <template x-if="problems">
            <div class="flex flex-wrap items-center gap-2">
                <span class="px-2.5 py-1 rounded-md" style="background:rgba(239,68,68,.15);color:#fca5a5">Ошибок: <b x-text="prob.counts.bad"></b></span>
                <span x-show="!onlyErrors" class="px-2.5 py-1 rounded-md" style="background:rgba(245,158,11,.15);color:#fcd34d">Предупреждений: <b x-text="prob.counts.warn"></b></span>
                <div class="flex flex-wrap items-center gap-1 rounded-md border border-zinc-700 bg-zinc-900/70 p-1">
                    <template x-for="filter in [['all', 'Все'], ['bad', 'Ошибки'], ['warn', 'Предупреждения'], ['fixable', 'Можно исправить'], ['group', 'Группы'], ['teacher', 'Преподаватели'], ['room', 'Кабинеты']]" :key="filter[0]">
                        <button type="button" @click="setProblemFilter(filter[0])"
                            class="rounded px-2 py-1 text-[11px] transition"
                            :class="problemFilter === filter[0] ? 'bg-red-700 text-white' : 'text-zinc-400 hover:bg-zinc-800 hover:text-zinc-100'"
                            x-text="filter[1]"></button>
                    </template>
                </div>
                <button type="button" @click="loadProblems()" class="px-2.5 py-1 rounded-md bg-zinc-800 hover:bg-zinc-700 text-zinc-200" title="Пересчитать проблемы">↻ Обновить</button>
                <button type="button" @click="jump(-1)" class="px-2.5 py-1 rounded-md bg-zinc-800 hover:bg-zinc-700 text-zinc-200" title="Предыдущая проблема">‹</button>
                <button type="button" @click="jump(1)" class="px-2.5 py-1 rounded-md bg-zinc-800 hover:bg-zinc-700 text-zinc-200" title="Следующая проблема">›</button>
                <span x-show="!prob.counts.bad && !prob.counts.warn" style="color:#6ee7b7">Проблем нет</span>
                <button type="button" x-show="probList().length" @click="showList = !showList" class="px-2.5 py-1 rounded-md bg-zinc-800 hover:bg-zinc-700 text-zinc-300"
                    x-text="showList ? 'Скрыть список' : 'Список (' + probList().length + ')'"></button>
            </div>
        </template>
        <div x-show="sel" x-cloak class="ml-auto flex items-center gap-2 px-3 py-1.5 rounded-lg" style="background:rgba(56,189,248,.12);color:#bae6fd">
            <span>Пара выбрана: нажмите на зелёную или жёлтую ячейку, чтобы перенести</span>
            <button type="button" @click="clearSel(); $wire.$island('smart').closeSmart()" class="underline">отмена (Esc)</button>
        </div>
    </div>
    <div x-show="problems && showList && probList().length" x-cloak
         class="max-h-64 overflow-y-auto rounded-lg border border-zinc-800 bg-zinc-900/60 divide-y divide-zinc-800 text-sm">
        <template x-for="(item, i) in probList()" :key="i + item.key + item.text">
            <div class="flex items-center gap-3 px-3 py-2">
                <span class="w-2 h-2 rounded-full shrink-0" :style="'background:' + (item.level === 'bad' ? '#ef4444' : '#f59e0b')"></span>
                <span class="flex-1" :style="msgStyle(item.level)" x-text="item.text"></span>
                <button type="button" x-show="item.entity" @click="openCal(item.entity)" class="px-2.5 py-1 rounded-md text-xs shrink-0 font-medium" style="background:rgba(56,189,248,.15);color:#7dd3fc">Подробнее</button>
                <button type="button" @click="probCurrent = item.key; goTo(item.key)" class="px-2.5 py-1 rounded-md bg-zinc-800 hover:bg-zinc-700 text-zinc-200 text-xs shrink-0">Перейти</button>
            </div>
        </template>
    </div>

    {{-- «Подробнее»: календарь недели группы / преподавателя, к которому относится проблема --}}
    <template x-teleport="body">
        <div x-show="cal" x-cloak @keydown.escape.window="cal = null" style="position:fixed;inset:0;z-index:60">
        <div @click.self="cal = null" style="position:absolute;inset:0;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;padding:24px">
            <div style="width:min(1200px,100%);max-height:calc(100vh - 48px);overflow:auto;background:#18181b;border:1px solid #3f3f46;border-radius:14px;box-shadow:0 20px 60px rgba(0,0,0,.5)" class="text-zinc-200">
                <div class="flex items-start justify-between gap-3 px-5 py-4" style="border-bottom:1px solid #27272a;position:sticky;top:0;background:#18181b;z-index:2">
                    <div>
                        <div class="text-lg font-semibold" x-text="cal?.title"></div>
                        <div class="text-xs text-zinc-400" x-text="calLoading ? 'Загружаю календарь…' : cal?.subtitle"></div>
                    </div>
                    <div class="flex items-center gap-2">
                        <a :href="calUrl()" x-show="cal?.type" class="px-3 py-1.5 rounded-md text-xs bg-zinc-800 hover:bg-zinc-700 text-zinc-200">Открыть в сетке</a>
                        <button type="button" @click="cal = null" class="px-2 py-1 text-zinc-400 hover:text-zinc-100 text-lg leading-none">✕</button>
                    </div>
                </div>
                <div class="px-5 py-3 space-y-1 text-sm" x-show="cal?.issues?.length">
                    <template x-for="(it, i) in (cal?.issues || [])" :key="i">
                        <div class="flex items-center gap-2"><span class="w-2 h-2 rounded-full shrink-0" :style="'background:' + (it.level === 'bad' ? '#ef4444' : '#f59e0b')"></span><span :style="msgStyle(it.level)" x-text="it.text"></span></div>
                    </template>
                </div>
                <div class="px-5 pb-5 overflow-x-auto">
                    <style>
                        .cal-grid { width: 100%; min-width: 860px; table-layout: fixed; border-collapse: collapse; border: 1px solid #3f3f46; }
                        .cal-grid th, .cal-grid td { border: 1px solid #3f3f46; }
                        .cal-grid thead th { background: #232327; position: sticky; top: 0; z-index: 1; padding: 8px 10px; text-align: left; vertical-align: bottom; }
                        .cal-grid td.cal-num { background: #232327; text-align: center; vertical-align: middle; color: #a1a1aa; font-weight: 600; font-size: 13px; }
                        .cal-grid td.cal-cell { vertical-align: top; padding: 8px 10px; height: 76px; }
                        .cal-grid tbody tr:hover td.cal-cell { background-color: rgba(255,255,255,.025); }
                        .cal-grid .cal-item + .cal-item { margin-top: 6px; padding-top: 6px; border-top: 1px dashed #3f3f46; }
                    </style>
                    <table class="cal-grid text-xs">
                        <thead>
                            <tr>
                                <th class="text-zinc-500 font-medium" style="text-align:center;width:52px">Пара</th>
                                <template x-for="day in (cal?.days || [])" :key="day.date">
                                    <th class="font-semibold">
                                        <span x-text="day.label"></span>
                                        <span class="block font-normal" :style="day.pairs === 0 && day.workday ? 'color:#f87171' : 'color:#71717a'" x-text="day.pairs === 0 ? (cal?.type === 'group' && !day.workday ? 'выходной' : 'нет пар') : (day.pairs + ' пар.')"></span>
                                    </th>
                                </template>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="n in (cal?.slots || [])" :key="n">
                                <tr>
                                    <td class="cal-num" x-text="n"></td>
                                    <template x-for="day in (cal?.days || [])" :key="day.date + n">
                                        <td class="cal-cell" :style="calCellStyle(calCell(day, n))">
                                            <template x-for="(it, k) in (calCell(day, n).items || [])" :key="k">
                                                <div class="cal-item">
                                                    <div class="font-semibold text-zinc-100 leading-snug" x-text="it.discipline"></div>
                                                    <div class="text-zinc-400" x-text="it.who"></div>
                                                    <div :style="it.distance ? 'color:#a78bfa' : 'color:#71717a'" x-text="it.room"></div>
                                                </div>
                                            </template>
                                            <div x-show="calCell(day, n).gap" class="text-center font-medium pt-3" style="color:#fbbf24">окно</div>
                                        </td>
                                    </template>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        </div>
    </template>
    @endif

    @if ($shareLink)
        <div class="flex items-center gap-2 p-3 bg-zinc-900 border border-zinc-800 rounded-lg">
            <input type="text" value="{{ $shareLink }}" readonly
                class="flex-1 bg-transparent border-none text-sm text-zinc-300 outline-none" onclick="this.select()">
            <button onclick="navigator.clipboard.writeText('{{ $shareLink }}')"
                class="px-3 py-1.5 bg-zinc-800 hover:bg-zinc-700 text-xs text-zinc-300 rounded-md transition">Копировать</button>
            <button wire:click="$set('shareLink', null)" class="text-zinc-500 hover:text-zinc-300 transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
    @endif

    {{-- ===== SCHEDULE TABLES ===== --}}
    @php
        if ($viewMode === 'group' && $viewId === 0) {
            $entityIds = $grouped->keys();
        } else {
            $entityIds = $grouped->keys()->take(50);
        }
    @endphp

    @forelse ($entityIds as $entityId)
        @php
            $lessons = $grouped->get($entityId, collect());
            $entity = null;
            if ($viewMode === 'group' || $viewMode === 'department') {
                $entity = $this->groups->firstWhere('id', $entityId);
            } elseif ($viewMode === 'teacher') {
                $entity = $this->teachers->firstWhere('id', $entityId);
            } else {
                $entity = $this->rooms->firstWhere('id', $entityId);
            }
        @endphp

        <div class="rounded-xl overflow-hidden border border-zinc-800 bg-zinc-950 shadow-lg">
            {{-- Entity header --}}
            <div class="px-5 py-3 bg-zinc-900/60 border-b border-zinc-800 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    @if ($viewMode === 'group' || $viewMode === 'department')
                        @php
                            $targetHours = $entity instanceof \App\Models\Group ? $entity->getWeeklyHours() : 0;
                            // Пара — это слот группы: параллельные подгруппы (ин. язык) и деление на подгруппы не удваивают часы.
                            $actualHours = collect($lessons)->reject(fn ($l) => ! empty($l['is_parallel_secondary']))
                                ->unique(fn ($l) => ($l['date'] ?? '').'-'.($l['lesson_number'] ?? ''))
                                ->count() * 2;
                        @endphp
                        <span class="font-bold text-white text-sm">{{ $entity?->name ?? 'Группа #' . $entityId }}</span>
                        @if ($targetHours > 0)
                            <span class="text-xs font-medium px-2 py-0.5 rounded bg-zinc-800 border border-zinc-700">
                                Нагрузка:
                                <span class="{{ $actualHours === $targetHours ? 'text-emerald-400' : ($actualHours > $targetHours ? 'text-amber-400' : 'text-red-400') }} font-bold">
                                    {{ $actualHours }}
                                </span>
                                <span class="text-zinc-500">/ {{ $targetHours }} ч.</span>
                            </span>
                        @endif
                    @elseif ($viewMode === 'teacher')
                        <span class="font-bold text-white text-sm">{{ $entity?->last_name }} {{ $entity?->first_name }}</span>
                    @else
                        <span class="font-bold text-white text-sm">{{ $entity ? (($entity->number ?? $entity->name).($entity->building ? ' — '.($entity->building->short_name ?? $entity->building->name) : '')) : 'Аудитория #' . $entityId }}</span>
                    @endif
                </div>
                @if (!empty($highlightedLessonIds))
                    <button wire:click="clearHighlights" class="text-xs text-zinc-500 hover:text-zinc-300 transition">Снять подсветку</button>
                @endif
            </div>

            {{-- Grid --}}
            <div class="overflow-x-auto">
                <table class="w-full text-sm border-collapse">
                    <thead>
                        <tr class="border-b border-zinc-800">
                            <th class="px-4 py-3 text-left w-[120px] shrink-0">
                                <span class="text-[10px] font-bold text-zinc-500 uppercase tracking-widest">Время / День</span>
                            </th>
                            @foreach ($dayFullNames as $i => $dayName)
                                @php $dayDate = \Carbon\Carbon::parse($weekStart)->addDays($i); @endphp
                                <th class="px-4 py-3 text-left border-l border-zinc-800 min-w-[180px]">
                                    <div class="font-semibold text-zinc-200 text-sm">{{ $dayName }}</div>
                                    <div class="text-[10px] font-bold text-zinc-600 uppercase tracking-widest mt-0.5">
                                        {{ $dayDate->format('d.m') }} · Занятия
                                    </div>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lessonNumbers as $lessonNum)
                            <tr class="border-b border-zinc-800/60 hover:bg-zinc-900/20 transition-colors">
                                {{-- Time column --}}
                                <td class="px-4 py-3 align-top shrink-0 border-r border-zinc-800/60">
                                    <div class="text-emerald-400 font-semibold text-sm">{{ $lessonNum }}-я пара</div>
                                    @if(isset($bellTimes[$lessonNum]))
                                        <div class="text-[11px] text-zinc-500 mt-0.5">{{ $bellTimes[$lessonNum] }}</div>
                                    @endif
                                </td>

                                @foreach ($dayOffsets as $dayOffset)
                                    @php
                                        $date = \Carbon\Carbon::parse($weekStart)->addDays($dayOffset)->format('Y-m-d');
                                        $allCellLessons = array_filter($lessons->toArray(), fn($l) =>
                                            $l['date'] === $date && $l['lesson_number'] === $lessonNum
                                        );

                                        // Каникулы — информационная пометка из таблицы. Они НЕ отменяют учёбу:
                                        // если группе выданы пары или стоит практика, группа учится и пометка уступает.
                                        $vacationInfo = $vacationData[$date] ?? null;

                                        $practiceInfo = null;
                                        if (($viewMode === 'group' || $viewMode === 'department') && isset($practiceData[$entityId])) {
                                            $practiceInfo = collect($practiceData[$entityId])->first(fn($p) => $p['date'] === $date);
                                        }

                                        $dayHasLessons = collect($lessons->toArray())->contains(fn($l) => $l['date'] === $date);
                                        // Показываем «каникулы» только когда группа в этот день реально не занята.
                                        $showVacation = $vacationInfo && !$practiceInfo && !$dayHasLessons;

                                        // Автоматически сгенерированные пары практики тоже должны быть видны.
                                        $cellLessons = $allCellLessons;
                                        // Ин. язык в двух подгруппах — одна карточка «преподаватель / преподаватель».
                                        if ($viewMode === 'group' || $viewMode === 'department') {
                                            $cellLessons = \App\Services\Schedule\ParallelLessonMerger::merge($cellLessons);
                                        }

                                        $pSym = $practiceInfo ? mb_strtolower(trim($practiceInfo['symbol'])) : '';
                                        $pLabel = $practiceLabels[$pSym] ?? ($practiceInfo ? 'Практика (' . mb_strtoupper($pSym) . ')' : null);
                                        $pColorClass = $practiceInfo ? ($practiceColors[$pLabel] ?? 'bg-zinc-800/60 text-zinc-400 border-zinc-700/50') : '';
                                        $practicePairs = 0;
                                        $practiceStartSlot = $entity instanceof \App\Models\Group && $entity->shift === 2 ? 3 : 1;
                                        if ($practiceInfo && $entity instanceof \App\Models\Group) {
                                            $practicePairs = app(\App\Services\Schedule\PracticeDayPlanner::class)
                                                ->pairsForDay($entity->current_course, $practiceInfo['type'], \Carbon\Carbon::parse($date));
                                        }
                                        $practiceSlot = $practiceInfo && $lessonNum >= $practiceStartSlot
                                            && $lessonNum < $practiceStartSlot + $practicePairs;
                                    @endphp

                                    @php $cellKey = $entityId.'|'.$date.'|'.$lessonNum; @endphp
                                    <td class="px-3 py-2 border-l border-zinc-800/60 align-top min-w-[180px] relative transition-colors"
                                        @if($viewMode === 'group' || $viewMode === 'department')
                                            data-cell="{{ $cellKey }}"
                                            x-on:click.capture="cellClick($event, '{{ $cellKey }}')"
                                            x-on:mousemove="over($event, '{{ $cellKey }}')"
                                            x-on:mouseleave="if (hover === '{{ $cellKey }}') hover = null"
                                            x-on:dragover.prevent="over($event, '{{ $cellKey }}')"
                                            x-on:dragleave="if (hover === '{{ $cellKey }}') hover = null"
                                            x-on:drop.prevent="drop('{{ $cellKey }}')"
                                        @endif>

                                        {{-- Vacation / holiday overlay (only on lesson 1, when group is not studying) --}}
                                        @if($showVacation && $lessonNum === 1)
                                            <div class="absolute inset-x-0 -top-px z-10">
                                                <div class="mx-1 px-2 py-0.5 rounded-b text-[9px] font-bold uppercase tracking-wider text-center border {{ $vacationInfo['type'] === 'holiday' ? 'bg-rose-500/15 text-rose-400 border-rose-500/30' : 'bg-sky-500/15 text-sky-400 border-sky-500/30' }}">
                                                    {{ $vacationInfo['label'] }}
                                                </div>
                                            </div>
                                        @endif

                                        {{-- Practice day overlay (only on lesson 1) --}}
                                        @if($practiceInfo && $lessonNum === 1)
                                            <div class="absolute inset-x-0 -top-px z-10">
                                                <div class="mx-1 px-2 py-0.5 rounded-b text-[9px] font-bold uppercase tracking-wider text-center border {{ $pColorClass }}">
                                                    {{ $pLabel }}
                                                </div>
                                            </div>
                                        @endif

                                        {{-- Lessons (manual on practice days, all on normal days) --}}
                                        @foreach ($cellLessons as $lesson)
                                            @php
                                                $isHl = in_array($lesson['id'], $highlightedLessonIds);
                                                $conflictType = $lessonConflictMap[$lesson['id']] ?? null;
                                                $discCode = trim($lesson['discipline']['code'] ?? '');
                                                $discName = trim($lesson['discipline']['name'] ?? '—');
                                                $ltCode   = $lesson['lesson_type']['code'] ?? '';
                                                $ltShort  = $lesson['lesson_type']['short_name'] ?? '';
                                                $ltColor  = $lesson['lesson_type']['color'] ?? '#6b7280';
                                                $isMdk    = (bool) preg_match('/^МДК/ui', $discCode);
                                                $isPractice = $ltCode === 'edu_practice' || $ltCode === 'prod_practice' || (bool) preg_match('/^(УП|ПП|ПДП|ГИА|ГП|ДП)/ui', $discCode);
                                                $isExam   = !$isPractice && ($ltCode === 'exam' || $ltCode === 'test' || $ltCode === 'diff_test');

                                                $tLn = $lesson['teacher']['last_name'] ?? '';
                                                $tFn = $lesson['teacher']['first_name'] ?? '';
                                                $tMn = $lesson['teacher']['middle_name'] ?? '';
                                                $tFi = $tFn ? mb_substr($tFn, 0, 1) . '.' : '';
                                                $tMi = $tMn ? mb_substr($tMn, 0, 1) . '.' : '';
                                                $tName = trim("$tLn $tFi$tMi");

                                                $roomNum  = $lesson['room']['number'] ?? ($lesson['room']['name'] ?? '');
                                                $buildShort = $lesson['room']['building']['short_name'] ?? ($lesson['room']['building']['name'] ?? '');

                                                if (!empty($lesson['is_distance'])) {
                                                    $roomNum = 'д/о';
                                                    $buildShort = '';
                                                }
                                                if (!empty($lesson['merged'])) {
                                                    $tName = implode(' / ', $lesson['merged']['teachers']);
                                                    $roomNum = implode(' / ', $lesson['merged']['rooms']);
                                                    $buildShort = implode(' / ', $lesson['merged']['buildings']);
                                                }
                                                $roomLabel = $roomNum === 'д/о' ? 'д/о (дистанционно)' : 'Ауд. ' . $roomNum . ($buildShort ? ' (' . $buildShort . ')' : '');

                                                $conflictBorder = match($conflictType) {
                                                    'error'   => 'border-red-600/60',
                                                    'warning' => 'border-amber-500/60',
                                                    default   => 'border-zinc-700/60',
                                                };
                                            @endphp
                                            <div class="group relative mb-1.5 p-2.5 rounded-lg border bg-zinc-900 transition-all cursor-pointer
                                                {{ $conflictBorder }}
                                                {{ $isHl ? 'border-red-500! ring-1 ring-red-500/40' : 'hover:border-zinc-600' }}"
                                                wire:click="openSmart({{ $lesson['id'] }})" wire:island="smart"
                                                @if($viewMode === 'group' || $viewMode === 'department')
                                                    x-on:click="select({{ $lesson['id'] }}, {{ $entityId }}, '{{ $cellKey }}')"
                                                @endif
                                                @if(($viewMode === 'group' || $viewMode === 'department') && ($lesson['discipline']['category'] ?? '') !== 'pe' && !empty($lesson['teacher_id']))
                                                    draggable="true"
                                                    x-on:dragstart="dragStart($event, {{ $lesson['id'] }}, {{ $entityId }})"
                                                    x-on:dragend="dragEnd()"
                                                    title="Перетащите пару, чтобы перенести; нажмите — варианты замены"
                                                @endif
                                                @if($isHl) data-hl="true" @endif>

                                                {{-- Lesson type badge + title --}}
                                                <div class="flex items-start gap-2 mb-1.5">
                                                    @if($ltShort)
                                                        <span class="shrink-0 px-1.5 py-0.5 rounded text-[9px] font-bold uppercase"
                                                            style="background-color: {{ $ltColor }}22; color: {{ $ltColor }}; border: 1px solid {{ $ltColor }}44;">
                                                            {{ $ltShort }}
                                                        </span>
                                                    @endif
                                                    <span class="font-semibold text-zinc-100 text-xs leading-snug flex-1"
                                                        title="{{ $discCode ? $discCode . ' – ' . $discName : $discName }}">
                                                        @if($isMdk)
                                                            {{ $discCode }}
                                                        @elseif($isPractice)
                                                            {{ $discCode ?: $discName }}
                                                        @else
                                                            {{ $discName }}
                                                        @endif
                                                    </span>
                                                </div>

                                                {{-- Teacher --}}
                                                @if($tName)
                                                    <div class="flex items-center gap-1.5 text-[11px] text-zinc-400">
                                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 shrink-0"></span>
                                                        @if ($viewMode === 'teacher')
                                                            {{ $lesson['group']['name'] ?? '' }}
                                                        @else
                                                            {{ $tName }}
                                                        @endif
                                                    </div>
                                                @endif

                                                {{-- Room --}}
                                                @if($roomNum && $viewMode !== 'room')
                                                    <div class="flex items-center gap-1 text-[11px] text-zinc-500 mt-0.5">
                                                        <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                                        <span>{{ $roomLabel }}</span>
                                                    </div>
                                                @endif

                                                {{-- Delete button --}}
                                                <button wire:click.stop="deleteLesson({{ $lesson['id'] }})"
                                                    wire:confirm="Удалить занятие?"
                                                    class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-red-600 text-white text-[9px] flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity z-20 shadow-md">
                                                    ✕
                                                </button>
                                            </div>
                                        @endforeach

                                        {{-- Empty cell: show add button or practice placeholder --}}
                                        @if(empty($cellLessons))
                                            @if($practiceInfo && $practiceSlot)
                                                <div class="py-2 px-2 rounded-md border {{ $pColorClass }} text-center">
                                                    <span class="text-[10px] font-semibold">{{ $pLabel }}</span>
                                                    <span class="block text-[9px] opacity-70">требуется уточнение</span>
                                                </div>
                                            @elseif($practiceInfo)
                                                <div class="py-2 text-center">
                                                    <span class="text-[10px] text-zinc-700">—</span>
                                                </div>
                                            @else
                                                @php
                                                    $cellDayOfWeek = (int) \Carbon\Carbon::parse($weekStart)->addDays($dayOffset)->format('N');
                                                    $cellCanAdd = true;
                                                    if ($entity && method_exists($entity, 'getWorkingDays')) {
                                                        $cellCanAdd = in_array($cellDayOfWeek, $entity->getWorkingDays());
                                                    }
                                                    if ($entity && method_exists($entity, 'getAllowedLessonNumbersForDay')) {
                                                        $allowed = $entity->getAllowedLessonNumbersForDay($cellDayOfWeek);
                                                        if (!empty($allowed)) {
                                                            $cellCanAdd = $cellCanAdd && in_array($lessonNum, $allowed);
                                                        }
                                                    }
                                                @endphp
                                                @if($cellCanAdd)
                                                    <button wire:click="{{ ($viewMode === 'group' || $viewMode === 'department') ? 'openAddSmart' : ($viewMode === 'teacher' ? 'openAddSmartForTeacher' : 'addLesson') }}('{{ $date }}', {{ $lessonNum }}, {{ $entityId }})" @if (in_array($viewMode, ['group', 'department', 'teacher'], true)) wire:island="smart" @endif
                                                        class="w-full py-2 rounded-lg border border-dashed border-zinc-800 text-zinc-700 hover:border-emerald-600/50 hover:text-emerald-500 hover:bg-emerald-950/20 text-xs font-medium transition-all group/add">
                                                        <span class="opacity-0 group-hover/add:opacity-100 transition-opacity">+ Добавить</span>
                                                        <span class="group-hover/add:hidden">—</span>
                                                    </button>
                                                @else
                                                    <div class="py-2 text-center text-zinc-800 text-xs">—</div>
                                                @endif
                                            @endif
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @empty
        <div class="rounded-xl border border-zinc-800 bg-zinc-950 p-16 text-center">
            <p class="text-zinc-500 text-sm">Нет занятий на эту неделю</p>
        </div>
    @endforelse

    {{-- ===== Перетаскивание: подсказка у курсора, подтверждение, сообщение ===== --}}
    <template x-teleport="body">
        <div>
            <div x-show="tip()" x-cloak
                 class="fixed z-[9999] pointer-events-none max-w-xs rounded-lg border shadow-xl p-2.5 text-xs bg-zinc-900 text-zinc-100"
                 :style="`left: ${Math.min(tipX + 16, window.innerWidth - 330)}px; top: ${tipY + 16}px; border-color: ${ { ok: '#10b981', warn: '#f59e0b', bad: '#ef4444' }[tip()?.status] || '#52525b' }`">
                <div class="font-semibold mb-1" x-text="tip()?.title"></div>
                <template x-for="m in (tip()?.messages || [])">
                    <div :style="msgStyle(m.level)" x-text="'• ' + m.text"></div>
                </template>
                <div x-show="tip()?.kind === 'move' && tip()?.status === 'ok' && !(tip()?.messages || []).length" style="color:#6ee7b7">Можно ставить — нарушений нет</div>
                <div x-show="sel && tip()?.kind === 'move' && tip()?.action !== 'same'" class="mt-1" style="color:#a1a1aa">Нажмите, чтобы перенести сюда</div>
            </div>

            <div x-show="(active && loadingHeat) || loadingProb" x-cloak class="fixed bottom-4 left-1/2 -translate-x-1/2 z-[9999] px-3 py-1.5 rounded-full bg-zinc-800 text-zinc-200 text-xs shadow">Проверяю варианты…</div>

            <div x-show="pending" x-cloak class="fixed bottom-4 right-4 z-[9999] w-[min(28rem,calc(100vw-2rem))] rounded-xl border border-red-500/70 bg-red-950/95 p-4 text-sm text-red-50 shadow-2xl">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="font-semibold text-red-100">Внимание диспетчеру</div>
                        <div class="mt-1 text-red-200" x-text="pending?.cell?.title"></div>
                    </div>
                    <button type="button" @click="pending = null; reset()" class="text-red-300 hover:text-white">✕</button>
                </div>
                    <div class="mt-3 text-red-200">Изменение нарушает ограничения. Уверены, что нужно применить его?</div>
                    <template x-for="m in (pending?.cell?.messages || [])">
                        <div class="mt-1" :style="msgStyle(m.level)" x-text="'• ' + m.text"></div>
                    </template>
                    <div class="mt-4 flex justify-end gap-2">
                        <button type="button" class="rounded-lg bg-zinc-800 px-3 py-1.5 text-zinc-200 hover:bg-zinc-700" @click="pending = null; reset()">Отмена</button>
                        <button type="button" class="rounded-lg bg-red-600 px-3 py-1.5 font-semibold text-white hover:bg-red-500" @click="commit(pending.id, pending.date, pending.slot, true)">Подтвердить и применить</button>
                    </div>
            </div>

            <div x-show="notice" x-cloak class="fixed bottom-4 right-4 z-[9999] max-w-sm rounded-xl bg-zinc-900 border border-red-500/60 p-4 text-sm text-zinc-100 shadow-xl">
                <div class="flex justify-between gap-3">
                    <div class="font-semibold text-red-300">Так поставить нельзя: <span class="text-zinc-100" x-text="notice?.title"></span></div>
                    <button type="button" @click="notice = null" class="text-zinc-400">✕</button>
                </div>
                <template x-for="m in (notice?.messages || [])">
                    <div class="mt-1" :style="msgStyle(m.level)" x-text="'• ' + m.text"></div>
                </template>
            </div>
        </div>
    </template>

    {{-- ===== Умная замена: варианты по клику на пару =====
         Остров: открытие панели, вкладки и выбор варианта перерисовывают только панель, а не всю
         сетку (в «Все группы» это мегабайты HTML). Применение — без wire:island, полная перерисовка. --}}
    @island(name: 'smart', always: true)
    @if (($smartLessonId && $smartLesson) || ($smartMode === 'add' && $smartAdd))
    @php $isPick = $smartMode === 'add' || $smartTab === 'replace'; /* список дисциплин: «Рекомендовано» + «Все дисциплины группы» */ @endphp
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4 space-y-3">
        <div class="flex items-start justify-between gap-2">
            <div>
                @if ($smartMode === 'add')
                    <h3 class="font-semibold">Добавить пару</h3>
                    <p class="text-xs text-zinc-400">{{ $smartAdd['group'] }} · {{ $smartAdd['title'] }} — что можно поставить</p>
                @else
                    <h3 class="font-semibold">{{ $smartLesson['discipline'] }}</h3>
                    <p class="text-xs text-zinc-400">{{ $smartLesson['group'] }} · {{ $smartLesson['when'] }} · {{ $smartLesson['teacher'] }} · {{ $smartLesson['room'] }}</p>
                @endif
            </div>
            <button wire:click="closeSmart" wire:island="smart" class="drawer__close">✕</button>
        </div>

        @if ($smartMode !== 'add')
        <div class="flex gap-1 p-1 rounded-lg bg-zinc-800/60 text-xs">
            @foreach (['time' => 'Время', 'teacher' => 'Преподаватель', 'room' => 'Кабинет', 'replace' => 'Замена', 'why' => 'Почему?'] as $tab => $tabLabel)
                <button wire:click="setSmartTab('{{ $tab }}')" wire:island="smart" class="flex-1 px-2 py-1.5 rounded-md {{ $smartTab === $tab ? 'bg-zinc-700 text-white' : 'text-zinc-400 hover:text-zinc-200' }}">{{ $tabLabel }}</button>
            @endforeach
        </div>
        @endif

        <div wire:loading wire:target="setSmartTab,openSmart" class="text-xs text-zinc-400">Проверяю варианты…</div>

        <style>
            .smart-opt { cursor: pointer; user-select: none; transition: border-color .15s, background-color .15s, box-shadow .15s, transform .15s; }
            .smart-opt[data-status="bad"] { cursor: not-allowed; }
            .smart-opt:not(.is-selected):hover { border-color: rgba(56,189,248,.75) !important; background-color: rgba(56,189,248,.08) !important; box-shadow: 0 0 0 1px rgba(56,189,248,.35), 0 4px 14px rgba(0,0,0,.25); transform: translateY(-1px); }
            .smart-opt[data-status="bad"]:not(.is-selected):hover { border-color: rgba(239,68,68,.6) !important; background-color: rgba(239,68,68,.06) !important; box-shadow: none; transform: none; }
            .smart-opt:focus-visible { outline: 2px solid rgb(56,189,248); outline-offset: 1px; }
            .smart-opt.is-selected { box-shadow: 0 0 0 1px rgba(56,189,248,.5); }
        </style>
        @if ($smartMode !== 'add' && $smartTab === 'why')
        <div class="space-y-3 max-h-[55vh] overflow-y-auto pr-1 text-xs" wire:loading.remove wire:target="setSmartTab,openSmart">
            @foreach ($smartWhy as $section)
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-zinc-400 mb-1">{{ $section['title'] }}</div>
                    @foreach ($section['items'] as $item)
                        <div class="pl-1" style="display:flex; gap:6px; color: {{ ['bad' => '#f87171', 'warn' => '#fcd34d', 'good' => '#6ee7b7'][$item['level']] ?? '#d4d4d8' }}">
                            <span>{{ ['bad' => '✕', 'warn' => '!', 'good' => '✓'][$item['level']] ?? '•' }}</span><span>{{ $item['text'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
        @else
        <div class="space-y-1.5 max-h-[55vh] overflow-y-auto pr-1" wire:loading.remove wire:target="setSmartTab,openSmart">
            @forelse ($smartOptions as $i => $option)
                @php
                    $dot = ['ok' => '#10b981', 'warn' => '#f59e0b', 'bad' => '#ef4444'][$option['status']] ?? '#71717a';
                    $label = $option['label'] ?? $option['title'];
                    $isRec = $isPick && ! empty($option['recommended']);
                    $prevRec = $i > 0 && ! empty($smartOptions[$i - 1]['recommended']);
                @endphp
                @if ($isPick && $i === 0 && $isRec)
                    <div class="pt-1 text-[11px] font-semibold uppercase tracking-wide" style="color:#6ee7b7">Рекомендовано</div>
                @endif
                @if ($isPick && ! $isRec && ($i === 0 || $prevRec))
                    <div class="pt-3 text-[11px] font-semibold uppercase tracking-wide text-zinc-400">{{ $smartMode === 'add' && empty($smartAdd['group_id']) ? 'Все группы и дисциплины преподавателя' : 'Все дисциплины группы' }}</div>
                @endif
                <div role="button" tabindex="0" wire:click="selectSmartOption({{ $i }})" wire:island="smart" x-on:dblclick="$wire.applySmartOption({{ $i }})" wire:key="smart-{{ $smartTab }}-{{ $i }}"
                    data-status="{{ $option['status'] }}"
                    class="smart-opt {{ $smartSelected === $i ? 'is-selected' : '' }} w-full text-left p-2.5 rounded-lg border text-xs transition {{ $smartSelected === $i ? 'border-sky-400 bg-sky-500/10' : 'border-zinc-700/60 hover:border-zinc-500' }}"
                    @if ($isRec && $smartSelected !== $i) style="border-color: rgba(16,185,129,.6); background: rgba(16,185,129,.07);" @endif>
                    @if ($isRec)
                        <div class="mb-1"><span class="px-1.5 py-0.5 rounded text-[10px] font-semibold" style="background: rgba(16,185,129,.2); color: #6ee7b7">★ Наиболее подходящий · подобрано алгоритмом</span></div>
                    @endif
                    <div class="flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full shrink-0" style="background-color: {{ $dot }}"></span>
                        <span class="font-semibold text-zinc-100">{{ $label }}</span>
                        @if (($option['action'] ?? '') === 'swap') <span class="text-sky-300">обмен</span> @endif
                        @if (! empty($option['hint']) && ! $isPick) <span class="ml-auto text-zinc-500">{{ $option['hint'] }}</span> @endif
                    </div>
                    @if (! empty($option['hint']) && $isPick)
                        <div class="pl-4 text-zinc-500">{{ $option['hint'] }}</div>
                    @endif
                    @if ($isRec && ! empty($option['why']))
                        <div class="pl-4 mt-0.5" style="color:#6ee7b7">Почему: {{ implode('; ', $option['why']) }}</div>
                    @endif
                    @if ($smartSelected === $i || $option['status'] !== 'ok')
                        @foreach ($option['messages'] as $m)
                            <div class="mt-0.5 pl-4" style="color: {{ ['bad' => '#f87171', 'warn' => '#fcd34d', 'good' => '#6ee7b7'][$m['level']] ?? '#a1a1aa' }}">• {{ $m['text'] }}</div>
                        @endforeach
                    @endif
                    @if ($smartSelected === $i)
                        <button type="button" wire:click.stop="applySmart" wire:loading.attr="disabled"
                            class="mt-2 w-full px-3 py-1.5 rounded-md font-semibold text-xs text-white disabled:opacity-40"
                            style="background: {{ $option['status'] === 'warn' ? '#d97706' : ($option['status'] === 'bad' ? '#52525b' : '#059669') }}">
                            {{ in_array($option['status'], ['warn', 'bad'], true) ? 'Подтвердить и применить' : ($smartMode === 'add' ? 'Добавить' : ($smartTab === 'replace' ? 'Заменить' : 'Применить')) }}
                        </button>
                    @endif
                </div>
            @empty
                <p class="text-xs text-zinc-500 py-4 text-center">
                    {{ $smartMode === 'add' ? (empty($smartAdd['group_id']) ? 'У преподавателя нет дисциплин в этом семестре у групп, свободных в эту пару' : 'У группы нет дисциплин с назначенными преподавателями в этом семестре') : ['time' => 'Свободных мест для переноса на этой неделе нет', 'teacher' => 'Других преподавателей этой дисциплины нет', 'room' => 'Других свободных кабинетов в этом корпусе нет (или пара «д/о»/физкультура)', 'replace' => 'Заменить нечем: у группы нет других дисциплин с назначенными преподавателями (физкультура и пары по подгруппам не заменяются)'][$smartTab] }}
                </p>
            @endforelse
        </div>
        @endif

        <div class="flex justify-between text-xs pt-1">
            @if ($smartMode === 'add')
                <button wire:click="openManualAdd" class="text-zinc-400 hover:text-zinc-200 underline">Добавить вручную</button>
            @else
                <button wire:click="openManualEdit" class="text-zinc-400 hover:text-zinc-200 underline">Редактировать вручную</button>
                <button wire:click="deleteLesson({{ $smartLessonId }})" wire:confirm="Удалить занятие?" class="text-red-400 hover:text-red-300">Удалить</button>
            @endif
        </div>
        <p class="text-[11px] text-zinc-500">Нажмите на вариант, затем «{{ $smartMode === 'add' ? 'Добавить' : ($smartTab === 'replace' ? 'Заменить' : 'Применить') }}» в карточке (или двойной клик по варианту). Пару можно и перетащить мышкой — ячейки подсветятся.</p>
        @if($smartConfirmPending)
            <div class="rounded-lg border border-red-500/70 bg-red-950/60 p-3 text-xs text-red-100">
                <div class="font-semibold text-red-200">Внимание диспетчеру</div>
                <p class="mt-1">{{ $smartConfirmMessage ?: 'Действие нарушает одно или несколько правил.' }}</p>
                <p class="mt-1 text-red-300">Подтвердить и применить изменение сразу?</p>
                <div class="mt-3 flex justify-end gap-2">
                    <button type="button" wire:click="$set('smartConfirmPending', false)" class="rounded-md bg-zinc-800 px-3 py-1.5 text-zinc-200 hover:bg-zinc-700">Отмена</button>
                    <button type="button" wire:click="applySmart" class="rounded-md bg-red-600 px-3 py-1.5 font-semibold text-white hover:bg-red-500">Подтвердить</button>
                </div>
            </div>
        @endif
    </div>
    @endteleport
    @endif
    @endisland

    {{-- ===== MODALS (unchanged logic, restyled) ===== --}}

    {{-- Edit / Add lesson modal --}}
    @if ($editing)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold">{{ $editDisciplineId > 0 ? 'Редактирование занятия' : 'Добавление занятия' }} @if ($editIsPublished) <span class="ml-2 text-[10px] px-2 py-0.5 rounded bg-amber-900/40 text-amber-400 border border-amber-700/40">Замена</span> @endif</h3>
            <button wire:click="cancelEdit" class="drawer__close">✕</button>
        </div>
<div class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Дата</label>
                        <input type="date" wire:model="editDate"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                        @error('editDate') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Дисциплина</label>
                        <div x-data="{ open: false }" class="relative">
                            <div class="flex items-center gap-2">
                                <button type="button" @click="open = !open"
                                    class="flex-1 flex justify-between items-center rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-left text-sm text-zinc-100 hover:border-zinc-600 transition">
                                    <span class="truncate">{{ $disciplineSearch ?: 'Выберите дисциплину...' }}</span>
                                    <svg class="w-4 h-4 text-zinc-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                </button>
                                @if($editDisciplineId > 0)
                                    <button type="button" wire:click="selectDiscipline(0, '')" class="p-2 text-zinc-500 hover:text-red-400 transition">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                @endif
                            </div>
                            <div x-show="open" @click.outside="open = false"
                                class="absolute z-50 w-full mt-1 bg-zinc-900 border border-zinc-700 rounded-xl shadow-2xl max-h-60 overflow-y-auto">
                                <input type="text" wire:model.live.debounce.300ms="disciplineSearch" placeholder="Поиск..."
                                    class="w-full p-3 border-b border-zinc-800 bg-transparent outline-none text-sm text-zinc-100 placeholder-zinc-600">
                                @foreach ($this->filteredDisciplines as $disc)
                                    <button type="button" @click="open = false" wire:click="selectDiscipline({{ $disc->id }}, '{{ addslashes($disc->name) }}')"
                                        class="w-full text-left px-3 py-2.5 text-sm hover:bg-zinc-800 flex justify-between items-center gap-2 text-zinc-300 hover:text-white transition">
                                        <span class="truncate">
                                            @if($disc->code)
                                                <span class="font-mono text-[10px] text-zinc-500 mr-1">[{{ $disc->code }}]</span>
                                            @endif
                                            {{ $disc->display_name }}
                                        </span>
                                        <span class="shrink-0 text-[10px] px-1.5 py-0.5 rounded bg-zinc-800 text-zinc-500">
                                            {{ $disc->remaining_hours }}/{{ $disc->total_hours }} ч
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Номер пары</label>
                        <input type="number" wire:model="editLessonNumber" min="1" max="8"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                        @error('editLessonNumber') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Преподаватель</label>
                        <div x-data="{ open: false }" class="relative">
                            <div class="flex items-center gap-2">
                                <button type="button" @click="open = !open"
                                    class="flex-1 flex justify-between items-center rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-left text-sm text-zinc-100 hover:border-zinc-600 transition">
                                    <span class="truncate">{{ $teacherSearchInput ?: 'Выберите преподавателя...' }}</span>
                                    <svg class="w-4 h-4 text-zinc-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                </button>
                                @if($editTeacherId > 0)
                                    <button type="button" wire:click="selectTeacher(0, '')" class="p-2 text-zinc-500 hover:text-red-400 transition">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                @endif
                            </div>
                            <div x-show="open" @click.outside="open = false"
                                class="absolute z-50 w-full mt-1 bg-zinc-900 border border-zinc-700 rounded-xl shadow-2xl max-h-60 overflow-y-auto">
                                <input type="text" wire:model.live.debounce.300ms="teacherSearchInput" placeholder="Поиск..."
                                    class="w-full p-3 border-b border-zinc-800 bg-transparent outline-none text-sm text-zinc-100 placeholder-zinc-600">
                                @foreach ($this->filteredTeachers as $teacher)
                                    <button type="button" @click="open = false" wire:click="selectTeacher({{ $teacher->id }}, '{{ addslashes($teacher->full_name) }}')"
                                        class="w-full text-left px-3 py-2.5 text-sm hover:bg-zinc-800 text-zinc-300 hover:text-white transition">
                                        {{ $teacher->full_name }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Аудитория</label>
                        <div x-data="{ open: false }" class="relative">
                            <div class="flex items-center gap-2">
                                <button type="button" @click="open = !open"
                                    class="flex-1 flex justify-between items-center rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-left text-sm text-zinc-100 hover:border-zinc-600 transition">
                                    <span class="truncate">{{ $roomSearch ?: 'Выберите аудиторию...' }}</span>
                                    <svg class="w-4 h-4 text-zinc-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                </button>
                                @if($editRoomId > 0)
                                    <button type="button" wire:click="selectRoom(0, '')" class="p-2 text-zinc-500 hover:text-red-400 transition">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                @endif
                            </div>
                            <div x-show="open" @click.outside="open = false"
                                class="absolute z-50 w-full mt-1 bg-zinc-900 border border-zinc-700 rounded-xl shadow-2xl max-h-60 overflow-y-auto">
                                <input type="text" wire:model.live.debounce.300ms="roomSearch" placeholder="Поиск по номеру..."
                                    class="w-full p-3 border-b border-zinc-800 bg-transparent outline-none text-sm text-zinc-100 placeholder-zinc-600">
                                @foreach ($this->filteredRooms as $room)
                                    <button type="button" @click="open = false" wire:click="selectRoom({{ $room->id }}, '№{{ $room->number }}')"
                                        class="w-full text-left px-3 py-2.5 text-sm hover:bg-zinc-800 flex justify-between items-center gap-2 text-zinc-300 hover:text-white transition">
                                        <div>
                                            <span class="font-medium">{{ $room->display_name }}</span>
                                            <div class="text-[10px] {{ $room->suitability === 'perfect' ? 'text-emerald-500' : ($room->suitability === 'preferred' ? 'text-indigo-400' : 'text-zinc-500') }}">
                                                {{ $room->suitability_label }}
                                            </div>
                                        </div>
                                        @if($room->suitability === 'perfect')
                                            <svg class="w-4 h-4 text-emerald-500 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Заметки</label>
                        <textarea wire:model="editNotes" rows="2"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition resize-none placeholder-zinc-600"
                            placeholder="Необязательно..."></textarea>
                    </div>
                    @if($editIsPublished)
                        <div>
                            <label class="block text-xs font-semibold text-amber-400 mb-1.5 uppercase tracking-wide">Причина замены <span class="text-red-400">*</span></label>
                            <input type="text" wire:model="editReason" placeholder="Напр.: замена преподавателя, перенос"
                                class="w-full rounded-lg border border-amber-700/50 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-amber-500 outline-none transition placeholder-zinc-600">
                            @error('editReason') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                            @error('editReason') @enderror
                        </div>
                    @endif
                </div>
                <div class="px-6 py-4 bg-zinc-950/50 border-t border-zinc-800 flex justify-between items-center">
                    <button wire:click="deleteLesson({{ $editingLessonId }})" wire:confirm="Удалить занятие?"
                        class="px-4 py-2 bg-red-600/20 hover:bg-red-600/30 border border-red-700/50 text-red-400 rounded-lg text-sm font-medium transition">
                        Удалить
                    </button>
                    <div class="flex gap-2">
                        <button wire:click="cancelEdit"
                            class="px-4 py-2 bg-zinc-800 hover:bg-zinc-700 text-zinc-300 rounded-lg text-sm transition">Отмена</button>
                        <button wire:click="saveLesson"
                            class="px-5 py-2 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg text-sm font-semibold transition shadow-sm">
                            {{ $editIsPublished ? 'Сохранить замену' : 'Сохранить' }}
                        </button>
                    </div>
                </div>
    </div>
    @endteleport
@endif

    {{-- Conflict modal --}}
    @if ($showConflictModal)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold">Конфликты в расписании</h3>
            <button wire:click="$set('showConflictModal', false)" class="drawer__close">✕</button>
        </div>
<div class="overflow-y-auto flex-1">
                    @if (empty($conflicts))
                        <div class="p-4 bg-emerald-900/20 border border-emerald-700/40 rounded-lg text-sm text-emerald-400">
                            Конфликтов не найдено.
                        </div>
                    @else
                        <div class="space-y-2">
                            @foreach ($conflicts as $conflict)
                                @php
                                    $sevClass = match ($conflict['severity'] ?? 'warning') {
                                        'error'   => 'border-red-700/50 bg-red-950/30',
                                        'warning' => 'border-amber-700/50 bg-amber-950/30',
                                        default   => 'border-zinc-700 bg-zinc-900/50',
                                    };
                                    $typeLabel = match ($conflict['conflict_type']) {
                                        'teacher_window'          => 'Окно у препода',
                                        'teacher_min_lessons'     => 'Мало пар',
                                        'teacher_parallel'        => 'Параллельные пары',
                                        'teacher_overload'        => 'Перегрузка препода',
                                        'teacher_building_conflict' => 'Корпус препода',
                                        'teacher_discipline_mismatch' => 'Чужая дисциплина',
                                        'teacher_unavailability'  => 'Препод недоступен',
                                        'saturday_lesson_limit'   => 'Суббота',
                                        'group_min_lessons'       => 'Мало пар у группы',
                                        'group_window'            => 'Окно у группы',
                                        'group_shift_mismatch'    => 'Смена',
                                        'group_parallel'          => 'Параллельные пары',
                                        'group_overload'          => 'Перегрузка группы',
                                        'group_building_conflict' => 'Корпус группы',
                                        'group_practice_overlap'  => 'Практика',
                                        'pe_grouping'             => 'Физ-ра',
                                        'pe_after_fourth_pair'    => 'Физ-ра после 4-й',
                                        'room_multi_group'        => 'Аудитория',
                                        'room_capacity'           => 'Вместимость',
                                        'sport_complex_reserved'  => 'Спорткомплекс',
                                        'custom_rule'             => 'Авторское правило',
                                        default                   => $conflict['conflict_type'],
                                    };
                                @endphp
                                <div class="p-3 rounded-lg border text-sm {{ $conflict['is_resolved'] ? 'border-emerald-700/50 bg-emerald-950/20' : $sevClass }}">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="flex items-center gap-2">
                                            <span class="text-[10px] font-bold px-2 py-0.5 rounded uppercase
                                                {{ $conflict['severity'] === 'error' ? 'bg-red-900/40 text-red-400 border border-red-700/40' : 'bg-amber-900/40 text-amber-400 border border-amber-700/40' }}">
                                                {{ $typeLabel }}
                                            </span>
                                            <span class="text-xs text-zinc-500">{{ $conflict['date'] ?? '' }}</span>
                                        </div>
                                        <div class="flex items-center gap-2 shrink-0">
                                            <button wire:click="highlightConflict('{{ $conflict['date'] }}', {{ $conflict['teacher_id'] ?? 'null' }}, {{ $conflict['group_id'] ?? 'null' }}, {{ $conflict['room_id'] ?? 'null' }}, {{ $conflict['lesson_number'] ?? 'null' }})"
                                                class="text-xs text-amber-500 hover:text-amber-400 underline decoration-dashed transition">Подробнее →</button>
                                            @if (!$conflict['is_resolved'])
                                                <button wire:click="startResolve({{ $conflict['id'] }})"
                                                    class="text-xs text-indigo-400 hover:text-indigo-300 transition">Разрешить</button>
                                            @endif
                                        </div>
                                    </div>
                                    <p class="mt-1.5 text-zinc-300">{{ $conflict['description'] }}</p>
                                    @if (!empty($conflict['suggestion']) && !$conflict['is_resolved'])
                                        <p class="mt-1 text-xs text-emerald-500">💡 {{ $conflict['suggestion'] }}</p>
                                    @endif
                                    @if ($conflict['is_resolved'])
                                        <p class="mt-1 text-xs text-emerald-500">✓ {{ $conflict['resolution_notes'] ?? 'Разрешено' }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="px-6 py-4 border-t border-zinc-800 flex justify-end shrink-0">
                    <button wire:click="$set('showConflictModal', false)"
                        class="px-4 py-2 bg-zinc-800 hover:bg-zinc-700 text-zinc-300 rounded-lg text-sm transition">Закрыть</button>
                </div>
    </div>
    @endteleport
@endif

    {{-- Resolve conflict modal --}}
    @if ($resolvingConflictId)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold">Разрешение конфликта</h3>
            <button wire:click="$set('resolvingConflictId', null)" class="drawer__close">✕</button>
        </div>
<label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Примечание</label>
                <textarea wire:model="resolutionNote" rows="3"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition resize-none"
                    placeholder="Опишите, как разрешён конфликт..."></textarea>
                <div class="flex justify-end gap-2 mt-4">
                    <button wire:click="$set('resolvingConflictId', null)"
                        class="px-4 py-2 bg-zinc-800 hover:bg-zinc-700 text-zinc-300 rounded-lg text-sm transition">Отмена</button>
                    <button wire:click="resolveConflict"
                        class="px-5 py-2 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg text-sm font-semibold transition">Подтвердить</button>
                </div>
    </div>
    @endteleport
@endif

    {{-- Share modal --}}
    @if ($showShareModal)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold">Поделиться расписанием</h3>
            <button wire:click="$set('showShareModal', false)" class="drawer__close">✕</button>
        </div>
<div class="space-y-3">
                    <div>
                        <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Тип ссылки</label>
                        <select wire:model.live="shareType"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                            <option value="week">На неделю (группа/преподаватель)</option>
                            <option value="day">На день (вся кафедра)</option>
                        </select>
                    </div>
                    @if ($shareType === 'week')
                        <div>
                            <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Просмотр</label>
                            <select wire:model.live="shareViewMode"
                                class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                                <option value="group">По группе</option>
                                <option value="teacher">По преподавателю</option>
                                <option value="room">По аудитории</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Выберите</label>
                            <select wire:model="shareViewId"
                                class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                                @if ($shareViewMode === 'group')
                                    @foreach ($this->groups as $group)
                                        <option value="{{ $group->id }}">{{ $group->name }}</option>
                                    @endforeach
                                @elseif ($shareViewMode === 'teacher')
                                    @foreach ($this->teachers as $teacher)
                                        <option value="{{ $teacher->id }}">{{ $teacher->last_name }} {{ $teacher->first_name }}</option>
                                    @endforeach
                                @elseif ($shareViewMode === 'room')
                                    @foreach ($this->rooms as $room)
                                        <option value="{{ $room->id }}">{{ $room->number ?? $room->name }}{{ $room->building ? ' — '.($room->building->short_name ?? $room->building->name) : '' }}</option>
                                    @endforeach
                                @endif
                            </select>
                        </div>
                    @else
                        <div>
                            <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Кафедра</label>
                            <select wire:model="shareViewId"
                                class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                                @foreach ($this->departments as $dept)
                                    <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-zinc-400 mb-1.5 uppercase tracking-wide">Дата</label>
                            <input type="date" wire:model="shareDate"
                                class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition">
                        </div>
                    @endif
                    <button wire:click="generateShareLink"
                        class="w-full px-4 py-2.5 bg-indigo-600 hover:bg-indigo-500 text-white rounded-lg text-sm font-semibold transition">
                        Сгенерировать ссылку
                    </button>
                </div>
                <div class="flex justify-end mt-4">
                    <button wire:click="$set('showShareModal', false)"
                        class="px-4 py-2 bg-zinc-800 hover:bg-zinc-700 text-zinc-300 rounded-lg text-sm transition">Закрыть</button>
                </div>
    </div>
    @endteleport
@endif

    {{-- Export Date Picker Modal --}}
    @if($showExportModal)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold">Экспорт расписания</h3>
            <button wire:click="closeExportModal" class="drawer__close">✕</button>
        </div>

                {{-- Body --}}
                <div>
                    <p class="text-sm text-zinc-400 mb-4">
                        Выберите дату и файл: <strong class="text-white">2–4 курсы</strong> — 1 лист = 1 кафедра;
                        <strong class="text-white">1 курс</strong> — отдельный файл, все группы 1 курса на одном листе;
                        <strong class="text-white">Оба файла</strong> — архив с двумя файлами. Группы в 3 колонки.
                    </p>

                    @php $dates = $this->availableExportDates; @endphp

                    @if(empty($dates))
                        <div class="text-center py-8 text-zinc-500">
                            <p class="text-sm">Нет доступных дат в данной версии</p>
                        </div>
                    @else
                        <div class="grid grid-cols-3 gap-2 max-h-72 overflow-y-auto pr-1">
                            @foreach($dates as $date)
                                <div
                                    class="flex flex-col items-center justify-center gap-1.5 px-2 py-2.5 rounded-xl border text-center
                                        {{ $date['hasLessons']
                                            ? 'border-indigo-500/50 bg-indigo-950/60 text-indigo-300'
                                            : 'border-zinc-700 bg-zinc-800/50 text-zinc-400' }}"
                                >
                                    <span class="text-xs font-semibold uppercase tracking-wide opacity-60">
                                        {{ $date['dayLabel'] }}
                                    </span>
                                    <span class="text-base font-bold leading-tight">
                                        {{ $date['dateLabel'] }}
                                    </span>
                                    <div class="flex flex-col gap-1 w-full mt-0.5">
                                        <a href="{{ route('schedule.export.download', [$versionId, $date['value'], 'both']) }}"
                                           class="text-xs font-semibold rounded-md px-1.5 py-1 bg-indigo-500 hover:bg-indigo-400 text-white">Оба файла (zip)</a>
                                        <a href="{{ route('schedule.export.download', [$versionId, $date['value'], 'senior']) }}" target="_blank"
                                           class="text-xs rounded-md px-1.5 py-1 bg-indigo-600/30 hover:bg-indigo-600/60 text-white">2–4 курсы</a>
                                        <a href="{{ route('schedule.export.download', [$versionId, $date['value'], 'first']) }}" target="_blank"
                                           class="text-xs rounded-md px-1.5 py-1 bg-emerald-600/30 hover:bg-emerald-600/60 text-white">1 курс</a>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <p class="text-xs text-zinc-500 mt-3 flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-indigo-400 inline-block"></span>
                            Дни с занятиями выделены синим
                        </p>
                    @endif
                </div>

                {{-- Footer --}}
                <div class="pt-4 mt-4 border-t border-zinc-700 flex justify-end">
                    <button wire:click="closeExportModal"
                        class="px-4 py-2 text-sm text-zinc-400 hover:text-white transition">
                        Закрыть
                    </button>
                </div>
    </div>
    @endteleport
@endif
</div>
