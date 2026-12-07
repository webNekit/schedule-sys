<div class="space-y-5">
    <div>
        <h2 class="text-2xl font-bold">Календарь</h2>
        <p class="text-sm text-gray-500 mt-1">Праздники, каникулы, переносы рабочих дней, особые звонки и практики. Генератор не ставит пары в праздники и каникулы; в перенесённый рабочий день ставит пары «как» в указанный день недели (дни группы, график преподавателей, физкультура).</p>
    </div>
    <div style="display:flex; gap:4px" class="border-b border-gray-200 dark:border-gray-700">
        @foreach (['calendar' => 'Календарь', 'bells' => 'Звонки'] as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" class="px-4 py-2 text-sm font-medium border-b-2 {{ $tab === $key ? 'border-emerald-500 text-emerald-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">{{ $label }}</button>
        @endforeach
    </div>
    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300" wire:key="cn-{{ md5($notice) }}">✓ {{ $notice }}</div>
    @endif

    @if ($tab === 'calendar')
        <style>
            .cal-grid { display:grid; grid-template-columns:repeat(7, minmax(0, 1fr)); gap:4px; }
            .cal-day { display:flex; flex-direction:column; justify-content:flex-start; align-items:stretch; min-height:92px; border-radius:10px; padding:6px; border:1px solid rgba(148,163,184,.25); text-align:left; font-size:11px; line-height:1.3; cursor:pointer; overflow:hidden; }
            .cal-day:hover { border-color:#10b981; }
            .cal-day.is-out { opacity:.4; }
            .cal-day.is-sel { box-shadow:0 0 0 2px #10b981; }
            .cal-tag { display:block; border-radius:4px; padding:1px 4px; margin-top:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
            @media (max-width: 700px) { .cal-day { min-height:64px; font-size:10px; padding:3px; } }
        </style>
        <div style="display:flex; flex-wrap:wrap; gap:16px; align-items:flex-start">
            <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4" style="flex:3 1 560px; min-width:0">
                <div style="display:flex; align-items:center; gap:10px; margin-bottom:10px">
                    <button type="button" wire:click="shiftMonth(-1)" class="px-3 py-1 rounded-lg border border-gray-300 dark:border-gray-600">←</button>
                    <span class="font-semibold" style="min-width:150px; text-align:center">{{ $monthLabel }}</span>
                    <button type="button" wire:click="shiftMonth(1)" class="px-3 py-1 rounded-lg border border-gray-300 dark:border-gray-600">→</button>
                    <span wire:loading class="text-xs text-gray-400">…</span>
                </div>
                <div class="cal-grid text-xs text-gray-400" style="margin-bottom:4px">
                    @foreach (['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $w)
                        <div style="text-align:center">{{ $w }}</div>
                    @endforeach
                </div>
                <div class="cal-grid">
                    @foreach ($days as $d)
                        @php
                            $off = $d['holiday'] || $d['vacation'] || ($d['weekday'] === 7 && ! ($d['special']?->type === 'workday'));
                            $bg = $d['holiday'] ? 'rgba(239,68,68,.12)' : ($d['vacation'] ? 'rgba(59,130,246,.12)' : ($d['special']?->type === 'workday' ? 'rgba(16,185,129,.14)' : ($d['weekday'] === 7 ? 'rgba(148,163,184,.12)' : 'transparent')));
                        @endphp
                        <button type="button" wire:click="selectDay('{{ $d['date'] }}')" wire:key="cd-{{ $d['date'] }}" class="cal-day {{ $d['inMonth'] ? '' : 'is-out' }} {{ $selected === $d['date'] ? 'is-sel' : '' }}" style="background:{{ $bg }}">
                            <span class="font-semibold {{ $d['today'] ? 'text-emerald-600' : '' }}">{{ $d['day'] }}</span>
                            @if ($d['holiday']) <span class="cal-tag" style="background:rgba(239,68,68,.2); color:#dc2626" title="{{ $d['holiday'] }}">🎉 {{ $d['holiday'] }}</span> @endif
                            @if ($d['vacation']) <span class="cal-tag" style="background:rgba(59,130,246,.18); color:#2563eb" title="{{ $d['vacation'] }}">каникулы</span> @endif
                            @if ($d['special']?->type === 'workday') <span class="cal-tag" style="background:rgba(16,185,129,.2); color:#059669">раб. как {{ ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб'][$d['special']->as_weekday] ?? '' }}</span> @endif
                            @if ($d['special']?->bellProfile) <span class="cal-tag" style="background:rgba(245,158,11,.2); color:#b45309">🔔 {{ $d['special']->bellProfile->name }}</span> @endif
                            @if ($d['practices'] && ! $off) <span class="cal-tag" style="background:rgba(139,92,246,.18); color:#7c3aed" title="Практика / сессия: {{ implode(', ', $d['practices']) }}">практ. {{ count($d['practices']) }} гр.</span> @endif
                        </button>
                    @endforeach
                </div>
                <div class="text-xs text-gray-500 mt-3" style="display:flex; flex-wrap:wrap; gap:12px">
                    <span><span style="color:#dc2626">■</span> праздник</span><span><span style="color:#2563eb">■</span> каникулы</span>
                    <span><span style="color:#059669">■</span> перенос рабочего дня</span><span><span style="color:#b45309">■</span> особые звонки</span><span><span style="color:#7c3aed">■</span> практика / сессия групп</span>
                </div>
            </div>

            <div style="flex:1 1 300px; min-width:0; display:flex; flex-direction:column; gap:16px">
                @if ($selected)
                    @php $selDays = collect($days)->firstWhere('date', $selected); @endphp
                    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4 space-y-3">
                        <h3 class="font-semibold">{{ \Illuminate\Support\Carbon::parse($selected)->locale('ru')->isoFormat('dddd, D MMMM YYYY') }}</h3>
                        @if ($selDays['vacation'] ?? null)
                            <p class="text-xs text-blue-600">Каникулы «{{ $selDays['vacation'] }}» (меняются в списке каникул ниже)</p>
                        @endif
                        <div class="space-y-1.5 text-sm">
                            @foreach (['normal' => 'Обычный день', 'holiday' => 'Праздник (пар нет)', 'workday' => 'Перенос: рабочий день как…', 'short' => 'Особые звонки (сокращённый день)'] as $kind => $label)
                                <label style="display:flex; gap:8px; align-items:center"><input type="radio" value="{{ $kind }}" wire:model.live="day.kind"> {{ $label }}</label>
                            @endforeach
                        </div>
                        @if ($day['kind'] === 'holiday')
                            <input type="text" wire:model="day.name" placeholder="Название праздника" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                            @error('day.name') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @endif
                        @if ($day['kind'] === 'workday')
                            <select wire:model="day.as_weekday" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                                @foreach ($weekdays as $n => $w)
                                    <option value="{{ $n }}">работаем как {{ $w }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if (in_array($day['kind'], ['workday', 'short'], true))
                            <select wire:model="day.bell_profile_id" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                                <option value="">звонки — основные</option>
                                @foreach ($profiles as $p)
                                    <option value="{{ $p->id }}">звонки — {{ $p->name }}</option>
                                @endforeach
                            </select>
                            <input type="text" wire:model="day.note" placeholder="Комментарий (например: перенос с 2 мая)" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                        @endif
                        <button type="button" wire:click="saveDay" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Сохранить день</button>
                        @if ($selDays['practices'] ?? [])
                            <div class="text-xs text-gray-500"><b>Практика / сессия:</b> {{ implode(', ', $selDays['practices']) }}</div>
                        @endif
                        <p class="text-xs text-gray-400">Уже готовое расписание не меняется само — перегенерируйте неделю или поправьте вручную.</p>
                    </div>
                @else
                    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4 text-sm text-gray-500">Нажмите на день, чтобы сделать его праздником, рабочим (перенос) или задать особые звонки.</div>
                @endif

                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4 space-y-2">
                    <h3 class="font-semibold">Каникулы</h3>
                    @foreach ($vacations as $v)
                        <div wire:key="vac-{{ $v->id }}" class="text-sm" style="display:flex; gap:8px; align-items:center">
                            <span style="flex:1">{{ $v->name }} <span class="text-xs text-gray-500">{{ $v->start_date->format('d.m.Y') }} – {{ $v->end_date->format('d.m.Y') }}</span></span>
                            <button type="button" wire:click="deleteVacation({{ $v->id }})" wire:confirm="Удалить каникулы «{{ $v->name }}»?" class="text-xs text-gray-400 hover:text-red-600">✕</button>
                        </div>
                    @endforeach
                    <div style="display:flex; flex-wrap:wrap; gap:6px" class="pt-2">
                        <input type="text" wire:model="vacationName" placeholder="Название" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm" style="flex:1 1 100%">
                        <input type="date" wire:model="vacationStart" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm" style="flex:1 1 120px">
                        <input type="date" wire:model="vacationEnd" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm" style="flex:1 1 120px">
                        <button type="button" wire:click="addVacation" class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-sm">Добавить</button>
                    </div>
                    @error('vacationName') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                    @error('vacationEnd') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </div>
    @else
        <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5 space-y-4">
            <p class="text-sm text-gray-500">Основное расписание звонков действует всегда. Другие («Сокращённое», «Классный час»…) назначаются на конкретные дни в календаре.</p>
            <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center">
                <select wire:model.live="profileId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    @foreach ($profiles as $p)
                        <option value="{{ $p->id }}">{{ $p->name }}{{ $p->is_default ? ' (основное)' : '' }}</option>
                    @endforeach
                </select>
                @if ($profileId && ! $profiles->firstWhere('id', $profileId)?->is_default)
                    <button type="button" wire:click="deleteProfile" wire:confirm="Удалить это расписание звонков?" class="text-sm text-gray-400 hover:text-red-600">Удалить</button>
                @endif
                <span style="flex:1"></span>
                <input type="text" wire:model="newProfileName" placeholder="Новое: например «Сокращённое»" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                <button type="button" wire:click="createProfile" class="px-3 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm">+ Создать (копия выбранного)</button>
            </div>
            @error('newProfileName') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            <table class="text-sm">
                <thead><tr><th class="text-left text-gray-500" style="padding:4px 8px !important">Пара</th><th class="text-left text-gray-500" style="padding:4px 8px !important">Начало</th><th class="text-left text-gray-500" style="padding:4px 8px !important">Конец</th><th class="text-left text-gray-500" style="padding:4px 8px !important">Есть</th></tr></thead>
                <tbody>
                    @foreach ($bells as $n => $b)
                        <tr wire:key="bell-{{ $profileId }}-{{ $n }}">
                            <td style="padding:4px 8px !important">{{ $n }}</td>
                            <td style="padding:4px 8px !important"><input type="time" wire:model="bells.{{ $n }}.time_start" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1 text-sm"></td>
                            <td style="padding:4px 8px !important"><input type="time" wire:model="bells.{{ $n }}.time_end" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1 text-sm"></td>
                            <td style="padding:4px 8px !important"><input type="checkbox" wire:model="bells.{{ $n }}.is_active" class="rounded"></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @error('bells') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            <button type="button" wire:click="saveBells" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Сохранить звонки</button>
        </div>
    @endif
</div>
