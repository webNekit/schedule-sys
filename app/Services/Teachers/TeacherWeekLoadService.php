<?php

declare(strict_types=1);

namespace App\Services\Teachers;

use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Services\Curriculum\CurriculumProgressService;
use Carbon\Carbon;

/**
 * Нагрузка преподавателей по неделям полугодия (только опубликованные расписания):
 * часы в неделю (пара = 2 ч), перегрузы выше лимита преподавателя, пустые недели.
 */
class TeacherWeekLoadService
{
    /** Лимит по умолчанию, если у преподавателя не задан. */
    public const DEFAULT_MAX_HOURS = 36;

    public function __construct(private CurriculumProgressService $progress) {}

    /**
     * @param  int|null  $versionId  только эта версия (null — все опубликованные)
     * @return array{weeks: array<int, array{start: string, label: string, current: bool}>, rows: array<int, array<string, mixed>>, label: string}
     */
    public function grid(?int $departmentId = null, ?Carbon $date = null, bool $onlyWithLessons = true, ?int $versionId = null): array
    {
        $date ??= Carbon::today();
        $period = $this->progress->period($date);
        if (! $period['start']) {
            return ['weeks' => [], 'rows' => [], 'label' => ''];
        }

        $weeks = [];
        $currentWeek = $date->copy()->startOfWeek()->format('Y-m-d');
        for ($w = $period['start']->copy()->startOfWeek(); $w->lte($period['end']); $w->addWeek()) {
            $weeks[] = ['start' => $w->format('Y-m-d'), 'label' => $w->format('d.m'), 'current' => $w->format('Y-m-d') === $currentWeek];
        }

        // Опубликованные версии — или одна выбранная версия (например, черновик до публикации).
        $lessons = ScheduleLesson::when($versionId, fn ($q) => $q->where('version_id', $versionId),
            fn ($q) => $q->whereIn('version_id', ScheduleVersion::where('status', 'published')->select('id')))
            ->whereNotNull('teacher_id')->where('status', '!=', 'cancelled')
            ->whereDate('date', '>=', $weeks[0]['start'])->whereDate('date', '<=', $period['end']->toDateString())
            ->get(['teacher_id', 'version_id', 'date', 'lesson_number']);
        $cells = [];
        $versionOfWeek = [];
        foreach ($lessons as $l) {
            $week = $l->date->copy()->startOfWeek()->format('Y-m-d');
            $cells[$l->teacher_id][$week][$l->date->format('Y-m-d').'|'.$l->lesson_number] = true;
            $versionOfWeek[$l->teacher_id][$week] = $l->version_id;
        }

        $teachers = Teacher::with('department')->where('is_active', true)
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderBy('last_name')->orderBy('first_name')->get();

        $rows = [];
        foreach ($teachers as $teacher) {
            $max = (int) ($teacher->max_hours_per_week ?: self::DEFAULT_MAX_HOURS);
            $hours = [];
            $total = 0;
            $over = 0;
            foreach ($weeks as $week) {
                $h = count($cells[$teacher->id][$week['start']] ?? []) * 2;
                $hours[] = ['hours' => $h, 'version' => $versionOfWeek[$teacher->id][$week['start']] ?? null];
                $total += $h;
                $over += $h > $max ? 1 : 0;
            }
            if ($onlyWithLessons && $total === 0) {
                continue;
            }
            $rows[] = [
                'id' => $teacher->id,
                'name' => $teacher->short_name ?: $teacher->last_name,
                'department' => (string) ($teacher->department?->short_name ?: $teacher->department?->name ?? ''),
                'max' => $max,
                'weeks' => $hours,
                'total' => $total,
                'over' => $over,
                'empty' => count(array_filter($hours, fn ($c) => $c['hours'] === 0)),
            ];
        }

        return ['weeks' => $weeks, 'rows' => $rows, 'label' => $period['label']];
    }
}
