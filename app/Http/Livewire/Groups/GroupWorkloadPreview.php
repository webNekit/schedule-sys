<?php

declare(strict_types=1);

namespace App\Http\Livewire\Groups;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Services\Curriculum\GroupWorkloadParserService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class GroupWorkloadPreview extends Component
{
    public Group $group;

    public array $previewData = [];

    public array $selectedRows = [];

    public bool $showTeacherCreate = false;

    public string $newTeacherLastName = '';

    public string $newTeacherFirstName = '';

    public string $newTeacherMiddleName = '';

    public ?int $pendingTeacherRowIdx = null;

    public ?int $editingDisciplineIdx = null;

    public ?int $selectedDisciplineId = null;

    public string $disciplineSearch = '';

    public ?int $editingTeacherIdx = null;

    public ?int $selectedTeacherId = null;

    public string $teacherSearch = '';

    public array $disciplineOverrides = [];

    public array $teacherOverrides = [];

    public function mount(Group $group): void
    {
        $this->group = $group->load(['specialty', 'academicYear']);
        $this->previewData = session('group_workload_preview_'.$group->id, []);
        $this->selectedRows = array_keys(array_filter($this->previewData['rows'] ?? [], fn ($r) => $r['discipline_found'] && $r['teacher_found']));
    }

    public function openDisciplineEdit(int $idx): void
    {
        $this->editingDisciplineIdx = $idx;
        $row = $this->previewData['rows'][$idx] ?? null;
        $this->selectedDisciplineId = $row['discipline']['id'] ?? 0;
        $this->disciplineSearch = '';
        $this->dispatch('open-drawer');
    }

    public function closeDisciplineEdit(): void
    {
        $this->editingDisciplineIdx = null;
        $this->selectedDisciplineId = null;
        $this->disciplineSearch = '';
    }

    public function saveDisciplineForRow(): void
    {
        if ($this->editingDisciplineIdx === null || ! $this->selectedDisciplineId) {
            return;
        }
        $discipline = CurriculumDiscipline::with('curriculumPlan')->find($this->selectedDisciplineId);
        if (! $discipline) {
            return;
        }
        $idx = $this->editingDisciplineIdx;
        $plan = $discipline->curriculumPlan;
        $hoursInPlan = CurriculumSemester::where('discipline_id', $discipline->id)->sum('hours_total');
        $rowHours = $this->previewData['rows'][$idx]['hours'] ?? [];
        $rowTotal = is_array($rowHours) ? array_sum(array_map('intval', $rowHours)) : (int) $rowHours;
        $this->previewData['rows'][$idx]['discipline'] = ['id' => $discipline->id, 'name' => $discipline->name, 'code' => $discipline->code];
        $this->previewData['rows'][$idx]['discipline_found'] = true;
        $this->previewData['rows'][$idx]['hours_in_plan'] = $hoursInPlan;
        $this->previewData['rows'][$idx]['hours_match'] = $hoursInPlan === 0 || $rowTotal <= $hoursInPlan;
        $this->previewData['rows'][$idx]['status_comment'] = $discipline->name !== ($this->previewData['rows'][$idx]['subject'] ?? '') ? 'Назначено вручную' : ($this->previewData['rows'][$idx]['status_comment'] ?? '');
        session(['group_workload_preview_'.$this->group->id => $this->previewData]);
        $this->closeDisciplineEdit();
    }

    public function openTeacherEdit(int $idx): void
    {
        $this->editingTeacherIdx = $idx;
        $row = $this->previewData['rows'][$idx] ?? null;
        $this->selectedTeacherId = $row['teacher']['id'] ?? 0;
        $this->teacherSearch = '';
        $this->dispatch('open-drawer');
    }

    public function closeTeacherEdit(): void
    {
        $this->editingTeacherIdx = null;
        $this->selectedTeacherId = null;
        $this->teacherSearch = '';
    }

    public function saveTeacherForRow(): void
    {
        if ($this->editingTeacherIdx === null || ! $this->selectedTeacherId) {
            return;
        }
        $teacher = Teacher::find($this->selectedTeacherId);
        if (! $teacher) {
            return;
        }
        $idx = $this->editingTeacherIdx;
        $this->previewData['rows'][$idx]['teacher'] = ['id' => $teacher->id, 'name' => $teacher->full_name];
        $this->previewData['rows'][$idx]['teacher_label'] = $teacher->full_name;
        $this->previewData['rows'][$idx]['current_teacher_label'] = $teacher->full_name;
        $this->previewData['rows'][$idx]['teacher_found'] = true;
        $this->previewData['rows'][$idx]['can_create_teacher'] = false;
        $this->previewData['rows'][$idx]['needs_replacement'] = false;
        session(['group_workload_preview_'.$this->group->id => $this->previewData]);
        $this->closeTeacherEdit();
    }

    public function updatedDisciplineOverrides($value, $key): void
    {
        $idx = (int) $key;
        $discipline = CurriculumDiscipline::find((int) $value);
        if (! $discipline || ! isset($this->previewData['rows'][$idx])) {
            return;
        }
        $hoursInPlan = CurriculumSemester::where('discipline_id', $discipline->id)->sum('hours_total');
        $rowHours = $this->previewData['rows'][$idx]['hours'] ?? [];
        $rowTotal = is_array($rowHours) ? array_sum(array_map('intval', $rowHours)) : (int) $rowHours;
        $this->previewData['rows'][$idx]['discipline'] = ['id' => $discipline->id, 'name' => $discipline->name, 'code' => $discipline->code];
        $this->previewData['rows'][$idx]['discipline_found'] = true;
        $this->previewData['rows'][$idx]['hours_in_plan'] = $hoursInPlan;
        $this->previewData['rows'][$idx]['hours_match'] = $hoursInPlan === 0 || $rowTotal <= $hoursInPlan;
        $this->previewData['rows'][$idx]['status_comment'] = 'Назначено вручную';
        session(['group_workload_preview_'.$this->group->id => $this->previewData]);
    }

