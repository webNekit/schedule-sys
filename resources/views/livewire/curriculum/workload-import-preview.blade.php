<div class="flex h-full min-h-0 flex-col overflow-hidden p-3 text-ink" @if ($waiting) wire:poll.1s="checkReady" @endif>
    <header class="mb-3 flex shrink-0 flex-wrap items-center gap-3">
        <a href="{{ route('curriculum.workload') }}" class="text-sm text-gray-500 hover:text-emerald-600">← К загрузке</a>
        <h1 class="text-base font-bold">Импорт нагрузки</h1>
        @unless ($missing || $waiting)
            <span class="text-sm text-gray-500">Лист «{{ $sheet }}». Строк: {{ $rowCount }}. Узнано: {{ $readyCount }}. Отмечено: {{ $selectedCount }}.</span>
        @endunless
        <span class="flex-1"></span>
        @unless ($missing || $waiting)
            <button type="button" wire:click="toggleReady" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm dark:border-gray-600">Отметить узнанные</button>
            <button type="button" wire:click="importSelected" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700">Импортировать отмеченные</button>
        @endunless
    </header>

    @if ($message)
        <div class="mb-3 shrink-0 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200">{{ $message }}</div>
    @endif

    @if ($waiting)
        <div class="rounded-xl border border-dashed border-gray-300 px-4 py-10 text-center text-sm text-gray-500">
            Таблица разбирается…
        </div>
    @elseif ($missing)
        <div class="rounded-xl border border-dashed border-gray-300 px-4 py-10 text-center text-sm text-gray-500">
            Сначала загрузите таблицу на странице импорта нагрузки.
            <a href="{{ route('curriculum.workload') }}" class="ml-1 underline">Выбрать файл</a>
        </div>
    @else
        @if ($headers)
            <div class="mb-3 shrink-0 rounded-xl border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                <div class="grid gap-2 sm:grid-cols-3 xl:grid-cols-6">
                    @foreach (['subject' => 'Предмет', 'group' => 'Группа', 'teacher' => 'Преподаватель', 'hours_i' => 'Часы I', 'hours_ii' => 'Часы II', 'hours' => 'Часы'] as $key => $label)
                        <label class="text-xs text-gray-500">
                            {{ $label }}
                            <select wire:model="columns.{{ $key }}" wire:change="remap" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                                <option value="">Не указана</option>
                                @foreach ($headers as $index => $header)
                                    <option value="{{ $index + 1 }}">{{ $header }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
                @if ($needsColumns)
                    <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">Укажите колонки предмета и преподавателя, чтобы система разобрала строки.</p>
                @endif
            </div>
        @endif

        <div class="grid min-h-0 flex-1 gap-3 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="flex min-h-0 flex-col overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                <div id="workload-preview-scroll" class="min-h-0 flex-1 overflow-auto">
                    <table class="workload-preview-table min-w-full border-collapse text-left text-sm">
                        <thead class="sticky top-0 bg-gray-50 text-xs uppercase text-gray-500 dark:bg-gray-900 dark:text-gray-400">
                            <tr>
                                <th class="border-r border-gray-200 px-3 py-2 dark:border-gray-700"> </th>
                                <th class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">Группа</th>
                                <th class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">Предмет</th>
                                <th class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">Преподаватель</th>
                                <th class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">Часы I</th>
                                <th class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">Часы II</th>
                                <th class="px-3 py-2">В системе</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pageRows as $index => $row)
                                <tr wire:key="workload-row-{{ $index }}" wire:click="inspect({{ $index }})"
                                    class="cursor-pointer border-t border-gray-100 dark:border-gray-700 {{ $focus === $index ? 'bg-emerald-50 dark:bg-emerald-900/20' : '' }}">
                                    <td class="border-r border-gray-200 px-3 py-2 dark:border-gray-700" wire:click.stop="toggle({{ $index }})">
                                        <input type="checkbox" class="pointer-events-none h-4 w-4" @checked(! empty($selected[$index])) @disabled(! ($row['match']['ready'] ?? false))>
                                    </td>
                                    <td class="border-r border-gray-200 px-3 py-2 whitespace-nowrap dark:border-gray-700">{{ $row['group'] ?: '—' }}</td>
                                    <td class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">{{ $row['subject'] }}</td>
                                    <td class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">{{ $row['teacher'] ?: '—' }}</td>
                                    <td class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">{{ $row['hours_i'] ?: '—' }}</td>
                                    <td class="border-r border-gray-200 px-3 py-2 dark:border-gray-700">{{ $row['hours_ii'] ?: '—' }}</td>
                                    @php
                                        $existingStatus = $row['match']['existing'] ?? null;
                                        $statusLabel = match ($existingStatus) {
                                            'same' => 'есть',
                                            'hours' => 'часы другие',
                                            'other' => 'другой преподаватель',
                                            'none' => 'нет',
                                            default => '—',
                                        };
                                    @endphp
                                    <td class="workload-status workload-status-{{ $existingStatus ?: 'unknown' }} px-3 py-2 whitespace-nowrap">{{ $statusLabel }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($pages > 1)
                    <div class="flex shrink-0 items-center justify-between border-t border-gray-200 px-4 py-2 text-sm dark:border-gray-700">
                        <button type="button" wire:click="previousPage" wire:loading.attr="disabled" class="rounded-lg border px-3 py-1 dark:border-gray-600" @disabled($page <= 1)>Назад</button>
                        <span>{{ $page }} / {{ $pages }}</span>
                        <button type="button" wire:click="nextPage" wire:loading.attr="disabled" class="rounded-lg border px-3 py-1 dark:border-gray-600" @disabled($page >= $pages)>Дальше</button>
                    </div>
                @endif
            </div>

            <aside class="overflow-auto rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
                <h2 class="text-sm font-semibold">Что поняла система</h2>
                @if ($focusRow)
                    <p class="mt-2 text-sm {{ ($focusRow['match']['ready'] ?? false) ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300' }}">{{ $focusRow['match']['note'] }}</p>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs uppercase text-gray-400">В файле</dt>
                            <dd class="mt-1">{{ $focusRow['group'] ?: 'группа не указана' }} · {{ $focusRow['subject'] }} · {{ $focusRow['teacher'] ?: 'преподаватель не указан' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-400">Группа</dt>
                            <dd class="mt-1 font-medium">{{ $focusRow['match']['group'] ?: 'не найдена' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-400">Учебный план</dt>
                            <dd class="mt-1 font-medium">
                                @if (! empty($focusRow['match']['plan_url']))
                                    <a href="{{ $focusRow['match']['plan_url'] }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline hover:text-emerald-600 dark:text-emerald-300">{{ $focusRow['match']['plan'] ?: 'Открыть учебный план' }}</a>
                                @else
                                    не найден
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-400">Дисциплина</dt>
                            <dd class="mt-1 font-medium">{{ $focusRow['match']['discipline'] ?: 'не найдена' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-400">Преподаватель</dt>
                            <dd class="mt-1 font-medium">{{ $focusRow['match']['teacher'] ?: 'не найден' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-400">В системе</dt>
                            <dd class="workload-status workload-status-{{ ($focusRow['match']['existing'] ?? null) ?: 'unknown' }} mt-1 inline-flex rounded-md px-2 py-1 font-medium">{{ $focusRow['match']['existing_note'] ?: 'нельзя проверить' }}</dd>
                            @if ($planSubjects !== [] || (($focusRow['match']['plan_id'] ?? null) && (($focusRow['match']['existing'] ?? null) === 'none' || empty($focusRow['match']['discipline']))))
                                @php
                                    $selectedSubjectLabel = collect($planSubjects)->firstWhere('id', (int) $manualDisciplineId)['label'] ?? null;
                                @endphp
                                <div
                                    class="relative mt-2"
                                    wire:key="plan-subject-picker-{{ $focus }}-{{ (int) $manualDisciplineId }}"
                                    x-data="{
                                        open: false,
                                        query: '',
                                        labels: @js(array_column($planSubjects, 'label')),
                                        menuStyle: '',
                                        matches(label) {
                                            const q = this.query.trim().toLocaleLowerCase('ru');
                                            return q === '' || String(label).toLocaleLowerCase('ru').includes(q);
                                        },
                                        get empty() {
                                            return ! this.labels.some((label) => this.matches(label));
                                        },
                                        place() {
                                            const box = this.$refs.trigger.getBoundingClientRect();
                                            const gap = 6;
                                            const below = window.innerHeight - box.bottom - gap;
                                            const above = box.top - gap;
                                            const openUp = below < 220 && above > below;
                                            const max = Math.min(280, Math.max(140, openUp ? above : below));
                                            this.menuStyle = openUp
                                                ? `position:fixed;z-index:80;left:${box.left}px;width:${box.width}px;bottom:${window.innerHeight - box.top + gap}px;max-height:${max}px`
                                                : `position:fixed;z-index:80;left:${box.left}px;width:${box.width}px;top:${box.bottom + gap}px;max-height:${max}px`;
                                        },
                                        toggle() {
                                            this.open = ! this.open;
                                            if (! this.open) {
                                                return;
                                            }
                                            this.query = '';
                                            this.$nextTick(() => {
                                                this.place();
                                                this.$refs.search?.focus();
                                            });
                                        },
                                    }"
                                    @click.outside="open = false"
                                    @keydown.escape.window="open = false"
                                    @resize.window="open && place()"
                                    @scroll.window="open && place()"
                                >
                                    <button
                                        type="button"
                                        x-ref="trigger"
                                        @click="toggle()"
                                        class="flex w-full items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-left text-sm text-gray-900 hover:border-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                                    >
                                        <span class="truncate">{{ $selectedSubjectLabel ?: 'Указать предмет вручную' }}</span>
                                        <svg class="h-4 w-4 shrink-0 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                    </button>
                                    <div
                                        x-show="open"
                                        x-cloak
                                        :style="menuStyle"
                                        class="flex flex-col overflow-hidden rounded-xl border border-gray-300 bg-white shadow-2xl dark:border-gray-600 dark:bg-gray-900"
                                    >
                                        <input
                                            x-ref="search"
                                            x-model="query"
                                            type="search"
                                            placeholder="Поиск предмета в учебном плане"
                                            class="w-full border-b border-gray-200 bg-transparent px-3 py-2 text-sm text-gray-900 outline-none placeholder:text-gray-400 dark:border-gray-700 dark:text-white"
                                            @keydown.escape.stop="open = false"
                                        >
                                        <div class="min-h-0 flex-1 overflow-y-auto py-1">
                                            @foreach ($planSubjects as $subject)
                                                <button
                                                    type="button"
                                                    wire:key="plan-subject-{{ $focus }}-{{ $subject['id'] }}"
                                                    x-show="matches(@js($subject['label']))"
                                                    @click="open = false; $wire.bindDiscipline({{ $subject['id'] }})"
                                                    class="flex w-full px-3 py-2 text-left text-sm {{ (int) $manualDisciplineId === (int) $subject['id'] ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200' : 'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800' }}"
                                                >
                                                    <span class="truncate">{{ $subject['label'] }}</span>
                                                </button>
                                            @endforeach
                                            <p x-show="empty" x-cloak class="px-3 py-2 text-sm text-gray-500">В учебном плане нет такого предмета</p>
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>
                        <div>
                            <dt class="text-xs uppercase text-gray-400">Часы</dt>
                            <dd class="mt-1">I полугодие: {{ $focusRow['hours_i'] }} · II полугодие: {{ $focusRow['hours_ii'] }}</dd>
                        </div>
                    </dl>
                @else
                    <p class="mt-2 text-sm text-gray-500">Отметьте строку, и здесь появится привязка.</p>
                @endif
            </aside>
        </div>
    @endif
</div>
