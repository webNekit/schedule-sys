<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\AcademicYear;
use App\Models\CurriculumSemester;
use App\Models\Group;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Учёт часов «контрольных точек» — видов работы, которые не ставятся в сетку
 * расписания, но входят в контактную нагрузку преподавателя:
 *
 *   - консультации (hours_consultation);
 *   - курсовое проектирование / курсовые работы (course_project_hours).
 *
 * Часы фиксируются вручную (в часах), хранятся в той же таблице hours_tracking,
 * но без привязки к паре (schedule_lesson_id = null) и без учёта в часах группы
 * по расписанию (counts_for_group = false), чтобы не искажать расчёт сетки.
 */
class ControlPointsService
{
    /** Виды контрольных точек: код типа занятия → поле плановых часов. */
    public const TYPES = [
        'consultation' => [
            'label' => 'Консультация',
            'plan_column' => 'hours_consultation',
        ],
        'course_project' => [
            'label' => 'Курсовой проект',
            'plan_column' => 'course_project_hours',
        ],
        'course_work' => [
            'label' => 'Курсовая работа',
            'plan_column' => 'course_project_hours',
        ],
    ];

    public function lessonTypeId(string $typeCode): ?int
    {
        return LessonType::where('code', $typeCode)->value('id');
    }

    /**
     * Плановые часы контрольной точки по дисциплине/семестру.
     */
    public function plannedHours(CurriculumSemester $semester, string $typeCode): int
    {
        $column = self::TYPES[$typeCode]['plan_column'] ?? null;
        if (! $column) {
            return 0;
        }

        return (int) ($semester->{$column} ?? 0);
    }

    /**
     * Уже проведённые часы контрольной точки у группы по дисциплине/семестру.
     */
    public function conductedHours(int $groupId, int $semesterId, string $typeCode): float
    {
        $lessonTypeId = $this->lessonTypeId($typeCode);

        return (float) HoursTracking::where('group_id', $groupId)
            ->where('semester_id', $semesterId)
            ->when($lessonTypeId, fn ($q) => $q->where('lesson_type_id', $lessonTypeId))
            ->where('is_cancelled', false)
            ->sum('hours_conducted');
    }

    /**
     * Сводка контрольных точек по группе: по каждой дисциплине с плановыми часами
     * консультаций или курсового проектирования.
     *
     * @return array<int, array<string, mixed>>
     */
    public function summaryForGroup(Group $group, ?int $semesterNumber = null): array
    {
        $semesterNumber ??= $group->getCurrentSemester();

        $assignment = $group->getCurriculumAssignmentForDate(Carbon::now());
        $planId = $assignment?->curriculum_plan_id ?? $group->curriculumPlans()->value('curriculum_plans.id');

        if (! $planId) {
            return [];
        }

        $semesters = CurriculumSemester::with('discipline')
            ->where('semester_number', $semesterNumber)
            ->whereHas('discipline', fn ($q) => $q->where('curriculum_plan_id', $planId))
            ->get();

        $rows = [];

        foreach ($semesters as $semester) {
            foreach (self::TYPES as $typeCode => $meta) {
                $planned = $this->plannedHours($semester, $typeCode);
                if ($planned <= 0) {
                    continue;
                }

                $conducted = $this->conductedHours($group->id, $semester->id, $typeCode);

                $rows[] = [
                    'semester_id' => $semester->id,
                    'discipline_id' => $semester->discipline_id,
                    'discipline_name' => $semester->discipline?->display_name ?? '—',
                    'type_code' => $typeCode,
                    'type_label' => $meta['label'],
                    'planned' => $planned,
                    'conducted' => $conducted,
                    'remaining' => max(0, $planned - $conducted),
                ];
            }
        }

        return $rows;
    }

    /**
     * Преподаватели, назначенные на дисциплину в семестре (для выбора при вводе часов).
     *
     * @return Collection<int, Teacher>
     */
    public function teachersForSemester(int $semesterId, ?int $groupId = null): Collection
    {
        return Teacher::whereHas('disciplines.semesters', function ($q) use ($semesterId) {
            $q->where('curriculum_semester_id', $semesterId);
        })->when($groupId, function ($q) use ($groupId) {
            $q->whereHas('disciplines', fn ($d) => $d->where(fn ($x) => $x->where('group_id', $groupId)->orWhereNull('group_id')));
        })->orderBy('last_name')->get();
    }

    /**
     * Фиксирует часы контрольной точки (консультация / курсовое проектирование).
     *
     * @return array{ok: bool, message: string, id: ?int}
     */
    public function record(
        Group $group,
        int $semesterId,
        int $disciplineId,
        int $teacherId,
        string $typeCode,
        float $hours,
        string $date,
        ?string $notes = null,
        ?int $academicYearId = null,
    ): array {
        if (! isset(self::TYPES[$typeCode])) {
            return ['ok' => false, 'message' => 'Неизвестный вид контрольной точки.', 'id' => null];
        }

        if ($hours <= 0) {
            return ['ok' => false, 'message' => 'Часы должны быть положительными.', 'id' => null];
        }

        $lessonTypeId = $this->lessonTypeId($typeCode);
        if (! $lessonTypeId) {
            return ['ok' => false, 'message' => "Тип занятия «{$typeCode}» не найден.", 'id' => null];
        }

        $semester = CurriculumSemester::find($semesterId);
        if (! $semester) {
            return ['ok' => false, 'message' => 'Семестр не найден.', 'id' => null];
        }

        // Не допускаем превышения плановых часов по контрольной точке.
        $planned = $this->plannedHours($semester, $typeCode);
        $already = $this->conductedHours($group->id, $semesterId, $typeCode);
        if ($planned > 0 && ($already + $hours) > $planned) {
            $left = max(0, $planned - $already);

            return [
                'ok' => false,
                'message' => 'Превышение плана: по «'.self::TYPES[$typeCode]['label']."» осталось {$left} ч.",
                'id' => null,
            ];
        }

        $academicYearId ??= $group->academic_year_id
            ?? AcademicYear::where('is_current', true)->value('id');

        $record = HoursTracking::create([
            'group_id' => $group->id,
            'discipline_id' => $disciplineId,
            'teacher_id' => $teacherId,
            'semester_id' => $semesterId,
            'academic_year_id' => $academicYearId,
            'lesson_type_id' => $lessonTypeId,
            'date' => $date,
            'hours_conducted' => $hours,
            'counts_for_group' => false,
            'schedule_lesson_id' => null,
            'is_cancelled' => false,
            'notes' => $notes,
        ]);

        return ['ok' => true, 'message' => 'Часы контрольной точки учтены.', 'id' => $record->id];
    }

    /**
     * Помечает запись контрольной точки отменённой (мягкое удаление).
     */
    public function cancel(int $hoursTrackingId): bool
    {
        $record = HoursTracking::whereKey($hoursTrackingId)
            ->whereNull('schedule_lesson_id')
            ->first();

        if (! $record) {
            return false;
        }

        $record->update(['is_cancelled' => true]);

        return true;
    }

    /**
     * Записи контрольных точек группы (без привязки к паре).
     *
     * @return Collection<int, HoursTracking>
     */
    public function recordsForGroup(Group $group): Collection
    {
        $typeIds = LessonType::whereIn('code', array_keys(self::TYPES))->pluck('id');

        return HoursTracking::with(['discipline', 'teacher', 'lessonType', 'semester'])
            ->where('group_id', $group->id)
            ->whereNull('schedule_lesson_id')
            ->whereIn('lesson_type_id', $typeIds)
            ->orderByDesc('date')
            ->get();
    }
}