    public function updatedTeacherOverrides($value, $key): void
    {
        $idx = (int) $key;
        $teacher = Teacher::find((int) $value);
        if (! $teacher || ! isset($this->previewData['rows'][$idx])) {
            return;
        }
        $this->previewData['rows'][$idx]['teacher'] = ['id' => $teacher->id, 'name' => $teacher->full_name];
        $this->previewData['rows'][$idx]['teacher_label'] = $teacher->full_name;
        $this->previewData['rows'][$idx]['current_teacher_label'] = $teacher->full_name;
        $this->previewData['rows'][$idx]['teacher_found'] = true;
        $this->previewData['rows'][$idx]['can_create_teacher'] = false;
        $this->previewData['rows'][$idx]['needs_replacement'] = false;
        $this->previewData['rows'][$idx]['teachers'] = [['id' => $teacher->id, 'name' => $teacher->full_name]];
        session(['group_workload_preview_'.$this->group->id => $this->previewData]);
    }

    public function openTeacherCreate(int $idx): void
    {
        $row = $this->previewData['rows'][$idx] ?? null;
        if (! $row) {
            return;
        }
        $parts = preg_split('/\s+/', trim($row['teacher_raw'] ?? ''));
        $this->newTeacherLastName = trim($parts[0] ?? $row['teacher_raw'] ?? '');
        $this->newTeacherFirstName = trim($parts[1] ?? '');
        $this->newTeacherMiddleName = trim($parts[2] ?? '');
        $this->pendingTeacherRowIdx = $idx;
        $this->showTeacherCreate = true;
        $this->dispatch('open-drawer');
    }

    public function closeTeacherCreate(): void
    {
        $this->showTeacherCreate = false;
        $this->pendingTeacherRowIdx = null;
        $this->reset(['newTeacherLastName', 'newTeacherFirstName', 'newTeacherMiddleName']);
    }

    public function saveTeacherForPreview(): void
    {
        $this->validate([
            'newTeacherLastName' => 'required|string|max:255',
            'newTeacherFirstName' => 'required|string|max:255',
            'newTeacherMiddleName' => 'nullable|string|max:255',
        ]);
        $teacher = Teacher::create([
            'last_name' => $this->newTeacherLastName,
            'first_name' => $this->newTeacherFirstName,
            'middle_name' => $this->newTeacherMiddleName ?: null,
            'full_name' => trim($this->newTeacherLastName.' '.$this->newTeacherFirstName.' '.$this->newTeacherMiddleName),
            'short_name' => $this->newTeacherLastName.' '.mb_substr($this->newTeacherFirstName, 0, 1).'.'.($this->newTeacherMiddleName ? mb_substr($this->newTeacherMiddleName, 0, 1).'.' : ''),
            'department_id' => Department::first()?->id ?? 1,
            'position_id' => TeacherPosition::first()?->id,
            'is_active' => true,
        ]);
        if ($this->pendingTeacherRowIdx !== null && isset($this->previewData['rows'][$this->pendingTeacherRowIdx])) {
            $idx = $this->pendingTeacherRowIdx;
            $this->previewData['rows'][$idx]['teacher_found'] = true;
            $this->previewData['rows'][$idx]['teacher'] = ['id' => $teacher->id, 'name' => $teacher->full_name];
            $this->previewData['rows'][$idx]['teacher_label'] = $teacher->full_name;
            $this->previewData['rows'][$idx]['can_create_teacher'] = false;
            session(['group_workload_preview_'.$this->group->id => $this->previewData]);
        }
        $this->closeTeacherCreate();
        session()->flash('message', 'Преподаватель '.$teacher->full_name.' создан');
    }

    public function createTeacherForRow(int $idx, GroupWorkloadParserService $parser): void
    {
        $this->openTeacherCreate($idx);
    }

    public function toggleSelectAll(bool $checked): void
    {
        if ($checked) {
            $this->selectedRows = array_keys($this->previewData['rows'] ?? []);
        } else {
            $this->selectedRows = [];
        }
    }

    public function importSelected(GroupWorkloadParserService $parser): void
    {
        if (empty($this->selectedRows)) {
            session()->flash('error', 'Выберите хотя бы одну строку');

            return;
        }
        $result = $parser->importSelected($this->group, $this->previewData, $this->selectedRows);
        session()->flash('message', "Импорт для группы {$this->group->name} завершён: {$result['imported']} записей, преподавателей создано: {$result['created_teachers']}");
        $this->selectedRows = [];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $academicYear = $this->group->academicYear ?? AcademicYear::where('is_current', true)->first();
        $plan = null;
        if (! empty($this->previewData['plan']['id'])) {
            $plan = CurriculumPlan::find($this->previewData['plan']['id']);
        } else {
            $plan = $this->group->getCurriculumAssignmentForDate(now())?->curriculumPlan;
        }

        return view('livewire.groups.group-workload-preview', [
            'group' => $this->group,
            'academicYear' => $academicYear,
            'plan' => $plan,
            'previewData' => $this->previewData,
            'selectedRows' => $this->selectedRows,
        ]);
    }
}
