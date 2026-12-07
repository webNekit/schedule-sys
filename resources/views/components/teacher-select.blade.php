@props([
    'label' => 'Преподаватель',
    'model' => '',
    'required' => false,
    'hint' => '',
    'error' => '',
])

@php
    $currentYear = \App\Models\AcademicYear::where('is_current', true)->first() ?? \App\Models\AcademicYear::orderByDesc('year_start')->first();
    $yearId = $currentYear?->id;
    $semester = 1;
    if ($currentYear) {
        try {
            $today = \Illuminate\Support\Carbon::today();
            $firstStart = $currentYear->first_semester_start ? \Illuminate\Support\Carbon::parse($currentYear->first_semester_start) : null;
            $firstEnd = $currentYear->first_semester_end ? \Illuminate\Support\Carbon::parse($currentYear->first_semester_end) : null;
            $secondStart = $currentYear->second_semester_start ? \Illuminate\Support\Carbon::parse($currentYear->second_semester_start) : null;
            $secondEnd = $currentYear->second_semester_end ? \Illuminate\Support\Carbon::parse($currentYear->second_semester_end) : null;
            if ($firstStart && $firstEnd && $today->between($firstStart, $firstEnd)) $semester = 1;
            elseif ($secondStart && $secondEnd && $today->between($secondStart, $secondEnd)) $semester = 2;
            elseif ($secondStart && $today->gte($secondStart)) $semester = 2;
            else $semester = 1;
        } catch (\Throwable $e) { $semester = 1; }
    }
    $foreignDisciplineIds = \App\Models\CurriculumDiscipline::where('name', 'like', '%Иностранный язык%')->pluck('id')->toArray();
    $foreignTeacherIds = \App\Models\TeacherDiscipline::whereIn('discipline_id', $foreignDisciplineIds)->distinct()->pluck('teacher_id')->toArray();
    if (empty($foreignTeacherIds)) {
        $foreignTeacherIds = \App\Models\ForeignLanguageSlot::distinct()->pluck('teacher_id')->toArray();
    }
    $query = \App\Models\Teacher::with(['department'])->whereIn('id', $foreignTeacherIds ?: [0]);
    $teachers = $query->get()->map(function($t) use ($yearId, $foreignDisciplineIds, $semester) {
            $q = $t->disciplines()->whereIn('discipline_id', $foreignDisciplineIds);
            if ($yearId) $q->where('academic_year_id', $yearId);
            $total = (int) $q->sum('planned_hours');
            if ($total === 0) {
                $q2 = $t->disciplines();
                if ($yearId) $q2->where('academic_year_id', $yearId);
                $total = (int) $q2->sum('planned_hours');
            }
            $lessons = \App\Models\ScheduleLesson::where('teacher_id', $t->id)
                ->where('status','!=','cancelled')
                ->whereIn('discipline_id', $foreignDisciplineIds)
                ->when($yearId, fn($qq) => $qq->whereHas('version', fn($v) => $v->where('academic_year_id',$yearId)->where('status','published')))
                ->count() * 2;
            $remaining = max(0, $total - $lessons);
            $tds = $t->disciplines()->whereIn('discipline_id', $foreignDisciplineIds)->when($yearId, fn($qq) => $qq->where('academic_year_id',$yearId))->with(['group','discipline.curriculumPlan','semesters.curriculumSemester'])->get()->filter(function($td) use ($semester) {
                $sems = $td->semesters->map(fn($s) => $s->curriculumSemester?->semester_number)->filter()->toArray();
                if (empty($sems) && $td->discipline_id) $sems = \App\Models\CurriculumSemester::where('discipline_id', $td->discipline_id)->pluck('semester_number')->toArray();
                return empty($sems) || in_array($semester, $sems);
            })->values();
            if ($tds->isEmpty()) $tds = $t->disciplines()->when($yearId, fn($qq) => $qq->where('academic_year_id',$yearId))->with(['group','discipline.curriculumPlan','semesters.curriculumSemester'])->get()->filter(function($td) use ($semester) {
                $sems = $td->semesters->map(fn($s) => $s->curriculumSemester?->semester_number)->filter()->toArray();
                if (empty($sems) && $td->discipline_id) $sems = \App\Models\CurriculumSemester::where('discipline_id', $td->discipline_id)->pluck('semester_number')->toArray();
                return empty($sems) || in_array($semester, $sems);
            })->values();
            $groupMap = [];
            foreach ($tds as $td) {
                $g = $td->group;
                $gName = $g?->name;
                $gId = $g?->id;
                if (!$gName) {
                    $specId = $td->discipline?->curriculumPlan?->specialty_id;
                    if ($specId) {
                        $fallbackGroup = \App\Models\Group::where('specialty_id', $specId)->when($yearId, fn($q) => $q->where('academic_year_id',$yearId))->first();
                        if (!$fallbackGroup) $fallbackGroup = \App\Models\Group::where('specialty_id', $specId)->first();
                        $g = $fallbackGroup;
                        $gName = $g?->name;
                        $gId = $g?->id;
                    }
                }
                if (!$gName || !$gId) continue;
                $sems = $td->semesters->map(fn($s) => $s->curriculumSemester?->semester_number)->filter()->unique()->sort()->values()->toArray();
                if (empty($sems) && $td->discipline) {
                    $planId = $g?->specialty_id ? \App\Models\CurriculumPlan::where('specialty_id', $g->specialty_id)->when($yearId, fn($q) => $q->where('academic_year_id',$yearId))->value('id') : $td->discipline->curriculum_plan_id;
                    $qSem = \App\Models\CurriculumSemester::where('discipline_id', $td->discipline_id);
                    if ($planId) $qSem->where('curriculum_plan_id', $planId);
                    if ($g) $qSem->where('course_number', $g->current_course);
                    $sems = $qSem->pluck('semester_number')->unique()->sort()->values()->toArray();
                    if (empty($sems)) $sems = \App\Models\CurriculumSemester::where('discipline_id', $td->discipline_id)->pluck('semester_number')->unique()->sort()->values()->toArray();
                    $sems = array_slice($sems, 0, 2);
                }
                $semText = $sems ? implode('/', $sems).' сем' : '—';
                $planned = (int) $td->planned_hours;
                $conducted = \App\Models\ScheduleLesson::where('teacher_id', $t->id)->where('discipline_id', $td->discipline_id)->where('group_id', $td->group_id)->when($yearId, fn($qq) => $qq->whereHas('version', fn($v) => $v->where('academic_year_id',$yearId)->where('status','published')))->count() * 2;
                $remainingForGroup = max(0, $planned - $conducted);
                $key = $gId;
                if (!isset($groupMap[$key])) {
                    $groupMap[$key] = ['name' => $gName, 'sems' => $sems, 'planned' => $planned, 'remaining' => $remainingForGroup];
                } else {
                    $groupMap[$key]['sems'] = array_values(array_unique(array_merge($groupMap[$key]['sems'], $sems)));
                    sort($groupMap[$key]['sems']);
                    $groupMap[$key]['planned'] += $planned;
                    $groupMap[$key]['remaining'] += $remainingForGroup;
                }
            }
            $groupDetails = [];
            foreach ($groupMap as $info) {
                $semText = $info['sems'] ? implode('/', array_slice($info['sems'],0,2)).' сем' : '—';
                $groupDetails[] = $info['name'].' ('.$semText.', '.$info['planned'].' ч, ост. '.$info['remaining'].' ч)';
            }
            $groupDetails = array_values($groupDetails);
            $groupsList = array_slice($groupDetails, 0, 3);
            $groupsText = $groupsList ? implode(', ', $groupsList) : '—';
            if (count($groupDetails) > 3) $groupsText .= '…';
            return [
                'id' => $t->id,
                'label' => trim($t->last_name.' '.$t->first_name),
                'short' => $t->short_name,
                'groups' => $groupsText,
                'groupsList' => $groupsList,
                'total' => $total,
                'remaining' => $remaining,
                'department' => $t->department?->short_name ?? '',
            ];
        })->values();
