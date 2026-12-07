<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\ForeignLanguageSlot;
use App\Models\Group;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

class ForeignLanguageManager extends Component
{
    use WithPagination;

    public bool $showForm = false;

    public ?int $editingId = null;

    public ?int $teacher_id = null;

    public ?int $discipline_id = null;

    public ?int $building_id = null;

    public ?int $group_id = null;

    public int $weekday = 1;

    public int $lesson_number = 1;

    public function create(): void
    {
        $this->resetForm();
        $this->showForm = true;
        $this->dispatch('open-drawer');
    }

    public function edit(int $id): void
    {
        $s = ForeignLanguageSlot::findOrFail($id);
        $this->editingId = $s->id;
        $this->teacher_id = $s->teacher_id;
        $this->discipline_id = $s->discipline_id;
        $this->building_id = $s->building_id;
        $this->group_id = $s->group_id;
        $this->weekday = $s->weekday;
        $this->lesson_number = $s->lesson_number;
        $this->showForm = true;
        $this->dispatch('open-drawer');
    }

    public function save(): void
    {
        $this->validate([
            'teacher_id' => 'required|exists:teachers,id',
            'building_id' => 'required|exists:buildings,id',
            'group_id' => 'required|exists:groups,id',
            'weekday' => 'required|integer|min:1|max:7',
            'lesson_number' => 'required|integer|min:1|max:7',
        ]);
        $disciplineId = $this->discipline_id ?? CurriculumDiscipline::where('name', 'like', '%Иностранный язык%')->value('id');
        $data = [
            'teacher_id' => $this->teacher_id,
            'discipline_id' => $disciplineId,
            'building_id' => $this->building_id,
            'group_id' => $this->group_id,
            'weekday' => $this->weekday,
            'lesson_number' => $this->lesson_number,
        ];
        if ($this->editingId) {
            ForeignLanguageSlot::findOrFail($this->editingId)->update($data);
        } else {
            ForeignLanguageSlot::create($data);
        }
        $this->showForm = false;
        $this->dispatch('close-drawer');
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        ForeignLanguageSlot::findOrFail($id)->delete();
    }

    public function cancel(): void
    {
        $this->showForm = false;
        $this->dispatch('close-drawer');
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->teacher_id = null;
        $this->discipline_id = null;
        $this->building_id = null;
        $this->group_id = null;
        $this->weekday = 1;
        $this->lesson_number = 1;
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
        $foreignTeacherIds = TeacherDiscipline::whereIn('discipline_id', $foreignDisciplineIds)->distinct()->pluck('teacher_id')->toArray();
        if (empty($foreignTeacherIds)) {
            $foreignTeacherIds = ForeignLanguageSlot::distinct()->pluck('teacher_id')->toArray();
        }
        $teachersQuery = Teacher::orderBy('last_name');
        if (! empty($foreignTeacherIds)) {
            $teachersQuery->whereIn('id', $foreignTeacherIds);
        }
        $teachers = $teachersQuery->get();
        $yearStart = $currentYear?->date_start;
        $yearEnd = $currentYear?->date_end;
        $teacherLabels = $teachers->map(function ($t) use ($yearStart, $yearEnd, $semester) {
            $lessons = ScheduleLesson::where('teacher_id', $t->id)
                ->when($yearStart && $yearEnd, fn ($q) => $q->whereBetween('date', [$yearStart, $yearEnd]))
                ->whereIn('discipline_id', CurriculumDiscipline::where('name', 'like', '%Иностранный язык%')->pluck('id'))
                ->with('group')->get();
            $byGroup = $lessons->groupBy('group_id');
            $parts = [];
            foreach ($byGroup as $gid => $ls) {
                $g = $ls->first()->group;
                $gName = $g?->name ?? "Гр $gid";
                $hours = $ls->count() * 2;
                $parts[] = "$gName ($hours ч)";
            }
            $slotGroups = ForeignLanguageSlot::where('teacher_id', $t->id)->with('group')->get();
            foreach ($slotGroups as $s) {
                $gName = $s->group?->name ?? "Гр {$s->group_id}";
                if (! str_contains(implode(',', $parts), $gName)) {
                    $parts[] = "$gName (фикс)";
                }
            }
            $suffix = $parts ? ' — '.implode(', ', $parts) : '';
            $suffix .= $semester ? " · $semester полугодие" : '';

            return ['id' => $t->id, 'label' => trim("{$t->last_name} {$t->first_name}").$suffix];
        })->toArray();

        return view('livewire.admin.foreign-language-manager', [
            'foreignSlots' => ForeignLanguageSlot::with(['teacher', 'discipline', 'building', 'group'])->paginate(20),
            'teachers' => $teacherLabels,
            'disciplines' => CurriculumDiscipline::orderBy('name')->get()->map(fn ($d) => ['id' => $d->id, 'label' => $d->display_name])->toArray(),
            'buildings' => Building::orderBy('name')->get()->map(fn ($b) => ['id' => $b->id, 'label' => $b->short_name ?? $b->name])->toArray(),
            'groups' => Group::orderBy('name')->get()->map(fn ($g) => ['id' => $g->id, 'label' => $g->name])->toArray(),
        ]);
    }
}
