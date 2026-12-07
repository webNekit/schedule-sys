<?php

declare(strict_types=1);

namespace App\Http\Livewire\Groups;

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumPlan;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\GroupCurriculumAssignment;
use App\Models\HoursTracking;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Services\Curriculum\GroupWorkloadParserService;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

class Show extends Component
{
    use WithFileUploads;

    public Group $group;

    public ?int $selectedCourse = null;

    public ?int $selectedSemester = null;

    public ?int $semesterFilter = null;

    public bool $showGroupForm = false;

    public string $groupFormName = '';

    public ?int $groupFormSpecialtyId = null;

    public ?int $groupFormDepartmentId = null;

    public ?int $groupFormAcademicYearId = null;

    public int $groupFormShift = 1;

    public int $groupFormStudentsCount = 0;

    public int $groupFormCourse = 1;

    public bool $showCurriculumForm = false;

    public ?int $selectedSpecialtyId = null;

    public ?int $selectedPlanIdForForm = null;

    public ?int $selectedYearIdForForm = null;

    public bool $showBuildingForm = false;

    public ?int $selectedBuildingId = null;

    public string $disciplineSearch = '';

    public ?int $disciplineTeacherFilter = null;

    public bool $showWorkloadImport = false;

    public $workloadFile;

    public array $workloadPreviewData = [];

    public array $workloadSelectedRows = [];

    public bool $showWorkloadTeacherCreate = false;

    public string $workloadNewLastName = '';

    public string $workloadNewFirstName = '';

    public string $workloadNewMiddleName = '';

    public ?int $workloadPendingRowIdx = null;

    public ?int $teacherAssignDisciplineId = null;

    public bool $showTeacherAssignModal = false;

    public string $teacherAssignSearch = '';

    public ?int $selectedTeacherForAssign = null;

    public function mount(Group $group): void
    {
        $this->group = $group->load([
            'specialty.educationLevel',
            'department.faculty',
            'academicYear',
            'buildings',
            'subgroups',
            'curriculumAssignments.curriculumPlan',
        ]);

        $this->selectedSpecialtyId = $group->specialty_id;
    }

    public int $groupFormEnrollmentYear = 0;

    public function openGroupForm(): void
    {
        $this->groupFormName = $this->group->name;
        $this->groupFormSpecialtyId = $this->group->specialty_id;
        $this->groupFormDepartmentId = $this->group->department_id;
        $this->groupFormAcademicYearId = $this->group->academic_year_id;
        $this->groupFormEnrollmentYear = $this->group->enrollment_year ?? ($this->group->academicYear?->year_start ?? (int) date('Y'));
        $this->groupFormShift = $this->group->shift;
        $this->groupFormStudentsCount = $this->group->students_count;
        $this->groupFormCourse = $this->group->current_course;
        $this->showGroupForm = true;
    }

    public function saveGroup(): void
    {
        $this->validate([
            'groupFormName' => 'required|string|max:255',
            'groupFormSpecialtyId' => 'nullable|integer|exists:specialties,id',
            'groupFormDepartmentId' => 'nullable|integer|exists:departments,id',
            'groupFormAcademicYearId' => 'nullable|integer|exists:academic_years,id',
            'groupFormEnrollmentYear' => 'nullable|integer|min:2000|max:2100',
            'groupFormShift' => 'nullable|integer|in:1,2',
            'groupFormStudentsCount' => 'nullable|integer|min:0',
            'groupFormCourse' => 'nullable|integer|min:1',
        ]);

        $enrollmentYear = $this->groupFormEnrollmentYear ?: null;
        $enrollmentDate = $enrollmentYear ? sprintf('%04d-09-01', $enrollmentYear) : $this->group->enrollment_date;
        $resolvedAcademicYearId = $this->groupFormAcademicYearId;
        if ($enrollmentYear) {
            $yearByEnrollment = AcademicYear::where('year_start', $enrollmentYear)->first();
            if ($yearByEnrollment) {
                $resolvedAcademicYearId = $yearByEnrollment->id;
            }
        }
        $this->group->update([
            'name' => $this->groupFormName,
            'specialty_id' => $this->groupFormSpecialtyId,
            'department_id' => $this->groupFormDepartmentId,
            'academic_year_id' => $resolvedAcademicYearId,
            'enrollment_year' => $enrollmentYear,
            'enrollment_date' => $enrollmentDate,
            'shift' => $this->groupFormShift,
            'students_count' => $this->groupFormStudentsCount,
            'current_course' => $this->groupFormCourse,
        ]);

        $this->showGroupForm = false;
        $this->group->refresh();
    }

