<div class="wte" x-data="weekTemplateEditor(@js($payload))" x-init="init()"
    @keydown.window="onKey($event)" @mouseup.window="painting = false">
    <script>
        window.weekTemplateEditor = window.weekTemplateEditor || function (p) {
            const DAY_NAMES = p.days;
            return {
                groups: p.groups, cells: p.cells || {}, issues: p.issues || [], departments: p.departments,
                name: p.name, week: p.week, total: p.total,
                dept: '', courses: [], search: '', lq: '', plan: p.plan || {}, day: 0, showIssues: true,
                selGroup: null, panelItems: [], panelLoading: false,
                brush: null, heat: {}, heatLoading: false, heatSeq: 0, heatTimer: null,
                tab: 'group', tip: { show: false, x: 0, y: 0, title: '', lines: [] },
                toast: null, toastTimer: null, painting: false, strokeStart: null, pending: {},
                teachers: p.teachers || [], teacherQuery: '', brushGroups: [], menu: null, queue: Promise.resolve(), busy: 0, flash: null,
                pe: null, peLoading: false, pePlace: '', peDouble: true, peOnlyMissing: false, peQuery: '', peClearDay: 0,
                af: null,

                init() {
                    try {
                        const s = JSON.parse(localStorage.getItem('wte.filters') || '{}');
                        this.dept = s.dept ?? ''; this.courses = s.courses ?? []; this.day = s.day ?? 0; this.showIssues = s.showIssues ?? true;
                    } catch (e) {}
                    ['dept', 'courses', 'day', 'showIssues'].forEach(k => this.$watch(k, () => this.saveFilters()));
                    this.$watch('dept', () => this.refreshHeat()); this.$watch('courses', () => this.refreshHeat());
                    this.$watch('tab', t => { if (t === 'pe' && !this.pe) this.loadPe(); });
                    this.$watch('pePlace', () => { if (this.brush && this.brush.type === 'pe') { this.brush.place = this.pePlace; this.refreshHeat(); } });
                    this.$watch('peDouble', () => { if (this.brush && this.brush.type === 'pe') this.brush.double = this.peDouble; });
                },
                saveFilters() {
                    try { localStorage.setItem('wte.filters', JSON.stringify({ dept: this.dept, courses: this.courses, day: this.day, showIssues: this.showIssues })); } catch (e) {}
                },

                // ── Отображение ──
                get visibleGroups() {
                    const q = this.search.trim().toLowerCase();
                    return this.groups.filter(g => (this.dept === '' || String(g.department_id) === String(this.dept))
                        && (this.courses.length === 0 || this.courses.includes(g.course))
                        && (q === '' || g.name.toLowerCase().includes(q))
                        && (this.lqNorm === '' || this.groupHits(g.id) > 0 || (this.plan[g.id] || '').includes(this.lqNorm)));
                },
                // ── Поиск по преподавателю / дисциплине ──
                get lqNorm() { return this.lq.trim().toLowerCase(); },
                cellHit(c) {
                    const q = this.lqNorm;
                    return !!c && q !== '' && c.some(x => (x.d + ' ' + x.dn + ' ' + x.t).toLowerCase().includes(q));
                },
                groupHits(gid) {
                    let n = 0;
                    for (const k in this.cells) { if (k.startsWith(gid + '|') && this.cellHit(this.cells[k])) n++; }
                    return n;
                },
                get lqStats() {
                    if (this.lqNorm === '') return null;
                    let pairs = 0; const groups = new Set();
                    for (const k in this.cells) { if (this.cellHit(this.cells[k])) { pairs++; groups.add(k.split('|')[0]); } }
                    const plan = this.visibleGroups.filter(g => !groups.has(String(g.id))).length;
                    return { pairs, groups: groups.size, plan };
                },
                get courseList() { return [...new Set(this.groups.map(g => g.course))].sort(); },
                get shownDays() { return this.day ? [this.day] : [1, 2, 3, 4, 5, 6]; },
                // Пары группы — все, что встречаются в её учебных днях (1 смена 1–5, 2 смена 1–7 с субботой).
                groupSlots(g) { return [...new Set(g.days.flatMap(d => g.slots[d] || []))].sort((a, b) => a - b); },
                // Строки полотна: группа × её пары; дни недели — столбцы.
                get rows() { return this.visibleGroups.flatMap(g => { const sl = this.groupSlots(g); return sl.map((s, i) => ({ g, s, first: i === 0, n: sl.length })); }); },
                dayName(d) { return DAY_NAMES[d]; },
                key(g, d, s) { return g + '|' + d + '|' + s; },
                cell(g, d, s) { return this.cells[this.key(g, d, s)] || null; },
                off(g, d, s) { return !g.days.includes(d) || !(g.slots[d] || []).includes(s); },
                hue(id) { return (id * 47) % 360; },
                groupPairs(gid) { let n = 0; for (const k in this.cells) { if (k.startsWith(gid + '|')) n++; } return n; },
                get issueMap() {
                    const map = {};
                    if (!this.showIssues) return map;
                    // Ошибки видны всегда, предупреждения — когда открыта вкладка «Проблемы».
                    for (const i of this.issues) {
                        if (i.level !== 'bad' && this.tab !== 'issues') continue;
                        for (const c of i.cells) { if (map[c] !== 'bad') map[c] = i.level; }
                    }
                    return map;
                },
                get badCount() { return this.issues.filter(i => i.level === 'bad').length; },
                get warnCount() { return this.issues.filter(i => i.level !== 'bad').length; },
                cellClass(g, d, s) {
                    const k = this.key(g.id, d, s), c = this.cells[k], h = this.heat[k];
                    const cls = [];
                    if (this.off(g, d, s)) cls.push('off');
                    if (c) cls.push('filled');
                    if (!c && h) cls.push('h-' + h.s);
                    if (this.issueMap[k]) cls.push('i-' + this.issueMap[k]);
                    if (this.flash === k) cls.push('flash');
                    if (this.outOfBrush(g.id)) cls.push('dim');
                    if (this.lqNorm !== '' && c) cls.push(this.cellHit(c) ? 'hit' : 'nohit');
                    return cls.join(' ');
                },
                cellStyle(g, d, s) {
                    const c = this.cell(g.id, d, s);
                    if (!c) return '';
                    const h = this.hue(c[0].did);
                    return `background:hsla(${h},70%,50%,.16);border-left:3px solid hsl(${h},60%,48%)`;
                },
                teachersLine(c) { return c.map(x => x.t).filter(Boolean).join(' / '); },

                // ── Подсказка у курсора ──
                hover(e, g, d, s) {
                    if (this.menu) return;
                    const k = this.key(g.id, d, s), c = this.cells[k], h = this.heat[k];
                    const title = `${g.name} · ${this.dayName(d)}, ${s} пара`;
                    let lines = [];
                    if (c) {
                        lines.push({ level: 'info', text: c[0].dn });
                        c.forEach(x => lines.push({ level: 'muted', text: [x.sg, x.t, x.r ? 'каб. ' + x.r : ''].filter(Boolean).join(' · ') }));
                        (this.issues || []).filter(i => i.cells.includes(k)).forEach(i => lines.push({ level: i.level, text: i.text }));
                        lines.push({ level: 'muted', text: this.brush && this.brush.type !== 'erase' ? 'Клик — заменить · правый клик — очистить' : 'Правый клик или ластик — очистить' });
                    } else if (this.off(g, d, s)) {
                        lines.push({ level: 'muted', text: 'Группа не учится в эту пару (смена / выходной)' });
                    } else if (h) {
                        const label = { ok: 'Можно ставить', warn: 'Можно, но есть предупреждения', bad: 'Нельзя — нарушит правило (Shift + клик — всё равно)' }[h.s] || '';
                        if (label) lines.push({ level: h.s === 'ok' ? 'good' : h.s, text: label });
                        (h.m || []).forEach(m => lines.push(m));
                    } else if (!this.brush) {
                        lines.push({ level: 'muted', text: 'Клик — выбрать, что поставить в эту пару' });
                    }
                    this.tip = { show: true, x: e.clientX, y: e.clientY, title, lines };
                },
                moveTip(e) { if (this.tip.show) { this.tip.x = e.clientX; this.tip.y = e.clientY; } },
                tipStyle() {
                    const w = 320, x = Math.min(this.tip.x + 16, window.innerWidth - w - 8), y = Math.min(this.tip.y + 16, window.innerHeight - 160);
                    return `left:${x}px;top:${y}px;width:${w}px`;
                },

                // ── Действия ──
                selectGroup(id) {
                    if (this.selGroup === id && this.panelItems.length) { this.tab = 'group'; return; }
                    this.selGroup = id; this.tab = 'group'; this.loadPanel();
                },
                async loadPanel() {
                    if (!this.selGroup) return;
                    this.panelLoading = true;
                    const id = this.selGroup;
                    const items = await this.$wire.panel(id);
                    if (id === this.selGroup) { this.panelItems = items; this.panelLoading = false; }
                },
                get selGroupObj() { return this.groups.find(g => g.id === this.selGroup) || null; },
                get regularItems() { return this.panelItems.filter(i => i.kind === 'regular'); },
                get specialItems() { return this.panelItems.filter(i => i.kind !== 'regular'); },
                pick(item, teacher) {
                    if (!teacher) { this.say('У дисциплины нет преподавателя — назначьте на странице «Статистика»', 'warn'); return; }
                    const b = { type: 'disc', group_id: this.selGroup, discipline_id: item.id, teacher_id: teacher.id, label: item.short + ' — ' + teacher.name, hue: this.hue(item.id) };
                    if (this.isBrush(b)) { this.dropBrush(); return; }
                    this.brush = b; this.refreshHeat();
                },
                pickSpecial(type) {
                    if (this.brush && this.brush.type === type) { this.dropBrush(); return; }
                    this.brush = type === 'pe'
                        ? { type, label: 'Физическая культура', place: this.pePlace, double: this.peDouble }
                        : { type, label: 'Иностранный язык' };
                    this.tab = type === 'pe' ? 'pe' : 'special'; this.refreshHeat();
                },
                // Кисть «преподаватель»: подсвечиваются только его группы.
                async pickTeacher(t) {
                    if (this.brush && this.brush.type === 'teacher' && this.brush.teacher_id === t.id) { this.dropBrush(); return; }
                    this.brush = { type: 'teacher', teacher_id: t.id, label: 'преподаватель ' + t.name };
                    this.brushGroups = []; this.heat = {};
                    const ids = await this.$wire.teacherGroups(t.id);
                    if (!this.brush || this.brush.teacher_id !== t.id) return;
                    this.brushGroups = ids;
                    if (!ids.length) this.say(t.name + ': в семестре недели проверки нет дисциплин у групп', 'warn');
                    this.refreshHeat();
                },
                get teacherMatches() {
                    const q = this.teacherQuery.trim().toLowerCase();
                    if (q.length < 2) return [];
                    return this.teachers.filter(t => t.q.includes(q) || t.name.toLowerCase().includes(q)).slice(0, 12);
                },
                outOfBrush(gid) {
                    if (!this.brush) return false;
                    if (this.brush.type === 'disc') return this.brush.group_id !== gid;
                    if (this.brush.type === 'teacher') return !this.brushGroups.includes(gid);
                    return false;
                },

                // ── Меню пустой ячейки: дисциплины группы, проверенные для неё ──
                async openMenu(e, g, d, s) {
                    const r = e.currentTarget.getBoundingClientRect();
                    const w = 360, x = Math.min(r.left, window.innerWidth - w - 10), below = window.innerHeight - r.bottom > 300;
                    this.menu = { g, d, s, x, y: below ? r.bottom + 4 : null, bottom: below ? null : window.innerHeight - r.top + 4, items: null, w, t: Date.now() };
                    this.tip.show = false;
                    const items = await this.$wire.cellOptions(g.id, d, s);
                    if (this.menu && this.menu.g.id === g.id && this.menu.d === d && this.menu.s === s) this.menu.items = items;
                },
                menuStyle() {
                    if (!this.menu) return '';
                    return `left:${this.menu.x}px;width:${this.menu.w}px;` + (this.menu.y !== null ? `top:${this.menu.y}px;max-height:${window.innerHeight - this.menu.y - 10}px` : `bottom:${this.menu.bottom}px;max-height:${window.innerHeight - this.menu.bottom - 10}px`);
                },
                choose(o, e) {
                    const m = this.menu;
                    if (!m) return;
                    if (o.status === 'bad' && !e.shiftKey) { this.say('Так поставить нельзя: ' + (o.messages.filter(x => x.level === 'bad').map(x => x.text).join('; ') || 'нарушение правил') + ' (Shift + клик — всё равно)', 'bad'); return; }
                    // Меню закрываем после ответа: если убрать кнопку сразу, Livewire отменяет вызов.
                    const k = this.key(m.g.id, m.d, m.s), brush = JSON.parse(JSON.stringify(o.brush));
                    m.busy = true;
                    this.pending[k] = true;
                    this.run(() => this.$wire.place(brush, m.g.id, m.d, m.s, !!e.shiftKey, false), res => {
                        delete this.pending[k];
                        if (this.menu === m) this.menu = null;
                        if (!res) return;
                        if (!res.ok) { this.say(res.error, 'bad'); return; }
                        const warns = (res.messages || []).filter(x => x.level === 'warn' || x.level === 'bad').map(x => x.text);
                        if (warns.length) this.say('Поставлено с предупреждением: ' + warns[0], 'warn');
                    });
                },
                toggleEraser() {
                    if (this.brush && this.brush.type === 'erase') { this.dropBrush(); return; }
                    this.brush = { type: 'erase', label: 'Ластик' }; this.heat = {};
                },
                isBrush(b) { return this.brush && this.brush.type === b.type && this.brush.discipline_id === b.discipline_id && this.brush.teacher_id === b.teacher_id && this.brush.group_id === b.group_id; },
                dropBrush() { this.brush = null; this.heat = {}; this.heatSeq++; this.brushGroups = []; },
                refreshHeat() {
                    clearTimeout(this.heatTimer);
                    if (!this.brush || this.brush.type === 'erase') { this.heat = {}; return; }
                    this.heatTimer = setTimeout(async () => {
                        const seq = ++this.heatSeq, brush = this.brush;
                            const ids = brush.type === 'disc' ? [brush.group_id]
                            : this.visibleGroups.map(g => g.id).filter(id => brush.type !== 'teacher' || this.brushGroups.includes(id));
                        this.heatLoading = true;
                        const heat = await this.$wire.heat(this.brushPayload(brush), ids);
                        if (seq === this.heatSeq) { this.heat = heat; this.heatLoading = false; }
                    }, 120);
                },
                brushPayload(b) { return { type: b.type, discipline_id: b.discipline_id || null, teacher_id: b.teacher_id || null, place: b.place || '', double: b.double !== false }; },

                // ── Физкультура: сводка, очистка, перенос старого расписания спорткомплекса ──
                async loadPe() {
                    this.peLoading = true;
                    try { this.pe = await this.$wire.peOverview(); } finally { this.peLoading = false; }
                },
                get peGroups() {
                    if (!this.pe) return [];
                    const q = this.peQuery.trim().toLowerCase();
                    const visible = new Set(this.visibleGroups.map(g => g.id));
                    return this.pe.groups.filter(g => visible.has(g.id) && (!this.peOnlyMissing || (!g.cells.length && g.place === 'sk')) && (q === '' || g.name.toLowerCase().includes(q) || g.teacher.toLowerCase().includes(q)));
                },
                get peMissing() { return this.pe ? this.pe.groups.filter(g => !g.cells.length && !g.practice && g.place === 'sk').length : 0; },
                showGroup(g) { this.search = g.name; this.selGroup = g.id; },
                clearPe() {
                    const d = Number(this.peClearDay);
                    if (!confirm(d ? `Убрать всю физкультуру в ${this.dayName(d)} из шаблона?` : 'Убрать ВСЮ физкультуру из шаблона?')) return;
                    this.run(() => this.$wire.clearPe(d || 0), res => {
                        if (!res) return;
                        this.cells = res.cells || {}; this.issues = res.issues; this.total = res.total; this.pe = res.overview;
                        this.say('Убрано пар физкультуры: ' + res.count); this.refreshHeat();
                    });
                },
                openAutoFill() {
                    this.af = { loading: true, kinds: { pe: true, lang: true, marked: true }, list: { pe: [], lang: [], marked: [] }, sel: {}, q: '', result: null };
                    this.$wire.autoFillCandidates().then(res => {
                        if (!this.af) return;
                        this.af.list = res; this.af.loading = false;
                        [...res.pe, ...res.lang, ...(res.marked || [])].forEach(t => { this.af.sel[t.id] = t.missing > 0; });
                    });
                },
                afRows(kind) {
                    if (!this.af) return [];
                    const q = this.af.q.trim().toLowerCase();
                    return (this.af.list[kind] || []).filter(t => q === '' || t.name.toLowerCase().includes(q));
                },
                afAll(kind, on) { this.afRows(kind).forEach(t => { this.af.sel[t.id] = on; }); },
                autoFillRun() {
                    const kinds = Object.keys(this.af.kinds).filter(k => this.af.kinds[k]);
                    const ids = [...new Set(kinds.flatMap(k => this.af.list[k]).filter(t => this.af.sel[t.id]).map(t => t.id))];
                    if (!kinds.length || !ids.length) { this.say('Отметьте, что ставить и для каких преподавателей', 'warn'); return; }
                    this.af.loading = true;
                    this.run(() => this.$wire.autoFill(kinds, ids), res => {
                        if (!this.af) return;
                        this.af.loading = false;
                        if (!res) return;
                        this.cells = res.cells || {}; this.issues = res.issues; this.total = res.total; this.pe = res.overview;
                        this.af.result = res;
                        this.say('Расставлено пар: ' + res.placed + ' у ' + res.groups + ' групп' + (res.skipped.length ? ' · не встало: ' + res.skipped.length : ''), res.skipped.length ? 'warn' : 'info');
                        this.refreshHeat();
                    });
                },
                importLegacy() {
                    if (!confirm('Перенести прежнее «Расписание спорткомплекса» (' + this.pe.legacy + ' отметок) в этот шаблон? Занятые ячейки шаблона не трогаются. После переноса прежнее расписание очищается — источником станет шаблон (откат — «Журнал настроек»).')) return;
                    this.run(() => this.$wire.importSportComplex(), res => {
                        if (!res) return;
                        this.cells = res.cells || {}; this.issues = res.issues; this.total = res.total; this.pe = res.overview;
                        this.say('Перенесено пар: ' + res.placed + (res.skipped.length ? ' · пропущено: ' + res.skipped.length + ' (' + res.skipped.slice(0, 3).join('; ') + (res.skipped.length > 3 ? '…' : '') + ')' : ''), res.skipped.length ? 'warn' : 'info');
                        this.refreshHeat();
                    });
                },

                down(e, g, d, s) {
                    if (e.button !== 0) return;
                    if (!this.brush) {
                        this.selectGroup(g.id);
                        if (!this.cell(g.id, d, s) && !this.off(g, d, s)) this.openMenu(e, g, d, s);
                        return;
                    }
                    if (this.outOfBrush(g.id)) {
                        if (this.brush.type === 'teacher') { this.say('У преподавателя нет дисциплин в группе ' + g.name, 'warn'); return; }
                        this.dropBrush(); this.selectGroup(g.id); return;
                    }
                    this.painting = true; this.strokeStart = this.key(g.id, d, s); this.act(g, d, s, e.shiftKey);
                },
                enter(e, g, d, s) {
                    this.hover(e, g, d, s);
                    if (!this.painting || !this.brush) return;
                    if (this.outOfBrush(g.id)) return;
                    this.act(g, d, s, e.shiftKey);
                },
                act(g, d, s, force) {
                    const k = this.key(g.id, d, s), filled = !!this.cells[k];
                    if (this.brush.type === 'erase') { if (filled) this.erase(g, d, s); return; }
                    if (this.off(g, d, s)) { this.say(`${g.name}: в ${this.dayName(d)} на ${s} паре группа не учится`, 'warn'); return; }
                    if (filled) {
                        const c = this.cells[k][0];
                        if (this.brush.type === 'disc' && c.did === this.brush.discipline_id && c.tid === this.brush.teacher_id) return;
                        if (this.painting && this.strokeStart !== k) return; // при протягивании занятые не заменяем
                    }
                    if (this.pending[k]) return; // эта ячейка уже отправлена на сервер
                    this.pending[k] = true;
                    const brush = this.brushPayload(this.brush), stroke = this.painting && this.strokeStart !== k;
                    this.run(() => this.$wire.place(brush, g.id, d, s, !!force, filled), res => {
                        delete this.pending[k];
                        if (!res.ok) { if (!stroke || !String(res.error).startsWith('Ячейка уже занята')) this.say(res.error, 'bad'); return; }
                        const warns = (res.messages || []).filter(m => m.level === 'warn' || m.level === 'bad').map(m => m.text);
                        if (warns.length) this.say('Поставлено с предупреждением: ' + warns[0], 'warn');
                    });
                },
                erase(g, d, s) {
                    this.run(() => this.$wire.erase(g.id, d, s));
                },
                clearGroup(dow) {
                    const g = this.selGroupObj;
                    if (!g) return;
                    if (!confirm(dow ? `Очистить ${this.dayName(dow)} у ${g.name}?` : `Очистить всю неделю ${g.name}?`)) return;
                    this.run(() => this.$wire.clearGroup(g.id, dow || 0));
                },
                run(call, after) {
                    this.busy++;
                    this.queue = this.queue.then(async () => {
                        try {
                            const res = await call();
                            this.apply(res);
                            if (after) after(res);
                        } catch (e) { this.pending = {}; this.say('Не удалось сохранить — обновите страницу', 'bad'); }
                        finally { this.busy--; }
                    });
                },
                apply(res) {
                    if (!res || !res.ok || !res.cells) return;
                    const prefix = res.groupId + '|';
                    const next = {};
                    for (const k in this.cells) if (!k.startsWith(prefix)) next[k] = this.cells[k];
                    Object.assign(next, res.cells);
                    this.cells = next;
                    this.issues = res.issues; this.total = res.total;
                    if (this.selGroup === res.groupId) this.loadPanel();
                    if (this.pe && this.tab === 'pe') this.loadPe(); else this.pe = null;
                    this.refreshHeat();
                },
                async saveMeta() {
                    const res = await this.$wire.saveMeta(this.name, this.week);
                    this.name = res.name; this.week = res.week; this.issues = res.issues;
                    document.title = 'Шаблон недели — ' + this.name;
                    this.panelItems = []; if (this.selGroup) this.loadPanel();
                    this.refreshHeat();
                },
                say(text, level = 'info') {
                    this.toast = { text, level }; clearTimeout(this.toastTimer);
                    this.toastTimer = setTimeout(() => this.toast = null, level === 'bad' ? 6000 : 3500);
                },
                goToIssue(issue) {
                    const k = issue.cells[0];
                    if (!k) return;
                    const [gid, d] = k.split('|').map(Number);
                    if (this.day && this.day !== d) this.day = d;
                    const g = this.groups.find(x => x.id === gid);
                    if (g && !this.visibleGroups.includes(g)) { this.dept = ''; this.courses = []; this.search = ''; }
                    this.$nextTick(() => {
                        const el = this.$root.querySelector(`[data-k="${k}"]`), box = this.$root.querySelector('.wte-canvas');
                        if (el && box) box.scrollTo({ top: Math.max(0, el.offsetTop - box.clientHeight / 2), left: Math.max(0, el.offsetLeft - 170 - (box.clientWidth - 170) / 2), behavior: 'smooth' });
                        this.flash = k; setTimeout(() => { if (this.flash === k) this.flash = null; }, 1800);
                    });
                },
                onKey(e) {
                    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(e.target.tagName)) return;
                    if (e.key === 'Escape') { if (this.menu) { this.menu = null; return; } this.dropBrush(); return; }
                    if (e.key === 'e' || e.key === 'у') { this.toggleEraser(); return; }
                    if (e.key === 'f' || e.key === 'а') { this.pickSpecial('pe'); return; }
                    if (e.key === 'l' || e.key === 'д') { this.pickSpecial('lang'); return; }
                    const n = parseInt(e.key, 10);
                    if (n >= 1 && n <= 9 && this.regularItems[n - 1]) { const it = this.regularItems[n - 1]; this.pick(it, it.teachers[0]); }
                },
            };
        };
    </script>

    <style>
        .wte { --wte-line: rgb(var(--c-slate-200) / .9); --wte-soft: rgb(var(--c-slate-200) / .35); color: rgb(var(--c-ink)); }
        .wte-root { display: flex; flex-direction: column; height: 100vh; padding: 10px 14px; box-sizing: border-box; }
        .wte-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin-bottom: 8px; }
        .wte-input { border: 1px solid var(--wte-line); background: rgb(var(--c-surface)); border-radius: 10px; padding: 6px 10px; font-size: 13px; color: inherit; }
        .wte-chip { border: 1px solid var(--wte-line); border-radius: 999px; padding: 3px 10px; font-size: 12px; cursor: pointer; user-select: none; background: rgb(var(--c-surface)); }
        .wte-chip.on { border-color: #10b981; background: rgba(16,185,129,.14); color: #10b981; }
        .wte-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--wte-line); border-radius: 10px; padding: 6px 11px; font-size: 13px; background: rgb(var(--c-surface)); cursor: pointer; }
        .wte-btn:hover { border-color: #10b981; }
        .wte-btn.on { background: #10b981; border-color: #10b981; color: #fff; }
        .wte-body { display: flex; gap: 12px; align-items: stretch; flex: 1 1 auto; min-height: 0; }
        .wte-canvas { position: relative; flex: 1 1 auto; min-width: 0; overflow: auto; border: 1px solid var(--wte-line); border-radius: 14px; background: rgb(var(--c-surface)); user-select: none; }
        .wte-table { border-collapse: separate; border-spacing: 0; font-size: 12px; width: 100%; table-layout: fixed; }
        /* Тема задаёт ячейкам таблиц отступы с !important — на полотне они не нужны. */
        .wte-table th, .wte-table td { padding: 0 !important; }
        .wte-table td.gname { padding: 6px 8px !important; }
        /* Тема сайта делает шапку таблиц прозрачной (!important) — у закреплённой шапки полотна нужен фон. */
        .wte-table thead th { position: sticky; z-index: 3; background: rgb(var(--c-elevated)) !important; padding-top: 0 !important; padding-bottom: 0 !important; font-weight: 600; text-align: center; color: rgb(var(--c-slate-500)) !important; }
        .wte-table thead th { top: 0; height: 30px; font-size: 12px !important; border-bottom: 1px solid var(--wte-line); }
        .wte-table th.gname, .wte-table td.gname { position: sticky; left: 0; z-index: 2; background: rgb(var(--c-surface)); width: 120px; padding: 6px 8px; border-right: 1px solid var(--wte-soft); cursor: pointer; text-align: left; vertical-align: top; }
        .wte-table th.pn, .wte-table td.pn { position: sticky; left: 120px; z-index: 2; background: rgb(var(--c-surface)); width: 30px; text-align: center; color: rgb(var(--c-slate-500)); font-size: 11px; font-weight: 600; border-right: 1px solid var(--wte-line); border-bottom: 1px solid var(--wte-soft); }
        .wte-table thead th.gname, .wte-table thead th.pn { z-index: 4; background: rgb(var(--c-elevated)) !important; padding-left: 8px !important; }
        .wte-table th.day { min-width: 150px; border-left: 1px solid var(--wte-line); }
        .wte-table tr.gstart td { border-top: 2px solid var(--wte-line); }
        .wte-table tr.sel td.gname, .wte-table tr.sel td.pn { background: rgba(16,185,129,.12); }
        .wte-table tr.sel td.gname { box-shadow: inset 3px 0 0 #10b981; }
        .wte-cell { height: 44px; border-bottom: 1px solid var(--wte-soft); border-left: 1px solid var(--wte-line); cursor: pointer; vertical-align: top; position: relative; }
        .wte.day1 .wte-cell { height: 46px; }
        .wte-cell .in { display: flex; flex-direction: column; justify-content: center; padding: 2px 7px; line-height: 1.25; overflow: hidden; height: 44px; box-sizing: border-box; }
        .wte-cell .d { display: block; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .wte-cell .t { display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: rgb(var(--c-slate-500)); font-size: 11px; }
        .wte-cell.off { background: repeating-linear-gradient(135deg, transparent 0 5px, rgb(var(--c-slate-200) / .35) 5px 6px); cursor: not-allowed; }
        .wte-af-overlay { position: fixed; inset: 0; z-index: 80; background: rgba(0,0,0,.55); display: flex; align-items: center; justify-content: center; padding: 16px; }
        .wte-tgl { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px 6px 8px; border-radius: 999px; border: 1px solid var(--wte-line); font-size: 13px; cursor: pointer; user-select: none; transition: background .15s, border-color .15s; }
        .wte-tgl input, .wte-tcard input { position: absolute; opacity: 0; pointer-events: none; width: 0; height: 0; }
        .wte-tgl .box, .wte-tcard .box { width: 18px; height: 18px; flex-shrink: 0; border-radius: 6px; border: 1.5px solid rgba(148,163,184,.7); display: inline-flex; align-items: center; justify-content: center; transition: all .15s; }
        .wte-tgl:has(input:checked), .wte-tcard:has(input:checked) { border-color: #10b981; background: rgba(16,185,129,.12); }
        .wte-tgl:has(input:checked) { color: #10b981; font-weight: 600; }
        .wte-tgl:has(input:checked) .box, .wte-tcard:has(input:checked) .box { background: #10b981; border-color: #10b981; }
        .wte-tgl:has(input:checked) .box::after, .wte-tcard:has(input:checked) .box::after { content: ''; width: 5px; height: 9px; border: solid #fff; border-width: 0 2px 2px 0; transform: rotate(45deg) translate(-1px,-1px); }
        .wte-tgl.amber:has(input:checked) { border-color: #f59e0b; background: rgba(245,158,11,.12); color: #f59e0b; }
        .wte-tgl.amber:has(input:checked) .box { background: #f59e0b; border-color: #f59e0b; }
        .wte-tcard { display: flex; align-items: center; gap: 10px; padding: 7px 10px; border-radius: 10px; border: 1px solid var(--wte-line); cursor: pointer; user-select: none; transition: background .15s, border-color .15s; }
        .wte-tcard:hover { border-color: rgba(16,185,129,.6); }
        .wte-tcard .nm { display: block; font-size: 13px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .wte-tcard .sub { display: block; font-size: 11px; color: rgb(var(--c-slate-500)); }
        .wte-tgl:has(input:focus-visible), .wte-tcard:has(input:focus-visible) { box-shadow: 0 0 0 2px rgba(16,185,129,.5); }
        .wte-cell.hit { box-shadow: inset 0 0 0 2px #f59e0b; }
        .wte-cell.nohit .in { opacity: .3; }
        .wte-cell.h-ok { background: rgba(16,185,129,.22); }
        .wte-cell.h-warn { background: rgba(245,158,11,.25); }
        .wte-cell.h-bad { background: rgba(239,68,68,.16); }
        .wte-cell.h-ok:hover { background: rgba(16,185,129,.45); }
        .wte-cell.h-warn:hover { background: rgba(245,158,11,.45); }
        .wte-cell:not(.off):not(.filled):hover { outline: 2px solid #10b981; outline-offset: -2px; }
        .wte-cell.filled:hover { filter: brightness(1.12); }
        .wte-cell.i-bad::after, .wte-cell.i-warn::after { content: ''; position: absolute; inset: 1px; border-radius: 3px; pointer-events: none; }
        .wte-cell.i-bad::after { box-shadow: inset 0 0 0 2px #ef4444; }
        .wte-cell.i-warn::after { box-shadow: inset 0 0 0 2px rgba(245,158,11,.85); }
        .wte-cell.flash { animation: wteFlash .45s ease-in-out 4; }
        @keyframes wteFlash { 50% { box-shadow: inset 0 0 0 3px #0ea5e9; } }
        .wte-cell.dim, tr.dim td.gname, tr.dim td.pn { opacity: .38; }
        .wte-panel { flex: 0 0 340px; width: 340px; display: flex; flex-direction: column; border: 1px solid var(--wte-line); border-radius: 14px; background: rgb(var(--c-surface)); overflow: hidden; }
        .wte-tabs { display: flex; border-bottom: 1px solid var(--wte-line); }
        .wte-tabs button { flex: 1; padding: 9px 6px; font-size: 12.5px; font-weight: 500; color: rgb(var(--c-slate-500)); border-bottom: 2px solid transparent; }
        .wte-tabs button.on { color: #10b981; border-color: #10b981; }
        .wte-scroll { overflow-y: auto; padding: 12px; flex: 1; }
        .wte-item { border: 1px solid var(--wte-line); border-radius: 10px; padding: 8px 10px; margin-bottom: 8px; }
        .wte-item .hk { display: inline-grid; place-items: center; width: 18px; height: 18px; border-radius: 5px; font-size: 10px; font-weight: 700; background: var(--wte-soft); margin-right: 6px; }
        .wte-teacher { display: inline-flex; align-items: center; gap: 4px; margin: 6px 6px 0 0; padding: 4px 9px; border-radius: 8px; font-size: 12px; cursor: pointer; border: 1px solid var(--wte-line); }
        .wte-teacher:hover { border-color: #10b981; }
        .wte-teacher.on { color: #fff; border-color: transparent; }
        .wte-big { display: flex; width: 100%; align-items: center; gap: 10px; padding: 12px; border-radius: 12px; border: 1px solid var(--wte-line); margin-bottom: 10px; text-align: left; cursor: pointer; }
        .wte-big:hover { border-color: #10b981; }
        .wte-big.on { border-color: #10b981; background: rgba(16,185,129,.14); }
        .wte-ico { flex: 0 0 38px; height: 38px; display: grid; place-items: center; border-radius: 10px; background: rgba(16,185,129,.16); color: #10b981; font-weight: 700; font-size: 13px; }
        .wte-issue { display: block; width: 100%; text-align: left; padding: 7px 9px; border-radius: 8px; font-size: 12px; margin-bottom: 4px; border-left: 3px solid; }
        .wte-issue.bad { border-color: #ef4444; background: rgba(239,68,68,.08); }
        .wte-issue.warn { border-color: #f59e0b; background: rgba(245,158,11,.08); }
        .wte-issue:hover { filter: brightness(1.15); }
        .wte-menu { position: fixed; z-index: 65; overflow-y: auto; background: rgb(var(--c-elevated)); border: 1px solid var(--wte-line); border-radius: 12px; box-shadow: 0 16px 40px -12px rgba(0,0,0,.55); }
        .wte-menu-head { position: sticky; top: 0; display: flex; justify-content: space-between; align-items: center; padding: 8px 12px; font-size: 13px; background: rgb(var(--c-elevated)); border-bottom: 1px solid var(--wte-soft); z-index: 1; }
        .wte-opt { display: block; width: 100%; text-align: left; padding: 7px 12px 7px 10px; border-left: 3px solid transparent; border-bottom: 1px solid var(--wte-soft); font-size: 13px; cursor: pointer; }
        .wte-opt:hover { background: rgba(16,185,129,.12); }
        .wte-opt.st-ok { background: rgba(16,185,129,.06); }
        .wte-opt.st-warn { background: rgba(245,158,11,.06); }
        .wte-opt.st-bad { opacity: .55; }
        .wte-opt.st-bad:hover { background: rgba(239,68,68,.1); opacity: .8; }
        .wte-tip { position: fixed; z-index: 60; pointer-events: none; background: rgb(var(--c-elevated)); border: 1px solid var(--wte-line); border-radius: 10px; padding: 8px 10px; font-size: 12px; box-shadow: 0 10px 30px -10px rgba(0,0,0,.45); }
        .wte-tip .bad { color: #ef4444; } .wte-tip .warn { color: #f59e0b; } .wte-tip .good { color: #10b981; } .wte-tip .muted, .wte-tip .info-muted { color: rgb(var(--c-slate-500)); }
        .wte-toast { position: fixed; z-index: 70; left: 50%; bottom: 24px; transform: translateX(-50%); max-width: 640px; padding: 10px 16px; border-radius: 12px; font-size: 13px; color: #fff; box-shadow: 0 10px 30px -10px rgba(0,0,0,.5); }
        .wte-brush { display: inline-flex; align-items: center; gap: 8px; padding: 5px 10px; border-radius: 10px; font-size: 13px; font-weight: 500; }
        .wte-legend span.sw { display: inline-block; width: 12px; height: 12px; border-radius: 3px; vertical-align: -1px; margin-right: 4px; }
    </style>

    <div wire:ignore :class="day ? 'day1' : ''" class="wte-root" @mousemove="moveTip($event)">
        {{-- Шапка: название, неделя проверки, фильтры --}}
        <div class="wte-bar">
            <a href="{{ route('schedule.generate') }}" class="text-sm text-gray-500 hover:text-emerald-600">← Генерация</a>
            <input type="text" x-model="name" @change="saveMeta()" class="wte-input" style="font-weight:600; min-width:260px" title="Название шаблона">
            <label class="text-xs text-gray-500" style="display:inline-flex; align-items:center; gap:6px" title="По этой неделе берутся семестр групп, часы и отсутствия преподавателей">
                Неделя проверки
                <input type="date" x-model="week" @change="saveMeta()" class="wte-input">
            </label>
            <span class="text-sm text-gray-500">пар в шаблоне: <b x-text="total"></b></span>
            <span class="text-sm" x-show="badCount" style="color:#ef4444" x-text="'ошибок: ' + badCount"></span>
            <span class="text-sm" x-show="warnCount" style="color:#f59e0b" x-text="'предупреждений: ' + warnCount"></span>
            <span class="text-xs text-gray-400" x-show="busy > 0 || heatLoading">сохраняю / проверяю…</span>
            <span style="flex:1"></span>
            <span class="text-xs text-gray-500" x-show="brush && brush.type !== 'erase'">Esc — снять кисть · правый клик — очистить · Shift + клик — поставить в красную</span>
            <button type="button" class="wte-btn" @click="openAutoFill()" title="Автоматически расставить физкультуру и ин. язык">Расставить…</button>
            <button type="button" class="wte-btn" :class="brush && brush.type === 'erase' ? 'on' : ''" @click="toggleEraser()" title="E">⌫ Ластик</button>
        </div>
        <div class="wte-bar">
            <select x-model="dept" class="wte-input">
                <option value="">Все кафедры</option>
                <template x-for="d in departments" :key="d.id"><option :value="String(d.id)" x-text="d.name"></option></template>
            </select>
            <span style="display:inline-flex; gap:6px; align-items:center">
                <template x-for="c in courseList" :key="c">
                    <span class="wte-chip" :class="courses.includes(c) ? 'on' : ''" @click="courses = courses.includes(c) ? courses.filter(x => x !== c) : [...courses, c]" x-text="c + ' курс'"></span>
                </template>
            </span>
            <input type="search" x-model="search" placeholder="Группа…" class="wte-input" style="width:130px">
            <input type="search" x-model="lq" placeholder="Преподаватель или дисциплина…" class="wte-input" style="width:230px" title="Оставит группы, где он(а) стоит в шаблоне или есть по плану; подходящие пары — в рамке">
            <span class="text-xs" x-show="lqStats" style="color:#f59e0b" x-text="lqStats ? 'найдено: ' + lqStats.pairs + ' пар у ' + lqStats.groups + ' групп' + (lqStats.plan ? ' · ещё ' + lqStats.plan + ' групп — только по плану' : '') : ''"></span>
            <span style="display:inline-flex; gap:4px">
                <span class="wte-chip" :class="day === 0 ? 'on' : ''" @click="day = 0">Вся неделя</span>
                <template x-for="d in [1,2,3,4,5,6]" :key="d"><span class="wte-chip" :class="day === d ? 'on' : ''" @click="day = d" x-text="dayName(d)"></span></template>
            </span>
            <label class="text-xs text-gray-500" style="display:inline-flex; align-items:center; gap:6px; cursor:pointer"><input type="checkbox" x-model="showIssues"> проблемы</label>
            <span style="flex:1"></span>
            <template x-if="brush">
                <span class="wte-brush" :style="brush.type === 'disc' ? `background:hsla(${brush.hue},70%,50%,.18);border:1px solid hsl(${brush.hue},60%,48%)` : 'background:rgba(16,185,129,.14);border:1px solid #10b981'">
                    <span x-text="brush.type === 'erase' ? 'Ластик: клик по паре — убрать' : 'Кисть: ' + brush.label"></span>
                    <button type="button" @click="dropBrush()" class="text-gray-400 hover:text-red-500" title="Esc">✕</button>
                </span>
            </template>
            <span class="text-xs text-gray-500" x-show="!brush">Группа слева → дисциплина справа → клик по ячейкам (можно вести мышью вниз — сдвоенная пара)</span>
        </div>

        <div class="wte-body">
            {{-- Полотно --}}
            <div class="wte-canvas" @mouseleave="tip.show = false">
                <table class="wte-table">
                    <thead>
                        <tr>
                            <th class="gname">Группа</th>
                            <th class="pn" title="Номер пары">№</th>
                            <template x-for="d in shownDays" :key="'h' + d">
                                <th class="day" x-text="dayName(d)"></th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="r in rows" :key="r.g.id + '-' + r.s">
                            <tr :class="(r.first ? 'gstart ' : '') + (selGroup === r.g.id ? 'sel ' : '') + (outOfBrush(r.g.id) ? 'dim' : '')">
                                <template x-if="r.first">
                                    <td class="gname" :rowspan="r.n" @click="dropBrush(); selectGroup(r.g.id)">
                                        <div style="font-weight:700; font-size:13px" x-text="r.g.name"></div>
                                        <div class="text-gray-400" style="font-size:11px; margin-top:2px" x-text="r.g.course + ' курс · ' + r.g.shift + ' см'"></div>
                                        <div class="text-gray-400" style="font-size:11px" x-text="groupPairs(r.g.id) + ' пар в шаблоне'"></div>
                                    </td>
                                </template>
                                <td class="pn" x-text="r.s"></td>
                                <template x-for="d in shownDays" :key="r.g.id + '|' + d + '|' + r.s">
                                    <td class="wte-cell" :data-k="key(r.g.id, d, r.s)" :class="cellClass(r.g, d, r.s)" :style="cellStyle(r.g, d, r.s)"
                                        @mousedown.prevent="down($event, r.g, d, r.s)" @mouseenter="enter($event, r.g, d, r.s)" @mouseleave="tip.show = false"
                                        @contextmenu.prevent="cell(r.g.id, d, r.s) && erase(r.g, d, r.s)">
                                        <template x-if="cell(r.g.id, d, r.s)">
                                            <span class="in">
                                                <span class="d" x-text="cell(r.g.id, d, r.s)[0].dn || cell(r.g.id, d, r.s)[0].d"></span>
                                                <span class="t" x-text="cell(r.g.id, d, r.s).map(x => [x.t, x.r].filter(Boolean).join(', ')).join(' / ')"></span>
                                            </span>
                                        </template>
                                    </td>
                                </template>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <div x-show="visibleGroups.length === 0" class="text-center text-gray-400 py-10">Нет групп по фильтру</div>
            </div>

            {{-- Правая панель --}}
            <div class="wte-panel">
                <div class="wte-tabs">
                    <button type="button" :class="tab === 'group' ? 'on' : ''" @click="tab = 'group'">Группа</button>
                    <button type="button" :class="tab === 'special' ? 'on' : ''" @click="tab = 'special'">Кисти</button>
                    <button type="button" :class="tab === 'pe' ? 'on' : ''" @click="tab = 'pe'">Физ-ра</button>
                    <button type="button" :class="tab === 'issues' ? 'on' : ''" @click="tab = 'issues'" x-text="'Проблемы' + (issues.length ? ' (' + issues.length + ')' : '')"></button>
                </div>

                <div class="wte-scroll" x-show="tab === 'group'">
                    <template x-if="!selGroupObj">
                        <p class="text-sm text-gray-500">Нажмите на группу слева — здесь появятся её дисциплины текущего семестра с преподавателями.</p>
                    </template>
                    <template x-if="selGroupObj">
                        <div>
                            <div style="display:flex; align-items:baseline; justify-content:space-between; gap:8px; margin-bottom:10px">
                                <div>
                                    <div style="font-weight:700; font-size:15px" x-text="selGroupObj.name"></div>
                                    <div class="text-xs text-gray-500" x-text="selGroupObj.course + ' курс · ' + selGroupObj.shift + ' смена · ' + selGroupObj.department"></div>
                                </div>
                                <a :href="'{{ url('/groups') }}/' + selGroupObj.id" target="_blank" class="text-xs text-emerald-600 hover:underline">группа ↗</a>
                            </div>
                            <div x-show="panelLoading" class="text-sm text-gray-400">Загружаю…</div>
                            <template x-for="(item, idx) in regularItems" :key="item.id">
                                <div class="wte-item" :style="`border-left:3px solid hsl(${hue(item.id)},60%,48%)`">
                                    <div style="display:flex; justify-content:space-between; gap:8px">
                                        <div style="font-size:13px; font-weight:600; min-width:0">
                                            <span class="hk" x-show="idx < 9" x-text="idx + 1"></span><span x-text="item.short"></span>
                                            <div class="text-xs text-gray-400" style="font-weight:400" x-text="item.code + (item.name !== item.short ? ' · ' + item.name : '')"></div>
                                        </div>
                                        <div class="text-xs" style="text-align:right; white-space:nowrap"
                                            :style="item.placed > item.perWeek && item.perWeek > 0 ? 'color:#f59e0b' : (item.placed > 0 ? 'color:#10b981' : 'color:rgb(var(--c-slate-500))')"
                                            :title="'Осталось по плану ' + item.remaining + ' ч; при равномерном темпе нужно ≈' + item.perWeek + ' пар в неделю'">
                                            <div><b x-text="item.placed"></b> в шаблоне</div>
                                            <div x-text="'≈' + item.perWeek + ' в нед. · ' + item.remaining + ' ч'"></div>
                                        </div>
                                    </div>
                                    <div>
                                        <template x-for="t in item.teachers" :key="t.id + '-' + (t.subgroup_id || 0)">
                                            <span class="wte-teacher" :class="brush && brush.type === 'disc' && brush.discipline_id === item.id && brush.teacher_id === t.id ? 'on' : ''"
                                                :style="brush && brush.type === 'disc' && brush.discipline_id === item.id && brush.teacher_id === t.id ? `background:hsl(${hue(item.id)},60%,45%)` : ''"
                                                @click="pick(item, t)" :title="'Пар в шаблоне у преподавателя: ' + t.pairs">
                                                <span x-text="t.name"></span>
                                            <span class="text-xs" style="color:#f59e0b" x-show="t.days" x-text="'в шаблон: ' + t.days"></span><span class="text-gray-400" x-text="'· ' + t.pairs"></span>
                                            </span>
                                        </template>
                                        <span x-show="item.teachers.length === 0" class="text-xs" style="color:#f59e0b">нет преподавателя — <a href="{{ route('curriculum.index', ['tab' => 'stats']) }}" target="_blank" class="underline">назначить</a></span>
                                    </div>
                                </div>
                            </template>
                            <template x-if="specialItems.length">
                                <div class="text-xs text-gray-500" style="margin:12px 0 6px">
                                    <span x-text="specialItems.map(i => i.short + ' (' + i.placed + ' в шаблоне)').join(', ')"></span>
                                    — на вкладке <button type="button" class="underline text-emerald-600" @click="tab = 'special'">«Кисти»</button>
                                </div>
                            </template>
                            <div x-show="!panelLoading && panelItems.length === 0" class="text-sm text-gray-500">У группы нет дисциплин в семестре недели проверки (нет учебного плана?).</div>
                            <div style="display:flex; flex-wrap:wrap; gap:6px; margin-top:14px">
                                <template x-for="d in selGroupObj.days" :key="'c' + d">
                                    <button type="button" class="wte-chip" @click="clearGroup(d)" x-text="'очистить ' + dayName(d)"></button>
                                </template>
                                <button type="button" class="wte-chip" @click="clearGroup(0)" style="color:#ef4444">очистить неделю</button>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="wte-scroll" x-show="tab === 'special'">
                    <div style="margin-bottom:12px">
                        <div style="font-weight:600; font-size:13px; margin-bottom:6px">Преподаватель</div>
                        <input type="search" x-model="teacherQuery" placeholder="Фамилия…" class="wte-input" style="width:100%">
                        <template x-for="t in teacherMatches" :key="t.id">
                            <button type="button" class="wte-big" style="padding:7px 10px; margin:6px 0 0" :class="brush && brush.type === 'teacher' && brush.teacher_id === t.id ? 'on' : ''" @click="pickTeacher(t)">
                                <span style="font-weight:600" x-text="t.name"></span><span class="text-xs text-gray-500" x-text="t.dept"></span>
                            </button>
                        </template>
                        <p class="text-xs text-gray-500" style="margin-top:6px" x-show="brush && brush.type === 'teacher'"
                            x-text="'Подсвечены его группы (' + brushGroups.length + '). Клик по ячейке — его дисциплина у этой группы, которой в шаблоне меньше всего относительно плана.'"></p>
                    </div>
                    <p class="text-xs text-gray-500" style="margin-bottom:10px">Физкультура и ин. язык — кликайте по ячейкам любых групп. Преподаватель (у ин. языка — оба по подгруппам), кабинет или зал и корпус подтянутся сами.</p>
                    <button type="button" class="wte-big" :class="brush && brush.type === 'pe' ? 'on' : ''" @click="pickSpecial('pe')">
                        <span class="wte-ico">ФК</span>
                        <span><b>Физическая культура</b><br><span class="text-xs text-gray-500">подсказки и сводка — на вкладке «Физ-ра» · клавиша F</span></span>
                    </button>
                    <button type="button" class="wte-big" :class="brush && brush.type === 'lang' ? 'on' : ''" @click="pickSpecial('lang')">
                        <span class="wte-ico">ИЯ</span>
                        <span><b>Иностранный язык</b><br><span class="text-xs text-gray-500">сразу обе подгруппы с их преподавателями · клавиша L</span></span>
                    </button>
                    <p class="text-xs text-gray-500">Подсветка показывает, куда можно поставить в группах по текущему фильтру.</p>
                </div>

                <div class="wte-scroll" x-show="tab === 'pe'">
                    <button type="button" class="wte-big" :class="brush && brush.type === 'pe' ? 'on' : ''" @click="pickSpecial('pe')">
                        <span class="wte-ico">ФК</span>
                        <span><b>Кисть «Физкультура»</b><br><span class="text-xs text-gray-500">клик по паре любой группы — сразу сдвоенная (1–2, 3–4) · F</span></span>
                    </button>
                    <div style="display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin:4px 0 8px">
                        <span class="text-xs text-gray-500">Зал:</span>
                        <template x-for="o in [['', 'авто'], ['sk', 'спорткомплекс'], ['gym', 'свой корпус']]" :key="o[0]">
                            <button type="button" class="wte-chip" :class="pePlace === o[0] ? 'on' : ''" @click="pePlace = o[0]" x-text="o[1]"></button>
                        </template>
                        <label class="text-xs" style="display:inline-flex; gap:5px; align-items:center"><input type="checkbox" x-model="peDouble"> сдвоенно</label>
                    </div>
                    <div class="text-xs text-gray-500" style="line-height:1.45; margin-bottom:10px">
                        Наведите на ячейку — подсказка: кто ведёт, какой зал, кто ещё у преподавателя на этой паре («через неделю» — 2 группы чередуются, 3 — не успеет), его пары в другом корпусе в этот день, сколько часов физкультуры осталось, практика.
                        «Авто»: спорткомплекс, если у основного корпуса группы нет своего спортзала. Генератор ставит физкультуру из шаблона первой и строит день группы вокруг неё (корпус рядом со спорткомплексом); при чередовании — ту группу, что сильнее отстаёт по часам.
                    </div>

                    <div x-show="peLoading && !pe" class="text-xs text-gray-400">Считаю…</div>
                    <template x-if="pe">
                        <div>
                            <template x-if="pe.legacy > 0">
                                <div style="border:1px solid #f59e0b; border-radius:10px; padding:8px 10px; margin-bottom:10px; background:rgba(245,158,11,.08)">
                                    <div class="text-xs" x-text="'В прежнем «Расписании спорткомплекса» (Настройки) осталось ' + pe.legacy + ' отметок. Генератор берёт их, только если в шаблоне нет физкультуры в спорткомплексе.'"></div>
                                    <button type="button" class="wte-btn" style="margin-top:6px; font-size:12px" @click="importLegacy()">Перенести в этот шаблон</button>
                                </div>
                            </template>

                            <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:4px">
                                <b style="font-size:13px">Группы</b>
                                <span class="text-xs" :style="peMissing ? 'color:#f59e0b' : 'color:#10b981'" x-text="peMissing ? 'спорткомплекс без дня: ' + peMissing : 'у всех стоит ✓'"></span>
                            </div>
                            <div style="display:flex; gap:6px; margin-bottom:6px">
                                <input type="search" x-model="peQuery" placeholder="Группа или преподаватель…" class="wte-input" style="flex:1; font-size:12px; padding:4px 8px">
                                <label class="text-xs" style="display:inline-flex; gap:4px; align-items:center; white-space:nowrap"><input type="checkbox" x-model="peOnlyMissing"> без физры</label>
                            </div>
                            <div style="max-height:260px; overflow:auto; border:1px solid var(--wte-line); border-radius:10px">
                                <template x-for="g in peGroups" :key="g.id">
                                    <button type="button" @click="showGroup(g)" style="display:flex; justify-content:space-between; gap:6px; width:100%; text-align:left; padding:5px 8px; border-bottom:1px solid var(--wte-soft); font-size:12px">
                                        <span style="min-width:0"><b x-text="g.name"></b> <span class="text-gray-500" x-text="g.teacher + ' · ' + (g.place === 'sk' ? 'СК' : 'свой зал')"></span></span>
                                        <span style="white-space:nowrap" :style="g.cells.length ? 'color:#10b981' : (g.practice || g.place === 'gym' ? 'color:rgb(var(--c-slate-500))' : 'color:#f59e0b')"
                                            :title="!g.cells.length && g.place === 'gym' ? 'Свой спортзал в корпусе — генератор поставит физкультуру сам, если не задать в шаблоне' : ''"
                                            x-text="g.cells.length ? g.cells.join(', ') : (g.practice ? 'практика' : (g.place === 'gym' ? 'генератор сам' : 'нет'))"></span>
                                    </button>
                                </template>
                                <div x-show="!peGroups.length" class="text-xs text-gray-400" style="padding:8px">Нет групп по фильтру</div>
                            </div>
                            <p class="text-xs text-gray-500" style="margin:4px 0 10px">Клик по группе — показать её на полотне. Список учитывает фильтр кафедры и курса сверху.</p>

                            <b style="font-size:13px">Преподаватели физкультуры</b>
                            <template x-for="t in pe.teachers" :key="t.name">
                                <div style="border:1px solid var(--wte-line); border-radius:10px; padding:6px 8px; margin-top:6px; font-size:12px">
                                    <div style="display:flex; justify-content:space-between"><b x-text="t.name"></b><span class="text-gray-500" x-text="t.pairs + ' пар · ' + t.groups + ' гр.'"></span></div>
                                    <template x-for="c in t.conflicts" :key="c.cell">
                                        <div :style="c.bad ? 'color:#ef4444' : 'color:#d97706'" x-text="(c.bad ? '⚠ ' : '↻ ') + c.cell + ': ' + c.groups.join(', ') + (c.bad ? ' — не успеет' : ' — через неделю')"></div>
                                    </template>
                                    <div x-show="!t.conflicts.length" class="text-gray-500">на каждой паре одна группа</div>
                                </div>
                            </template>
                            <div x-show="!pe.teachers.length" class="text-xs text-gray-400" style="margin-top:4px">В шаблоне пока нет физкультуры</div>

                            <div style="display:flex; gap:6px; align-items:center; margin-top:12px">
                                <select x-model="peClearDay" class="wte-input" style="font-size:12px; padding:4px 8px">
                                    <option value="0">вся неделя</option>
                                    <template x-for="d in [1,2,3,4,5,6]" :key="d"><option :value="d" x-text="dayName(d)"></option></template>
                                </select>
                                <button type="button" class="wte-btn" style="font-size:12px; color:#ef4444" @click="clearPe()">Убрать физкультуру</button>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="wte-scroll" x-show="tab === 'issues'">
                    <p x-show="issues.length === 0" class="text-sm" style="color:#10b981">Проблем нет ✓</p>
                    <template x-for="(i, n) in issues" :key="n">
                        <button type="button" class="wte-issue" :class="i.level === 'bad' ? 'bad' : 'warn'" @click="goToIssue(i)" x-text="i.text"></button>
                    </template>
                    <p class="text-xs text-gray-500" style="margin-top:8px" x-show="issues.length">Шаблон — только часть недели: окна и «одна пара за день» генератор может дополнить, поэтому это предупреждения.</p>
                </div>
            </div>
        </div>

        {{-- Меню пустой ячейки --}}
        <div class="wte-menu" x-show="menu" x-cloak :style="menuStyle() + (menu && menu.busy ? ';opacity:.6;pointer-events:none' : '')" @click.outside="if (menu && Date.now() - menu.t > 400) menu = null" @mousedown.stop>
            <template x-if="menu">
                <div>
                    <div class="wte-menu-head">
                        <b x-text="menu.g.name + ' · ' + dayName(menu.d) + ', ' + menu.s + ' пара'"></b>
                        <button type="button" class="text-gray-400 hover:text-red-500" @click="menu = null">✕</button>
                    </div>
                    <div x-show="!menu.items" class="text-sm text-gray-400" style="padding:10px 12px">Минуту…</div>
                    <template x-if="menu.items && menu.items.length === 0">
                        <div class="text-sm text-gray-400" style="padding:10px 12px">У группы нет дисциплин с преподавателями в этом семестре</div>
                    </template>
                    <template x-for="(o, n) in (menu.items || [])" :key="n">
                        <button type="button" class="wte-opt" :class="'st-' + o.status" @click="choose(o, $event)"
                            :style="`border-left-color:hsl(${hue(o.did)},60%,48%)`">
                            <span style="display:flex; justify-content:space-between; gap:8px">
                                <span style="font-weight:600; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap" x-text="o.name"></span>
                                <span class="text-xs" style="white-space:nowrap" :style="o.placed >= o.perWeek ? 'color:rgb(var(--c-slate-500))' : 'color:#10b981'" x-text="o.placed + ' из ≈' + o.perWeek + ' в нед.'"></span>
                            </span>
                            <span class="text-xs text-gray-500" style="display:block" x-text="o.teacher"></span>
                            <template x-for="(m, i) in o.messages.slice(0, 2)" :key="i">
                                <span class="text-xs" style="display:block" :style="m.level === 'bad' ? 'color:#ef4444' : (m.level === 'good' ? 'color:#10b981' : 'color:#f59e0b')" x-text="m.text"></span>
                            </template>
                        </button>
                    </template>
                </div>
            </template>
        </div>

        {{-- Подсказка и сообщения --}}
        <div class="wte-tip" x-show="tip.show" x-cloak :style="tipStyle()">
            <div style="font-weight:600; margin-bottom:4px" x-text="tip.title"></div>
            <template x-for="(l, n) in tip.lines" :key="n"><div :class="l.level" x-text="l.text"></div></template>
        </div>
        <div class="wte-toast" x-show="toast" x-cloak x-transition
            :style="toast && toast.level === 'bad' ? 'background:#dc2626' : (toast && toast.level === 'warn' ? 'background:#d97706' : 'background:#059669')"
            x-text="toast ? toast.text : ''"></div>

        {{-- Окно «Расставить…»: что ставить и для каких преподавателей --}}
        <div x-show="af" x-cloak class="wte-af-overlay" @click.self="af = null" @keydown.escape.window="af = null">
            <template x-if="af">
                <div style="background:rgb(var(--c-elevated)); border:1px solid var(--wte-line); border-radius:14px; width:min(720px, 100%); max-height:88vh; display:flex; flex-direction:column; overflow:hidden">
                    <div style="padding:14px 18px; border-bottom:1px solid var(--wte-line)">
                        <div class="font-semibold">Расставить физкультуру и ин. язык</div>
                        <div class="text-xs text-gray-500 mt-1">Ставятся только группы, у которых этой пары в шаблоне ещё нет (или не хватает по часам), и только в ячейки без ошибок — по тем же правилам, что и кисть: «Корпус по дням», рабочие дни и пары, спорткомплекс, не больше 2 групп на одной паре у преподавателя. Физкультура — одна сдвоенная в неделю, ин. язык и предметы отмеченных — по часам плана. Если у преподавателя отмечены дни «в шаблон» — только в эти дни. Потом можно поправить руками.</div>
                    </div>
                    <div style="padding:12px 18px; display:flex; flex-wrap:wrap; gap:14px; align-items:center; border-bottom:1px solid var(--wte-line)">
                        <label class="wte-tgl"><input type="checkbox" x-model="af.kinds.pe"><span class="box"></span> Физкультура</label>
                        <label class="wte-tgl"><input type="checkbox" x-model="af.kinds.lang"><span class="box"></span> Иностранный язык</label>
                        <label class="wte-tgl amber" title="Преподаватели с галочкой «Ставить в шаблон в этот день» во вкладке «Преподаватели и корпуса» — все их предметы, только в отмеченные дни"><input type="checkbox" x-model="af.kinds.marked"><span class="box"></span> Отмеченные преподаватели</label>
                        <input type="text" x-model="af.q" placeholder="Преподаватель…" class="wte-input" style="flex:1; min-width:160px">
                    </div>
                    <div style="padding:12px 18px; overflow-y:auto; flex:1">
                        <div x-show="af.loading" class="text-sm text-gray-500">Загружаю…</div>
                        <template x-for="kind in ['pe', 'lang', 'marked']" :key="kind">
                            <div x-show="af.kinds[kind] && !af.loading" style="margin-bottom:14px">
                                <div style="display:flex; gap:10px; align-items:center; margin-bottom:6px">
                                    <b class="text-sm" x-text="{ pe: 'Физкультура', lang: 'Иностранный язык', marked: 'Отмеченные преподаватели (свои предметы)' }[kind]"></b>
                                    <button type="button" class="text-xs text-emerald-600 hover:underline" @click="afAll(kind, true)">все</button>
                                    <button type="button" class="text-xs text-gray-500 hover:underline" @click="afAll(kind, false)">никого</button>
                                </div>
                                <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(200px, 1fr)); gap:6px">
                                    <template x-for="t in afRows(kind)" :key="kind + t.id">
                                        <label class="wte-tcard">
                                            <input type="checkbox" x-model="af.sel[t.id]">
                                            <span class="box"></span>
                                            <span style="min-width:0">
                                                <span class="nm" x-text="t.name"></span>
                                                <span class="sub" :style="t.missing ? 'color:#f59e0b' : ''" x-text="(t.missing ? 'нет пары: ' + t.missing + ' из ' + t.groups : 'все ' + t.groups + ' стоят') + (t.days ? ' · дни: ' + t.days : '')"></span>
                                            </span>
                                        </label>
                                    </template>
                                    <div x-show="!afRows(kind).length" class="text-xs text-gray-500" style="grid-column:1/-1" x-text="kind === 'marked' ? 'Никто не отмечен: во вкладке «Преподаватели и корпуса» откройте день преподавателя и поставьте галочку «Ставить в шаблон в этот день»' : 'никого'"></div>
                                </div>
                            </div>
                        </template>
                        <template x-if="af.result">
                            <div class="text-sm" style="border-top:1px solid var(--wte-line); padding-top:10px">
                                <div><b x-text="'Расставлено пар: ' + af.result.placed"></b> <span x-text="'(групп: ' + af.result.groups + ')'"></span></div>
                                <template x-if="af.result.skipped.length">
                                    <div style="margin-top:6px">
                                        <div class="text-xs" style="color:#f59e0b" x-text="'Не встало (' + af.result.skipped.length + ') — поставьте кистью, Shift + клик — в красную:'"></div>
                                        <ul class="text-xs text-gray-500" style="margin-top:4px; max-height:160px; overflow-y:auto">
                                            <template x-for="line in af.result.skipped" :key="line"><li x-text="'• ' + line"></li></template>
                                        </ul>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                    <div style="padding:12px 18px; border-top:1px solid var(--wte-line); display:flex; gap:8px; justify-content:flex-end">
                        <button type="button" class="wte-btn" @click="af = null">Закрыть</button>
                        <button type="button" class="wte-btn on" :disabled="af.loading" @click="autoFillRun()" x-text="af.loading ? 'Расставляю…' : 'Расставить'"></button>
                    </div>
                </div>
            </template>
        </div>
    </div>
</div>
