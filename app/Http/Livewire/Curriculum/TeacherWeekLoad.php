<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Models\Department;
use App\Models\ScheduleVersion;
use App\Services\Teachers\TeacherWeekLoadService;
use Carbon\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Учебные планы → «Нагрузка по неделям»: тепловая карта «преподаватель × неделя полугодия»
 * по опубликованным расписаниям или по выбранной версии (черновику).
 */
class TeacherWeekLoad extends Component
{
    #[Url(as: 'dept')]
    public string $departmentId = '';

    #[Url(as: 'sort')]
    public string $sort = 'name';

    /** Источник: '' — опубликованные расписания, иначе id версии (черновик). */
    #[Url(as: 'v')]
    public string $versionId = '';

    public function render(TeacherWeekLoadService $service)
    {
        $versions = ScheduleVersion::orderByDesc('id')->limit(30)->get(['id', 'name', 'status', 'date_from', 'date_to']);
        $hasPublished = $versions->contains('status', 'published') || ScheduleVersion::where('status', 'published')->exists();
        // Опубликованных нет — показываем последний черновик, чтобы карта не была пустой.
        $versionId = $this->versionId !== '' ? (int) $this->versionId : ($hasPublished ? null : $versions->first()?->id);
        $grid = $service->grid($this->departmentId !== '' ? (int) $this->departmentId : null, Carbon::today(), true, $versionId);
        $rows = $grid['rows'];
        if ($this->sort === 'over') {
            usort($rows, fn ($a, $b) => [$b['over'], $b['total']] <=> [$a['over'], $a['total']]);
        } elseif ($this->sort === 'total') {
            usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);
        }

        return view('livewire.curriculum.teacher-week-load', [
            'weeks' => $grid['weeks'],
            'rows' => $rows,
            'label' => $grid['label'],
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'versions' => $versions,
            'autoDraft' => $this->versionId === '' && $versionId ? $versions->firstWhere('id', $versionId) : null,
        ]);
    }
}
