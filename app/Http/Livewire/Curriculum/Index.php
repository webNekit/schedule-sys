<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Models\AcademicYear;
use App\Models\CurriculumPlan;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Services\Curriculum\CurriculumImportService;
use App\Services\Curriculum\ExcelCurriculumParserService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

class Index extends Component
{
    use WithFileUploads;

    /** Вкладка: учебные планы (plans) или статистика назначения преподавателей (stats). */
    #[Url]
    public string $tab = 'plans';

    public string $search = '';

    public string $statusFilter = '';

    /** @var array<int, bool> */
    public array $expandedDepartments = [];

    /** @var array<int, bool> */
    public array $expandedYears = [];

    /** @var array<int, bool> */
    public array $expandedSpecialties = [];

    public function toggleDepartment(int $id): void
    {
        $this->expandedDepartments[$id] = ! ($this->expandedDepartments[$id] ?? false);
    }

    public function toggleYear(int $id): void
    {
        $this->expandedYears[$id] = ! ($this->expandedYears[$id] ?? false);
    }

    public function toggleSpecialty(int $id): void
    {
        $this->expandedSpecialties[$id] = ! ($this->expandedSpecialties[$id] ?? false);
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->statusFilter = '';
    }

    public ?int $editingPlanId = null;

    public string $editingPlanName = '';

    public function editPlanName(int $id): void
    {
        $plan = CurriculumPlan::findOrFail($id);
        $this->editingPlanId = $plan->id;
        $this->editingPlanName = $plan->name;
    }

    public function savePlanName(): void
    {
        $this->validate(['editingPlanName' => 'required|string|max:255']);
        CurriculumPlan::findOrFail($this->editingPlanId)->update(['name' => $this->editingPlanName]);
        $this->editingPlanId = null;
        $this->editingPlanName = '';
        session()->flash('message', 'Название плана обновлено');
    }

    public function cancelEditPlanName(): void
    {
        $this->editingPlanId = null;
        $this->editingPlanName = '';
    }

    public function deletePlan(int $id): void
    {
        $plan = CurriculumPlan::findOrFail($id);
        if ($plan->groupAssignments()->exists()) {
            session()->flash('error', 'Нельзя удалить учебный план, который привязан к группам. Сначала отвяжите план от всех групп.');

            return;
        }
        $plan->delete();
        session()->flash('message', 'Учебный план успешно удалён.');
    }

    public ?int $assignGroupId = null;

    public ?int $assignPlanId = null;

    public ?int $assignCourse = null;

    public bool $showAssignForm = false;

    public ?int $assigningPlanId = null;

    public function openAssignForm(int $planId): void
    {
        $this->assigningPlanId = $planId;
        $this->assignPlanId = $planId;
        $this->showAssignForm = true;
        $this->dispatch('open-drawer');
    }

    public function closeAssignForm(): void
    {
        $this->showAssignForm = false;
        $this->assigningPlanId = null;
        $this->reset(['assignGroupId', 'assignPlanId', 'assignCourse']);
        $this->dispatch('close-drawer');
    }

    public function updatedAssignGroupId($value): void
    {
        if ($value) {
            $group = Group::find((int) $value);
            if ($group) {
                $this->assignCourse = $group->current_course;
            } else {
                $this->assignCourse = null;
            }
        } else {
            $this->assignCourse = null;
        }
    }

    public function activateForAllCourses(): void
    {
        $this->validate(['assignPlanId' => 'required|exists:curriculum_plans,id']);
        $plan = CurriculumPlan::findOrFail($this->assignPlanId);
        $yearId = $plan->academic_year_id ?? $this->currentAcademicYearId;
        $specGroupIds = Group::where('specialty_id', $plan->specialty_id)->pluck('id');
        GroupCurriculumAssignment::whereIn('group_id', $specGroupIds)->where('academic_year_id', $yearId)->delete();
        $plan->update(['is_active' => true, 'group_id' => null, 'course_number' => null]);
        session()->flash('message', 'План '.$plan->name.' активирован для всей специальности — все привязки к группам отменены');
        $this->closeAssignForm();
    }

    public function assignPlanToGroup(?int $specialtyId = null): void
    {
        $this->validate([
            'assignGroupId' => 'required|exists:groups,id',
            'assignPlanId' => 'required|exists:curriculum_plans,id',
            'assignCourse' => 'nullable|integer|min:1|max:6',
        ]);
        $group = Group::findOrFail($this->assignGroupId);
        $plan = CurriculumPlan::findOrFail($this->assignPlanId);
        $course = $this->assignCourse ?? $group->current_course;
        $yearId = $group->academic_year_id ?? $plan->academic_year_id ?? $this->currentAcademicYearId;
        if ($group->willGraduateAtDate(Carbon::now()->addYear())) {
            session()->flash('error', 'Группа '.$group->name.' будет выпущена в следующем году (курс '.($course + 1).' > макс. '.$group->specialty?->max_courses.')');

            return;
        }
        GroupCurriculumAssignment::updateOrCreate(
            ['group_id' => $group->id, 'academic_year_id' => $yearId, 'course_number' => $course],
            ['curriculum_plan_id' => $plan->id, 'is_active' => true, 'assigned_at' => now(), 'assigned_by' => auth()->id()]
        );
        session()->flash('message', 'План '.$plan->name.' привязан к группе '.$group->name.' на '.$course.' курс');
        $this->closeAssignForm();
    }

