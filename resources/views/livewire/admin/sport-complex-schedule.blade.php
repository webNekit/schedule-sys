<div>
    <style>
        .scx { display:flex; gap:12px; align-items:flex-start; }
        .scx-side { flex:0 0 200px; position:sticky; top:8px; border:1px solid rgba(148,163,184,.25); border-radius:12px; padding:10px; }
        .scx-main { flex:1 1 0; min-width:0; overflow-x:auto; }
        @media (max-width: 760px) { .scx { flex-direction:column; } .scx-side { position:static; flex-basis:auto; width:100%; } }
        .scx-list { max-height:440px; overflow-y:auto; margin-top:8px; display:flex; flex-direction:column; gap:3px; }
        .scx-g { display:flex; justify-content:space-between; gap:6px; align-items:center; width:100%; text-align:left; padding:5px 8px; border-radius:8px; border:1px solid transparent; font-size:12px; cursor:pointer; }
        .scx-g:hover { border-color:rgba(16,185,129,.5); }
        .scx-g.on { background:#059669 !important; color:#fff; }
        .scx-g .s { font-size:10px; opacity:.65; white-space:nowrap; }
        .scx-chip { padding:3px 8px; border-radius:999px; border:1px solid rgba(148,163,184,.35); font-size:11px; cursor:pointer; }
        .scx-chip.on { background:#059669; border-color:#059669; color:#fff; }
        .scx table { border-collapse:separate; border-spacing:4px; width:100%; }
        .scx td.cell { vertical-align:top; min-width:110px; border-radius:10px; padding:6px !important; border:1px solid rgba(148,163,184,.2); }
        .scx td.cell.paint { cursor:pointer; }
        .scx td.cell.paint:hover { border-color:#10b981; background:rgba(16,185,129,.06); }
        .scx td.cell.mine { border-color:#10b981; background:rgba(16,185,129,.14); }
        .scx .tag { display:flex; justify-content:space-between; gap:4px; align-items:center; padding:2px 6px; border-radius:6px; font-size:11px; margin-bottom:3px; background:rgba(16,185,129,.12); color:#059669; }
        .scx .tag.me { background:#059669; color:#fff; }
        .scx .paste { width:100%; font-size:11px; padding:3px 6px; border-radius:6px; border:1px dashed rgba(148,163,184,.5); background:transparent; margin-top:2px; }
        .scx th { font-size:11px; color:#6b7280; text-transform:uppercase; padding:2px 4px !important; background:transparent; }
    </style>

    @if ($notice)
        <div class="mb-3 p-2.5 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300" wire:key="sn-{{ md5($notice) }}">✓ {{ $notice }}</div>
    @endif
    @if ($error)
        <div class="mb-3 p-2.5 bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 rounded-lg text-sm text-amber-700 dark:text-amber-300">{{ $error }}</div>
    @endif

    <div class="scx">
        {{-- Кисть: выбрать группу и щёлкать по парам --}}
        <div class="scx-side">
            <div class="text-sm font-semibold">Кисть — группа</div>
            <p class="text-xs text-gray-500 mt-0.5">Выберите группу и щёлкайте по ячейкам справа. Повторный щелчок убирает.</p>
            <input type="search" wire:model.live.debounce.200ms="search" placeholder="Группа…" class="mt-2 w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 px-2 py-1.5 text-sm">
            <div class="mt-2" style="display:flex; flex-wrap:wrap; gap:4px">
                @foreach (['' => 'все', '1' => '1 к', '2' => '2 к', '3' => '3 к', '4' => '4 к'] as $value => $label)
                    <button type="button" wire:click="$set('course', '{{ $value }}')" class="scx-chip {{ $course === (string) $value ? 'on' : '' }}">{{ $label }}</button>
                @endforeach
            </div>
            <div class="mt-1" style="display:flex; flex-wrap:wrap; gap:4px">
                @foreach (['' => 'обе смены', '1' => '1 смена', '2' => '2 смена'] as $value => $label)
                    <button type="button" wire:click="$set('shift', '{{ $value }}')" class="scx-chip {{ $shift === (string) $value ? 'on' : '' }}">{{ $label }}</button>
                @endforeach
            </div>
            <select wire:model.live="departmentId" class="mt-2 w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 px-2 py-1.5 text-xs">
                <option value="">Все отделения</option>
                @foreach ($departments as $d)
                    <option value="{{ $d->id }}">{{ $d->name }}</option>
                @endforeach
            </select>
            <label class="mt-2 text-xs" style="display:flex; gap:6px; align-items:center"><input type="checkbox" wire:model.live="onlyFree" class="rounded"> только без дня ({{ $freeCount }})</label>
            <div class="scx-list">
                @forelse ($groups as $g)
                    <button type="button" wire:key="sg-{{ $g['id'] }}" wire:click="pick({{ $g['id'] }})" class="scx-g {{ $brushId === $g['id'] ? 'on' : '' }}">
                        <span>{{ $g['name'] }} <span class="s">{{ $g['course'] }}к·{{ $g['shift'] }}см</span></span>
                        <span class="s" style="{{ $g['summary'] === '' ? 'color:#f59e0b; opacity:1' : '' }}">{{ $g['summary'] ?: 'нет дня' }}</span>
                    </button>
                @empty
                    <p class="text-xs text-gray-400 p-2">Нет групп</p>
                @endforelse
            </div>
        </div>

        <div class="scx-main">
            <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; margin-bottom:6px">
                @if ($brush)
                    <span class="text-sm">Кисть: <b class="text-emerald-600">{{ $brush['name'] }}</b> — щёлкните по паре</span>
                    <button type="button" wire:click="$set('brushId', null)" class="text-xs text-gray-400 hover:text-gray-600">снять кисть</button>
                @else
                    <span class="text-sm text-gray-500">Выберите группу слева или впишите группы в поле ячейки и нажмите Enter</span>
                @endif
                <label class="text-xs ml-auto" style="display:flex; gap:6px; align-items:center"><input type="checkbox" wire:model.live="double" class="rounded"> сдвоенная пара (1–2, 3–4)</label>
            </div>
            @if ($overloadSummary)
                <details class="mb-2 p-2.5 rounded-lg text-xs" style="background:rgba(239,68,68,.08); border:1px solid rgba(239,68,68,.35)">
                    <summary class="cursor-pointer"><b style="color:#ef4444">Физкультура может не встать у {{ count($risky) }} гр.</b> — у преподавателя на паре больше групп, чем он проведёт, или в этот день он в другом корпусе. Подробнее</summary>
                    <ul class="mt-1.5" style="list-style:disc; padding-left:18px">
                        @foreach ($overloadSummary as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                    <p class="text-gray-500 mt-1">Генератор ставит физкультуру сначала и чередует группы по неделям, но одна группа на паре у преподавателя за неделю — предел. Разнесите группы по другим дням/парам или преподавателям: кистью щёлкните новую ячейку, × — убрать из старой. «Через неделю» (2 группы) — нормально.</p>
                </details>
            @endif
            <table>
                <thead>
                    <tr>
                        <th style="width:36px">Пара</th>
                        @foreach ($weekdays as $wd)
                            <th>
                                {{ $dayLabels[$wd] }}
                                <button type="button" wire:click="clearDay({{ $wd }})" wire:confirm="Очистить {{ $dayLabels[$wd] }}: убрать все группы этого дня?" class="ml-1 text-[10px] normal-case text-gray-400 hover:text-red-500" title="Очистить день">очистить</button>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($pairs as $pair)
                        <tr>
                            <td class="text-sm text-gray-500" style="vertical-align:top; padding-top:8px !important">{{ $pair }}</td>
                            @foreach ($weekdays as $wd)
                                @php
                                    $cellSlots = $cells[$wd.'-'.$pair] ?? collect();
                                    $mine = $brushId && $cellSlots->contains('group_id', $brushId);
                                @endphp
                                <td class="cell {{ $brushId ? 'paint' : '' }} {{ $mine ? 'mine' : '' }}" wire:key="sc-{{ $wd }}-{{ $pair }}"
                                    @if ($brushId) wire:click="paint({{ $wd }}, {{ $pair }})" title="{{ $mine ? 'Убрать' : 'Поставить' }} {{ $brush['name'] ?? '' }}" @endif>
                                    @foreach ($pair % 2 === 1 ? ($warnings[$wd.'-'.$pair] ?? []) : [] as $w)
                                        <div class="text-[10px] leading-tight mb-1" style="color: {{ $w['level'] === 'bad' ? '#ef4444' : '#d97706' }}">{{ $w['level'] === 'bad' ? '⚠' : '↻' }} {{ $w['text'] }}</div>
                                    @endforeach
                                    @foreach ($cellSlots as $slot)
                                        <div class="tag {{ $slot->group_id === $brushId ? 'me' : '' }}" @if (isset($risky[$slot->group_id])) style="box-shadow: inset 0 0 0 1px #ef4444" title="Физкультура может не встать: {{ $risky[$slot->group_id] }}" @endif>
                                            <span>{{ $slot->group?->name ?? '—' }} <span style="opacity:.6">{{ \Illuminate\Support\Str::before($peTeachers[$slot->group_id]['name'] ?? '', ' ') }}</span></span>
                                            <button type="button" wire:click.stop="removeSlot({{ $slot->id }})" title="Убрать" style="opacity:.7">&times;</button>
                                        </div>
                                    @endforeach
                                    <input type="text" class="paste" placeholder="+ группы…" title="Впишите одну или несколько групп через пробел или запятую и нажмите Enter" wire:model="paste.{{ $wd }}-{{ $pair }}"
                                        wire:keydown.enter="pasteInto({{ $wd }}, {{ $pair }})" x-on:click.stop>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="mt-3" style="display:flex; flex-wrap:wrap; gap:10px; justify-content:flex-end; align-items:center">
                <span class="text-xs text-gray-400">Сохраняется сразу. Любое изменение можно откатить в «Журнале настроек».</span>
                <button type="button" wire:click="clearAll" wire:confirm="Очистить всё расписание спорткомплекса?" class="px-4 py-2 rounded-lg border border-red-300 text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 text-sm font-medium">Очистить всё</button>
                <button type="button" wire:click="autoAssign" wire:confirm="Распределить дни физкультуры автоматически? Текущие отметки будут заменены." class="px-4 py-2 rounded-lg border border-emerald-600 text-emerald-700 dark:text-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-900/20 text-sm font-medium">Распределить автоматически</button>
            </div>
        </div>
    </div>
</div>
