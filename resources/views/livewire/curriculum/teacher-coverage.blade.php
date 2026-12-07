<div class="space-y-4">
    {{-- Фильтры --}}
    <div class="flex flex-col sm:flex-row sm:items-center gap-3">
        <div class="inline-flex rounded-lg border border-gray-200 dark:border-gray-700 p-0.5 bg-gray-50 dark:bg-gray-800 text-sm">
            @foreach (['semester' => 'Текущее полугодие', 'year' => 'Весь учебный год'] as $value => $label)
                <button type="button" wire:click="$set('scope', '{{ $value }}')"
                    class="px-3 py-1.5 rounded-md whitespace-nowrap transition-colors {{ $scope === $value ? 'bg-white dark:bg-gray-700 shadow-sm font-medium text-gray-900 dark:text-white' : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200' }}">{{ $label }}</button>
            @endforeach
        </div>
        <select wire:model.live="departmentId"
            class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            <option value="">Все кафедры</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}">{{ $department->name }}</option>
            @endforeach
        </select>
        <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300 cursor-pointer select-none">
            <input type="checkbox" wire:model.live="onlyMissing" class="rounded border-gray-300 dark:border-gray-600">
            Только где не хватает
        </label>
        <div class="sm:ml-auto text-sm text-gray-500 dark:text-gray-400" wire:loading.remove>
            Загружено <span class="font-semibold text-emerald-600 dark:text-emerald-400">{{ $totals['assigned'] }} ч</span>
            · не хватает <span class="font-semibold {{ $totals['missing'] ? 'text-red-600 dark:text-red-400' : 'text-gray-500' }}">{{ $totals['missing'] }} ч</span>
        </div>
        <div class="sm:ml-auto text-sm text-gray-400" wire:loading>Считаю…</div>
    </div>

    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300 flex items-start justify-between gap-3">
            <span>✓ {{ $notice }}. Преподаватель уже есть в учебном плане и в расписании.</span>
            <button type="button" wire:click="$set('notice', null)" class="text-emerald-600/70 hover:text-emerald-700">✕</button>
        </div>
    @endif

    <p class="text-xs text-gray-400 dark:text-gray-500">
        «Загружено» — часы дисциплин, на которые назначен преподаватель; «не хватает» — часы без преподавателя
        ({{ $scope === 'year' ? 'оба полугодия текущего курса' : 'текущее полугодие' }}). Практики, экзамены и заголовки ПМ не учитываются.
        Выбор преподавателя сразу сохраняется — на все полугодия текущего курса, где у группы по дисциплине его ещё нет.
    </p>

    {{-- Специальность → группа → дисциплины --}}
    <div class="space-y-2">
        @forelse ($specialties as $specialty)
            @php
                $specOpen = $expandedSpecialties[$specialty['id']] ?? false;
                $pct = $specialty['total'] ? (int) round($specialty['assigned'] * 100 / $specialty['total']) : 100;
            @endphp
            {{-- Без overflow-hidden: иначе выпадающий список преподавателей обрезается краем блока. --}}
            <div class="rounded-lg border border-gray-200 dark:border-gray-700" wire:key="spec-{{ $specialty['id'] }}">
                <button type="button" wire:click="toggleSpecialty({{ $specialty['id'] }})"
                    class="w-full flex items-center gap-3 px-4 py-3 bg-gray-50 dark:bg-gray-700/50 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors text-left {{ $specOpen ? 'rounded-t-lg' : 'rounded-lg' }}">
                    <svg class="w-4 h-4 text-gray-400 transition-transform shrink-0 {{ $specOpen ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    <div class="flex-1 min-w-0">
                        <p class="font-medium text-gray-900 dark:text-white truncate">
                            <span class="text-xs font-bold text-gray-500 dark:text-gray-400 mr-1">{{ $specialty['code'] }}</span>{{ $specialty['name'] }}
                        </p>
                        <p class="text-xs text-gray-400 dark:text-gray-500 truncate">{{ $specialty['department'] }} · групп: {{ count($specialty['groups']) }}@if ($specialty['missingCount']) · без преподавателя: {{ $specialty['missingCount'] }} дисц.@endif</p>
                    </div>
                    @include('livewire.curriculum.partials.coverage-badges', ['row' => $specialty, 'pct' => $pct])
                </button>

                @if ($specOpen)
                    <div class="border-t border-gray-200 dark:border-gray-700 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($specialty['groups'] as $group)
                            @continue($onlyMissing && $group['missing'] === 0 && collect($justAssigned)->where('group_id', $group['id'])->isEmpty())
                            @php
                                $groupOpen = $expandedGroups[$group['id']] ?? false;
                                $gPct = $group['total'] ? (int) round($group['assigned'] * 100 / $group['total']) : 100;
                                $assignedHere = collect($justAssigned)->where('group_id', $group['id']);
                            @endphp
                            <div wire:key="grp-{{ $group['id'] }}">
                                <div role="button" tabindex="0" wire:click="toggleGroup({{ $group['id'] }})"
                                    class="w-full flex items-center gap-3 px-4 py-2.5 pl-10 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700/30 transition-colors text-left cursor-pointer">
                                    <svg class="w-3.5 h-3.5 text-gray-400 transition-transform shrink-0 {{ $groupOpen ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-900 dark:text-white"><a href="{{ route('groups.show', $group['id']) }}" @click.stop class="hover:text-emerald-600 hover:underline" title="Страница группы">{{ $group['name'] }}</a> <span class="text-xs text-gray-400 font-normal">· {{ $group['course'] }} курс · {{ implode(' и ', $group['semesters']) }} сем.</span></p>
                                        @if (! $group['hasPlan'])
                                            <p class="text-xs text-amber-600">Учебный план не привязан к группе</p>
                                        @elseif (count($group['missingDisciplines']))
                                            <p class="text-xs text-gray-400 dark:text-gray-500">без преподавателя: {{ count($group['missingDisciplines']) }} дисц.</p>
                                        @endif
                                    </div>
                                    @include('livewire.curriculum.partials.coverage-badges', ['row' => $group, 'pct' => $gPct])
                                </div>

                                @if ($groupOpen)
                                    <div class="bg-gray-50/60 dark:bg-gray-900/20 px-4 py-2 pl-16 space-y-1.5">
                                        @foreach ($group['missingDisciplines'] as $discipline)
                                            <div class="flex flex-col md:flex-row md:items-center gap-2 md:gap-4 py-1.5" wire:key="miss-{{ $discipline['key'] }}">
                                                <div class="flex-1 min-w-0">
                                                    <p class="text-sm text-gray-900 dark:text-gray-100"><a href="{{ route('curriculum.show', $discipline['plan_id']) }}" class="hover:text-emerald-600 hover:underline" title="Учебный план группы">{{ $discipline['name'] }}</a></p>
                                                    <p class="text-xs text-gray-400 dark:text-gray-500">{{ $discipline['hours'] }} ч · {{ implode(' и ', $discipline['semesters']) }} семестр @if ($discipline['category'] === 'pe') · физкультура @endif</p>
                                                </div>
                                                <div class="w-full md:w-80 shrink-0" wire:key="pick-{{ $discipline['key'] }}">
                                                    <x-searchable-select model="pick.{{ $discipline['key'] }}" :options="$this->teacherOptions($discipline['discipline_id'])"
                                                        none-label="Назначить преподавателя…" placeholder="Поиск по фамилии…" />
                                                </div>
                                            </div>
                                        @endforeach
                                        @foreach ($assignedHere as $done)
                                            <div class="flex items-center gap-2 py-1.5 text-sm text-emerald-700 dark:text-emerald-400">
                                                <span>✓</span><span class="truncate">{{ $done['discipline'] }}</span><span class="text-gray-400">—</span><span class="font-medium">{{ $done['teacher'] }}</span>
                                            </div>
                                        @endforeach
                                        @if (empty($group['missingDisciplines']) && $assignedHere->isEmpty())
                                            <p class="text-sm text-gray-400 py-1.5">Все дисциплины с преподавателями</p>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @empty
            <div class="text-center py-12 text-gray-400 italic">
                {{ $onlyMissing ? 'Во всех группах назначены преподаватели' : 'Групп нет' }}
            </div>
        @endforelse
    </div>
</div>
