@php
    $dayNames = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
    $badgeClass = [
        'ok' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
        'warn' => 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
        'bad' => 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    ];
@endphp
<div class="space-y-5">
    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300 flex justify-between gap-3">
            <span>✓ {{ $notice }}</span>
            <button type="button" wire:click="$set('notice', null)" class="opacity-60 hover:opacity-100">✕</button>
        </div>
    @endif
    @if ($error)
        <div class="p-3 bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 rounded-lg text-sm text-red-700 dark:text-red-300 flex justify-between gap-3">
            <span>{{ $error }}</span>
            <button type="button" wire:click="$set('error', null)" class="opacity-60 hover:opacity-100">✕</button>
        </div>
    @endif

    {{-- Новое отсутствие --}}
    <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 shadow-sm p-4">
        <h3 class="font-semibold text-gray-900 dark:text-white mb-3">Отсутствие преподавателя</h3>
        <div style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end">
            <div style="flex:2 1 260px; min-width:0">
                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Преподаватель</label>
                <x-searchable-select model="teacherId" :options="$teacherOptions" none-label="Выберите преподавателя…" placeholder="Поиск по фамилии…" />
                @error('teacherId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
            </div>
            <div style="flex:1 1 140px">
                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">С</label>
                <input type="date" wire:model="dateFrom" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            </div>
            <div style="flex:1 1 140px">
                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">По</label>
                <input type="date" wire:model="dateTo" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            </div>
            <div style="flex:1 1 140px">
                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Причина</label>
                <select wire:model="reason" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
                    @foreach ($reasons as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div style="flex:1 1 140px">
                <button type="button" wire:click="createAbsence" wire:loading.attr="disabled"
                    class="w-full px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium transition-colors">Найти замены</button>
            </div>
            <div style="flex:1 1 100%">
                <input type="text" wire:model="note" placeholder="Комментарий (необязательно), например: больничный лист №…"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            </div>
        </div>
        <p class="text-xs text-gray-400 dark:text-gray-500 mt-2">Отсутствие сразу учитывается генератором и подсказками: в эти дни преподаватель не ставится.</p>

        @if ($absences->isNotEmpty())
            <div class="flex flex-wrap gap-2 mt-4 pt-4 border-t border-gray-100 dark:border-gray-700">
                <span class="text-xs text-gray-400 self-center">Недавние:</span>
                @foreach ($absences as $a)
                    <button type="button" wire:click="openAbsence({{ $a->id }})" wire:key="abs-{{ $a->id }}"
                        class="px-3 py-1 rounded-full text-xs border transition-colors {{ $absence?->id === $a->id ? 'bg-emerald-600 border-emerald-600 text-white' : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700' }}">
                        {{ $a->teacher?->short_name }} · {{ $a->date_from->format('d.m') }}@if (! $a->date_from->equalTo($a->date_to))–{{ $a->date_to->format('d.m') }}@endif · {{ $a->reasonLabel() }}
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    @if ($absence)
        <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 shadow-sm overflow-hidden">
            <div class="p-4 border-b border-gray-100 dark:border-gray-700" style="display:flex; flex-wrap:wrap; align-items:center; gap:12px">
                <div style="flex:1 1 280px; min-width:0">
                    <h3 class="font-semibold text-gray-900 dark:text-white">
                        <a href="{{ route('teachers.show', $absence->teacher_id) }}" class="hover:text-emerald-600 hover:underline">{{ $absence->teacher?->short_name }}</a> — {{ mb_strtolower($absence->reasonLabel()) }},
                        {{ $absence->date_from->format('d.m.Y') }}@if (! $absence->date_from->equalTo($absence->date_to)) – {{ $absence->date_to->format('d.m.Y') }}@endif
                    </h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Без замены: <b class="{{ $pending->count() ? 'text-red-500' : 'text-emerald-600' }}">{{ $pending->count() }}</b>
                        · заменено и отменено: <b>{{ count($done) }}</b>
                        @if ($absence->note) · {{ $absence->note }} @endif
                    </p>
                    <div x-data="{ edit: false }" class="mt-1">
                        <button type="button" x-show="!edit" @click="edit = true" class="text-xs text-emerald-600 dark:text-emerald-400 hover:underline">Изменить даты (например, вышел раньше)</button>
                        <div x-show="edit" x-cloak style="display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-top:4px">
                            <input type="date" wire:model="editFrom" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-2 py-1 text-sm text-gray-900 dark:text-gray-200">
                            <span class="text-gray-400">—</span>
                            <input type="date" wire:model="editTo" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-2 py-1 text-sm text-gray-900 dark:text-gray-200">
                            <button type="button" wire:click="savePeriod" @click="edit = false" class="px-3 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm">Сохранить</button>
                            <button type="button" @click="edit = false" class="text-sm text-gray-500">Отмена</button>
                        </div>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($pending->isNotEmpty())
                        <button type="button" wire:click="autoAssign" wire:loading.attr="disabled" wire:confirm="Назначить лучших кандидатов на все пары? Только тех, кто ведёт эту дисциплину или эту группу и встаёт без окна."
                            class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Принять лучшие</button>
                    @endif
                    <a href="{{ route('schedule.absences.export', $absence) }}" class="px-3 py-1.5 rounded-lg border border-gray-200 dark:border-gray-700 text-sm text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700">Лист замен (Excel)</a>
                    <button type="button" wire:click="deleteAbsence" wire:confirm="Удалить отсутствие? Сделанные замены останутся."
                        class="px-3 py-1.5 rounded-lg border border-gray-200 dark:border-gray-700 text-sm text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20">Удалить</button>
                    <button type="button" wire:click="closeAbsence" class="px-2 py-1.5 text-gray-400 hover:text-gray-600">✕</button>
                </div>
            </div>

            {{-- Пары без замены --}}
            <div class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse ($pending as $lesson)
                    @php $list = $candidates[$lesson->id] ?? []; @endphp
                    <div class="p-4" style="display:flex; flex-wrap:wrap; gap:12px" wire:key="pend-{{ $lesson->id }}">
                        <div style="flex:0 1 280px; min-width:220px">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                {{ $dayNames[$lesson->date->dayOfWeekIso] }} {{ $lesson->date->format('d.m') }}, {{ $lesson->lesson_number }} пара
                                <span class="ml-1 text-[10px] px-1.5 py-0.5 rounded {{ $lesson->version?->status === 'published' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : 'bg-gray-100 text-gray-500 dark:bg-gray-700 dark:text-gray-400' }}">
                                    {{ $lesson->version?->status === 'published' ? 'опубликовано' : 'черновик' }}
                                </span>
                            </p>
                            <p class="text-sm text-gray-600 dark:text-gray-300">
                                <a href="{{ route('groups.show', $lesson->group_id) }}" class="hover:text-emerald-600 hover:underline">{{ $lesson->group?->name }}</a> · {{ $lesson->discipline?->display_name }}
                            </p>
                            <a href="{{ route('schedule.view', ['version' => $lesson->version_id, 'viewMode' => 'group', 'viewId' => $lesson->group_id, 'weekStart' => $lesson->date->copy()->startOfWeek()->format('Y-m-d')]) }}"
                                class="text-xs text-emerald-600 dark:text-emerald-400 hover:underline">Открыть в сетке →</a>
                            <p class="text-xs text-gray-400">{{ $lesson->is_distance ? 'д/о' : trim(($lesson->room?->number ? 'каб. '.$lesson->room->number : '').' '.($lesson->building?->name ?? '')) }}</p>
                        </div>
                        <div style="flex:1 1 420px; min-width:0">
                            @if ($list)
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($list as $i => $c)
                                        <div class="relative" wire:key="cand-{{ $lesson->id }}-{{ $c['teacher_id'] }}">
                                        <a href="{{ route('teachers.show', $c['teacher_id']) }}" target="_blank" title="Карточка преподавателя (в новой вкладке)"
                                            class="absolute top-1.5 right-2 text-xs text-gray-400 hover:text-emerald-600">↗</a>
                                        <button type="button" wire:click="assign({{ $lesson->id }}, {{ $c['teacher_id'] }})" wire:loading.attr="disabled"
                                            class="text-left px-3 py-2 rounded-lg border transition-colors max-w-xs {{ $i === 0 && $c['auto'] ? 'border-emerald-400 bg-emerald-50/50 dark:bg-emerald-900/20' : 'border-gray-200 dark:border-gray-700' }} hover:border-emerald-500 hover:bg-emerald-50 dark:hover:bg-emerald-900/30">
                                            <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $c['name'] }}
                                                <span class="text-xs font-normal text-gray-400">{{ $c['department'] }}</span></span>
                                            <span class="flex flex-wrap gap-1 mt-1">
                                                @foreach ($c['badges'] as [$level, $text])
                                                    <span class="text-[10px] px-1.5 py-0.5 rounded {{ $badgeClass[$level] }}">{{ $text }}</span>
                                                @endforeach
                                            </span>
                                        </button>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <p class="text-sm text-amber-600 dark:text-amber-400 py-2">Свободных преподавателей в эту пару нет — отмените пару или перенесите её в сетке расписания.</p>
                            @endif
                        </div>
                        <div class="shrink-0 flex flex-wrap items-start gap-2">
                            <button type="button" wire:click="openCustom({{ $lesson->id }})"
                                class="px-3 py-1.5 rounded-lg border text-xs {{ $customLessonId === $lesson->id ? 'border-emerald-500 text-emerald-600 dark:text-emerald-400' : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300 hover:border-emerald-400' }}">Свой вариант</button>
                            <button type="button" wire:click="cancelLesson({{ $lesson->id }})" wire:confirm="Отменить эту пару?"
                                class="px-3 py-1.5 rounded-lg border border-gray-200 dark:border-gray-700 text-xs text-gray-500 hover:text-red-600 hover:border-red-300">Отменить пару</button>
                        </div>
                        @if ($customLessonId === $lesson->id)
                            <div style="flex:1 1 100%; display:flex; flex-wrap:wrap; gap:8px; align-items:center" wire:key="custom-{{ $lesson->id }}">
                                <div style="flex:1 1 320px; max-width:460px">
                                    <x-searchable-select model="customTeacherId" :options="$teacherOptions" none-label="Любой преподаватель…" placeholder="Поиск по фамилии…" />
                                </div>
                                <button type="button" wire:click="assignCustom" wire:loading.attr="disabled"
                                    class="px-3 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Назначить</button>
                                <button type="button" wire:click="openCustom({{ $lesson->id }})" class="px-3 py-2 text-sm text-gray-500 hover:text-gray-700">Отмена</button>
                                <span class="text-xs text-gray-400" style="flex:1 1 100%">Можно выбрать любого преподавателя. Занятого в эту пару или отсутствующего система не назначит, об остальном (окно, не его рабочие пары, другой корпус) предупредит.</span>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="p-6 text-center text-sm text-gray-400">
                        {{ count($done) ? 'Все пары за этот период заменены или отменены' : 'У преподавателя нет пар в эти дни (в опубликованных расписаниях и черновиках)' }}
                    </p>
                @endforelse
            </div>

            {{-- Сделанные замены --}}
            @if ($done)
                <div class="border-t border-gray-200 dark:border-gray-700 p-4">
                    <h4 class="text-sm font-semibold text-gray-700 dark:text-gray-200 mb-2">Замены и отмены</h4>
                    <div class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($done as $row)
                            <div class="py-2 flex items-center gap-3 text-sm" wire:key="done-{{ $row['change_id'] }}">
                                <span class="w-32 shrink-0 text-gray-500">{{ \Carbon\Carbon::parse($row['date'])->format('d.m') }}, {{ $row['lesson_number'] }} пара</span>
                                <span class="flex-1 min-w-0 truncate text-gray-700 dark:text-gray-300">{{ $row['group'] }} · {{ $row['discipline'] }}</span>
                                @if ($row['cancelled'])
                                    <span class="text-red-500">отменена</span>
                                @else
                                    <span class="font-medium text-emerald-700 dark:text-emerald-400">→ {{ $row['teacher'] }}</span>
                                @endif
                                <button type="button" wire:click="revert({{ $row['change_id'] }})" class="text-xs text-gray-400 hover:text-red-600">вернуть</button>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    @endif
</div>
