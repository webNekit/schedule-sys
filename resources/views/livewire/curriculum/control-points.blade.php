<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Контрольные точки</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Учёт часов консультаций и курсового проектирования (не входят в сетку расписания).
            </p>
        </div>
        <div class="flex items-end gap-3">
            <div>
                <label class="block text-xs font-medium mb-1 text-gray-500">Группа</label>
                <select wire:model.live="groupId"
                    class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm min-w-[180px]">
                    @foreach ($groups as $g)
                        <option value="{{ $g->id }}">{{ $g->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium mb-1 text-gray-500">Семестр</label>
                <input type="number" min="1" max="8" wire:model.live="semesterNumber"
                    class="w-24 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
            </div>
        </div>
    </div>

    @if (session()->has('message'))
        <div class="rounded-lg border border-emerald-300 bg-emerald-50 dark:bg-emerald-900/20 dark:border-emerald-800 px-4 py-3 text-sm text-emerald-700 dark:text-emerald-300">
            {{ session('message') }}
        </div>
    @endif
    @if (session()->has('error'))
        <div class="rounded-lg border border-red-300 bg-red-50 dark:bg-red-900/20 dark:border-red-800 px-4 py-3 text-sm text-red-700 dark:text-red-300">
            {{ session('error') }}
        </div>
    @endif

    <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 dark:border-gray-700">
            <h2 class="font-semibold text-gray-900 dark:text-white">План и факт по контрольным точкам</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="bg-gray-50/50 dark:bg-gray-800/50 border-b border-gray-100 dark:border-gray-700">
                        <th class="text-left px-6 py-3 font-medium text-gray-500">Дисциплина</th>
                        <th class="text-left px-6 py-3 font-medium text-gray-500">Вид</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500">План</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500">Проведено</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500">Осталось</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($summary as $row)
                        @php $pct = $row['planned'] > 0 ? min(100, $row['conducted'] / $row['planned'] * 100) : 0; @endphp
                        <tr class="hover:bg-gray-50/50 dark:hover:bg-gray-700/30 transition-colors">
                            <td class="px-6 py-3 text-gray-900 dark:text-white">{{ $row['discipline_name'] }}</td>
                            <td class="px-6 py-3">
                                <span class="px-2 py-0.5 rounded text-xs font-medium bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300">
                                    {{ $row['type_label'] }}
                                </span>
                            </td>
                            <td class="px-6 py-3 text-center">{{ $row['planned'] }}</td>
                            <td class="px-6 py-3 text-center">
                                <div class="flex items-center gap-2 justify-center">
                                    <div class="w-20 bg-gray-200 dark:bg-gray-700 rounded-full h-1.5">
                                        <div class="bg-emerald-500 h-1.5 rounded-full" style="width: {{ $pct }}%"></div>
                                    </div>
                                    <span>{{ $row['conducted'] }}</span>
                                </div>
                            </td>
                            <td class="px-6 py-3 text-center {{ $row['remaining'] > 0 ? 'text-amber-600' : 'text-emerald-600' }}">
                                {{ $row['remaining'] }}
                            </td>
                            <td class="px-6 py-3 text-center">
                                <button type="button"
                                    wire:click="selectRow({{ $row['semester_id'] }}, {{ $row['discipline_id'] }}, '{{ $row['type_code'] }}')"
                                    class="text-xs text-emerald-600 hover:text-emerald-700 font-medium">
                                    Учесть часы
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-8 text-center text-gray-500">
                                Нет дисциплин с плановыми часами консультаций или курсового проектирования в этом семестре.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 p-6">
        <h2 class="font-semibold text-gray-900 dark:text-white mb-4">Добавить запись</h2>
        <form wire:submit="save" class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Семестр / дисциплина</label>
                <select wire:model.live="semesterId"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    <option value="">— выберите из таблицы или здесь —</option>
                    @foreach (collect($summary)->unique('semester_id') as $row)
                        <option value="{{ $row['semester_id'] }}">{{ $row['discipline_name'] }}</option>
                    @endforeach
                </select>
                @error('semesterId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Дисциплина</label>
                <select wire:model="disciplineId"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    <option value="">—</option>
                    @foreach ($disciplineOptions as $opt)
                        <option value="{{ $opt['discipline_id'] }}">{{ $opt['discipline_name'] }}</option>
                    @endforeach
                </select>
                @error('disciplineId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Вид</label>
                <select wire:model="typeCode"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    <option value="consultation">Консультация</option>
                    <option value="course_project">Курсовой проект</option>
                    <option value="course_work">Курсовая работа</option>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Преподаватель</label>
                <select wire:model="teacherId"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    <option value="">—</option>
                    @foreach ($teachers as $t)
                        <option value="{{ $t->id }}">{{ $t->short_name }}</option>
                    @endforeach
                </select>
                @error('teacherId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Часы</label>
                <input type="number" step="0.5" min="0.5" wire:model="hours"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                @error('hours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Дата</label>
                <input type="date" wire:model="date"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                @error('date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div class="md:col-span-3">
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Примечание</label>
                <input type="text" wire:model="notes" placeholder="необязательно"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
            </div>
            <div class="md:col-span-3">
                <button type="submit"
                    class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium transition-colors">
                    Учесть часы
                </button>
            </div>
        </form>
    </div>

    <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 dark:border-gray-700">
            <h2 class="font-semibold text-gray-900 dark:text-white">Внесённые записи</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="bg-gray-50/50 dark:bg-gray-800/50 border-b border-gray-100 dark:border-gray-700">
                        <th class="text-left px-6 py-3 font-medium text-gray-500">Дата</th>
                        <th class="text-left px-6 py-3 font-medium text-gray-500">Дисциплина</th>
                        <th class="text-left px-6 py-3 font-medium text-gray-500">Вид</th>
                        <th class="text-left px-6 py-3 font-medium text-gray-500">Преподаватель</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500">Часы</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($records as $record)
                        <tr class="{{ $record->is_cancelled ? 'opacity-40 line-through' : '' }}">
                            <td class="px-6 py-3 text-gray-500">{{ $record->date?->format('d.m.Y') }}</td>
                            <td class="px-6 py-3 text-gray-900 dark:text-white">{{ $record->discipline?->display_name }}</td>
                            <td class="px-6 py-3 text-gray-500">{{ $record->lessonType?->name }}</td>
                            <td class="px-6 py-3 text-gray-500">{{ $record->teacher?->short_name }}</td>
                            <td class="px-6 py-3 text-center">{{ rtrim(rtrim(number_format((float) $record->hours_conducted, 2, '.', ''), '0'), '.') }}</td>
                            <td class="px-6 py-3 text-center">
                                @if (! $record->is_cancelled)
                                    <button type="button" wire:click="cancelRecord({{ $record->id }})"
                                        wire:confirm="Отменить эту запись?"
                                        class="text-xs text-red-500 hover:text-red-600">Отменить</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-8 text-center text-gray-500">Записей пока нет.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
