<div class="space-y-4">
    <style>
        .tdy table { border-collapse:separate; border-spacing:3px; width:100%; }
        .tdy th { font-size:11px; color:#6b7280; text-transform:uppercase; padding:2px 6px !important; background:transparent !important; text-align:left; }
        .tdy td { padding:0 !important; vertical-align:top; }
        .tdy .cell { display:block; width:100%; text-align:left; min-height:40px; border-radius:8px; padding:5px 7px; font-size:11px; line-height:1.3; border:1px solid rgba(148,163,184,.25); cursor:pointer; }
        .tdy .cell:hover { border-color:#10b981; }
        .tdy .cell.off { background:rgba(148,163,184,.12); color:#9ca3af; }
        .tdy .cell.special { border-color:rgba(99,102,241,.6); background:rgba(99,102,241,.08); }
        .tdy .cell.sel { box-shadow:0 0 0 2px #10b981; }
        .tdy .chip { padding:3px 9px; border-radius:999px; border:1px solid rgba(148,163,184,.4); font-size:12px; cursor:pointer; }
        .tdy .mini { padding:1px 6px; border-radius:6px; border:1px solid rgba(148,163,184,.35); font-size:11px; color:#9ca3af; cursor:pointer; }
        .tdy .mini.on { background:rgba(16,185,129,.15); border-color:#10b981; color:#10b981; font-weight:600; }
        .tdy .room { min-width:42px; padding:3px 8px; border-radius:8px; border:1px solid rgba(148,163,184,.4); font-size:12px; cursor:pointer; }
        .tdy .room.main { background:#059669; border-color:#059669; color:#fff; font-weight:600; }
        .tdy .room.extra { background:rgba(16,185,129,.12); border-color:#10b981; color:#10b981; }
        .tdy .tgl { display:inline-flex; align-items:center; gap:8px; padding:6px 12px 6px 8px; border-radius:999px; border:1px solid rgba(148,163,184,.4); font-size:13px; cursor:pointer; user-select:none; transition:background .15s, border-color .15s; }
        .tdy .tgl input { position:absolute; opacity:0; pointer-events:none; width:0; height:0; }
        .tdy .tgl .box { width:18px; height:18px; border-radius:6px; border:1.5px solid rgba(148,163,184,.7); display:inline-flex; align-items:center; justify-content:center; transition:all .15s; }
        .tdy .tgl:has(input:checked) { border-color:#10b981; background:rgba(16,185,129,.12); color:#10b981; font-weight:600; }
        .tdy .tgl:has(input:checked) .box { background:#10b981; border-color:#10b981; }
        .tdy .tgl:has(input:checked) .box::after { content:''; width:5px; height:9px; border:solid #fff; border-width:0 2px 2px 0; transform:rotate(45deg) translate(-1px,-1px); }
        .tdy .tgl.amber:has(input:checked) { border-color:#f59e0b; background:rgba(245,158,11,.12); color:#f59e0b; }
        .tdy .tgl.amber:has(input:checked) .box { background:#f59e0b; border-color:#f59e0b; }
        .tdy .tgl:has(input:focus-visible) { box-shadow:0 0 0 2px rgba(16,185,129,.5); }
        .tdy .chip.on { background:#059669; border-color:#059669; color:#fff; }
    </style>
    <div class="tdy">
        <p class="text-sm text-gray-500">По каждому дню: работает ли преподаватель, в каком корпусе, на каких парах и сколько пар максимум. Генератор, шаблон недели и проверки соблюдают это строго. Столбец «Обычно» — корпуса преподавателя (те же, что в карточке преподавателя), щелчок добавляет или снимает корпус. Щелчок по дню — изменить день. <span style="color:#6366f1">Фиолетовые</span> — день задан особо (свой корпус или предел пар), в остальных днях — обычные корпуса. Под корпусами — аудитории преподавателя (основные — жирным), щелчок — изменить.</p>

        <div class="mt-3" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center">
            <input type="search" wire:model.live.debounce.250ms="search" placeholder="Фамилия…" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm" style="flex:1 1 200px">
            <select wire:model.live="departmentId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm">
                <option value="">Все отделения</option>
                @foreach ($departments as $d)
                    <option value="{{ $d->id }}">{{ $d->name }}</option>
                @endforeach
            </select>
            <select wire:model.live="buildingId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm">
                <option value="">Все корпуса</option>
                @foreach ($buildings as $bId => $bName)
                    <option value="{{ $bId }}">{{ $bName }}</option>
                @endforeach
            </select>
            <label class="text-sm" style="display:inline-flex; gap:6px; align-items:center"><input type="checkbox" wire:model.live="onlySpecial" class="rounded"> только с особыми днями ({{ $specialCount }})</label>
        </div>

        @if ($notice)
            <div class="mt-3 p-2.5 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300" wire:key="tdn-{{ md5($notice) }}">✓ {{ $notice }}</div>
        @endif

        <div class="mt-3" style="overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th style="width:170px">Преподаватель</th>
                        <th style="width:120px" title="Обычные корпуса — как в карточке и на доске «По корпусам». Действуют в дни без особого корпуса.">Обычно</th>
                        @foreach ($days as $d => $label)
                            <th>{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php $t = $row['teacher']; @endphp
                        <tr wire:key="tdr-{{ $t->id }}">
                            <td style="padding:6px 6px 0 0 !important">
                                <a href="{{ route('teachers.show', $t) }}" class="text-sm font-medium hover:text-emerald-600">{{ $t->short_name ?: $t->last_name }}</a>
                                <div class="text-[11px] text-gray-400">{{ $t->department?->short_name ?: $t->department?->name }}</div>
                            </td>
                            <td style="padding:6px 6px 0 0 !important">
                                <div style="display:flex; flex-wrap:nowrap; gap:3px; min-width:150px">
                                    @foreach ($buildings as $bId => $bName)
                                        <button type="button" wire:click="toggleGeneral({{ $t->id }}, {{ $bId }})" class="mini {{ in_array($bId, $row['week'][1]['general'], true) ? 'on' : '' }}" title="{{ in_array($bId, $row['week'][1]['general'], true) ? 'Снять' : 'Добавить' }} корпус «{{ $bName }}»">{{ mb_substr($bName, 0, 3) }}</button>
                                    @endforeach
                                </div>
                                <button type="button" wire:click="editRooms({{ $t->id }})" class="text-[11px] mt-1 hover:text-emerald-600 {{ $roomsTeacherId === $t->id ? 'text-emerald-600' : 'text-gray-400' }}" style="text-align:left" title="Аудитории: основные — жирным, дополнительные — обычным. Щелчок — изменить.">
                                    @if ($row['rooms'])
                                        ауд.: @foreach ($row['rooms'] as $r)<span style="{{ $r['main'] ? 'font-weight:700; color:#10b981' : '' }}">{{ $r['number'] }}</span>@if (! $loop->last), @endif @endforeach
                                    @else
                                        + аудитории
                                    @endif
                                </button>
                            </td>
                            @foreach ($days as $d => $label)
                                @php
                                    $day = $row['week'][$d];
                                    $isSel = $editing === $t->id.'-'.$d;
                                    $special = $day['works'] && ($day['buildings'] || $day['max']);
                                @endphp
                                <td>
                                    <button type="button" wire:click="edit({{ $t->id }}, {{ $d }})" class="cell {{ $day['works'] ? '' : 'off' }} {{ $special ? 'special' : '' }} {{ $isSel ? 'sel' : '' }}">
                                        @if (! $day['works'])
                                            не работает
                                        @else
                                            @if ($day['buildings'])
                                                <b>{{ implode(', ', array_map(fn ($id) => $buildings[$id] ?? '?', $day['buildings'])) }}</b>
                                            @elseif ($day['general'])
                                                <span title="Обычные корпуса (столбец «Обычно»)">{{ implode(', ', array_map(fn ($id) => $buildings[$id] ?? '?', $day['general'])) }}</span>
                                            @else
                                                <span class="text-gray-400">любой корпус</span>
                                            @endif
                                            @if ($day['pairs'] && count($day['pairs']) < $maxPair)<br>пары {{ app(\App\Services\Teachers\WorkScheduleService::class)->pairsLabel($day['pairs']) }}@endif
                                            @if ($day['max'])<br>не больше {{ $day['max'] }} пар@endif
                                            @if ($day['template'])<br><span style="color:#f59e0b" title="Авторасстановка шаблона ставит его пары в этот день">в шаблон</span>@endif
                                        @endif
                                    </button>
                                </td>
                            @endforeach
                        </tr>
                        @if ($roomsTeacherId === $t->id)
                            @php $generalIds = $row['week'][1]['general']; @endphp
                            <tr wire:key="tdrm-{{ $t->id }}">
                                <td colspan="8" style="padding:4px 0 10px !important">
                                    <div class="rounded-xl border border-emerald-500/50 p-3" style="display:flex; flex-direction:column; gap:10px; background:rgba(16,185,129,.05)">
                                        <div class="text-sm font-semibold">{{ $t->short_name ?: $t->last_name }} — аудитории</div>
                                        <div class="text-xs text-gray-500">Щелчок по номеру: <span class="room main" style="cursor:default">основная</span> → <span class="room extra" style="cursor:default">дополнительная</span> → не его. Генератор ставит сначала в основные, потом в дополнительные. Сначала — его обычные корпуса.</div>
                                        @foreach (collect($roomBuildings)->sortBy(fn ($rooms, $bId) => in_array((int) $bId, $generalIds, true) ? 0 : 1) as $bId => $bRooms)
                                            <div>
                                                <div class="text-xs mb-1 {{ in_array((int) $bId, $generalIds, true) ? 'font-semibold' : 'text-gray-500' }}">{{ $buildings[$bId] ?? '?' }}@if (! in_array((int) $bId, $generalIds, true)) <span class="text-gray-400">(не его обычный корпус — при выборе аудитории корпус добавится)</span>@endif</div>
                                                <div style="display:flex; flex-wrap:wrap; gap:4px">
                                                    @foreach ($bRooms as $room)
                                                        @php $state = (int) ($roomForm[$room->id] ?? 0); @endphp
                                                        <button type="button" wire:click="cycleRoom({{ $room->id }})" class="room {{ $state === 1 ? 'main' : ($state === 2 ? 'extra' : '') }}" title="{{ $room->roomType?->name }}{{ $room->capacity ? ', '.$room->capacity.' мест' : '' }}">{{ $room->number }}</button>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endforeach
                                        <div style="display:flex; gap:8px">
                                            <button type="button" wire:click="saveRooms" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Сохранить</button>
                                            <button type="button" wire:click="$set('roomsTeacherId', null)" class="px-4 py-2 rounded-lg text-sm border border-gray-300 dark:border-gray-600">Отмена</button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                        @if ($editing && str_starts_with($editing, $t->id.'-'))
                            @php $ed = (int) explode('-', $editing)[1]; @endphp
                            <tr wire:key="tde-{{ $t->id }}">
                                <td colspan="8" style="padding:4px 0 10px !important">
                                    <div class="rounded-xl border border-emerald-500/50 p-3" style="display:flex; flex-direction:column; gap:10px; background:rgba(16,185,129,.05)">
                                        <div class="text-sm font-semibold">{{ $t->short_name ?: $t->last_name }} — {{ $days[$ed] }}</div>
                                        <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center">
                                            <label class="tgl">
                                                <input type="checkbox" wire:model.live="form.works">
                                                <span class="box"></span> Работает в этот день
                                            </label>
                                            @if ($form['works'])
                                                <label class="tgl amber" title="Кнопка «Расставить…» в шаблоне недели поставит пары этого преподавателя (все его предметы) только в отмеченные дни">
                                                    <input type="checkbox" wire:model="form.template">
                                                    <span class="box"></span> Ставить в шаблон в этот день
                                                </label>
                                                <span class="text-xs text-gray-500">авторасстановка шаблона — только в отмеченные дни</span>
                                            @endif
                                        </div>
                                        @if ($form['works'])
                                            <div>
                                                <div class="text-xs text-gray-500 mb-1">Корпус в этот день (отмечены обычные: {{ implode(', ', array_map(fn ($id) => $buildings[$id] ?? '?', $row['week'][$ed]['general'])) ?: 'нет' }} — оставьте так, и день будет «как обычно»)</div>
                                                <div style="display:flex; flex-wrap:wrap; gap:6px">
                                                    @foreach ($buildings as $id => $name)
                                                        <button type="button" wire:click="toggle('buildings', {{ $id }})" class="chip {{ in_array($id, $form['buildings'], true) ? 'on' : '' }}">{{ $name }}</button>
                                                    @endforeach
                                                </div>
                                            </div>
                                            <div>
                                                <div class="text-xs text-gray-500 mb-1">На каких парах работает (отмечены все или ничего — любые)</div>
                                                <div style="display:flex; flex-wrap:wrap; gap:6px">
                                                    @foreach (range(1, $maxPair) as $p)
                                                        <button type="button" wire:click="toggle('pairs', {{ $p }})" class="chip {{ in_array($p, $form['pairs'], true) ? 'on' : '' }}">{{ $p }}</button>
                                                    @endforeach
                                                </div>
                                            </div>
                                            <label class="text-sm">Не больше пар в этот день
                                                <input type="number" min="1" max="7" wire:model="form.max" placeholder="—" class="ml-2 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1 text-sm" style="width:80px">
                                            </label>
                                        @endif
                                        <div style="display:flex; gap:8px">
                                            <button type="button" wire:click="save" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Сохранить</button>
                                            <button type="button" wire:click="$set('editing', null)" class="px-4 py-2 rounded-lg text-sm border border-gray-300 dark:border-gray-600">Отмена</button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
            @if (count($rows) >= 150)
                <p class="text-xs text-gray-400 mt-2">Показаны первые 150 — уточните поиск или отделение.</p>
            @endif
        </div>
    </div>
</div>