@endphp

<div
    x-data="{
        search: '',
        open: false,
        value: @js($this->$model ?? ''),
        options: @js($teachers),
        init() {
            this.$watch('value', v => {
                let el = this.$refs.native;
                el.value = v;
                el.dispatchEvent(new Event('input'));
                el.dispatchEvent(new Event('change'));
            });
        },
        get filtered() {
            if (!this.search) return this.options;
            const s = this.search.toLowerCase();
            return this.options.filter(o => o.label.toLowerCase().includes(s) || o.short.toLowerCase().includes(s) || o.groups.toLowerCase().includes(s));
        },
        get selected() {
            return this.options.find(o => String(o.id) === String(this.value)) || null;
        },
        choose(id) { this.value = String(id); this.open=false; this.search=''; },
        toggle(){ this.open=!this.open; this.$nextTick(()=>{ if(this.open && this.$refs.si) this.$refs.si.focus(); }); }
    }"
    @click.outside="open=false; search=''"
    class="relative isolate"
    :class="{ 'z-30': open }"
>
    @if($label)
        <label class="block text-sm font-medium mb-1 text-ink">{{ $label }}@if($required)<span class="text-red-500 ml-0.5">*</span>@endif</label>
    @endif
    <select x-ref="native" wire:model.live="{{ $model }}" class="hidden" tabindex="-1" aria-hidden="true">
        <option value="">Не выбрано</option>
        <template x-for="opt in options" :key="opt.id">
            <option :value="opt.id" :selected="String(opt.id)===String(value)" x-text="opt.label"></option>
        </template>
    </select>
    <button type="button" @click="toggle()" class="w-full flex items-center justify-between gap-2 px-3 py-2 text-sm rounded-xl border border-slate-200 bg-elevated text-ink hover:border-slate-300 text-left">
        <span class="truncate flex-1" x-text="selected ? selected.label + ' · ' + selected.groups : 'Не выбрано'"></span>
        <svg class="w-4 h-4 opacity-50 shrink-0" :class="{ 'rotate-180': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
    </button>
    <div x-show="open" x-cloak x-transition class="absolute z-[9999] mt-1 w-full rounded-xl border border-slate-200 bg-surface shadow-2xl overflow-hidden" style="isolation:isolate;">
        <div class="p-2 border-b border-slate-200">
            <input type="text" x-model="search" x-ref="si" placeholder="Поиск по ФИО или группе..." class="w-full px-2 py-1.5 text-sm rounded-lg border border-slate-200 bg-elevated text-ink placeholder-slate-400 outline-none focus:border-brand-500">
        </div>
        <ul class="max-h-64 overflow-y-auto">
            <li @mousedown.prevent="choose('')" class="px-3 py-2 text-sm cursor-pointer hover:bg-slate-100" :class="!value ? 'bg-brand-500/10 text-brand-600' : 'text-slate-500'">Не выбрано</li>
            <template x-for="opt in filtered" :key="opt.id">
                <li @mousedown.prevent="choose(opt.id)" class="px-3 py-2 cursor-pointer hover:bg-slate-100 flex flex-col gap-0.5" :class="String(opt.id)===String(value) ? 'bg-brand-500/10' : ''">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-sm font-medium text-ink" x-text="opt.label"></span>
                        <span class="text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-500" x-text="opt.department"></span>
                    </div>
                    <div class="flex flex-col gap-1">
                        <template x-for="g in (opt.groupsList || [])" :key="g"><span class="inline-flex items-center px-2 py-1 rounded-lg border border-slate-200 bg-elevated text-xs font-medium text-ink" x-text="g"></span></template>
                        <span x-show="!opt.groupsList || opt.groupsList.length===0" class="text-xs px-2 py-1 rounded-lg border border-slate-200 bg-elevated text-slate-500" x-text="opt.groups"></span>
                    </div>
                    <div class="flex items-center gap-2 text-[11px]">
                        <span class="text-slate-400">Всего <b class="text-ink font-mono" x-text="opt.total"></b> ч</span>
                        <span class="w-px h-3 bg-slate-200"></span>
                        <span :class="opt.remaining > 0 ? 'text-amber-600' : 'text-emerald-600'"><span x-text="opt.remaining"></span> ч осталось</span>
                        <div class="flex-1"></div>
                        <div class="w-16 h-1.5 rounded-full bg-slate-100 overflow-hidden">
                            <div class="h-full bg-brand-500" :style="`width: ${opt.total ? Math.round((opt.total-opt.remaining)/opt.total*100) : 0}%`"></div>
                        </div>
                    </div>
                </li>
            </template>
            <li x-show="filtered.length===0" class="px-3 py-2 text-sm text-slate-400">Ничего не найдено</li>
        </ul>
    </div>
    @if($hint)<p class="text-xs mt-1 text-slate-400">{{ $hint }}</p>@endif
    @if($error)<p class="text-xs text-red-500 mt-1">{{ $error }}</p>@endif
</div>
