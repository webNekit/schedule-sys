<?php

declare(strict_types=1);

namespace App\Http\Livewire\Teachers;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\ForeignLanguageSlot;
use App\Models\Group;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Services\Import\ExcelDictionaryImportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Index extends Component
{
    use WithFileUploads, WithPagination;

    public string $search = '';

    public string $departmentFilter = '';

    public string $statusFilter = '';

    public bool $showCreateModal = false;

    public function mount(): void
    {
        if (request()->query('create') == '1' && request()->query('name')) {
            $raw = trim((string) request()->query('name'));
            $parts = preg_split('/\s+/', $raw);
            $this->newLastName = trim($parts[0] ?? $raw);
            $this->newFirstName = trim($parts[1] ?? '');
            $this->newMiddleName = trim($parts[2] ?? '');
            $this->showCreateModal = true;
        }
    }

    public string $newLastName = '';

    public string $newFirstName = '';

    public string $newMiddleName = '';

    public ?int $newDepartmentId = null;

    public ?int $newPositionId = null;

    public string $newEmploymentType = 'full_time';

    public string $newRate = '1.00';

    public string $newEmail = '';

    public string $newPhone = '';

    public bool $newIsActive = true;

    // Импорт
    public bool $showImportModal = false;

    public $importFile;

    public function openCreateModal(): void
    {
        $this->resetNewForm();
        $this->showCreateModal = true;
        $this->dispatch('open-drawer');
    }

    #[On('open-teacher-create')]
    public function openCreateForWorkload(string $rawName): void
    {
        $this->resetNewForm();
        $parts = preg_split('/\s+/', trim($rawName));
        $this->newLastName = trim($parts[0] ?? $rawName);
        $this->newFirstName = trim($parts[1] ?? '');
        $this->newMiddleName = trim($parts[2] ?? '');
        if ($this->newLastName !== '' && $this->newFirstName === '' && str_contains($rawName, '/')) {
            $this->newFirstName = 'Новый';
        }
        $this->showCreateModal = true;
        $this->dispatch('open-drawer');
    }

    public function resetNewForm(): void
    {
        $this->newLastName = '';
        $this->newFirstName = '';
        $this->newMiddleName = '';
        $this->newDepartmentId = null;
        $this->newPositionId = null;
        $this->newEmploymentType = 'full_time';
        $this->newRate = '1.00';
        $this->newEmail = '';
        $this->newPhone = '';
        $this->newIsActive = true;
    }

    public function saveTeacher(): void
    {
        $this->validate([
            'newLastName' => 'required|string|max:255',
            'newFirstName' => 'required|string|max:255',
            'newMiddleName' => 'nullable|string|max:255',
            'newDepartmentId' => 'nullable|integer|exists:departments,id',
            'newPositionId' => 'nullable|integer|exists:teacher_positions,id',
            'newEmploymentType' => 'nullable|in:full_time,part_time,hourly',
            'newRate' => 'required|numeric|min:0|max:3',
            'newEmail' => 'nullable|email|max:255',
            'newPhone' => 'nullable|string|max:50',
        ]);

        Teacher::create([
            'last_name' => $this->newLastName,
            'first_name' => $this->newFirstName,
            'middle_name' => $this->newMiddleName ?: null,
            'full_name' => trim("{$this->newLastName} {$this->newFirstName} {$this->newMiddleName}"),
            'short_name' => $this->newLastName.' '.mb_substr($this->newFirstName, 0, 1).'.'.($this->newMiddleName ? mb_substr($this->newMiddleName, 0, 1).'.' : ''),
            'department_id' => $this->newDepartmentId,
            'position_id' => $this->newPositionId,
            'employment_type' => $this->newEmploymentType,
            'rate' => (float) $this->newRate,
            'email' => $this->newEmail ?: null,
            'phone' => $this->newPhone ?: null,
            'is_active' => $this->newIsActive,
        ]);

        $this->showCreateModal = false;
        $this->resetNewForm();
        session()->flash('message', 'Преподаватель успешно добавлен.');
    }

    public function openImportModal(): void
    {
        $this->importFile = null;
        $this->showImportModal = true;
    }

    public function closeImportModal(): void
    {
        $this->showImportModal = false;
        $this->importFile = null;
    }

    public function importExcel(ExcelDictionaryImportService $importService): void
    {
        $this->validate([
            'importFile' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        $storedPath = $this->importFile->store('imports', 'local');
        $fullPath = Storage::disk('local')->path($storedPath);

        try {
            $result = $importService->importTeachers($fullPath);
            $this->closeImportModal();

            if ($result['imported'] > 0) {
                session()->flash('message', "Импорт завершен. Добавлено/обновлено: {$result['imported']}.");
            }
            if (! empty($result['errors'])) {
                session()->flash('error', 'Ошибки импорта: '.implode(' ', array_slice($result['errors'], 0, 3)).(count($result['errors']) > 3 ? '...' : ''));
            }
        } catch (\Exception $e) {
            session()->flash('error', 'Ошибка при импорте: '.$e->getMessage());
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDepartmentFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->departmentFilter = '';
        $this->statusFilter = '';
    }

    public ?int $detailTeacherId = null;

    public function showDisciplines(int $teacherId): void
    {
        $this->detailTeacherId = $teacherId;
        $this->dispatch('open-drawer');
    }

    public function closeDisciplines(): void
    {
        $this->detailTeacherId = null;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $currentYear = AcademicYear::where('is_current', true)->first() ?? AcademicYear::orderByDesc('year_start')->first();
        $semester = 1;
        if ($currentYear) {
            try {
                $today = Carbon::today();
                $firstStart = $currentYear->first_semester_start ? Carbon::parse($currentYear->first_semester_start) : null;
                $firstEnd = $currentYear->first_semester_end ? Carbon::parse($currentYear->first_semester_end) : null;
                $secondStart = $currentYear->second_semester_start ? Carbon::parse($currentYear->second_semester_start) : null;
                $secondEnd = $currentYear->second_semester_end ? Carbon::parse($currentYear->second_semester_end) : null;
                if ($firstStart && $firstEnd && $today->between($firstStart, $firstEnd)) {
                    $semester = 1;
                } elseif ($secondStart && $secondEnd && $today->between($secondStart, $secondEnd)) {
                    $semester = 2;
                } elseif ($secondStart && $today->gte($secondStart)) {
                    $semester = 2;
                } else {
                    $semester = 1;
                }
            } catch (\Throwable $e) {
                $semester = 1;
            }
        }
        $foreignDisciplineIds = CurriculumDiscipline::where('name', 'like', '%Иностранный язык%')->pluck('id')->toArray();
        $query = Teacher::query()->with(['department', 'position']);

        if ($this->search) {
            $query->where(function ($q) {
                $q->where('last_name', 'like', '%'.$this->search.'%')
                    ->orWhere('first_name', 'like', '%'.$this->search.'%')
                    ->orWhere('middle_name', 'like', '%'.$this->search.'%')
                    ->orWhere('full_name', 'like', '%'.$this->search.'%')
                    ->orWhere('email', 'like', '%'.$this->search.'%');
            });
        }

        if ($this->departmentFilter) {
            $query->where('department_id', $this->departmentFilter);
        }

        if ($this->statusFilter === 'active') {
            $query->where('is_active', true);
        } elseif ($this->statusFilter === 'inactive') {
            $query->where('is_active', false);
        }

        $teachersPage = $query->latest()->paginate(15);
        $teacherIdsOnPage = $teachersPage->pluck('id');
        $semesterStart = $currentYear ? ($semester === 1 ? $currentYear->first_semester_start : $currentYear->second_semester_start) : null;
        $semesterEnd = $currentYear ? ($semester === 1 ? $currentYear->first_semester_end : $currentYear->second_semester_end) : null;
        $slots = ForeignLanguageSlot::with('group')->whereIn('teacher_id', $teacherIdsOnPage)->get();
        $lessons = ScheduleLesson::with('group')->whereIn('teacher_id', $teacherIdsOnPage)
            ->when($currentYear, fn ($q) => $q->whereBetween('date', [$currentYear->date_start, $currentYear->date_end]))
            ->when($semesterStart && $semesterEnd, fn ($q) => $q->whereBetween('date', [$semesterStart, $semesterEnd]))
            ->get();
        $foreignLessons = $lessons->whereIn('discipline_id', $foreignDisciplineIds);
        $groupsByTeacher = collect();
        $hoursByTeacherGroup = collect();
        $remainingByTeacherGroup = collect();
        $semesterByTeacherGroup = collect();
        $disciplinesByTeacherGroup = collect();
        $semester1ByTeacherGroup = collect();
        $semester2ByTeacherGroup = collect();
        $foreignDisciplineIdsForBadge = $foreignDisciplineIds;
        foreach ($teacherIdsOnPage as $tid) {
            $slotGroups = $slots->where('teacher_id', $tid)->pluck('group')->filter()->unique('id')->values();
            $lessonGroups = $foreignLessons->where('teacher_id', $tid)->pluck('group')->filter()->unique('id')->values();
            if ($lessonGroups->isEmpty()) {
                $lessonGroups = $lessons->where('teacher_id', $tid)->pluck('group')->filter()->unique('id')->values();
            }
            $tdGroupsCollection = TeacherDiscipline::where('teacher_id', $tid)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->with(['group', 'semesters.curriculumSemester', 'discipline'])->get()->filter(function ($td) use ($semester) {
                $sems = $td->semesters->map(fn ($s) => $s->curriculumSemester?->semester_number)->filter()->toArray();
                if (empty($sems) && $td->discipline_id) {
                    $sems = CurriculumSemester::where('discipline_id', $td->discipline_id)->pluck('semester_number')->toArray();
                }

                return empty($sems) || in_array($semester, $sems);
            });
            $tdGroups = $tdGroupsCollection->pluck('group')->filter()->unique('id')->values();
            $merged = $slotGroups->merge($lessonGroups)->merge($tdGroups)->unique('id')->values();
            if ($merged->isEmpty()) {
                $teacher = Teacher::find($tid);
                if ($teacher) {
                    $specIds = $teacher->disciplines()->whereIn('discipline_id', $foreignDisciplineIdsForBadge)->with('discipline.curriculumPlan')->get()->pluck('discipline.curriculumPlan.specialty_id')->filter()->unique()->toArray();
                    $specGroups = collect();
                    if (! empty($specIds)) {
                        $specGroups = Group::whereIn('specialty_id', $specIds)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->get();
                        if ($specGroups->isEmpty()) {
                            $specGroups = Group::whereIn('specialty_id', $specIds)->get();
                        }
                    }
                    if ($specGroups->isEmpty()) {
                        $specIds = $teacher->disciplines()->with('discipline.curriculumPlan')->get()->pluck('discipline.curriculumPlan.specialty_id')->filter()->unique()->toArray();
                        if (! empty($specIds)) {
                            $specGroups = Group::whereIn('specialty_id', $specIds)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->get();
                            if ($specGroups->isEmpty()) {
                                $specGroups = Group::whereIn('specialty_id', $specIds)->get();
                            }
                        }
                    }
                    if ($specGroups->isNotEmpty()) {
                        $merged = $specGroups->unique('id')->values();
                    }
                }
            }
            if ($currentYear && $merged->isNotEmpty()) {
                $filtered = $merged->filter(fn ($g) => ! $g->academic_year_id || $g->academic_year_id == $currentYear->id)->values();
                if ($filtered->isNotEmpty()) {
                    $merged = $filtered;
                }
            }
            $groupsByTeacher[$tid] = $merged;
            $hoursMap = [];
            $remainingMap = [];
            $semesterMap = [];
            $disciplinesMap = [];
            $semester1Map = [];
            $semester2Map = [];
            foreach ($merged as $g) {
                $s1Start = $currentYear?->first_semester_start;
                $s1End = $currentYear?->first_semester_end;
                $s2Start = $currentYear?->second_semester_start;
                $s2End = $currentYear?->second_semester_end;
                $totalForGroup = Teacher::find($tid)?->disciplines()->where('group_id', $g->id)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->sum('planned_hours') ?? 0;
                if ((int) $totalForGroup === 0) {
                    $totalForGroup = Teacher::find($tid)?->disciplines()->whereIn('discipline_id', $foreignDisciplineIdsForBadge)->where('group_id', $g->id)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->sum('planned_hours') ?? 0;
                }
                if ((int) $totalForGroup === 0) {
                    $hoursTmp = $foreignLessons->where('teacher_id', $tid)->where('group_id', $g->id)->count();
                    if ($hoursTmp === 0) {
                        $hoursTmp = $lessons->where('teacher_id', $tid)->where('group_id', $g->id)->count();
                    }
                    if ($hoursTmp === 0 && $slots->where('teacher_id', $tid)->where('group_id', $g->id)->isNotEmpty()) {
                        $hoursTmp = $slots->where('teacher_id', $tid)->where('group_id', $g->id)->count() * 2;
                    }
                    $totalForGroup = $hoursTmp > 0 ? $hoursTmp : 72;
                } else {
                    $totalForGroup = (int) $totalForGroup;
                }
                $conducted = $foreignLessons->where('teacher_id', $tid)->where('group_id', $g->id)->count() * 2;
                if ($conducted === 0) {
                    $conducted = $lessons->where('teacher_id', $tid)->where('group_id', $g->id)->count() * 2;
                }
                $remainingForGroup = max(0, $totalForGroup - $conducted);
                $hoursMap[$g->id] = $totalForGroup;
                $remainingMap[$g->id] = $remainingForGroup;
                $tdForGroup = TeacherDiscipline::where('teacher_id', $tid)->where('group_id', $g->id)->with('semesters.curriculumSemester')->first();
                if (! $tdForGroup) {
                    $tdForGroup = TeacherDiscipline::where('teacher_id', $tid)->whereIn('discipline_id', $foreignDisciplineIdsForBadge)->with('semesters.curriculumSemester')->first();
                }
                $sems = $tdForGroup ? $tdForGroup->semesters->map(fn ($s) => $s->curriculumSemester?->semester_number)->filter()->unique()->sort()->values()->toArray() : [];
                if (empty($sems) && $tdForGroup && $tdForGroup->discipline_id) {
                    $sems = CurriculumSemester::where('discipline_id', $tdForGroup->discipline_id)->pluck('semester_number')->unique()->sort()->values()->toArray();
                }
                $semesterMap[$g->id] = $sems ? implode('/', $sems).' сем' : $semester.' сем';
                // per semester breakdown
                $s1Total = TeacherDiscipline::where('teacher_id', $tid)->where('group_id', $g->id)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->with('semesters.curriculumSemester')->get()->filter(fn ($td) => $td->semesters->isEmpty() || $td->semesters->contains(fn ($s) => ($s->curriculumSemester?->semester_number) == 1) || CurriculumSemester::where('discipline_id', $td->discipline_id)->where('semester_number', 1)->exists())->sum('planned_hours');
                if ($s1Total === 0) {
                    $s1Total = (int) ($totalForGroup / 2);
                }
                $s2Total = max(0, $totalForGroup - $s1Total);
                $s1Conducted = $s1Start && $s1End ? ScheduleLesson::where('teacher_id', $tid)->where('group_id', $g->id)->whereBetween('date', [$s1Start, $s1End])->count() * 2 : 0;
                $s2Conducted = $s2Start && $s2End ? ScheduleLesson::where('teacher_id', $tid)->where('group_id', $g->id)->whereBetween('date', [$s2Start, $s2End])->count() * 2 : 0;
                $semester1Map[$g->id] = ['total' => $s1Total, 'remaining' => max(0, $s1Total - $s1Conducted), 'conducted' => $s1Conducted];
                $semester2Map[$g->id] = ['total' => $s2Total, 'remaining' => max(0, $s2Total - $s2Conducted), 'conducted' => $s2Conducted];
                $disciplinesForGroupRaw = TeacherDiscipline::where('teacher_id', $tid)->where('group_id', $g->id)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->with(['discipline', 'semesters.curriculumSemester'])->get();
                if ($disciplinesForGroupRaw->isEmpty()) {
                    $disciplinesForGroupRaw = TeacherDiscipline::where('teacher_id', $tid)->whereIn('discipline_id', $foreignDisciplineIdsForBadge)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->with(['discipline', 'semesters.curriculumSemester'])->get()->filter(function ($td) use ($semester) {
                        $sems = $td->semesters->map(fn ($s) => $s->curriculumSemester?->semester_number)->filter()->toArray();
                        if (empty($sems) && $td->discipline_id) {
                            $sems = CurriculumSemester::where('discipline_id', $td->discipline_id)->pluck('semester_number')->toArray();
                        }

                        return empty($sems) || in_array($semester, $sems);
                    });
                }
                $s1StartTmp = $currentYear?->first_semester_start;
                $s1EndTmp = $currentYear?->first_semester_end;
                $s2StartTmp = $currentYear?->second_semester_start;
                $s2EndTmp = $currentYear?->second_semester_end;
                $disciplinesDetailed = [];
                foreach ($disciplinesForGroupRaw as $td) {
                    $sems = $td->semesters->map(fn ($s) => $s->curriculumSemester?->semester_number)->filter()->unique()->toArray();
                    if (empty($sems) && $td->discipline_id) {
                        $sems = CurriculumSemester::where('discipline_id', $td->discipline_id)->where('curriculum_plan_id', $td->discipline?->curriculum_plan_id)->pluck('semester_number')->unique()->toArray();
                    }
                    if (empty($sems)) {
                        $sems = [1, 2];
                    }
                    $planned = (int) $td->planned_hours;
                    $s1Planned = in_array(1, $sems) ? (in_array(2, $sems) ? intdiv($planned, 2) : $planned) : 0;
                    $s2Planned = in_array(2, $sems) ? (in_array(1, $sems) ? $planned - $s1Planned : $planned) : 0;
                    $s1Conducted = $s1Planned && $s1StartTmp && $s1EndTmp ? ScheduleLesson::where('teacher_id', $tid)->where('discipline_id', $td->discipline_id)->where('group_id', $g->id)->whereBetween('date', [$s1StartTmp, $s1EndTmp])->count() * 2 : 0;
                    $s2Conducted = $s2Planned && $s2StartTmp && $s2EndTmp ? ScheduleLesson::where('teacher_id', $tid)->where('discipline_id', $td->discipline_id)->where('group_id', $g->id)->whereBetween('date', [$s2StartTmp, $s2EndTmp])->count() * 2 : 0;
                    $disciplinesDetailed[] = [
                        'name' => $td->discipline?->display_name ?? 'Дисциплина',
                        's1' => ['total' => $s1Planned, 'remaining' => max(0, $s1Planned - $s1Conducted), 'conducted' => $s1Conducted],
                        's2' => ['total' => $s2Planned, 'remaining' => max(0, $s2Planned - $s2Conducted), 'conducted' => $s2Conducted],
                    ];
                }
                if (empty($disciplinesDetailed)) {
                    $disciplinesDetailed = [['name' => 'Нет дисциплин', 's1' => ['total' => 0, 'remaining' => 0], 's2' => ['total' => 0, 'remaining' => 0]]];
                }
                $disciplinesMap[$g->id] = $disciplinesDetailed;
            }
            $hoursByTeacherGroup[$tid] = $hoursMap;
            $remainingByTeacherGroup[$tid] = $remainingMap;
            $semesterByTeacherGroup[$tid] = $semesterMap;
            $disciplinesByTeacherGroup[$tid] = $disciplinesMap;
            $semester1ByTeacherGroup[$tid] = $semester1Map;
            $semester2ByTeacherGroup[$tid] = $semester2Map;
            $semester1ByTeacherGroup[$tid] = $semester1Map;
            $semester2ByTeacherGroup[$tid] = $semester2Map;
        }

        return view('livewire.teachers.index', [
            'teachers' => $teachersPage,
            'departments' => Department::where('is_active', true)->get(),
            'positions' => TeacherPosition::orderBy('name')->get(),
            'groupsByTeacher' => $groupsByTeacher,
            'hoursByTeacherGroup' => $hoursByTeacherGroup,
            'remainingByTeacherGroup' => $remainingByTeacherGroup,
            'semesterByTeacherGroup' => $semesterByTeacherGroup,
            'disciplinesByTeacherGroup' => $disciplinesByTeacherGroup,
            'semester1ByTeacherGroup' => $semester1ByTeacherGroup,
            'semester2ByTeacherGroup' => $semester2ByTeacherGroup,
            'currentSemester' => $semester,
            'currentYear' => $currentYear,
        ]);
    }
}
