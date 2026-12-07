<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Models\Group;
use App\Services\Schedule\ControlPointsService;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Учёт часов контрольных точек: консультации и курсовое проектирование.
 */
class ControlPoints extends Component
{
    public ?int $groupId = null;

    public ?int $semesterNumber = null;

    public string $date = '';

    public ?int $semesterId = null;

    public ?int $disciplineId = null;

    public ?int $teacherId = null;

    public string $typeCode = 'consultation';

    public float $hours = 2;

    public string $notes = '';

    public function mount(): void
    {
        $this->date = now()->toDateString();

        $firstGroup = Group::active()->orderBy('name')->first();
        if ($firstGroup) {
            $this->groupId = $firstGroup->id;
            $this->semesterNumber = $firstGroup->getCurrentSemester();
        }
    }

    public function updatedGroupId(): void
    {
        $group = $this->group();
        $this->semesterNumber = $group?->getCurrentSemester();
        $this->resetForm();
    }

    public function updatedSemesterNumber(): void
    {
        $this->resetForm();
    }

    public function save(ControlPointsService $service): void
    {
        $this->validate([
            'groupId' => 'required|exists:groups,id',
            'semesterId' => 'required|exists:curriculum_semesters,id',
            'disciplineId' => 'required|exists:curriculum_disciplines,id',
            'teacherId' => 'required|exists:teachers,id',
            'typeCode' => 'required|in:consultation,course_project,course_work',
            'hours' => 'required|numeric|min:0.5|max:100',
            'date' => 'required|date',
        ]);

        $group = $this->group();
        if (! $group) {
            return;
        }

        $result = $service->record(
            $group,
            (int) $this->semesterId,
            (int) $this->disciplineId,
            (int) $this->teacherId,
            $this->typeCode,
            (float) $this->hours,
            $this->date,
            $this->notes ?: null,
        );

        if (! $result['ok']) {
            session()->flash('error', $result['message']);

            return;
        }

        $this->resetForm();
        session()->flash('message', $result['message']);
    }

    public function cancelRecord(int $id, ControlPointsService $service): void
    {
        if ($service->cancel($id)) {
            session()->flash('message', 'Запись отменена.');
        }
    }

    public function selectRow(int $semesterId, int $disciplineId, string $typeCode): void
    {
        $this->semesterId = $semesterId;
        $this->disciplineId = $disciplineId;
        $this->typeCode = $typeCode;
    }

    private function resetForm(): void
    {
        $this->semesterId = null;
        $this->disciplineId = null;
        $this->teacherId = null;
        $this->hours = 2;
        $this->notes = '';
    }

    private function group(): ?Group
    {
        return $this->groupId ? Group::find($this->groupId) : null;
    }

    #[Layout('components.layouts.app')]
    public function render(ControlPointsService $service)
    {
        $group = $this->group();
        $summary = $group ? $service->summaryForGroup($group, $this->semesterNumber) : [];
        $records = $group ? $service->recordsForGroup($group) : collect();

        // Варианты дисциплин/преподавателей для формы — из строк сводки выбранного семестра
        $options = collect($summary)->filter(fn ($r) => $r['semester_id'] === $this->semesterId);

        return view('livewire.curriculum.control-points', [
            'groups' => Group::active()->orderBy('name')->get(),
            'summary' => $summary,
            'records' => $records,
            'teachers' => $this->semesterId
                ? $service->teachersForSemester((int) $this->semesterId, $this->groupId)
                : collect(),
            'disciplineOptions' => $options->unique('discipline_id')->values(),
        ]);
    }
}