    public ?UploadedFile $importFile = null;

    public int $importSpecialtyId = 0;

    public int $importAcademicYearId = 0;

    public ?int $importGroupId = null;

    public ?int $importCourseNumber = null;

    public bool $showImportForm = false;

    public function openImportForm(?int $specialtyId = null): void
    {
        if ($specialtyId) {
            $this->importSpecialtyId = $specialtyId;
        }
        $this->importAcademicYearId = AcademicYear::where('is_current', true)->value('id') ?? AcademicYear::orderByDesc('year_start')->value('id') ?? 0;
        $this->showImportForm = true;
        $this->dispatch('open-drawer');
    }

    public function closeImportForm(): void
    {
        $this->showImportForm = false;
        $this->importFile = null;
        $this->dispatch('close-drawer');
    }

    public function importPlan(CurriculumImportService $importService, ExcelCurriculumParserService $excelParser): void
    {
        $this->validate([
            'importFile' => 'required|file|mimes:xlsx,xls,xml|max:10240',
            'importSpecialtyId' => 'required|integer|exists:specialties,id',
            'importAcademicYearId' => 'required|integer|exists:academic_years,id',
            'importGroupId' => 'nullable|integer|exists:groups,id',
            'importCourseNumber' => 'nullable|integer|min:1|max:6',
        ]);
        $ext = strtolower($this->importFile->getClientOriginalExtension());
        $storedPath = $this->importFile->store('curriculum_uploads', 'local');
        $fullPath = Storage::disk('local')->path($storedPath);
        try {
            if (in_array($ext, ['xlsx', 'xls'])) {
                $parsed = $excelParser->parseFile($fullPath);
                $groupId = $this->importGroupId ?: null;
                $courseNum = $this->importCourseNumber ?: ($groupId ? Group::find($groupId)?->current_course : null);
                $result = $excelParser->importToDatabase($parsed, (int) $this->importSpecialtyId, (int) $this->importAcademicYearId, auth()->id(), $storedPath, $groupId, $courseNum);
                if ($result['imported'] > 0) {
                    $gName = $groupId ? Group::find($groupId)?->name : null;
                    $msg = $gName ? "Импорт для группы {$gName} завершён: {$result['imported']} дисциплин добавлено." : 'Импорт завершён: '.$result['imported'].' дисциплин добавлено.';
                    session()->flash('message', $msg);
                }
                if (! empty($result['errors'])) {
                    session()->flash('warning', 'Ошибки: '.implode(', ', $result['errors']));
                }
            } else {
                $result = $importService->import(xmlPath: $fullPath, specialtyId: $this->importSpecialtyId, academicYearId: $this->importAcademicYearId, userId: auth()->id());
                if ($result->success) {
                    session()->flash('message', 'Учебный план импортирован: '.$result->disciplinesImported.' дисциплин');
                } else {
                    session()->flash('error', 'Ошибка: '.implode(', ', $result->errors));
                }
            }
            $this->closeImportForm();
        } catch (\Throwable $e) {
            session()->flash('error', 'Ошибка импорта: '.$e->getMessage());
            Log::error('Ошибка импорта', ['error' => $e->getMessage()]);
        }
    }

    #[Computed]
    public function currentAcademicYearId(): ?int
    {
        return AcademicYear::where('is_current', true)->first()?->id;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $plansQuery = CurriculumPlan::with(['specialty.department', 'academicYear', 'creator', 'group']);

        if ($this->search) {
            $plansQuery->where('name', 'like', '%'.$this->search.'%');
        }

        if ($this->statusFilter === 'active') {
            $plansQuery->where('is_active', true);
        } elseif ($this->statusFilter === 'inactive') {
            $plansQuery->where('is_active', false);
        }

        $plans = $plansQuery->orderBy('name')->get();

        $departments = Department::where('is_active', true)
            ->with(['specialties' => function ($q) {
                $q->where('is_active', true)->orderBy('name');
            }])
            ->whereHas('specialties', function ($q) {
                $q->where('is_active', true);
            })
            ->orderBy('name')
            ->get();

        $academicYears = AcademicYear::orderBy('year_start', 'desc')->get();

        return view('livewire.curriculum.index', [
            'departments' => $departments,
            'plans' => $plans,
            'academicYears' => $academicYears,
        ]);
    }
}