    public function openCurriculumForm(): void
    {
        $this->selectedSpecialtyId = $this->group->specialty_id;
        $this->selectedPlanIdForForm = null;
        $this->selectedYearIdForForm = AcademicYear::where('is_current', true)->first()?->id;
        $this->showCurriculumForm = true;
    }

    public function assignCurriculum(): void
    {
        $this->validate([
            'selectedPlanIdForForm' => 'required|integer|exists:curriculum_plans,id',
            'selectedYearIdForForm' => 'required|integer|exists:academic_years,id',
        ]);

        GroupCurriculumAssignment::create([
            'group_id' => $this->group->id,
            'academic_year_id' => $this->selectedYearIdForForm,
            'curriculum_plan_id' => $this->selectedPlanIdForForm,
            'course_number' => $this->group->current_course,
            'assigned_at' => now(),
            'assigned_by' => auth()->id(),
            'is_active' => true,
        ]);

        $this->showCurriculumForm = false;
        $this->selectedPlanIdForForm = null;
        $this->selectedYearIdForForm = null;
        $this->group->load('curriculumAssignments.curriculumPlan');
    }

    public function removeCurriculum(int $assignmentId): void
    {
        GroupCurriculumAssignment::where('group_id', $this->group->id)
            ->where('id', $assignmentId)
            ->delete();

        $this->group->load('curriculumAssignments.curriculumPlan');
    }

    public function openBuildingForm(): void
    {
        $this->selectedBuildingId = null;
        $this->showBuildingForm = true;
    }

    public function assignBuilding(): void
    {
        $this->validate([
            'selectedBuildingId' => 'required|integer|exists:buildings,id',
        ]);

        $exists = GroupBuilding::where('group_id', $this->group->id)
            ->where('building_id', $this->selectedBuildingId)
            ->exists();

        if (! $exists) {
            GroupBuilding::create([
                'group_id' => $this->group->id,
                'building_id' => $this->selectedBuildingId,
                'is_primary' => $this->group->buildings()->count() === 0,
            ]);
        }

        $this->showBuildingForm = false;
        $this->group->load('buildings');
    }

    public function removeBuilding(int $buildingId): void
    {
        $wasPrimary = GroupBuilding::where('group_id', $this->group->id)
            ->where('building_id', $buildingId)
            ->value('is_primary');

        GroupBuilding::where('group_id', $this->group->id)
            ->where('building_id', $buildingId)
            ->delete();

        // Если удалили основной — назначаем основным первый из оставшихся
        if ($wasPrimary) {
            $next = GroupBuilding::where('group_id', $this->group->id)->first();
            $next?->update(['is_primary' => true]);
        }

        $this->group->load('buildings');
    }

    public function setPrimaryBuilding(int $buildingId): void
    {
        GroupBuilding::where('group_id', $this->group->id)->update(['is_primary' => false]);
        GroupBuilding::where('group_id', $this->group->id)
            ->where('building_id', $buildingId)
            ->update(['is_primary' => true]);

        $this->group->load('buildings');
    }

    public function openWorkloadImport(): void
    {
        $this->showWorkloadImport = true;
        $this->dispatch('open-drawer');
    }

    public function closeWorkloadImport(): void
    {
        $this->showWorkloadImport = false;
        $this->workloadFile = null;
        $this->workloadPreviewData = [];
        $this->workloadSelectedRows = [];
    }

    public function previewWorkload(GroupWorkloadParserService $parser): void
    {
        $this->validate(['workloadFile' => 'required|file|mimes:xlsx,xls|max:10240']);
        $path = $this->workloadFile->getRealPath();
        $parsed = $parser->parseFile($path, $this->group);
        $this->workloadPreviewData = $parsed;
        session(['group_workload_preview_'.$this->group->id => $parsed]);
        $this->dispatch('workload-preview-ready', url: route('groups.workload.preview', $this->group));
    }

    public function importWorkload(GroupWorkloadParserService $parser): void
    {
        if (empty($this->workloadSelectedRows)) {
            session()->flash('error', 'Выберите хотя бы одну строку');

            return;
        }
        $result = $parser->importSelected($this->group, $this->workloadPreviewData, $this->workloadSelectedRows);
        if ($result['imported'] > 0) {
            session()->flash('message', "Импорт для группы {$this->group->name} завершён: {$result['imported']} записей, преподавателей создано: {$result['created_teachers']}");
        }
        if (! empty($result['errors'])) {
            session()->flash('error', implode(', ', $result['errors']));
        }
        $this->closeWorkloadImport();
    }

