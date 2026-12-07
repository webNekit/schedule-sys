@php
    $palette = ['#10b981', '#6366f1', '#f59e0b', '#0ea5e9', '#f43f5e', '#8b5cf6', '#14b8a6', '#f97316'];
    $data = [
        'buildings' => array_map(fn ($b, $i) => $b + ['color' => $palette[$i % count($palette)]], $buildings, array_keys($buildings)),
        'free' => $free,
        'departments' => $departments->map(fn ($d) => ['id' => $d->id, 'name' => $d->short_name ?: $d->name])->values(),
    ];
@endphp
<div class="bt" x-data="buildingTeachers()" @keydown.escape.window="closeAll()"
    @click.window="if (!$event.target.closest('.bt-menu') && !$event.target.closest('.bt-chip') && !$event.target.closest('.bt-selbar')) menu.open = false">
    {{-- Данные для Alpine: обновляются при каждом ответе сервера. --}}
    <script type="application/json" x-ref="data">@json($data)</script>

    <style>
        .bt { --bt-card:#fff; --bt-border:var(--color-gray-200, #d4d4d8); --bt-muted:var(--color-gray-400, #71717a); --bt-text:var(--color-gray-900, #0f0f11); --bt-hover:var(--color-gray-100, #e4e4e7); --bt-head:var(--color-gray-50, #f4f4f5); --bt-input:var(--color-gray-50, #f4f4f5); --bt-input-border:var(--color-gray-300, #a1a1aa); }
        .dark .bt { --bt-card:var(--color-gray-800, #18181b); --bt-border:var(--color-gray-700, #27272a); --bt-text:#fff; --bt-hover:var(--color-gray-700, #27272a); --bt-head:color-mix(in srgb, var(--color-gray-700, #27272a) 50%, transparent); --bt-input:var(--color-gray-700, #27272a); --bt-input-border:var(--color-gray-600, #3f3f46); }
        .bt-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(420px, 1fr)); gap:14px; align-items:start; }
        @media (max-width: 640px) { .bt-grid { grid-template-columns:1fr; } }
        .bt-card { background:var(--bt-card); border:1px solid var(--bt-border); border-radius:12px; overflow:hidden; transition:box-shadow .2s, border-color .2s; }
        .bt-card.is-drop { border-color:var(--c); box-shadow:0 0 0 3px color-mix(in srgb, var(--c) 35%, transparent); }
        .bt-card.is-hl { border-color:var(--c); box-shadow:0 0 0 2px color-mix(in srgb, var(--c) 40%, transparent); }
        .bt-head { display:flex; align-items:center; gap:10px; padding:12px 14px; background:var(--bt-head); border-bottom:1px solid var(--bt-border); }
        .bt-avatar { width:30px; height:30px; flex-shrink:0; border-radius:8px; display:flex; align-items:center; justify-content:center; background:color-mix(in srgb, var(--c) 16%, transparent); color:var(--c); }
        .bt-head h3 { font-size:15px; font-weight:600; color:var(--bt-text); }
        .bt-count { font-size:12px; padding:2px 8px; border-radius:999px; background:color-mix(in srgb, var(--c) 15%, transparent); color:var(--c); }
        .bt-body { padding:12px 14px 14px; display:flex; flex-wrap:wrap; gap:6px; min-height:56px; align-content:flex-start; }
        .bt-empty { font-size:13px; color:var(--bt-muted); font-style:italic; padding:6px 0; }
        .bt-chip { display:inline-flex; align-items:center; gap:6px; padding:4px 10px 4px 8px; border-radius:999px; border:1px solid var(--bt-border); background:var(--bt-card); font-size:13px; color:var(--bt-text); cursor:grab; user-select:none; transition:background .15s, border-color .15s, opacity .15s; }
        .bt-chip:hover { background:var(--bt-hover); }
        .bt-chip .dot { width:8px; height:8px; border-radius:999px; background:var(--c); flex-shrink:0; }
        .bt-chip .star { color:#f59e0b; font-size:12px; }
        .bt-chip .dept { font-size:11px; color:var(--bt-muted); max-width:130px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .bt-chip .rooms { font-size:10px; padding:0 5px; border-radius:6px; background:var(--bt-hover); color:var(--bt-muted); }
        .bt-chip.is-sel { border-color:var(--c); background:color-mix(in srgb, var(--c) 16%, var(--bt-card)); }
        .bt-chip.is-match { border-color:#f59e0b; background:color-mix(in srgb, #f59e0b 18%, var(--bt-card)); }
        .bt-chip.is-dim { opacity:.3; }
        .bt-chip.is-drag { opacity:.4; }
        .bt-btn { display:inline-flex; align-items:center; gap:6px; padding:5px 11px; border-radius:9px; font-size:13px; font-weight:500; border:1px solid var(--bt-border); background:var(--bt-card); color:var(--bt-text); cursor:pointer; }
        .bt-btn:hover { background:var(--bt-hover); }
        .bt-btn.primary { background:#059669; border-color:#059669; color:#fff; }
        .bt-btn.primary:disabled { opacity:.5; cursor:not-allowed; }
        .bt-input { width:100%; border-radius:8px; border:1px solid var(--bt-input-border); background:var(--bt-input); color:var(--bt-text); padding:7px 11px; font-size:14px; }
        .bt-menu { position:fixed; z-index:60; width:280px; max-height:70vh; overflow:auto; background:var(--bt-card); border:1px solid var(--bt-border); border-radius:12px; box-shadow:0 12px 32px rgba(0,0,0,.25); padding:6px; color:var(--bt-text); }
        .bt-menu .cap { font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:var(--bt-muted); padding:8px 10px 3px; }
        .bt-menu button, .bt-menu a { display:flex; width:100%; align-items:center; gap:8px; text-align:left; padding:6px 10px; border-radius:8px; font-size:13px; }
        .bt-menu button:hover, .bt-menu a:hover { background:var(--bt-hover); }
        .bt-modal-bg { position:fixed; inset:0; z-index:50; background:rgba(0,0,0,.5); display:flex; align-items:center; justify-content:center; padding:16px; }
        .bt-modal { background:var(--bt-card); color:var(--bt-text); border:1px solid var(--bt-border); border-radius:16px; width:100%; max-width:720px; height:min(720px, calc(100vh - 32px)); display:flex; flex-direction:column; box-shadow:0 24px 60px rgba(0,0,0,.35); }
        .bt-row { display:flex; align-items:center; gap:10px; padding:7px 10px; border-radius:9px; cursor:pointer; font-size:14px; }
        .bt-row:hover { background:var(--bt-hover); }
        .bt-tag { font-size:11px; color:var(--bt-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .bt-seg { display:inline-flex; border:1px solid var(--bt-border); border-radius:9px; overflow:hidden; flex-shrink:0; }
        .bt-seg button { padding:4px 9px; font-size:12px; color:var(--bt-muted); border-left:1px solid var(--bt-border); }
        .bt-seg button:first-child { border-left:0; }
        .bt-seg button:hover { background:var(--bt-hover); }
        .bt-seg button.on { color:var(--bt-text); background:var(--bt-hover); font-weight:600; }
        .bt-seg button.on.pref { background:#059669; color:#fff; }
        .bt-seg button.on.can { background:color-mix(in srgb, #0ea5e9 30%, transparent); color:var(--bt-text); }
        .bt-selbar { position:sticky; bottom:12px; z-index:40; margin-top:12px; }
        .bt-dropbar { position:fixed; left:50%; bottom:18px; transform:translateX(-50%); z-index:70; display:flex; flex-wrap:wrap; align-items:center; justify-content:center; gap:8px; max-width:calc(100vw - 32px); padding:10px 14px; border-radius:16px; background:var(--bt-card); border:1px solid var(--bt-border); box-shadow:0 16px 40px rgba(0,0,0,.35); }
        .bt-drop { padding:10px 16px; border-radius:12px; font-size:14px; font-weight:600; border:2px dashed var(--c); color:var(--c); background:color-mix(in srgb, var(--c) 8%, transparent); }
        .bt-drop.is-drop { background:color-mix(in srgb, var(--c) 28%, transparent); }
    </style>

    <div wire:ignore>
        <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; margin-bottom:12px">
            <input type="search" x-model="q" placeholder="Найти преподавателя — подсветится в корпусах" class="bt-input" style="flex:1 1 260px; width:auto">
            <select x-model="dept" class="bt-input" style="flex:0 1 240px; width:auto">
                <option value="">Все кафедры</option>
                <template x-for="d in data.departments" :key="d.id"><option :value="String(d.id)" x-text="d.name"></option></template>
            </select>
            <button type="button" class="bt-btn" @click="openAdd(data.buildings[0]?.id ?? 0)">Распределить преподавателей</button>
        </div>
        <p class="text-xs text-gray-500 dark:text-gray-400" style="margin-bottom:12px">
            Перетащите преподавателя на другой корпус — переведётся; с зажатым Alt (⌥) — добавится ещё один корпус. Клик — меню, Ctrl/⌘ + клик — выбрать нескольких.
            ★ — основной корпус. Номера рядом — аудитории преподавателя (жирным — предпочитаемые); клик по ним — изменить. При уходе из корпуса его аудитории в нём снимаются.
        </p>
    </div>

    @if ($notice)
        <div class="p-3 mb-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300 flex items-start justify-between gap-3" wire:key="bt-notice-{{ md5($notice) }}">
            <span>✓ {{ $notice }}</span>
            <button type="button" wire:click="$set('notice', null)" class="opacity-60 hover:opacity-100">✕</button>
        </div>
    @endif

    <div wire:ignore>
        <div class="bt-grid">
            <template x-for="b in cards" :key="b.id">
                <div class="bt-card" :id="'bt-' + b.id" :style="`--c:${b.color}`"
                    :class="{ 'is-drop': dropId === b.id, 'is-hl': hl === b.id || hasMatch(b) }"
                    @dragover.prevent="dropId = b.id" @dragleave="if (!$el.contains($event.relatedTarget)) dropId = null" @drop.prevent="drop($event, b.id)">
                    <div class="bt-head">
                        <div class="bt-avatar">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                        </div>
                        <div style="flex:1; min-width:0">
                            <div style="display:flex; align-items:center; gap:8px">
                                <h3 x-text="b.name"></h3>
                                <span class="bt-count" x-text="countLabel(b)"></span>
                            </div>
                            <p class="bt-tag" x-text="b.id ? 'Генератор ставит этих преподавателей только в разрешённые им корпуса' : 'Корпуса не заданы — генератор ставит в любой корпус'"></p>
                        </div>
                        <button type="button" class="bt-btn" style="padding:4px 9px; font-size:12px" @click="openAdd(b.id)" x-show="b.id">+ Добавить</button>
                    </div>
                    <div class="bt-body">
                        <template x-for="t in visible(b)" :key="b.id + '-' + t.id">
                            <span class="bt-chip" draggable="true"
                                :class="{ 'is-sel': isSel(t.id, b.id), 'is-match': isMatch(t), 'is-dim': q.trim() !== '' && !isMatch(t), 'is-drag': dragging(t.id, b.id) }"
                                :title="t.name + (t.dept ? ' · ' + t.dept : '') + (t.primary ? ' — основной корпус' : '')"
                                @click="chipClick($event, t, b)" @dragstart="dragStart($event, t, b)" @dragend="dragEnd()">
                                <span class="dot"></span>
                                <span x-text="t.name"></span>
                                <span class="star" x-show="t.primary">★</span>
                                <span class="rooms" x-show="(t.pref || []).length + (t.can || []).length" title="Аудитории: предпочитаемые (жирным) · возможные" @click.stop="openRooms(t.id, b.id)" style="cursor:pointer">
                                    <b x-text="roomNumbers(b, t.pref)"></b><span x-show="(t.can || []).length" x-text="((t.pref || []).length ? ' · ' : '') + roomNumbers(b, t.can)"></span>
                                </span>
                                <span class="dept" x-show="t.dept" x-text="t.dept"></span>
                            </span>
                        </template>
                        <p class="bt-empty" x-show="!visible(b).length" x-text="b.teachers.length ? 'Нет преподавателей выбранной кафедры' : 'Пусто — перетащите сюда преподавателей или нажмите «Добавить»'"></p>
                    </div>
                </div>
            </template>
        </div>

        {{-- Во время перетаскивания: корпуса внизу экрана — не нужно листать к нужной карточке --}}
        <div class="bt-dropbar" x-show="drag.length" x-cloak>
            <span class="text-xs" style="color:var(--bt-muted)">Перетащите сюда · с Alt (⌥) — добавить корпус</span>
            <template x-for="b in cards" :key="'d' + b.id">
                <span class="bt-drop" :style="`--c:${b.color}`" :class="{ 'is-drop': dropId === 'bar' + b.id }"
                    @dragover.prevent="dropId = 'bar' + b.id" @dragleave="dropId = null" @drop.prevent="drop($event, b.id)" x-text="b.name"></span>
            </template>
        </div>

        {{-- Панель выбора --}}
        <div class="bt-selbar" x-show="selected.length" x-cloak x-transition>
            <div class="mx-auto w-fit flex items-center gap-3 px-4 py-2.5 rounded-2xl shadow-xl bg-gray-900 text-white dark:bg-white dark:text-gray-900 text-sm">
                <span>Выбрано: <b x-text="selected.length"></b></span>
                <button type="button" class="px-3 py-1 rounded-lg" style="background:rgba(127,127,127,.25)" @click="openMenuAt($event, null, null)">Действия…</button>
                <button type="button" class="opacity-70 hover:opacity-100" @click="selected = []">Снять</button>
            </div>
        </div>

        {{-- Меню --}}
        <div class="bt-menu" x-show="menu.open" x-cloak x-transition.opacity :style="`left:${menu.x}px; top:${menu.y}px`">
            <p class="px-2.5 pt-1 pb-1 text-xs" style="color:var(--bt-muted)" x-text="menuTitle()"></p>
            <div class="cap">Перевести в</div>
            <template x-for="b in data.buildings" :key="'m' + b.id">
                <button type="button" @click="act('move', b.id)" x-show="!menuItems().every(i => i.b === b.id)">
                    <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="`background:${b.color}`"></span><span class="flex-1 truncate" x-text="b.name"></span>
                </button>
            </template>
            <button type="button" @click="act('move', 0)" x-show="!menuItems().every(i => i.b === 0)">
                <span class="w-2.5 h-2.5 rounded-full shrink-0 bg-gray-400"></span><span class="flex-1">Без корпуса (любой)</span>
            </button>
            <template x-if="menuItems().some(i => i.b !== 0) || menuItems().length">
                <div>
                    <div class="cap">Добавить также в</div>
                    <template x-for="b in data.buildings" :key="'a' + b.id">
                        <button type="button" @click="act('add', b.id)" x-show="menuItems().some(i => !inBuilding(i.t, b.id))">
                            <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="`background:${b.color}`"></span><span class="flex-1 truncate" x-text="b.name"></span>
                        </button>
                    </template>
                </div>
            </template>
            <div style="border-top:1px solid var(--bt-border); margin-top:4px; padding-top:4px">
                <button type="button" x-show="menuSingle() && menuSingle().b" @click="menu.open = false; openRooms(menuSingle().t, menuSingle().b)">▦ Аудитории в этом корпусе…</button>
                <button type="button" x-show="menuSingle() && menuSingle().b && !teacherIn(menuSingle().t, menuSingle().b)?.primary" @click="act('primary', menuSingle().b)">★ Сделать этот корпус основным</button>
                <button type="button" x-show="menuItems().some(i => i.b)" @click="act('remove', null)" style="color:#dc2626" x-text="menuSingle() ? 'Убрать из «' + bName(menuSingle().b) + '»' : 'Убрать из их корпусов'"></button>
                <a x-show="menuSingle()" :href="menuSingle() ? `{{ url('/teachers') }}/${menuSingle().t}` : '#'" class="text-indigo-500">Карточка преподавателя →</a>
            </div>
        </div>

        {{-- Аудитории преподавателя в корпусе: предпочитаемая (1) / возможная (2) --}}
        <template x-teleport="body">
            <div class="bt bt-modal-bg" x-show="rooms.open" x-cloak x-transition.opacity @mousedown.self="rooms.open = false">
                <div class="bt-modal" style="max-width:640px">
                    <div class="p-5 pb-3 flex items-start gap-3">
                        <div class="flex-1">
                            <h2 class="text-lg font-semibold" x-text="rooms.teacher + ' — ' + bName(rooms.b)"></h2>
                            <p class="text-sm" style="color:var(--bt-muted)">Предпочитаемая — сюда генератор и доработка ставят преподавателя в первую очередь. Возможная — если предпочитаемая занята.</p>
                        </div>
                        <button type="button" class="opacity-60 hover:opacity-100" @click="rooms.open = false">✕</button>
                    </div>
                    <div class="px-5" style="display:flex; gap:8px; align-items:center">
                        <input type="search" x-model="rooms.q" placeholder="Номер или название аудитории…" class="bt-input" style="flex:1">
                        <span class="text-xs" style="color:var(--bt-muted); white-space:nowrap" x-text="`★ ${rooms.pref.length} · ${rooms.can.length}`"></span>
                    </div>
                    <div class="px-3 py-2 overflow-auto flex-1 min-h-0">
                        <template x-for="r in roomList()" :key="r.id">
                            <div class="bt-row" style="cursor:default">
                                <span style="flex:0 0 56px; font-weight:600" x-text="r.number"></span>
                                <span style="flex:1 1 auto; min-width:0; overflow:hidden">
                                    <span class="bt-tag" style="display:block" x-text="[r.name, r.type].filter(Boolean).join(' · ') + (r.active ? '' : ' · не используется')"></span>
                                    <span class="bt-tag" style="display:block" x-show="others(r).length" x-text="'Уже: ' + others(r).join(', ')"></span>
                                </span>
                                <span class="bt-seg">
                                    <button type="button" :class="roomState(r.id) === 'pref' ? 'on pref' : ''" @click="setRoom(r.id, 'pref')" title="Приоритет 1">Предпочитаемая</button>
                                    <button type="button" :class="roomState(r.id) === 'can' ? 'on can' : ''" @click="setRoom(r.id, 'can')" title="Приоритет 2">Возможная</button>
                                    <button type="button" :class="roomState(r.id) === '' ? 'on' : ''" @click="setRoom(r.id, '')">—</button>
                                </span>
                            </div>
                        </template>
                        <p x-show="!roomList().length" class="text-center text-sm py-10" style="color:var(--bt-muted)">В корпусе нет аудиторий</p>
                    </div>
                    <div class="p-5 pt-3" style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid var(--bt-border)">
                        <button type="button" class="bt-btn" @click="rooms.open = false">Отмена</button>
                        <button type="button" class="bt-btn primary" @click="saveRooms()">Сохранить</button>
                    </div>
                </div>
            </div>
        </template>

        {{-- Распределить / добавить --}}
        <template x-teleport="body">
            <div class="bt bt-modal-bg" x-show="add.open" x-cloak x-transition.opacity @mousedown.self="add.open = false">
                <div class="bt-modal">
                    <div class="p-5 pb-3 flex items-start gap-3">
                        <div class="flex-1">
                            <h2 class="text-lg font-semibold">Преподаватели в корпус</h2>
                            <p class="text-sm" style="color:var(--bt-muted)">Отметьте преподавателей, выберите корпус и что сделать.</p>
                        </div>
                        <button type="button" class="opacity-60 hover:opacity-100" @click="add.open = false">✕</button>
                    </div>
                    <div class="px-5" style="display:flex; flex-wrap:wrap; gap:8px">
                        <input type="search" x-model="add.q" x-ref="addSearch" placeholder="Поиск по фамилии…" class="bt-input" style="flex:1 1 200px; width:auto">
                        <select x-model="add.dept" class="bt-input" style="flex:0 1 190px; width:auto">
                            <option value="">Все кафедры</option>
                            <template x-for="d in data.departments" :key="d.id"><option :value="String(d.id)" x-text="d.name"></option></template>
                        </select>
                        <select x-model="add.from" class="bt-input" style="flex:0 1 190px; width:auto">
                            <option value="">Где угодно</option>
                            <template x-for="b in data.buildings" :key="b.id"><option :value="String(b.id)" x-text="'Сейчас: ' + b.name"></option></template>
                            <option value="0">Без корпуса</option>
                        </select>
                    </div>
                    <div class="px-5 pt-2 flex items-center gap-3 text-xs" style="color:var(--bt-muted)">
                        <span x-text="`Показано: ${addList().length}`"></span>
                        <button type="button" class="text-indigo-500 hover:underline" @click="addList().forEach(t => add.ids.includes(t.id) || add.ids.push(t.id))">Отметить всех показанных</button>
                        <button type="button" class="hover:underline" x-show="add.ids.length" @click="add.ids = []">Снять отметки</button>
                    </div>
                    <div class="px-3 py-2 overflow-auto flex-1 min-h-0">
                        <template x-for="t in addList()" :key="t.id">
                            <label class="bt-row">
                                <input type="checkbox" :checked="add.ids.includes(t.id)" @change="add.ids = add.ids.includes(t.id) ? add.ids.filter(x => x !== t.id) : [...add.ids, t.id]" class="rounded border-gray-300 dark:border-gray-600">
                                <span class="flex-1 min-w-0 truncate" x-text="t.name"></span>
                                <span class="bt-tag" style="width:120px" x-text="t.dept"></span>
                                <span class="bt-tag" style="width:200px; text-align:right" x-text="whereLabel(t.id)"></span>
                            </label>
                        </template>
                        <p x-show="!addList().length" class="text-center text-sm py-10" style="color:var(--bt-muted)">Никого не найдено</p>
                    </div>
                    <div class="p-5 pt-3" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; border-top:1px solid var(--bt-border)">
                        <select x-model.number="add.target" class="bt-input" style="flex:1 1 200px; width:auto">
                            <template x-for="b in data.buildings" :key="b.id"><option :value="b.id" x-text="b.name" :selected="b.id === add.target"></option></template>
                        </select>
                        <label class="text-sm" style="display:inline-flex; gap:6px; align-items:center"><input type="radio" value="add" x-model="add.mode"> добавить корпус</label>
                        <label class="text-sm" style="display:inline-flex; gap:6px; align-items:center" title="Остальные корпуса у них уберутся"><input type="radio" value="move" x-model="add.mode"> только этот корпус</label>
                        <button type="button" class="bt-btn primary" :disabled="!add.ids.length" @click="submitAdd()" x-text="add.ids.length ? `Готово (${add.ids.length})` : 'Готово'"></button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</div>

@script
<script>
    Alpine.data('buildingTeachers', () => ({
        q: '', dept: '', selected: [], drag: [], dropId: null, hl: null,
        menu: { open: false, x: 0, y: 0, items: [] },
        add: { open: false, q: '', dept: '', from: '', ids: [], target: 0, mode: 'add' },
        rooms: { open: false, t: null, b: null, teacher: '', q: '', pref: [], can: [], order: [] },
        rev: 0, _raw: null, _data: { buildings: [], free: [], departments: [] },
        get data() {
            this.rev;
            const raw = this.$refs.data?.textContent ?? '';
            if (raw !== this._raw) { this._raw = raw; try { this._data = JSON.parse(raw); } catch (e) {} }
            return this._data;
        },
        get cards() { return [...this.data.buildings, { id: 0, name: 'Без корпуса', color: '#71717a', teachers: this.data.free }]; },
        init() {
            this._unhook = Livewire.hook('morphed', ({ component }) => { if (component.id === this.$wire.id) { this.rev++; this.flashCard(this.$wire.highlightId); } });
        },
        destroy() { this._unhook?.(); },
        flashCard(id) {
            if (id === null || id === undefined) return;
            this.hl = id;
            this.$nextTick(() => document.getElementById('bt-' + id)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }));
            setTimeout(() => { if (this.hl === id) this.hl = null; }, 2500);
        },

        // ---- отображение и поиск
        norm(s) { return (s || '').toLowerCase().replace(/ё/g, 'е').trim(); },
        isMatch(t) { const q = this.norm(this.q); return q !== '' && this.norm(t.search).includes(q); },
        hasMatch(b) { return this.q.trim() !== '' && b.teachers.some(t => this.isMatch(t)); },
        visible(b) { return this.dept === '' ? b.teachers : b.teachers.filter(t => String(t.dept_id) === String(this.dept)); },
        countLabel(b) { const v = this.visible(b).length; return this.dept === '' ? String(b.teachers.length) : `${v} из ${b.teachers.length}`; },
        bName(id) { return id ? (this.data.buildings.find(b => b.id === id)?.name ?? '') : 'Без корпуса'; },
        teacherIn(teacherId, buildingId) { return (this.cards.find(b => b.id === buildingId)?.teachers || []).find(t => t.id === teacherId); },
        inBuilding(teacherId, buildingId) { return !!this.teacherIn(teacherId, buildingId); },
        allTeachers() {
            const map = new Map();
            this.cards.forEach(b => b.teachers.forEach(t => { if (!map.has(t.id)) map.set(t.id, t); }));
            return [...map.values()].sort((a, b) => a.search.localeCompare(b.search));
        },
        whereLabel(id) {
            const names = this.data.buildings.filter(b => this.inBuilding(id, b.id)).map(b => b.name + (this.teacherIn(id, b.id).primary ? ' ★' : ''));
            return names.length ? names.join(', ') : 'без корпуса';
        },

        // ---- выбор и перетаскивание (элемент = преподаватель в корпусе)
        isSel(t, b) { return this.selected.some(s => s.t === t && s.b === b); },
        chipClick(e, t, b) {
            if (e.ctrlKey || e.metaKey || e.shiftKey) {
                this.selected = this.isSel(t.id, b.id) ? this.selected.filter(s => !(s.t === t.id && s.b === b.id)) : [...this.selected, { t: t.id, b: b.id }];
                return;
            }
            this.openMenuAt(e, t.id, b.id);
        },
        dragging(t, b) { return this.drag.some(s => s.t === t && s.b === b); },
        dragStart(e, t, b) {
            this.drag = this.isSel(t.id, b.id) ? [...this.selected] : [{ t: t.id, b: b.id }];
            e.dataTransfer.effectAllowed = 'copyMove';
            e.dataTransfer.setData('text/plain', String(t.id));
            this.menu.open = false;
        },
        dragEnd() { this.drag = []; this.dropId = null; },
        drop(e, to) {
            const items = this.drag;
            this.drag = []; this.dropId = null;
            if (!items.length) return;
            this.selected = [];
            this.run(e.altKey && to ? 'add' : 'move', items, to);
        },

        // ---- меню
        openMenuAt(e, t, b) {
            const r = e.currentTarget.getBoundingClientRect();
            const h = Math.min(window.innerHeight * 0.7, 140 + this.data.buildings.length * 64);
            this.menu = {
                open: true, items: t ? [{ t, b }] : [...this.selected],
                x: Math.max(8, Math.min(r.left, window.innerWidth - 290)),
                y: r.bottom + h + 8 > window.innerHeight ? Math.max(8, r.top - h - 6) : r.bottom + 6,
            };
        },
        menuItems() { return this.menu.items || []; },
        menuSingle() { return this.menuItems().length === 1 ? this.menuItems()[0] : null; },
        menuTitle() {
            const s = this.menuSingle();
            if (s) { const t = this.teacherIn(s.t, s.b); return (t?.name ?? '') + (s.b ? ' · ' + this.bName(s.b) : ' · без корпуса'); }
            return `Выбрано: ${this.menuItems().length}`;
        },
        act(kind, to) {
            const items = this.menuItems();
            this.menu.open = false;
            this.selected = [];
            this.run(kind, items, to);
        },
        // Вызовы на сервер: перевод — по корпусу-источнику, остальное — списком.
        run(kind, items, to) {
            const ids = [...new Set(items.map(i => i.t))];
            if (kind === 'add') return this.$wire.addTeachers(ids, to);
            if (kind === 'primary') return this.$wire.makePrimary(items[0].t, to);
            if (kind === 'remove') {
                const byB = {};
                items.filter(i => i.b).forEach(i => (byB[i.b] ||= []).push(i.t));
                return Object.entries(byB).reduce((p, [b, list]) => p.then(() => this.$wire.removeTeachers(list, Number(b))), Promise.resolve());
            }
            const byFrom = {};
            items.filter(i => i.b !== to).forEach(i => (byFrom[i.b] ||= []).push(i.t));
            return Object.entries(byFrom).reduce((p, [from, list]) => p.then(() => this.$wire.moveTeachers(list, Number(from) || null, to)), Promise.resolve());
        },

        // ---- окно «Преподаватели в корпус»
        openAdd(target) {
            this.add = { open: true, q: '', dept: '', from: '', ids: [...new Set(this.selected.map(s => s.t))], target: target || (this.data.buildings[0]?.id ?? 0), mode: 'add' };
            this.$nextTick(() => this.$refs.addSearch?.focus());
        },
        addList() {
            const q = this.norm(this.add.q);
            return this.allTeachers().filter(t => (!q || this.norm(t.search).includes(q))
                && (this.add.dept === '' || String(t.dept_id) === String(this.add.dept))
                && (this.add.from === '' || (this.add.from === '0' ? !this.data.buildings.some(b => this.inBuilding(t.id, b.id)) : this.inBuilding(t.id, Number(this.add.from)))));
        },
        submitAdd() {
            const ids = [...this.add.ids], target = Number(this.add.target);
            this.add.open = false; this.selected = [];
            if (!ids.length || !target) return;
            this.add.mode === 'move' ? this.$wire.moveTeachers(ids, null, target) : this.$wire.addTeachers(ids, target);
        },
        // ---- аудитории преподавателя в корпусе
        roomNumbers(b, ids) { return (ids || []).map(id => b.rooms?.find(r => r.id === id)?.number).filter(Boolean).join(', '); },
        openRooms(t, b) {
            const row = this.teacherIn(t, b);
            const pref = [...(row?.pref || [])], can = [...(row?.can || [])];
            // Порядок фиксируется при открытии: сначала его аудитории, затем остальные — строки не прыгают при выборе.
            const all = (this.data.buildings.find(x => x.id === b)?.rooms || []).map(r => r.id);
            const order = [...pref, ...can, ...all.filter(id => !pref.includes(id) && !can.includes(id))];
            this.rooms = { open: true, t, b, teacher: row?.name ?? '', q: '', pref, can, order };
        },
        roomList() {
            const b = this.data.buildings.find(x => x.id === this.rooms.b), q = this.norm(this.rooms.q);
            return (b?.rooms || []).filter(r => !q || this.norm(r.number + ' ' + r.name + ' ' + r.type).includes(q))
                .sort((x, y) => (this.rooms.order.indexOf(x.id)) - (this.rooms.order.indexOf(y.id)));
        },
        roomState(id) { return this.rooms.pref.includes(id) ? 'pref' : (this.rooms.can.includes(id) ? 'can' : ''); },
        setRoom(id, state) {
            this.rooms.pref = this.rooms.pref.filter(x => x !== id);
            this.rooms.can = this.rooms.can.filter(x => x !== id);
            if (state === 'pref') this.rooms.pref.push(id);
            if (state === 'can') this.rooms.can.push(id);
        },
        // Кто ещё претендует на аудиторию (без самого преподавателя).
        others(r) {
            const me = this.rooms.teacher;
            return [...(r.pref || []).filter(n => n !== me).map(n => n + ' ★'), ...(r.can || []).filter(n => n !== me)];
        },
        saveRooms() {
            const r = this.rooms;
            this.rooms.open = false;
            this.$wire.saveRooms(r.t, r.b, r.pref, r.can);
        },
        closeAll() { this.menu.open = false; this.add.open = false; this.rooms.open = false; },
    }));
</script>
@endscript
