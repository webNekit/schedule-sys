<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Models\Department;
use App\Services\Curriculum\CurriculumProgressService;
use Carbon\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Учебные планы → «Выполнение»: план / проведено / по графику по дисциплинам групп
 * (только опубликованные расписания). Специальность → группа → дисциплины.
 */
class PlanProgress extends Component
{
    #[Url(as: 'dept')]
    public string $departmentId = '';

    #[Url(as: 'only')]
    public bool $onlyProblems = false;

    #[Url(as: 'on')]
    public string $date = '';

    /** Учёт с даты ('' — с первого опубликованного расписания полугодия). */
    #[Url(as: 'from')]
    public string $from = '';

    /** @var array<int, bool> */
    public array $openSpecialties = [];

    /** @var array<int, bool> */
    public array $openGroups = [];

    public function mount(): void
    {
        $this->date = $this->date ?: Carbon::today()->toDateString();
    }

    public function toggleSpecialty(int $id): void
    {
        $this->openSpecialties[$id] = ! ($this->openSpecialties[$id] ?? false);
    }

    public function toggleGroup(int $id): void
    {
        $this->openGroups[$id] = ! ($this->openGroups[$id] ?? false);
    }

    public function render(CurriculumProgressService $service)
    {
        $data = $service->overview($this->departmentId !== '' ? (int) $this->departmentId : null, Carbon::parse($this->date ?: 'today'),
            $this->from !== '' ? Carbon::parse($this->from) : null);

        return view('livewire.curriculum.plan-progress', [
            'period' => $data['period'],
            'specialties' => $data['specialties'],
            'departments' => Department::orderBy('name')->get(['id', 'name']),
        ]);
    }
}