    public function createTeacherForWorkloadRow(int $idx): void
    {
        $row = $this->workloadPreviewData['rows'][$idx] ?? null;
        if (! $row || ($row['teacher_found'] ?? false)) {
            return;
        }
        $parts = preg_split('/\s+/', trim($row['teacher_raw'] ?? ''));
        $this->workloadNewLastName = trim($parts[0] ?? $row['teacher_raw'] ?? '');
        $this->workloadNewFirstName = trim($parts[1] ?? '');
        $this->workloadNewMiddleName = trim($parts[2] ?? '');
        $this->workloadPendingRowIdx = $idx;
        $this->showWorkloadTeacherCreate = true;
        $this->dispatch('open-drawer');
    }

    public function closeWorkloadTeacherCreate(): void
    {
        $this->showWorkloadTeacherCreate = false;
        $this->workloadPendingRowIdx = null;
        $this->reset(['workloadNewLastName', 'workloadNewFirstName', 'workloadNewMiddleName']);
    }

    public function saveWorkloadTeacher(): void
    {
        $this->validate([
            'workloadNewLastName' => 'required|string|max:255',
            'workloadNewFirstName' => 'required|string|max:255',
            'workloadNewMiddleName' => 'nullable|string|max:255',
        ]);
        $teacher = Teacher::create([
            'last_name' => $this->workloadNewLastName,
            'first_name' => $this->workloadNewFirstName,
            'middle_name' => $this->workloadNewMiddleName ?: null,
            'full_name' => trim($this->workloadNewLastName.' '.$this->workloadNewFirstName.' '.$this->workloadNewMiddleName),
            'short_name' => $this->workloadNewLastName.' '.mb_substr($this->workloadNewFirstName, 0, 1).'.'.($this->workloadNewMiddleName ? mb_substr($this->workloadNewMiddleName, 0, 1).'.' : ''),
            'department_id' => Department::first()?->id ?? 1,
            'position_id' => TeacherPosition::first()?->id,
            'is_active' => true,
        ]);
        if ($this->workloadPendingRowIdx !== null && isset($this->workloadPreviewData['rows'][$this->workloadPendingRowIdx])) {
            $idx = $this->workloadPendingRowIdx;
            $this->workloadPreviewData['rows'][$idx]['teacher_found'] = true;
            $this->workloadPreviewData['rows'][$idx]['teacher'] = ['id' => $teacher->id, 'name' => $teacher->full_name];
            $this->workloadPreviewData['rows'][$idx]['teacher_label'] = $teacher->full_name;
            $this->workloadPreviewData['rows'][$idx]['can_create_teacher'] = false;
            session(['group_workload_preview_'.$this->group->id => $this->workloadPreviewData]);
        }
        $this->closeWorkloadTeacherCreate();
        session()->flash('message', 'Преподаватель '.$teacher->full_name.' создан');
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $currentYear = AcademicYear::where('is_current', true)->first();

        $assignments = $this->group->curriculumAssignments()
            ->with(['curriculumPlan.disciplines.semesters.discipline', 'curriculumPlan.disciplines.semesters.controlForm', 'academicYear'])
            ->get();

        // Фильтруем дисциплины и семестры: показываем только те, что относятся к ТЕКУЩЕМУ учебному году
        $activeAssignment = $assignments->where('academic_year_id', $currentYear?->id)->first()
                          ?? $assignments->where('is_active', true)->first();

        $disciplines = collect();
        $semesters = collect();

        if ($activeAssignment) {
            $plan = $activeAssignment->curriculumPlan;
            foreach ($plan->disciplines as $discipline) {
                foreach ($discipline->semesters as $semester) {
                    $semesters->push($semester);
                }
                $disciplines->push($discipline);
            }
        }

        $courses = $semesters->pluck('course_number')->unique()->sort()->values();
        $calculatedCourse = $this->group->calculateCurrentCourse();
        $selectedCourse = $this->selectedCourse ?? ($courses->contains($calculatedCourse) ? $calculatedCourse : $courses->first());
        $semestersForCourse = $semesters->where('course_number', $selectedCourse)->sortBy('semester_number');

        $availableSemesters = $semestersForCourse->pluck('semester_number')->unique()->sort()->values();

        if ($this->semesterFilter) {
            $semestersForCourse = $semestersForCourse->where('semester_number', $this->semesterFilter);
        }

        $teacherAssignments = TeacherDiscipline::whereIn(
            'discipline_id',
            $disciplines->pluck('id')
        )->where(fn ($query) => $query->where('group_id', $this->group->id)->orWhereNull('group_id'))
            ->with(['teacher', 'discipline', 'group'])->get()->groupBy('discipline_id');

        $disciplineIds = $disciplines->pluck('id');
        $accountedHours = HoursTracking::where('group_id', $this->group->id)
            ->whereIn('semester_id', $semesters->pluck('id'))
            ->where('academic_year_id', $activeAssignment?->academic_year_id)
            ->where('is_cancelled', false)
            ->where('counts_for_group', true)
            ->selectRaw('semester_id, SUM(hours_conducted) as total')
            ->groupBy('semester_id')
            ->pluck('total', 'semester_id');

        $filteredTeacherAssignments = $teacherAssignments;
        if ($this->disciplineTeacherFilter) {
            $filteredTeacherAssignments = $filteredTeacherAssignments->filter(function ($assignments) {
                return $assignments->contains('teacher_id', $this->disciplineTeacherFilter);
            });

            $filteredDisciplineIds = $filteredTeacherAssignments->keys();
            $semestersForCourse = $semestersForCourse->filter(fn ($s) => $filteredDisciplineIds->contains($s->discipline_id));
        }

        if ($this->disciplineSearch) {
            $search = mb_strtolower($this->disciplineSearch);
            $semestersForCourse = $semestersForCourse->filter(function ($s) use ($search) {
                $discipline = $s->discipline;

                return $discipline && mb_strpos(mb_strtolower($discipline->name), $search) !== false;
            });
        }

        $plansForSpecialty = CurriculumPlan::where('specialty_id', $this->group->specialty_id)
            ->with('specialty')
            ->orderBy('name')
            ->get();

        $teachersByDiscipline = Teacher::active()
            ->whereHas('disciplines', fn ($q) => $q->whereIn('discipline_id', $disciplineIds)
                ->where(fn ($groups) => $groups->where('group_id', $this->group->id)->orWhereNull('group_id')))
            ->orderBy('last_name')
            ->get();

        return view('livewire.groups.show', [
            'group' => $this->group,
            'assignments' => $assignments,
            'activeAssignment' => $activeAssignment,
            'currentYear' => $currentYear,
            'disciplines' => $disciplines,
            'semesters' => $semesters,
            'courses' => $courses,
            'selectedCourse' => $selectedCourse,
            'semestersForCourse' => $semestersForCourse,
            'availableSemesters' => $availableSemesters,
            'teacherAssignments' => $teacherAssignments,
            'accountedHours' => $accountedHours,
            'specialties' => Specialty::where('is_active', true)->orderBy('name')->get(),
            'departments' => Department::active()->orderBy('name')->get(),
            'academicYears' => AcademicYear::orderBy('year_start', 'desc')->get(),
            'availablePlans' => CurriculumPlan::with('specialty')->orderBy('name')->get(),
            'buildings' => Building::active()->orderBy('name')->get(),
            'plansForSpecialty' => $plansForSpecialty,
            'teachersByDiscipline' => $teachersByDiscipline,
        ]);
    }

