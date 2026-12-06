<div class="agc" x-data="allGroupsCanvas()">
    {{-- Данные полотна (кириллица без экранирования, «<» экранирован) --}}
    <script type="application/json" x-ref="data">{!! json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <script>
        const AGC_DAYS = { 1: 'Пн', 2: 'Вт', 3: 'Ср', 4: 'Чт', 5: 'Пт', 6: 'Сб' };
        const AGC_TABS = { time: 'Время', teacher: 'Преподаватель', room: 'Кабинет', replace: 'Замена', why: 'Почему?' };
        function allGroupsCanvas() {
            return {
                groups: [], cells: {}, days: {}, practice: {}, bells: {},
                departments: [], week: '', weekLabel: '', weeks: [], version: null, total: 0, canEdit: false, viewUrl: null,
                isoDow: {},
                dept: '', courses: [], search: '', lq: '', day: 0,
                tip: { show: false, x: 0, y: 0, title: '', lines: [], status: '' },
                // Редактирование
                side: 'pair', panel: null, panelLoading: false, selOpt: null, busy: false,
                drag: null, heat: {}, heatLoading: false, press: null, pending: null, toast: null, toastTimer: null,
                prob: false, probData: { cells: {}, list: [], counts: { bad: 0, warn: 0 } }, probLoading: false,

                init() {
                    const p = JSON.parse(this.$refs.data.textContent);
                    Object.assign(this, {
                        groups: p.groups || [], cells: p.cells || {}, days: p.days || {}, practice: p.practice || {}, bells: p.bells || {},
                        departments: p.departments || [], week: p.week, weekLabel: p.weekLabel, weeks: p.weeks || [], version: p.version, total: p.total,
                        canEdit: !!p.canEdit, viewUrl: p.viewUrl,
                    });
                    for (const d in this.days) { this.isoDow[this.days[d].iso] = Number(d); }
                    try {
                        const s = JSON.parse(localStorage.getItem('agc.filters') || '{}');
                        this.dept = s.dept ?? ''; this.courses = s.courses ?? []; this.day = s.day ?? 0; this.prob = !!s.prob;
                    } catch (e) {}
                    this.$watch(() => JSON.stringify([this.dept, this.courses, this.day, this.prob]), () => {
                        try { localStorage.setItem('agc.filters', JSON.stringify({ dept: this.dept, courses: this.courses, day: this.day, prob: this.prob })); } catch (e) {}
                    });
                    if (this.prob) this.loadProblems();
                    // Отпустили вне ячейки — отменить перетаскивание (после обработчика ячейки).
                    window.addEventListener('mouseup', () => setTimeout(() => { if (this.drag) { this.cancelDrag(); this.tip.show = false; } else if (this.press) this.press = null; }, 0));
                },

                // ── Неделя ──
                goWeek(date) {
                    const u = new URL(window.location.href);
                    u.searchParams.set('week', date);
                    window.location.href = u.toString();
                },
                shiftWeek(n) {
                    const d = new Date(this.week + 'T00:00:00');
                    d.setDate(d.getDate() + 7 * n);
                    const pad = x => String(x).padStart(2, '0');
                    this.goWeek(d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()));
                },
                printUrl() {
                    const u = new URL(window.location.href);
                    u.searchParams.set('print', '1');
                    return u.toString();
                },
                manualUrl(gid) {
                    if (!this.viewUrl) return '#';
                    const u = new URL(this.viewUrl, window.location.origin);
                    u.searchParams.set('viewMode', 'group'); u.searchParams.set('viewId', gid); u.searchParams.set('weekStart', this.week);
                    return u.toString();
                },

                // ── Отображение ──
                get lqNorm() { return this.lq.trim().toLowerCase(); },
                get visibleGroups() {
                    const q = this.search.trim().toLowerCase();
                    return this.groups.filter(g => (this.dept === '' || String(g.department_id) === String(this.dept))
                        && (this.courses.length === 0 || this.courses.includes(g.course))
                        && (q === '' || g.name.toLowerCase().includes(q))
                        && (this.lqNorm === '' || this.groupHits(g.id) > 0));
                },
                get courseList() { return [...new Set(this.groups.map(g => g.course))].sort(); },
                get shownDays() { return this.day ? [this.day] : [1, 2, 3, 4, 5, 6]; },
                groupSlots(g) { return [...new Set(g.days.flatMap(d => g.slots[d] || []))].sort((a, b) => a - b); },
                get rows() { return this.visibleGroups.flatMap(g => { const sl = this.groupSlots(g); return sl.map((s, i) => ({ g, s, first: i === 0, n: sl.length })); }); },
                dayName(d) { return AGC_DAYS[d]; },
                tabName(t) { return AGC_TABS[t]; },
                key(g, d, s) { return g + '|' + d + '|' + s; },
                practiceInfo(g, d) {
                    const p = this.practice[g.id + '|' + d];
                    return typeof p === 'string' ? { label: p, pairs: 0, start: 1 } : p;
                },
                cell(g, d, s) {
                    const actual = this.cells[this.key(g, d, s)];
                    if (actual) return actual;
                    const p = this.practiceInfo(g, d);
                    if (p && !this.off(g, d, s) && s >= p.start && s < p.start + p.pairs) {
                        return [{ id: 0, d: p.label, dn: p.label, did: 0, t: 'требуется уточнение', r: '', lt: 'Практика', service: true }];
                    }
                    return null;
                },
                off(g, d, s) { return !g.days.includes(d) || !(g.slots[d] || []).includes(s); },
                hue(id) { return (id * 47) % 360; },
                groupPairs(gid) {
                    let n = 0;
                    for (const k in this.cells) {
                        if (k.startsWith(gid + '|') && this.cells[k].some(x => !x.service)) n++;
                    }
                    for (const k in this.practice) {
                        if (!k.startsWith(gid + '|')) continue;
                        const d = Number(k.split('|')[1]), p = this.practice[k];
                        for (let s = p.start; s < p.start + p.pairs; s++) {
                            if (!this.cells[this.key(gid, d, s)]) n++;
                        }
                    }
                    return n;
                },
                dayOff(g, d) { const p = this.practiceInfo(g, d); return (p && p.label) || (this.days[d] && this.days[d].off) || null; },
                // ключ MovePlanner «группа|Y-m-d|пара» → ключ полотна «группа|день|пара»
                toCanvasKey(k) { const [g, date, s] = k.split('|'); return this.isoDow[date] ? g + '|' + this.isoDow[date] + '|' + s : null; },
                cellHit(c) {
                    const q = this.lqNorm;
                    return !!c && q !== '' && c.some(x => (x.d + ' ' + x.dn + ' ' + x.t + ' ' + x.r).toLowerCase().includes(q));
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
                    return { pairs, groups: groups.size };
                },
                get probCells() {
                    const map = {};
                    if (!this.prob) return map;
                    for (const k in this.probData.cells || {}) { const ck = this.toCanvasKey(k); if (ck) map[ck] = this.probData.cells[k]; }
                    return map;
                },
                cellClass(g, d, s) {
                    const k = this.key(g.id, d, s), c = this.cells[k], cls = [];
                    if (this.off(g, d, s)) cls.push('off');
                    if (!c && this.dayOff(g, d)) cls.push('dayoff');
                    if (c && c.some(x => !x.service)) cls.push('filled');
                    if (c && c.every(x => x.service)) cls.push('practice-placeholder');
                    if (this.drag && this.drag.gid === g.id && this.heat[k]) cls.push('h-' + this.heat[k].status);
                    if (this.drag && this.drag.key === k) cls.push('dragging');
                    if (this.drag && this.drag.gid !== g.id) cls.push('dim');
                    if (this.probCells[k]) cls.push('i-' + this.probCells[k].status);
                    if (this.panel && this.panel.key === k) cls.push('sel');
                    if (this.lqNorm !== '' && c) cls.push(this.cellHit(c) ? 'hit' : 'nohit');
                    if (this.canEdit && !(c && c.every(x => x.service))) cls.push('editable');
                    return cls.join(' ');
                },
                cellStyle(g, d, s) {
                    const c = this.cell(g.id, d, s);
                    if (!c) return '';
                    if (c.every(x => x.service)) return 'background:repeating-linear-gradient(135deg,rgba(99,102,241,.10) 0 6px,rgba(99,102,241,.18) 6px 12px);border-left:3px dashed #818cf8';
                    const h = this.hue(c[0].did);
                    return c[0].dist
                        ? `background:repeating-linear-gradient(135deg,hsla(${h},70%,50%,.10) 0 6px,hsla(${h},70%,50%,.18) 6px 12px);border-left:3px dashed hsl(${h},60%,48%)`
                        : `background:hsla(${h},70%,50%,.16);border-left:3px solid hsl(${h},60%,48%)`;
                },
                cellSub(c) {
                    const t = [...new Set(c.map(x => x.t).filter(Boolean))].join(' / ');
                    const r = [...new Set(c.map(x => x.r).filter(Boolean))].join(' / ');
                    return [t, r].filter(Boolean).join(' · ');
                },
                bell(g, s) { return (this.bells[g.shift] || this.bells[1] || {})[s] || ''; },

                // ── Подсказка ──
                enter(e, g, d, s) {
                    const k = this.key(g.id, d, s), c = this.cell(g.id, d, s);
                    if (this.drag) {
                        this.drag.over = k;
                        const h = this.heat[k];
                        if (this.drag.gid !== g.id) { this.tip = { show: true, x: e.clientX, y: e.clientY, title: 'Пару можно перенести только внутри своей группы', lines: [], status: 'bad' }; return; }
                        if (!h) { this.tip = { show: true, x: e.clientX, y: e.clientY, title: this.heatLoading ? 'Проверяю варианты…' : 'Сюда нельзя', lines: [], status: '' }; return; }
                        const lines = (h.messages || []).map(m => ({ level: m.level, text: '• ' + m.text }));
                        if (h.status === 'ok' && !lines.length && h.action !== 'same') lines.push({ level: 'good', text: 'Можно ставить — нарушений нет' });
                        if (h.action === 'swap') lines.unshift({ level: 'info', text: 'Обмен местами с парой в этой ячейке' });
                        this.tip = { show: true, x: e.clientX, y: e.clientY, title: h.title, lines, status: h.status };
                        return;
                    }
                    const title = g.name + ' · ' + this.dayName(d) + ' ' + (this.days[d]?.date || '') + ', ' + s + ' пара' + (this.bell(g, s) ? ' (' + this.bell(g, s) + ')' : '');
                    let lines = [];
                    if (c) {
                        lines = c.every(x => x.service)
                            ? [{ level: 'warn', text: 'Практика: требуется уточнить преподавателя или кабинет' }]
                            : c.flatMap(x => [
                                { level: '', text: x.dn || x.d },
                                { level: 'muted', text: [x.t, x.r ? (x.dist ? 'дистанционно' : 'каб. ' + x.r) : '', x.sg, x.lt].filter(Boolean).join(' · ') },
                            ]);
                    } else if (this.dayOff(g, d)) {
                        lines = [{ level: 'warn', text: this.dayOff(g, d) }];
                    } else if (this.off(g, d, s)) {
                        lines = [{ level: 'muted', text: 'Не учебная пара группы' }];
                    } else {
                        lines = [{ level: 'muted', text: 'Окно — пары нет' + (this.canEdit ? ' · клик — добавить' : '') }];
                    }
                    const pr = this.probCells[k];
                    if (pr) lines = lines.concat(pr.messages.map(m => ({ level: m.level, text: '• ' + m.text })));
                    if (c && this.canEdit && !c.every(x => x.service)) lines.push({ level: 'muted', text: 'Клик — варианты · перетащите мышью — перенос' });
                    this.tip = { show: true, x: e.clientX, y: e.clientY, title, lines, status: pr ? pr.status : '' };
                },
                moveTip(e) {
                    if (this.tip.show) { this.tip.x = e.clientX; this.tip.y = e.clientY; }
                    if (this.drag) { this.drag.x = e.clientX; this.drag.y = e.clientY; }
                    if (this.press && !this.drag && (Math.abs(e.clientX - this.press.x) + Math.abs(e.clientY - this.press.y)) > 6) this.startDrag();
                },
                tipStyle() {
                    // При перетаскивании подсказка — под карточкой, чтобы не закрывать её.
                    const below = this.drag && this.drag.card ? this.drag.card.h - this.drag.card.dy + 10 : 16;
                    const w = 340, x = Math.min(this.tip.x + 16, window.innerWidth - w - 8), y = Math.min(this.tip.y + below, window.innerHeight - 180);
                    const border = { ok: '#10b981', warn: '#f59e0b', bad: '#ef4444' }[this.tip.status] || '';
                    return `left:${x}px;top:${y}px;max-width:${w}px` + (border ? `;border-color:${border}` : '');
                },
                say(text, level = 'info') {
                    this.toast = { text, level };
                    clearTimeout(this.toastTimer);
                    this.toastTimer = setTimeout(() => { this.toast = null; }, level === 'bad' ? 7000 : 4000);
                },

                // ── Мышь: клик / перетаскивание ──
                down(e, g, d, s) {
                    if (e.button !== 0 || !this.canEdit || this.busy) return;
                    const c = this.cell(g.id, d, s);
                    if (c && !c.every(x => x.service)) {
                        const r = e.currentTarget.getBoundingClientRect();
                        this.press = { x: e.clientX, y: e.clientY, id: c[0].id, gid: g.id, key: this.key(g.id, d, s),
                            card: { d: c[0].d + (c.length > 1 ? ' ×' + c.length : ''), t: this.cellSub(c), style: this.cellStyle(g, d, s), w: r.width, h: r.height, dx: e.clientX - r.left, dy: e.clientY - r.top } };
                    }
                },
                up(e, g, d, s) {
                    if (!this.canEdit) return;
                    const k = this.key(g.id, d, s);
                    const current = this.cell(g.id, d, s);
                    if (current && current.every(x => x.service)) { this.press = null; return; }
                    if (this.drag) {
                        const drag = this.drag; this.drag = null; this.press = null; this.tip.show = false;
                        if (drag.gid !== g.id || k === drag.key) { this.heat = {}; return; }
                        const h = this.heat[k];
                        this.commit(drag.id, this.days[d].iso, s, false);
                        return;
                    }
                    if (this.press && this.press.key === k) { this.press = null; this.openLesson(this.cell(g.id, d, s)[0].id, k); return; }
                    this.press = null;
                    if (!this.cell(g.id, d, s) && !this.off(g, d, s)) this.openAdd(g, d, s);
                },
                startDrag() {
                    const p = this.press;
                    this.drag = { id: p.id, gid: p.gid, key: p.key, over: null, card: p.card, x: p.x, y: p.y };
                    this.heat = {}; this.heatLoading = true;
                    this.$wire.moveHeatmap(p.id).then(res => {
                        if (!this.drag || this.drag.id !== p.id) return;
                        const map = {};
                        for (const k in res || {}) { const ck = this.toCanvasKey(k); if (ck) map[ck] = res[k]; }
                        this.heat = map; this.heatLoading = false;
                    }).catch(() => { this.heatLoading = false; });
                },
                ghostStatus() {
                    if (!this.drag || !this.drag.over) return '';
                    if (this.drag.over.split('|')[0] !== String(this.drag.gid)) return 'bad';
                    const h = this.heat[this.drag.over];
                    return h ? (h.action === 'same' ? '' : h.status) : '';
                },
                ghostStyle() {
                    if (!this.drag || !this.drag.card) return 'display:none';
                    const c = this.drag.card;
                    const border = { ok: '#10b981', warn: '#f59e0b', bad: '#ef4444' }[this.ghostStatus()] || '#38bdf8';
                    return `left:${this.drag.x - c.dx}px;top:${this.drag.y - c.dy}px;width:${c.w}px;height:${c.h}px;outline:2px solid ${border}`;
                },
                cancelDrag() { this.drag = null; this.press = null; this.heat = {}; },
                commit(id, date, slot, confirmed) {
                    this.busy = true; this.pending = null;
                    this.$wire.applyPlannedMove(id, date, slot, confirmed).then(res => this.afterChange(res, () => this.commit(id, date, slot, true))).finally(() => { this.busy = false; this.heat = {}; });
                },
                afterChange(res, confirmFn = null) {
                    if (!res) return false;
                    if (res.needConfirm) { this.pending = { title: res.title, messages: res.messages || [], go: confirmFn }; return false; }
                    if (!res.ok) { this.say('Так нельзя: ' + (res.title || '') + ' — ' + (res.messages || []).filter(m => m.level === 'bad').map(m => m.text).join('; '), 'bad'); return false; }
                    if (res.cells) { this.cells = res.cells; this.total = res.total; }
                    this.say('Готово: ' + (res.title || 'изменено') + ((res.messages || []).length ? ' · ' + res.messages.length + ' замечаний' : ''), (res.status === 'warn') ? 'warn' : 'info');
                    if (this.prob) this.loadProblems();
                    return true;
                },

                // ── Панель пары / добавления ──
                openLesson(id, key, tab = null) {
                    this.side = 'pair'; this.selOpt = null; this.panelLoading = true;
                    const t = tab || (this.panel && this.panel.mode === 'lesson' ? this.panel.tab : 'time');
                    this.panel = { mode: 'lesson', id, key, tab: t, lesson: this.panel && this.panel.id === id ? this.panel.lesson : null, options: [], why: [] };
                    this.$wire.lessonPanel(id, t).then(res => {
                        if (!this.panel || this.panel.id !== id) return;
                        Object.assign(this.panel, { lesson: res.lesson, tab: res.tab, options: res.options || [], why: res.why || [] });
                    }).finally(() => { this.panelLoading = false; });
                },
                openAdd(g, d, s) {
                    this.side = 'pair'; this.selOpt = null; this.panelLoading = true;
                    const key = this.key(g.id, d, s);
                    this.panel = { mode: 'add', key, gid: g.id, date: this.days[d].iso, slot: s, add: { group: g.name, title: this.dayName(d) + ' ' + this.days[d].date + ', ' + s + ' пара' }, options: [] };
                    this.$wire.addPanel(g.id, this.days[d].iso, s).then(res => {
                        if (!this.panel || this.panel.key !== key) return;
                        if (res.error) { this.panel.error = res.error; return; }
                        this.panel.options = res.options || [];
                    }).finally(() => { this.panelLoading = false; });
                },
                closePanel() { this.panel = null; this.selOpt = null; },
                optLabel(o) { return o.label || o.title || ''; },
                isPick() { return this.panel && (this.panel.mode === 'add' || this.panel.tab === 'replace'); },
                applyOpt(i, confirmed = false) {
                    const o = this.panel.options[i];
                    if (!o) return;
                    this.busy = true;
                    const req = this.panel.mode === 'add'
                        ? this.$wire.applyAdd(this.panel.gid, this.panel.date, this.panel.slot, o, confirmed)
                        : this.$wire.applyLessonOption(this.panel.id, this.panel.tab, o, confirmed);
                    req.then(res => { if (this.afterChange(res, () => this.applyOpt(i, true))) this.closePanel(); }).finally(() => { this.busy = false; });
                },
                removeLesson() {
                    if (!this.panel || !confirm('Удалить пару?' + (this.panel.lesson && this.panel.lesson.published ? ' Расписание опубликовано — пара будет отменена с записью в журнал замен.' : ''))) return;
                    this.busy = true;
                    this.$wire.removeLesson(this.panel.id).then(res => { if (this.afterChange(res)) this.closePanel(); }).finally(() => { this.busy = false; });
                },

                // ── Проблемы ──
                toggleProb() { this.prob = !this.prob; if (this.prob) { this.loadProblems(); this.side = 'problems'; } },
                loadProblems() {
                    this.probLoading = true;
                    this.$wire.problems().then(res => { this.probData = res || { cells: {}, list: [], counts: { bad: 0, warn: 0 } }; }).finally(() => { this.probLoading = false; });
                },
                goProblem(p) {
                    const ck = this.toCanvasKey(p.key);
                    if (!ck) return;
                    const [g, d] = ck.split('|');
                    const group = this.groups.find(x => String(x.id) === g);
                    if (group && !this.visibleGroups.includes(group)) { this.dept = ''; this.courses = []; this.search = ''; this.lq = ''; }
                    if (this.day && String(this.day) !== d) this.day = 0;
                    this.$nextTick(() => {
                        const el = document.querySelector(`[data-k="${ck}"]`);
                        if (el) { el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'smooth' }); el.classList.add('flash'); setTimeout(() => el.classList.remove('flash'), 1600); }
                    });
                },
            };
        }
    </script>

    <style>
        .agc { --agc-line: rgb(var(--c-slate-200) / .9); --agc-soft: rgb(var(--c-slate-200) / .35); color: rgb(var(--c-ink)); }
        .agc-root { display: flex; flex-direction: column; height: 100vh; padding: 10px 14px; box-sizing: border-box; }
        .agc-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin-bottom: 8px; }
        .agc-input { border: 1px solid var(--agc-line); background: rgb(var(--c-surface)); border-radius: 10px; padding: 6px 10px; font-size: 13px; color: inherit; }
        .agc-chip { border: 1px solid var(--agc-line); border-radius: 999px; padding: 3px 10px; font-size: 12px; cursor: pointer; user-select: none; background: rgb(var(--c-surface)); }
        .agc-chip.on { border-color: #10b981; background: rgba(16,185,129,.14); color: #10b981; }
        .agc-chip.warn.on { border-color: #f59e0b; background: rgba(245,158,11,.14); color: #f59e0b; }
        .agc-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--agc-line); border-radius: 10px; padding: 6px 11px; font-size: 13px; background: rgb(var(--c-surface)); cursor: pointer; color: inherit; }
        .agc-btn:hover { border-color: #10b981; }
        .agc-body { display: flex; gap: 12px; align-items: stretch; flex: 1 1 auto; min-height: 0; }
        .agc-canvas { position: relative; flex: 1 1 auto; min-width: 0; min-height: 0; overflow: auto; border: 1px solid var(--agc-line); border-radius: 14px; background: rgb(var(--c-surface)); user-select: none; }
        .agc-side { width: 360px; flex-shrink: 0; display: flex; flex-direction: column; border: 1px solid var(--agc-line); border-radius: 14px; background: rgb(var(--c-surface)); overflow: hidden; }
        .agc-tabs { display: flex; border-bottom: 1px solid var(--agc-line); }
        .agc-tabs button { flex: 1; padding: 10px 6px; font-size: 13px; color: rgb(var(--c-slate-500)); border-bottom: 2px solid transparent; }
        .agc-tabs button.on { color: #10b981; border-bottom-color: #10b981; font-weight: 600; }
        .agc-side-body { flex: 1; overflow-y: auto; padding: 12px; }
        .agc-subtabs { display: flex; gap: 2px; padding: 3px; border-radius: 10px; background: rgb(var(--c-slate-200) / .35); margin: 8px 0; }
        .agc-subtabs button { flex: 1; padding: 5px 4px; border-radius: 8px; font-size: 11.5px; color: rgb(var(--c-slate-500)); }
        .agc-subtabs button.on { background: rgb(var(--c-elevated)); color: inherit; font-weight: 600; }
        .agc-opt { border: 1px solid var(--agc-line); border-radius: 10px; padding: 8px 10px; margin-bottom: 6px; font-size: 12px; cursor: pointer; transition: border-color .15s, background .15s; }
        .agc-opt:hover { border-color: rgba(56,189,248,.7); background: rgba(56,189,248,.06); }
        .agc-opt.sel { border-color: #38bdf8; background: rgba(56,189,248,.1); }
        .agc-opt.rec { border-color: rgba(16,185,129,.6); background: rgba(16,185,129,.07); }
        .agc-opt[data-status="bad"] { opacity: .65; cursor: not-allowed; }
        .agc-opt .dot { width: 8px; height: 8px; border-radius: 999px; display: inline-block; flex-shrink: 0; }
        .agc-msg.bad { color: #f87171; } .agc-msg.warn { color: #fbbf24; } .agc-msg.good { color: #34d399; }
        .agc-table { border-collapse: separate; border-spacing: 0; font-size: 12px; width: 100%; table-layout: fixed; }
        .agc-table th, .agc-table td { padding: 0 !important; }
        .agc-table td.gname { padding: 6px 8px !important; }
        .agc-table thead th { position: sticky; top: 0; z-index: 3; height: 34px; background: rgb(var(--c-elevated)) !important; font-weight: 600; text-align: center; color: rgb(var(--c-slate-500)) !important; font-size: 12px !important; border-bottom: 1px solid var(--agc-line); }
        .agc-table th.gname, .agc-table td.gname { position: sticky; left: 0; z-index: 2; background: rgb(var(--c-surface)); width: 120px; border-right: 1px solid var(--agc-soft); text-align: left; vertical-align: top; }
        .agc-table th.pn, .agc-table td.pn { position: sticky; left: 120px; z-index: 2; background: rgb(var(--c-surface)); width: 30px; text-align: center; color: rgb(var(--c-slate-500)); font-size: 11px; font-weight: 600; border-right: 1px solid var(--agc-line); border-bottom: 1px solid var(--agc-soft); }
        .agc-table thead th.gname, .agc-table thead th.pn { z-index: 4; background: rgb(var(--c-elevated)) !important; padding-left: 8px !important; }
        .agc-table th.day { min-width: 150px; border-left: 1px solid var(--agc-line); line-height: 1.15; }
        .agc-table th.day .dt { display: block; font-size: 10px; font-weight: 500; }
        .agc-table th.day .off { display: block; font-size: 10px; color: #f59e0b; font-weight: 500; }
        .agc-table tr.gstart td { border-top: 2px solid var(--agc-line); }
        .agc-cell { height: 44px; border-bottom: 1px solid var(--agc-soft); border-left: 1px solid var(--agc-line); vertical-align: top; position: relative; }
        .agc-cell.editable { cursor: pointer; }
        .agc-cell.editable.filled { cursor: grab; }
        .agc-cell.off { background: repeating-linear-gradient(135deg, transparent 0 5px, rgb(var(--c-slate-200) / .35) 5px 6px); cursor: default; }
        .agc-cell .in { display: flex; flex-direction: column; justify-content: center; padding: 2px 7px; line-height: 1.25; overflow: hidden; height: 44px; box-sizing: border-box; }
        .agc-cell .d { display: block; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .agc-cell .t { display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: rgb(var(--c-slate-500)); font-size: 11px; }
        .agc-cell.dayoff { background: rgba(245,158,11,.08); }
        .agc-cell.dayoff .lbl { display: flex; align-items: center; height: 44px; padding: 0 7px; font-size: 11px; color: #f59e0b; }
        .agc-cell.hit { box-shadow: inset 0 0 0 2px #f59e0b; }
        .agc-cell.nohit .in { opacity: .3; }
        .agc-cell.h-ok { background: rgba(16,185,129,.28) !important; }
        .agc-cell.h-warn { background: rgba(245,158,11,.3) !important; }
        .agc-cell.h-bad { background: rgba(239,68,68,.16) !important; }
        .agc-cell.dragging { opacity: .45; outline: 2px dashed #38bdf8; outline-offset: -2px; }
        .agc-cell.dim { opacity: .45; }
        .agc-cell.i-bad { box-shadow: inset 0 0 0 2px #ef4444; }
        .agc-cell.i-warn { box-shadow: inset 0 0 0 2px rgba(245,158,11,.8); }
        .agc-cell.sel { box-shadow: inset 0 0 0 2px #38bdf8; }
        .agc-cell.flash { animation: agcflash 1.6s ease; }
        @keyframes agcflash { 0%, 60% { box-shadow: inset 0 0 0 3px #38bdf8; } 100% { box-shadow: none; } }
        .agc-ghost { position: fixed; z-index: 65; pointer-events: none; border-radius: 6px; font-size: 12px; transform: rotate(-2deg) scale(1.03); box-shadow: 0 14px 30px -8px rgba(0,0,0,.6); background-color: rgb(var(--c-elevated)); overflow: hidden; }
        .agc-ghost .gi { display: flex; flex-direction: column; justify-content: center; height: 100%; padding: 2px 7px; line-height: 1.25; box-sizing: border-box; }
        .agc-ghost .d { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .agc-ghost .t { font-size: 11px; color: rgb(var(--c-slate-500)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .agc-root.dragging-on, .agc-root.dragging-on * { cursor: grabbing !important; }
        .agc-tip { position: fixed; z-index: 60; pointer-events: none; background: rgb(var(--c-elevated)); border: 1px solid var(--agc-line); border-radius: 10px; padding: 8px 10px; font-size: 12px; box-shadow: 0 10px 30px -10px rgba(0,0,0,.45); }
        .agc-tip .warn { color: #f59e0b; } .agc-tip .bad { color: #ef4444; } .agc-tip .good { color: #10b981; } .agc-tip .info { color: #38bdf8; } .agc-tip .muted { color: rgb(var(--c-slate-500)); }
        .agc-toast { position: fixed; z-index: 70; left: 50%; bottom: 24px; transform: translateX(-50%); max-width: 680px; padding: 10px 16px; border-radius: 12px; font-size: 13px; color: #fff; box-shadow: 0 10px 30px -10px rgba(0,0,0,.5); }
        .agc-modal { position: fixed; inset: 0; z-index: 80; background: rgba(0,0,0,.55); display: flex; align-items: center; justify-content: center; padding: 16px; }
        [x-cloak] { display: none !important; }
    </style>

    <div wire:ignore class="agc-root" :class="drag ? 'dragging-on' : ''" @mousemove="moveTip($event)" @keydown.escape.window="cancelDrag(); pending = null">
        <div class="agc-bar">
            <a href="{{ $payload['viewUrl'] ?? route('schedule.index') }}" class="text-sm text-gray-500 hover:text-emerald-600">← К расписанию</a>
            <span style="font-weight:700; font-size:15px">Все группы</span>
            <span class="text-sm text-gray-500" x-show="version" x-text="version ? version.name : ''"></span>
            <span class="text-xs" x-show="version && version.status === 'published'" style="color:#f59e0b">опубликовано — изменения записываются как замены</span>
            <span style="flex:1"></span>
            <button type="button" class="agc-btn" @click="shiftWeek(-1)" title="Предыдущая неделя">‹</button>
            <template x-if="weeks.length">
                <select class="agc-input" :value="week" @change="goWeek($event.target.value)">
                    <template x-for="w in weeks" :key="w.value"><option :value="w.value" :selected="w.value === week" x-text="w.label"></option></template>
                </select>
            </template>
            <template x-if="!weeks.length">
                <input type="date" class="agc-input" :value="week" @change="$event.target.value && goWeek($event.target.value)" title="Любой день недели">
            </template>
            <span class="text-sm text-gray-500" x-text="weekLabel"></span>
            <button type="button" class="agc-btn" @click="shiftWeek(1)" title="Следующая неделя">›</button>
            <a :href="printUrl()" class="agc-btn" title="Прежний бумажный вид: все группы таблицами по кафедрам">Печать</a>
        </div>
        <div class="agc-bar">
            <select x-model="dept" class="agc-input">
                <option value="">Все кафедры</option>
                <template x-for="d in departments" :key="d.id"><option :value="String(d.id)" x-text="d.name"></option></template>
            </select>
            <span style="display:inline-flex; gap:6px; align-items:center">
                <template x-for="c in courseList" :key="c">
                    <span class="agc-chip" :class="courses.includes(c) ? 'on' : ''" @click="courses = courses.includes(c) ? courses.filter(x => x !== c) : [...courses, c]" x-text="c + ' курс'"></span>
                </template>
            </span>
            <input type="search" x-model="search" placeholder="Группа…" class="agc-input" style="width:130px">
            <input type="search" x-model="lq" placeholder="Преподаватель, дисциплина или кабинет…" class="agc-input" style="width:260px" title="Оставит группы с такими парами; подходящие пары — в рамке">
            <span class="text-xs" x-show="lqStats" style="color:#f59e0b" x-text="lqStats ? 'найдено: ' + lqStats.pairs + ' пар у ' + lqStats.groups + ' групп' : ''"></span>
            <span style="display:inline-flex; gap:4px">
                <span class="agc-chip" :class="day === 0 ? 'on' : ''" @click="day = 0">Вся неделя</span>
                <template x-for="d in [1,2,3,4,5,6]" :key="d"><span class="agc-chip" :class="day === d ? 'on' : ''" @click="day = d" x-text="dayName(d)"></span></template>
            </span>
            <span class="agc-chip warn" :class="prob ? 'on' : ''" @click="toggleProb()" title="Ошибки и предупреждения недели: красная рамка — ошибка, жёлтая — предупреждение">
                Проблемы<span x-show="prob && !probLoading" x-text="' · ' + probData.counts.bad + ' / ' + probData.counts.warn"></span><span x-show="probLoading"> …</span>
            </span>
            <span style="flex:1"></span>
            <span class="text-xs text-gray-500" x-text="'групп: ' + visibleGroups.length + ' · пар за неделю: ' + total"></span>
        </div>

        <div class="agc-body">
            <div class="agc-canvas" @mouseleave="tip.show = false">
                <table class="agc-table">
                    <thead>
                        <tr>
                            <th class="gname">Группа</th>
                            <th class="pn" title="Номер пары">№</th>
                            <template x-for="d in shownDays" :key="'h' + d">
                                <th class="day">
                                    <span x-text="dayName(d)"></span>
                                    <span class="dt" x-text="days[d] ? days[d].date : ''"></span>
                                    <span class="off" x-show="days[d] && days[d].off" x-text="days[d] ? days[d].off : ''"></span>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="r in rows" :key="r.g.id + '-' + r.s">
                            <tr :class="r.first ? 'gstart' : ''">
                                <template x-if="r.first">
                                    <td class="gname" :rowspan="r.n">
                                        <div style="font-weight:700; font-size:13px" x-text="r.g.name"></div>
                                        <div class="text-gray-400" style="font-size:11px; margin-top:2px" x-text="r.g.course + ' курс · ' + r.g.shift + ' см'"></div>
                                        <div class="text-gray-400" style="font-size:11px" x-text="groupPairs(r.g.id) + ' пар за неделю'"></div>
                                    </td>
                                </template>
                                <td class="pn" x-text="r.s" :title="bell(r.g, r.s)"></td>
                                <template x-for="d in shownDays" :key="r.g.id + '-' + r.s + '-' + d">
                                    <td class="agc-cell" :data-k="key(r.g.id, d, r.s)" :class="cellClass(r.g, d, r.s)" :style="cellStyle(r.g, d, r.s)"
                                        @mousedown.prevent="down($event, r.g, d, r.s)" @mouseup="up($event, r.g, d, r.s)"
                                        @mouseenter="enter($event, r.g, d, r.s)" @mouseleave="tip.show = false">
                                        <template x-if="cell(r.g.id, d, r.s)">
                                            <div class="in">
                                                <span class="d" x-text="cell(r.g.id, d, r.s)[0].d + (cell(r.g.id, d, r.s).length > 1 ? ' ×' + cell(r.g.id, d, r.s).length : '')"></span>
                                                <span class="t" x-text="cellSub(cell(r.g.id, d, r.s))"></span>
                                            </div>
                                        </template>
                                        <template x-if="!cell(r.g.id, d, r.s) && dayOff(r.g, d) && r.first">
                                            <div class="lbl" x-text="dayOff(r.g, d)"></div>
                                        </template>
                                    </td>
                                </template>
                            </tr>
                        </template>
                        <tr x-show="!rows.length"><td colspan="8" class="text-sm text-gray-500" style="padding:30px !important; text-align:center">Нет групп под фильтр</td></tr>
                    </tbody>
                </table>
            </div>

            {{-- Правая панель: пара (варианты) и проблемы --}}
            <div class="agc-side" x-show="canEdit" x-cloak>
                <div class="agc-tabs">
                    <button type="button" :class="side === 'pair' ? 'on' : ''" @click="side = 'pair'">Пара</button>
                    <button type="button" :class="side === 'problems' ? 'on' : ''" @click="side = 'problems'; if (!prob) toggleProb()">
                        Проблемы<span x-show="prob" x-text="' (' + (probData.counts.bad + probData.counts.warn) + ')'"></span>
                    </button>
                </div>
                <div class="agc-side-body">
                    {{-- Пара / добавление --}}
                    <div x-show="side === 'pair'">
                        <template x-if="!panel">
                            <div class="text-sm text-gray-500" style="line-height:1.5">
                                Нажмите на пару — здесь появятся варианты: перенести на другое время, сменить преподавателя или кабинет, заменить дисциплину, «почему здесь».<br><br>
                                Нажмите на пустую ячейку — подбор, что можно поставить.<br><br>
                                Пару можно перетащить мышью: ячейки группы подсветятся зелёным / жёлтым / красным, при наведении — причина.
                            </div>
                        </template>
                        <template x-if="panel">
                            <div>
                                <div style="display:flex; justify-content:space-between; gap:8px; align-items:flex-start">
                                    <div style="min-width:0">
                                        <template x-if="panel.mode === 'add'">
                                            <div><div class="font-semibold">Добавить пару</div><div class="text-xs text-gray-500" x-text="panel.add.group + ' · ' + panel.add.title + ' — что можно поставить'"></div></div>
                                        </template>
                                        <template x-if="panel.mode === 'lesson'">
                                            <div>
                                                <div class="font-semibold" x-text="panel.lesson ? panel.lesson.discipline : '…'"></div>
                                                <div class="text-xs text-gray-500" x-show="panel.lesson" x-text="panel.lesson ? [panel.lesson.group, panel.lesson.when, panel.lesson.teacher, panel.lesson.room].join(' · ') : ''"></div>
                                            </div>
                                        </template>
                                    </div>
                                    <button type="button" class="text-gray-400 hover:text-red-500" @click="closePanel()">✕</button>
                                </div>
                                <template x-if="panel.mode === 'lesson'">
                                    <div class="agc-subtabs">
                                        <template x-for="t in ['time', 'teacher', 'room', 'replace', 'why']" :key="t">
                                            <button type="button" :class="panel.tab === t ? 'on' : ''" @click="openLesson(panel.id, panel.key, t)" x-text="tabName(t)"></button>
                                        </template>
                                    </div>
                                </template>
                                <div class="text-xs text-gray-500" x-show="panelLoading" style="margin:8px 0">Проверяю варианты…</div>
                                <div class="text-xs" x-show="panel.error" style="color:#f87171; margin:8px 0" x-text="panel.error"></div>

                                <template x-if="!panelLoading && panel.mode === 'lesson' && panel.tab === 'why'">
                                    <div style="font-size:12px">
                                        <template x-for="(sec, si) in panel.why" :key="si">
                                            <div style="margin-bottom:10px">
                                                <div class="text-gray-500" style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.04em; margin-bottom:3px" x-text="sec.title"></div>
                                                <template x-for="(it, ii) in sec.items" :key="ii">
                                                    <div class="agc-msg" :class="it.level" style="display:flex; gap:6px"><span x-text="{ bad: '✕', warn: '!', good: '✓' }[it.level] || '•'"></span><span x-text="it.text"></span></div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <template x-if="!panelLoading && !(panel.mode === 'lesson' && panel.tab === 'why')">
                                    <div style="margin-top:8px">
                                        <template x-for="(o, i) in panel.options" :key="(panel.tab || 'add') + i">
                                            <div>
                                                <div x-show="isPick() && i === 0 && o.recommended" style="font-size:11px; font-weight:600; color:#34d399; margin:4px 0">РЕКОМЕНДОВАНО</div>
                                                <div x-show="isPick() && !o.recommended && (i === 0 || panel.options[i - 1].recommended)" class="text-gray-500" style="font-size:11px; font-weight:600; margin:10px 0 4px">ВСЕ ДИСЦИПЛИНЫ ГРУППЫ</div>
                                                <div class="agc-opt" :class="(selOpt === i ? 'sel ' : '') + (isPick() && o.recommended && selOpt !== i ? 'rec' : '')" :data-status="o.status"
                                                    @click="selOpt = i" @dblclick="applyOpt(i)">
                                                    <div style="display:flex; align-items:center; gap:8px">
                                                        <span class="dot" :style="'background:' + ({ ok: '#10b981', warn: '#f59e0b', bad: '#ef4444' }[o.status] || '#71717a')"></span>
                                                        <span style="font-weight:600" x-text="optLabel(o)"></span>
                                                        <span x-show="o.action === 'swap'" style="color:#38bdf8">обмен</span>
                                                        <span x-show="o.hint && !isPick()" class="text-gray-500" style="margin-left:auto" x-text="o.hint"></span>
                                                    </div>
                                                    <div x-show="o.hint && isPick()" class="text-gray-500" style="padding-left:16px" x-text="o.hint"></div>
                                                    <div x-show="isPick() && o.recommended && o.why && o.why.length" style="padding-left:16px; color:#34d399" x-text="'Почему: ' + (o.why || []).join('; ')"></div>
                                                    <template x-if="selOpt === i || o.status !== 'ok'">
                                                        <div style="padding-left:16px">
                                                            <template x-for="(m, mi) in (o.messages || [])" :key="mi"><div class="agc-msg" :class="m.level" x-text="'• ' + m.text"></div></template>
                                                        </div>
                                                    </template>
                                                    <template x-if="selOpt === i">
                                                        <button type="button" @click.stop="applyOpt(i)" :disabled="busy"
                                                            style="margin-top:8px; width:100%; padding:6px; border-radius:8px; color:#fff; font-weight:600; font-size:12px"
                                                            :style="'background:' + (o.status === 'warn' ? '#d97706' : (o.status === 'bad' ? '#52525b' : '#059669'))"
                                                            x-text="(o.status === 'warn' || o.status === 'bad') ? 'Подтвердить и применить' : (panel.mode === 'add' ? 'Добавить' : (panel.tab === 'replace' ? 'Заменить' : 'Применить'))"></button>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <div x-show="!panel.options.length && !panel.error" class="text-xs text-gray-500" style="text-align:center; padding:16px 0"
                                            x-text="panel.mode === 'add' ? 'У группы нет дисциплин с назначенными преподавателями в этом семестре' : ({ time: 'Свободных мест для переноса на этой неделе нет', teacher: 'Других преподавателей этой дисциплины нет', room: 'Других свободных кабинетов в этом корпусе нет (или пара «д/о» / физкультура)', replace: 'Заменить нечем (физкультура и пары по подгруппам не заменяются)' })[panel.tab]"></div>
                                    </div>
                                </template>

                                <div style="display:flex; justify-content:space-between; margin-top:10px; font-size:12px">
                                    <a :href="manualUrl(panel.mode === 'add' ? panel.gid : (panel.lesson ? panel.lesson.group_id : ''))" class="text-gray-500 hover:text-emerald-600" style="text-decoration:underline">Редактировать вручную</a>
                                    <button type="button" x-show="panel.mode === 'lesson'" @click="removeLesson()" style="color:#f87171">Удалить</button>
                                </div>
                                <div class="text-gray-500" style="font-size:11px; margin-top:8px">Нажмите на вариант, затем «Применить» (или двойной клик по варианту).</div>
                            </div>
                        </template>
                    </div>

                    {{-- Проблемы --}}
                    <div x-show="side === 'problems'">
                        <div class="text-xs text-gray-500" x-show="probLoading">Проверяю неделю…</div>
                        <div x-show="!probLoading && prob" style="font-size:12px">
                            <div style="margin-bottom:8px"><span style="color:#ef4444" x-text="'ошибок: ' + probData.counts.bad"></span> · <span style="color:#f59e0b" x-text="'предупреждений: ' + probData.counts.warn"></span></div>
                            <template x-for="(p, i) in probData.list" :key="i">
                                <div class="agc-opt" @click="goProblem(p)" style="cursor:pointer">
                                    <div class="agc-msg" :class="p.level" x-text="(p.level === 'bad' ? '✕ ' : '! ') + p.text"></div>
                                </div>
                            </template>
                            <div x-show="!probData.list.length" class="text-gray-500" style="padding:16px 0; text-align:center">Проблем на этой неделе нет</div>
                        </div>
                        <div x-show="!prob" class="text-xs text-gray-500">Включите «Проблемы» — ошибки и предупреждения недели обведутся на полотне и появятся здесь списком.</div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Карточка пары за курсором при перетаскивании --}}
        <div class="agc-ghost" x-show="drag && drag.card" x-cloak :style="ghostStyle()">
            <div class="gi" :style="drag && drag.card ? drag.card.style : ''">
                <span class="d" x-text="drag && drag.card ? drag.card.d : ''"></span>
                <span class="t" x-text="drag && drag.card ? drag.card.t : ''"></span>
            </div>
        </div>

        <div class="agc-tip" x-show="tip.show" x-cloak :style="tipStyle()">
            <div style="font-weight:600; margin-bottom:4px" x-text="tip.title"></div>
            <template x-for="(l, n) in tip.lines" :key="n"><div :class="l.level" x-text="l.text"></div></template>
        </div>

        <div class="agc-modal" x-show="pending" x-cloak>
            <template x-if="pending">
                    <div style="width:min(460px, 100%); background:rgb(var(--c-elevated)); border:1px solid #ef4444; border-radius:14px; padding:18px; font-size:13px">
                    <div class="font-semibold" x-text="pending.title"></div>
                    <div style="color:#fca5a5; margin:6px 0">Изменение нарушает одно или несколько ограничений. Уверены, что хотите применить его?</div>
                    <template x-for="(m, i) in pending.messages" :key="i"><div class="agc-msg" :class="m.level" x-text="'• ' + m.text"></div></template>
                    <div style="display:flex; gap:8px; justify-content:flex-end; margin-top:14px">
                        <button type="button" class="agc-btn" @click="pending = null">Отмена</button>
                        <button type="button" class="agc-btn" style="background:#dc2626; border-color:#dc2626; color:#fff; font-weight:600" @click="pending.go && pending.go()">Подтвердить и применить</button>
                    </div>
                </div>
            </template>
        </div>

        <div class="agc-toast" x-show="toast" x-cloak :style="'background:' + (toast ? ({ bad: '#b91c1c', warn: '#b45309' }[toast.level] || '#047857') : '')">
            <span x-text="toast ? toast.text : ''"></span>
        </div>
    </div>
</div>
