<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Учебные планы</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ match ($tab) { 'stats' => 'Специальность → группа → дисциплины без преподавателя', 'progress' => 'Выполнение плана по опубликованным расписаниям', 'load' => 'Нагрузка преподавателей по неделям полугодия', default => 'Кафедры → учебный год → планы' } }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex items-center gap-2">
            <a href="{{ route('curriculum.workload') }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-gray-300 text-sm font-medium text-gray-700 hover:border-emerald-500 hover:text-emerald-700 dark:border-gray-600 dark:text-gray-200">
                Импорт нагрузки
            </a>
            <button wire:click="openImportForm" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium transition-colors">
                + Импортировать план
            </button>
        </div>
    </div>

    @if (session('message'))
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300">
            {{ session('message') }}
        </div>
    @endif
    @if (session('error'))
        <div class="p-3 bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 rounded-lg text-sm text-red-700 dark:text-red-300">
            {{ session('error') }}
        </div>
    @endif

    {{-- Вкладки: учебные планы / статистика назначения преподавателей --}}
    <div class="flex gap-1 border-b border-gray-200 dark:border-gray-700">
        @foreach (['plans' => 'Учебные планы', 'stats' => 'Статистика', 'progress' => 'Выполнение', 'load' => 'Нагрузка по неделям'] as $tabKey => $tabLabel)
            <button type="button" wire:click="$set('tab', '{{ $tabKey }}')"
                class="px-4 py-2 -mb-px text-sm font-medium border-b-2 transition-colors {{ $tab === $tabKey ? 'border-emerald-500 text-emerald-700 dark:text-emerald-400' : 'border-transparent text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200' }}">{{ $tabLabel }}</button>
        @endforeach
    </div>

    @if ($tab === 'stats')
        <livewire:curriculum.teacher-coverage />
    @elseif ($tab === 'progress')
        <livewire:curriculum.plan-progress />
    @elseif ($tab === 'load')
        <livewire:curriculum.teacher-week-load />
    @else
    <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 overflow-hidden shadow-sm">
        <div class="p-4 border-b border-gray-100 dark:border-gray-700">
            <div class="flex flex-col sm:flex-row gap-3">
                <div class="flex-1">
                    <input type="text" wire:model.live="search" placeholder="Поиск планов..."
                        class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-4 py-2 text-sm text-gray-900 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500 outline-none transition-colors">
                </div>
                <select wire:model.live="statusFilter"
                    class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-4 py-2 text-sm text-gray-900 dark:text-gray-200 focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500 outline-none transition-colors">
                    <option value="">Все статусы</option>
                    <option value="active">Активные</option>
                    <option value="inactive">Неактивные</option>
                </select>
                @if($search || $statusFilter)
                    <button wire:click="resetFilters"
                        class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition-colors">
                        Сбросить
                    </button>
                @endif
            </div>
        </div>

        <div class="p-4 space-y-2">
            @forelse($departments as $department)
                @php
                    $deptSpecialtyIds = $department->specialties->pluck('id');
                    $deptPlans = $plans->whereIn('specialty_id', $deptSpecialtyIds);
                    $plansByYear = $deptPlans->groupBy(fn($p) => $p->academic_year_id ?? 0);
                @endphp
                <div class="rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden">
                    <button wire:click="toggleDepartment({{ $department->id }})"
                        class="w-full flex items-center gap-3 px-4 py-3 bg-gray-50 dark:bg-gray-700/50 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors text-left">
                        <svg class="w-4 h-4 text-gray-400 transition-transform {{ ($expandedDepartments[$department->id] ?? false) ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                        </svg>
                        <div class="w-8 h-8 rounded-lg bg-emerald-50 dark:bg-emerald-900/30 flex items-center justify-center text-sm font-bold text-emerald-600 dark:text-emerald-400">К</div>
                        <div class="flex-1">
                            <p class="font-medium text-gray-900 dark:text-white">{{ $department->name }}</p>
                            <p class="text-xs text-gray-400 dark:text-gray-500">{{ $department->short_name ?? '' }} • {{ $deptPlans->count() }}</p>
                        </div>
                    </button>

                    @if($expandedDepartments[$department->id] ?? false)
                        <div class="border-t border-gray-200 dark:border-gray-700">
                            @php
                                $currentYear = $academicYears->firstWhere('is_current', true) ?? $academicYears->first();
                                $currentYearId = $currentYear?->id ?? 0;
                                $hasPlans = $deptPlans->isNotEmpty();
                                $yearsToShow = $academicYears->filter(fn($y) => $deptPlans->where('academic_year_id', $y->id)->isNotEmpty());
                                if($currentYear && !$yearsToShow->contains('id', $currentYearId)){
                                    $yearsToShow = $yearsToShow->prepend($currentYear);
                                }
                                if($yearsToShow->isEmpty()){
                                    $yearsToShow = $academicYears->take(1);
                                }
                            @endphp
                            @forelse($yearsToShow as $year)
                                @php
                                    $yearId = $year->id;
                                    $yearPlans = $deptPlans->where('academic_year_id', $yearId);
                                    $isExpanded = $expandedYears[$yearId] ?? false;
                                    $yearName = $year->name;
                                @endphp
                                <div class="border-b border-gray-100 dark:border-gray-700 last:border-b-0">
                                    <button wire:click="toggleYear({{ $yearId }})"
                                        class="w-full flex items-center gap-3 px-4 py-2.5 pl-12 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700/30 transition-colors text-left">
                                        <svg class="w-3.5 h-3.5 text-gray-400 transition-transform {{ $isExpanded ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                                        </svg>
                                        <span class="text-sm font-medium {{ $yearId === $currentYearId ? 'text-emerald-700 dark:text-emerald-400 font-bold' : 'text-gray-700 dark:text-gray-300' }}">{{ $yearName }} @if($yearId === $currentYearId) <span class="ml-1 text-[10px] px-1.5 py-0.5 rounded bg-emerald-50 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">Текущий</span> @endif</span>
                                        <span class="ml-auto text-xs px-2 py-0.5 rounded-full {{ $yearPlans->isEmpty() ? 'bg-gray-100 dark:bg-gray-700 text-gray-400' : 'bg-emerald-50 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300' }}">{{ $yearPlans->count() }}</span>
                                    </button>

                                    @if($isExpanded)
                                        <div class="border-t border-gray-100 dark:border-gray-700 bg-gray-50/30 dark:bg-gray-900/20">
                                            @php $plansBySpec = $yearPlans->groupBy('specialty_id'); @endphp
                                            @foreach($plansBySpec as $specId => $specPlans)
                                                @php $spec = $specPlans->first()->specialty; $specExpanded = $expandedSpecialties[$specId] ?? false; @endphp
                                                <div class="border-b border-gray-200 dark:border-gray-700 last:border-b-0">
                                                    <button wire:click="toggleSpecialty({{ $specId }})" class="w-full flex items-center gap-2 px-4 py-2 pl-16 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700/30 text-left">
                                                        <svg class="w-3 h-3 text-gray-400 transition-transform {{ $specExpanded ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                                                        <span class="text-xs font-bold text-gray-600 dark:text-gray-300">{{ $spec->code ?? '' }}</span>
                                                        <span class="text-sm font-medium text-gray-800 dark:text-gray-200 truncate">{{ $spec->name ?? 'Специальность' }}</span>
                                                        <span class="ml-auto text-xs px-1.5 py-0.5 rounded-full bg-gray-100 dark:bg-gray-700 text-gray-500">{{ $specPlans->count() }}</span>
                                                    </button>
                                                    @if($specExpanded)
                                                        <div class="bg-white dark:bg-gray-800">
                                                            @forelse($specPlans as $plan)
                                                @php
                                                    $assigns = \App\Models\GroupCurriculumAssignment::where('curriculum_plan_id', $plan->id)->with('group')->get();
                                                    $isBound = $assigns->isNotEmpty() || $plan->group_id;
                                                    if($isBound && $assigns->isEmpty() && $plan->group){
                                                        $assigns = collect([(object)['group' => $plan->group, 'course_number' => $plan->course_number, 'group_id' => $plan->group_id]]);
                                                    }
                                                @endphp
                                                <div class="flex items-center gap-3 px-4 py-2.5 pl-20 hover:bg-white dark:hover:bg-gray-800 transition-colors group">
                                                    <a href="{{ route('curriculum.show', $plan) }}" class="flex items-center gap-3 flex-1 min-w-0">
                                                        <div class="w-6 h-6 rounded-md bg-amber-50 dark:bg-amber-900/30 flex items-center justify-center text-xs font-bold text-amber-600 dark:text-amber-400 shrink-0">П</div>
                                                        <div class="flex-1 min-w-0">
                                                            @if($editingPlanId === $plan->id)
                                                                <div class="flex items-center gap-2" wire:click.stop>
                                                                    <input type="text" wire:model="editingPlanName" wire:keydown.enter="savePlanName" wire:keydown.escape="cancelEditPlanName" class="flex-1 rounded border border-emerald-500 px-2 py-1 text-sm" autofocus>
                                                                    <button wire:click="savePlanName" class="p-1 text-emerald-600 hover:text-emerald-800">✓</button>
                                                                    <button wire:click="cancelEditPlanName" class="p-1 text-gray-400 hover:text-gray-600">✕</button>
                                                                </div>
                                                            @else
                                                                <p class="text-sm font-medium text-gray-900 dark:text-white group-hover:text-emerald-600 dark:group-hover:text-emerald-400 truncate">{{ $plan->name }} @if($plan->course_number) <span class="text-amber-600">{{ $plan->course_number }} курс</span> @endif <span class="text-xs text-gray-400">· {{ $plan->specialty?->short_name ?? '' }}</span></p>
                                                            @endif
                                                            <p class="text-xs text-gray-400 dark:text-gray-500 truncate">{{ $plan->specialty?->name ?? '' }} • {{ $plan->version ?? '1.0' }} • {{ $plan->total_hours ?? 0 }} ч. @if($isBound) • {{ $assigns->map(fn($a) => ($a->group?->name ?? 'Гр.'.$a->group_id).' ('.$a->course_number.'к)')->implode(', ') }} @endif</p>
                                                        </div>
                                                    </a>
                                                    <div class="shrink-0 flex items-center gap-1.5">
                                                        @if($editingPlanId !== $plan->id)
                                                            <button wire:click.stop="editPlanName({{ $plan->id }})" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 hover:bg-gray-100 dark:hover:bg-gray-700" title="Редактировать название">✎</button>
                                                        @endif
                                                        @if($isBound)
                                                            @foreach($assigns as $a)
                                                                <span class="px-2 py-1 rounded-full text-xs font-medium bg-emerald-50 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800">{{ $a->group?->name ?? 'Группа' }}</span>
                                                            @endforeach
                                                        @endif
                                                    </div>
                                                    <button wire:click.stop="deletePlan({{ $plan->id }})" wire:confirm="Удалить учебный план?" class="shrink-0 p-1.5 rounded-lg text-red-400 hover:text-white hover:bg-red-500 transition-colors opacity-0 group-hover:opacity-100">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                                    </button>
                                                </div>
                                            @empty
                                                <div class="px-4 py-3 pl-20 text-sm text-gray-400">Учебных планов нет</div>
                                            @endforelse
                                                        </div>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @empty
                                <div class="px-4 py-3 pl-12 text-sm text-gray-400">Нет планов в этой кафедре</div>
                            @endforelse
                        </div>
                    @endif
                </div>
            @empty
                <div class="text-center py-12 text-gray-400 italic">Учебные планы не найдены</div>
            @endforelse
        </div>
    </div>
    @endif
    @if($showAssignForm)
        @teleport('#detail-body')
            <div class="rounded-xl border border-slate-200 bg-surface p-4">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="font-semibold">Привязать план к группе</h3>
                    <button wire:click="closeAssignForm" class="drawer__close">✕</button>
                </div>
                <div class="space-y-3">
                    <div>
                        @php
                            $assignGroupOptions = \App\Models\Group::with('specialty')->where('is_active', true)->orderBy('name')->get()->map(fn($g) => ['id' => (string)$g->id, 'label' => $g->name.' ('.$g->current_course.'к) — '.($g->specialty?->short_name ?? '')])->toArray();
                            $assignPlanOptions = \App\Models\CurriculumPlan::with('group')->orderBy('name')->get()->map(fn($p) => ['id' => (string)$p->id, 'label' => $p->name.' '.($p->course_number ? $p->course_number.'к' : '').' '.($p->group?->name ?? '')])->toArray();
                        @endphp
                        <x-searchable-select label="Группа" model="assignGroupId" :options="$assignGroupOptions" none-label="Выберите группу" placeholder="Поиск группы..." />
                        @error('assignGroupId') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-searchable-select label="План" model="assignPlanId" :options="$assignPlanOptions" none-label="Выберите план" placeholder="Поиск плана..." />
                        @error('assignPlanId') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium mb-1">Курс</label>
                        <input type="number" wire:model.live="assignCourse" wire:key="assignCourse-{{ $assignGroupId ?? 'none' }}" min="1" max="6" placeholder="Авто — из группы" class="w-full rounded-lg border border-slate-200 bg-elevated px-3 py-2 text-sm">
                        <p class="text-xs text-slate-400 mt-1">После выбора группы курс подставится автоматически @if($assignCourse)<span class="ml-1 font-medium text-emerald-600">→ {{ $assignCourse }} курс</span>@endif</p>
                    </div>
                    <div class="flex justify-end gap-2 pt-2 flex-wrap">
                        <button type="button" wire:click="closeAssignForm" class="px-4 py-2 bg-slate-100 rounded-lg text-sm">Отмена</button>
                        <button wire:click="activateForAllCourses" class="px-3 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-lg text-xs">Активный для всей специальности</button>
                        <button wire:click="assignPlanToGroup(0)" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm">Привязать к группе</button>
                    </div>
                </div>
            </div>
        @endteleport
    @endif
    @if($showImportForm)
        @teleport('#detail-body')
            <div class="rounded-xl border border-slate-200 bg-surface p-4 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold">Импорт учебного плана</h3>
                    <button wire:click="closeImportForm" class="drawer__close">✕</button>
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">Файл (XML, XLSX, XLS) <span class="text-red-500">*</span></label>
                    <input type="file" wire:model="importFile" accept=".xml,.xlsx,.xls" wire:loading.attr="disabled" wire:target="importPlan" class="w-full rounded-lg border border-slate-200 bg-elevated px-3 py-2 text-sm disabled:opacity-50">
                    @error('importFile') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    @php
                        $importSpecOptions = \App\Models\Specialty::where('is_active', true)->orderBy('name')->get()->map(fn($s) => ['id' => (string)$s->id, 'label' => $s->name.' ('.$s->code.')'.($s->short_name ? ' — '.$s->short_name : '')])->toArray();
                    @endphp
                    <x-searchable-select label="Специальность" model="importSpecialtyId" :options="$importSpecOptions" none-label="Выберите" placeholder="Поиск по коду, названию или сокр..." />
                    @error('importSpecialtyId') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">Учебный год <span class="text-red-500">*</span></label>
                    <select wire:model="importAcademicYearId" class="w-full rounded-lg border border-slate-200 bg-elevated px-3 py-2 text-sm">
                        @foreach(\App\Models\AcademicYear::orderBy('year_start','desc')->get() as $y)
                            <option value="{{ $y->id }}">{{ $y->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    @php
                        $importGroupOptions = \App\Models\Group::with('specialty')->where('is_active', true)->orderBy('name')->get()->map(fn($g) => ['id' => (string)$g->id, 'label' => $g->name.' — '.($g->specialty?->short_name ?? '').' ('.$g->current_course.'к)'])->toArray();
                    @endphp
                    <x-searchable-select label="Группа (опционально)" model="importGroupId" :options="$importGroupOptions" none-label="Для всей специальности" placeholder="Поиск группы..." />
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">Курс (1-6)</label>
                    <input type="number" wire:model="importCourseNumber" min="1" max="6" placeholder="Авто из группы" class="w-full rounded-lg border border-slate-200 bg-elevated px-3 py-2 text-sm">
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" wire:click="closeImportForm" wire:loading.attr="disabled" class="px-4 py-2 bg-slate-100 rounded-lg text-sm disabled:opacity-50">Отмена</button>
                    <button wire:click="importPlan" wire:loading.attr="disabled" wire:target="importPlan,importFile" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-sm inline-flex items-center gap-2">
                        <span wire:loading.remove wire:target="importPlan">Импортировать</span>
                        <span wire:loading wire:target="importPlan" class="inline-flex items-center gap-1.5"><svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg> Импорт...</span>
                    </button>
                </div>
            </div>
        @endteleport
    @endif

</div>