    public function openTeacherAssign(int $disciplineId): void
    {
        $this->teacherAssignDisciplineId = $disciplineId;
        $this->selectedTeacherForAssign = null;
        $this->teacherAssignSearch = '';
        $this->showTeacherAssignModal = true;
    }

    public function selectTeacherForAssign(int $teacherId): void
    {
        $this->selectedTeacherForAssign = $teacherId;
        $this->assignTeacherToDiscipline();
    }

    public function assignTeacherToDiscipline(): void
    {
        if (! $this->teacherAssignDisciplineId || ! $this->selectedTeacherForAssign) {
            return;
        }

        $exists = TeacherDiscipline::where('discipline_id', $this->teacherAssignDisciplineId)
            ->where('teacher_id', $this->selectedTeacherForAssign)
            ->where('group_id', $this->group->id)
            ->exists();

        if (! $exists) {
            TeacherDiscipline::create([
                'discipline_id' => $this->teacherAssignDisciplineId,
                'teacher_id' => $this->selectedTeacherForAssign,
                'group_id' => $this->group->id,
                'is_active' => true,
            ]);
        }

        $this->showTeacherAssignModal = false;
        $this->teacherAssignDisciplineId = null;
        $this->selectedTeacherForAssign = null;
        session()->flash('message', 'Преподаватель привязан к дисциплине');

        // Перезагружаем данные
        $this->mount($this->group);
    }

    public function closeTeacherAssignModal(): void
    {
        $this->showTeacherAssignModal = false;
        $this->teacherAssignDisciplineId = null;
        $this->selectedTeacherForAssign = null;
    }

    public function selectCourse(int $course): void
    {
        $this->selectedCourse = $course;
        $this->selectedSemester = null;
        $this->semesterFilter = null;
    }

    public function getBuildingsProperty()
    {
        return $this->group->buildings;
    }
}
