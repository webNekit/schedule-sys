<div class="space-y-4" x-data>
    <div class="flex items-center justify-between">
        <h2 class="text-lg font-bold">Предпросмотр нагрузки — {{ $group->name }}</h2>
        <a href="{{ route('groups.show', $group) }}" class="text-sm text-emerald-600 hover:text-emerald-700">← Назад к группе</a>
    </div>


    @php
        $planDisciplines = $plan ? \App\Models\CurriculumDiscipline::where('curriculum_plan_id', $plan->id)->with('semesters')->get() : collect();
        $planCourse = $group->current_course;
        $planForCourse = $planDisciplines->filter(fn($d) => $d->semesters->where('course_number', $planCourse)->isNotEmpty());
        $workloadDiscNames = collect($previewData['rows'] ?? [])->pluck('discipline.name')->filter()->map(fn($n) => mb_strtolower(trim($n)))->unique();
        $workloadSubjects = collect($previewData['rows'] ?? [])->pluck('subject')->filter()->map(fn($n) => mb_strtolower(trim($n)))->unique();
        $matched = $planForCourse->filter(fn($d) => $workloadDiscNames->contains(mb_strtolower($d->name)) || $workloadSubjects->contains(mb_strtolower($d->name)))->count();
        $missing = $planForCourse->filter(fn($d) => !$workloadDiscNames->contains(mb_strtolower($d->name)) && !$workloadSubjects->contains(mb_strtolower($d->name)));
        $extra = collect($previewData['rows'] ?? [])->filter(fn($r) => empty($r['discipline_found']))->count();
        $contact = fn($c) => ($c->hours_lecture ?? 0) + ($c->hours_practice ?? 0) + ($c->hours_lab ?? 0) + ($c->hours_consultation ?? 0);
        $planHoursTotal = $planForCourse->flatMap->semesters->where('course_number', $planCourse)->sum(fn($c) => $contact($c));
        $workloadHoursTotal = collect($previewData['rows'] ?? [])->flatMap(fn($r) => $r['hours'] ?? [])->map(fn($h) => (int)$h)->sum();
    @endphp
    <div class="bg-white dark:bg-gray-800 border border-slate-200 dark:border-gray-700 rounded-xl overflow-hidden">
        <div class="p-4 border-b border-slate-200 dark:border-gray-700">
            <h3 class="text-sm font-bold text-gray-900 dark:text-white">Соответствие — Дисциплины из плана на {{ $academicYear?->name ?? '' }} ({{ $planCourse }} курс)</h3>
            <div class="mt-2 grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                <div class="rounded-lg border border-slate-200 dark:border-gray-700 bg-slate-50 dark:bg-gray-700/30 p-2">
                    <div class="text-[11px] text-slate-500 uppercase tracking-wide">В плане</div>
                    <div class="text-lg font-bold text-gray-900 dark:text-white">{{ $planForCourse->count() }} <span class="text-xs font-normal text-slate-500">дисц. / {{ $planHoursTotal }} ч.</span></div>
                </div>
                <div class="rounded-lg border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-900/20 p-2">
                    <div class="text-[11px] text-emerald-600 dark:text-emerald-400 uppercase tracking-wide">В нагрузке</div>
                    <div class="text-lg font-bold text-emerald-700 dark:text-emerald-300">{{ collect($previewData['rows'] ?? [])->count() }} <span class="text-xs font-normal">строк / {{ $workloadHoursTotal }} ч.</span></div>
                </div>
                <div class="rounded-lg border {{ $matched === $planForCourse->count() ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50' }} dark:border-amber-800 dark:bg-amber-900/20 p-2">
                    <div class="text-[11px] uppercase tracking-wide {{ $matched === $planForCourse->count() ? 'text-emerald-600' : 'text-amber-600' }}">Совпало</div>
                    <div class="text-lg font-bold {{ $matched === $planForCourse->count() ? 'text-emerald-700' : 'text-amber-700' }}">{{ $matched }} <span class="text-xs font-normal">из {{ $planForCourse->count() }}</span></div>
                </div>
                <div class="rounded-lg border {{ $missing->isEmpty() && $extra==0 ? 'border-emerald-200 bg-emerald-50' : 'border-red-200 bg-red-50' }} dark:border-red-800 dark:bg-red-900/20 p-2">
                    <div class="text-[11px] uppercase tracking-wide {{ $missing->isEmpty() && $extra==0 ? 'text-emerald-600' : 'text-red-600' }}">Проблемы</div>
                    <div class="text-sm font-bold {{ $missing->isEmpty() && $extra==0 ? 'text-emerald-700' : 'text-red-700' }}">@if($missing->isEmpty() && $extra==0) Нет @else {{ $missing->count() }} пропущено, {{ $extra }} лишних @endif</div>
                </div>
            </div>
            @if($missing->isNotEmpty())
                <div class="mt-3 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-2">
                    <div class="text-xs font-semibold text-amber-700 dark:text-amber-300 mb-1">Пропущены в нагрузке (есть в плане, нет в файле):</div>
                    <div class="flex flex-wrap gap-1">
                        @foreach($missing as $d)
                            @php $missHours = $d->semesters->where('course_number', $planCourse)->sum(fn($c) => ($c->hours_lecture ?? 0)+($c->hours_practice ?? 0)+($c->hours_lab ?? 0)+($c->hours_consultation ?? 0)); @endphp
                            <span class="px-2 py-0.5 rounded-full bg-white dark:bg-gray-800 border border-amber-200 dark:border-amber-700 text-xs">{{ $d->code ? $d->code.' ' : '' }}{{ $d->name }} <span class="text-slate-400">({{ $missHours }} ч.)</span></span>
                        @endforeach
                    </div>
                </div>
            @endif
            @if($extra > 0)
                <div class="mt-2 text-xs text-amber-600 dark:text-amber-400">{{ $extra }} строк из нагрузки не найдены в плане — проверьте названия дисциплин.</div>
            @endif
        </div>
        <div class="p-3 bg-slate-50 dark:bg-gray-700/50 border-b border-slate-200 dark:border-gray-700">
            <p class="text-sm font-medium text-gray-900 dark:text-white">Группа {{ $group->name }} — {{ $group->current_course }} курс, {{ $academicYear?->name ?? '' }}</p>
            <p class="text-xs text-slate-500 dark:text-gray-400">План: {{ $plan?->name ?? '—' }}</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-xs table-fixed">
                <colgroup>
                    <col class="w-[36px]">
                    <col class="w-[320px]">
                    <col class="w-[260px]">
                    <col class="w-[90px]">
                    <col class="w-[120px]">
                </colgroup>
                <thead>
                    <tr class="bg-slate-100 dark:bg-gray-700">
                        <th class="px-2 py-1 text-left text-gray-700 dark:text-gray-300"><input type="checkbox" wire:change="toggleSelectAll($event.target.checked)" :checked="count($selectedRows) === count($previewData['rows'] ?? []) && count($previewData['rows'] ?? []) > 0"></th>
                        <th class="px-2 py-1 text-left text-gray-700 dark:text-gray-300">Дисциплина</th>
                        <th class="px-2 py-1 text-left text-gray-700 dark:text-gray-300">Преподаватель (Excel → Текущий)</th>
                        <th class="px-2 py-1 text-center text-gray-700 dark:text-gray-300">Часы (семестры)</th>
                        <th class="px-2 py-1 text-center text-gray-700 dark:text-gray-300">Статус</th>
                    </tr>
                </thead>
                <tbody>
                    @if(empty($previewData['rows']))
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-400">Нет данных предпросмотра. Вернитесь на страницу группы, загрузите Excel и нажмите «Предпросмотр».</td></tr>
                    @endif
                    @foreach(($previewData['rows'] ?? []) as $idx => $row)
                        @php
                            $planHours = $row['hours_in_plan'] ?? 0;
                            $rowHours = is_array($row['hours'] ?? null) ? array_sum(array_map('intval', $row['hours'])) : (int)($row['hours'][0] ?? 0);
                            $courseForDisc = $group->current_course;
                            $contact = fn($c) => ($c->hours_lecture ?? 0) + ($c->hours_practice ?? 0) + ($c->hours_lab ?? 0) + ($c->hours_consultation ?? 0);
                            $discTotal = 0;
                            if(!empty($row['discipline']['id'])){
                                $discTotal = \App\Models\CurriculumSemester::where('discipline_id', $row['discipline']['id'])->where('course_number', $courseForDisc)->get()->sum(fn($c) => $contact($c));
                                if($discTotal==0) $discTotal = \App\Models\CurriculumSemester::where('discipline_id', $row['discipline']['id'])->get()->sum(fn($c) => $contact($c));
                            } elseif($plan){
                                $discTotal = \App\Models\CurriculumDiscipline::where('curriculum_plan_id', $plan->id)->where('name', $row['subject'] ?? '')->withSum('semesters as total', 'hours_total')->first()?->total ?? 0;
                            }
                        @endphp
                        <tr wire:key="row-{{ $idx }}" class="border-t border-slate-200 dark:border-gray-700 {{ ($row['discipline_found'] ?? false) && ($row['teacher_found'] ?? false) && !($row['needs_replacement'] ?? false) ? 'bg-emerald-50/30 dark:bg-emerald-900/10' : 'bg-amber-50/30 dark:bg-amber-900/10' }}">
                            <td class="px-2 py-1"><input type="checkbox" wire:model.live="selectedRows" value="{{ $idx }}" class="rounded border-gray-300 text-emerald-600"></td>
                            <td class="px-2 py-1 font-medium text-gray-900 dark:text-white">
                                <div class="text-sm font-semibold">{{ $row['subject'] }}</div>
                                @if($row['discipline_found'])
                                    <div class="text-xs px-1.5 py-0.5 rounded bg-emerald-100 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300 inline-block mt-1">найдена → {{ $row['discipline']['name'] }}</div>
                                @else
                                    <div class="text-xs px-1.5 py-0.5 rounded bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-300 inline-block mt-1">не найдена</div>
                                @endif
                                <div class="mt-1 max-w-[300px]">
                                    @php
                                        $discOptions = \App\Models\CurriculumDiscipline::where('curriculum_plan_id', $plan?->id)->orderBy('name')->get()->map(fn($d) => ['id' => (string)$d->id, 'label' => ($d->code ? $d->code.' ' : '').$d->name])->toArray();
                                    @endphp
                                    <x-searchable-select model="disciplineOverrides.{{ $idx }}" :options="$discOptions" none-label="— Исправить дисциплину —" placeholder="Поиск дисциплины..." />
                                </div>
                                @if($row['discipline_found'])
                                    <div class="text-xs text-slate-500 dark:text-gray-400 mt-1">В плане: {{ $discTotal ?: $planHours }} ч. · В нагрузке: {{ $rowHours }} ч. @if($discTotal && $rowHours > $discTotal) <span class="text-red-500">превышение</span> @endif</div>
                                @endif
                                @if(!$row['hours_match'] && $row['discipline_found'])
                                    <div class="text-xs text-red-600 dark:text-red-400">часы {{ implode('/', $row['hours']) }} vs план {{ $row['hours_in_plan'] }}</div>
                                @endif
                            </td>
                            <td class="px-2 py-1 text-gray-900 dark:text-white">
                                <div class="text-sm">{{ $row['teacher_label'] }} <span class="text-slate-400">→</span> {{ $row['current_teacher_label'] ?? '—' }}</div>
                                <div class="mt-1 max-w-[240px]">
                                    @php
                                        $teachOptions = \App\Models\Teacher::where('is_active', true)->orderBy('last_name')->limit(100)->get()->map(fn($t) => ['id' => (string)$t->id, 'label' => $t->full_name])->toArray();
                                    @endphp
                                    <x-searchable-select model="teacherOverrides.{{ $idx }}" :options="$teachOptions" none-label="— Исправить преподавателя —" placeholder="Поиск преподавателя..." />
                                </div>
                                @if($row['needs_replacement'] ?? false)
                                    <div class="text-[10px] px-1 py-0.5 rounded bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300 inline-block mt-1">требует замены (сейчас {{ $row['current_teacher_label'] ?? '—' }})</div>
                                @elseif($row['teacher_found'] ?? false)
                                    <span class="ml-1 text-[10px] px-1 py-0.5 rounded bg-emerald-100 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300">найден</span>
                                @else
                                    <span class="inline-flex items-center gap-1 ml-1 text-[10px] px-1.5 py-0.5 rounded bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300">будет создан <button type="button" wire:click="openTeacherCreate({{ $idx }})" class="ml-1 w-4 h-4 rounded-full bg-emerald-500 text-white flex items-center justify-center hover:bg-emerald-600" title="Добавить преподавателя">+</button></span>
                                @endif
                            </td>
                            <td class="px-2 py-1 text-center text-gray-700 dark:text-gray-300">
                                <div>{{ implode(' / ', $row['hours'] ?? []) }}</div>
                                <div class="text-[10px] text-slate-400">план {{ $planHours ?: $discTotal }} ч.</div>
                            </td>
                            <td class="px-2 py-1 text-center">
                                @if(($row['discipline_found'] ?? false) && ($row['teacher_found'] ?? false) && ($row['hours_match'] ?? false) && !($row['needs_replacement'] ?? false))
                                    <span class="text-emerald-600 dark:text-emerald-400">✓ Готов</span>
                                    <div class="text-[10px] text-slate-400">{{ $row['status_comment'] ?? '' }}</div>
                                @else
                                    <span class="text-amber-600 dark:text-amber-400">⚠ Требует внимания</span>
                                    <div class="text-[10px] text-amber-700 dark:text-amber-300 mt-0.5">{{ $row['status_comment'] ?? '' }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="p-3 bg-slate-50 dark:bg-gray-700/50 border-t border-slate-200 dark:border-gray-700 flex flex-wrap justify-between items-center gap-2">
            <div class="flex items-center gap-2">
                <span class="text-xs text-slate-500 dark:text-gray-400">Выбрано: {{ count($selectedRows) }}</span>
                @if(session('message'))
                    <span class="text-xs px-2 py-1 rounded-full bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300">{{ session('message') }}</span>
                @endif
                @if(session('error'))
                    <span class="text-xs px-2 py-1 rounded-full bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 text-red-700 dark:text-red-300">{{ session('error') }}</span>
                @endif
            </div>
            <button wire:click="importSelected" wire:loading.attr="disabled" wire:target="importSelected" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-sm inline-flex items-center gap-2">
                <span wire:loading.remove wire:target="importSelected">Импортировать выбранные</span>
                <span wire:loading wire:target="importSelected" class="inline-flex items-center gap-1.5"><svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg> Импорт...</span>
            </button>
        </div>
    </div>

    <div class="bg-white dark:bg-gray-800 border border-slate-200 dark:border-gray-700 rounded-xl overflow-hidden mt-4">
        <div class="p-3 bg-slate-50 dark:bg-gray-700/50 border-b border-slate-200 dark:border-gray-700">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Оригинал Excel (как в файле)</h3>
        </div>
        <div class="overflow-x-auto max-h-[60vh]">
            <table class="w-full text-xs border-collapse">
                @foreach(($previewData['raw_rows'] ?? []) as $rowIdx => $row)
                    <tr class="{{ $rowIdx < 6 ? 'bg-slate-100 dark:bg-gray-700 font-semibold' : 'bg-white dark:bg-gray-800' }}">
                        @foreach($row as $cell)
                            <td class="border border-slate-200 dark:border-gray-700 px-2 py-1 text-gray-900 dark:text-white {{ $rowIdx < 6 ? 'bg-slate-100 dark:bg-gray-700' : '' }}">{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </table>
        </div>
    </div>
</div>

