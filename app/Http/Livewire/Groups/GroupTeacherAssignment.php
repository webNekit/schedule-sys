<?php

declare(strict_types=1);

namespace App\Http\Livewire\Groups;

use App\Models\CurriculumDiscipline;
use App\Models\Department;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class GroupTeacherAssignment extends Component
{
    public Group $group;

    public ?int $selectedDisciplineId = null;

    public ?int $selectedTeacherId = null;

    public bool $showCreateTeacher = false;

    public string $newTeacherLastName = '';

    public string $newTeacherFirstName = '';

    public string $newTeacherMiddleName = '';

    public string $teacherSearch = '';

    public function mount(Group $group): void
    {
        $this->group = $group->load(['teacherDisciplines.teacher']);
    }

    public function openCreateTeacher(): void
    {
        $this->showCreateTeacher = true;
        $this->newTeacherLastName = '';
        $this->newTeacherFirstName = '';
        $this->newTeacherMiddleName = '';
    }

    public function closeCreateTeacher(): void
    {
        $this->showCreateTeacher = false;
        $this->reset(['newTeacherLastName', 'newTeacherFirstName', 'newTeacherMiddleName']);
    }

    public function saveNewTeacher(): void
    {
        $this->validate([
            'newTeacherLastName' => 'required|string|max:255',
            'newTeacherFirstName' => 'required|string|max:255',
            'newTeacherMiddleName' => 'nullable|string|max:255',
            'selectedDisciplineId' => 'required|integer|exists:curriculum_disciplines,id',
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

        $this->attachTeacher($teacher->id);
        $this->closeCreateTeacher();
        session()->flash('message', 'Преподаватель '.$teacher->full_name.' создан и привязан');
    }

    public function attachTeacher(int $teacherId): void
    {
        $this->validate([
            'selectedDisciplineId' => 'required|integer|exists:curriculum_disciplines,id',
        ]);

        $exists = TeacherDiscipline::where('discipline_id', $this->selectedDisciplineId)
            ->where('teacher_id', $teacherId)
            ->where('group_id', $this->group->id)
            ->exists();

        if (! $exists) {
            TeacherDiscipline::create([
                'discipline_id' => $this->selectedDisciplineId,
                'teacher_id' => $teacherId,
                'group_id' => $this->group->id,
                'is_active' => true,
            ]);
        }

        session()->flash('message', 'Преподаватель привязан к дисциплине');
    }

    public function selectDiscipline(int $disciplineId): void
    {
        $this->selectedDisciplineId = $disciplineId;
        $this->selectedTeacherId = null;
    }

    public function selectTeacher(int $teacherId): void
    {
        $this->selectedTeacherId = $teacherId;
        $this->attachTeacher($teacherId);
    }

    public function removeTeacher(int $teacherDisciplineId): void
    {
        TeacherDiscipline::where('id', $teacherDisciplineId)
            ->where('group_id', $this->group->id)
            ->delete();

        session()->flash('message', 'Преподаватель отвязан');
    }

    public function getTeachersProperty()
    {
        if (! $this->selectedDisciplineId) {
            return collect();
        }

        return Teacher::where('is_active', true)
            ->whereDoesntHave('groupDisciplines', function ($q) {
                $q->where('discipline_id', $this->selectedDisciplineId)
                    ->where('group_id', $this->group->id);
            })
            ->orderBy('last_name')
            ->get();
    }

    public function getAvailableDisciplinesProperty()
    {
        return CurriculumDiscipline::where('curriculum_plan_id', function ($q) {
            $q->select('curriculum_plan_id')
                ->from('group_curriculum_assignments')
                ->where('group_id', $this->group->id)
                ->limit(1);
        })
            ->with('semesters')
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        return view('livewire.groups.group-teacher-assignment', [
            'assignedTeachers' => $this->group->teacherDisciplines()
                ->with(['teacher', 'discipline'])
                ->where('group_id', $this->group->id)
                ->get()
                ->groupBy('discipline_id'),
            'availableTeachers' => $this->teachers,
            'disciplines' => $this->availableDisciplines,
        ]);
    }
}
