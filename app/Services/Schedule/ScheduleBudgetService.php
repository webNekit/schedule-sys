<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\LessonType;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class ScheduleBudgetService
{
    public function __construct(private HoursTrackingService $hours) {}

    public function remainingGroup(int $versionId, Group $group, int $disciplineId, Carbon $date, ?string $type = null): int
    {
        return $this->remainingGroupForSemester($versionId, $group, $disciplineId, $group->getCurrentSemester($date), $type);
    }

    public function remainingGroupForSemester(int $versionId, Group $group, int $disciplineId, int $semester, ?string $type = null): int
    {
        $remaining = $type === null
            ? $this->hours->getRemainingHoursByIds($group->id, $disciplineId, $semester)
            : $this->hours->getRemainingHoursByType($group->id, $disciplineId, $semester, $type);
        $pending = $this->pending($versionId, $group, $disciplineId, $semester)
            ->reject(fn (ScheduleLesson $lesson) => $lesson->is_parallel_secondary)
            ->when($type !== null, fn (Collection $rows) => $rows->filter(fn ($row) => $row->lessonType?->code === $type))
            ->unique(fn ($lesson) => $lesson->date->toDateString().'|'.$lesson->lesson_number);

        return $remaining - $pending->count() * 2;
    }

    public function remainingTeacher(int $versionId, Group $group, int $disciplineId, Teacher $teacher, Carbon $date): int
    {
        $remaining = $this->hours->getTeacherRemainingHoursForDiscipline($teacher, $group->id, $disciplineId, $group->getCurrentSemester($date));
        $pending = $this->pending($versionId, $group, $disciplineId, $group->getCurrentSemester($date))->where('teacher_id', $teacher->id);

        return $remaining - $pending->count() * 2;
    }

    public function remainingWeek(int $versionId, Group $group, Carbon $date): int
    {
        $start = $date->copy()->startOfWeek();
        $end = $date->copy()->endOfWeek();
        $pending = $this->untracked($versionId)->where('group_id', $group->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('discipline_id')->whereNotNull('teacher_id')->where('is_service_marker', false)
            ->where('is_parallel_secondary', false)
            ->get(['date', 'lesson_number'])->unique(fn ($lesson) => $lesson->date->toDateString().'|'.$lesson->lesson_number)->count();

        return $group->getWeeklyHours() - $this->hours->getWeeklyLoad($group, $start) - $pending * 2;
    }

    public function remainingTeacherWeek(int $versionId, Teacher $teacher, Carbon $date): int
    {
        if (! $teacher->max_hours_per_week) {
            return PHP_INT_MAX;
        }
        $start = $date->copy()->startOfWeek();
        $pending = $this->untracked($versionId)->where('teacher_id', $teacher->id)
            ->whereBetween('date', [$start->toDateString(), $start->copy()->endOfWeek()->toDateString()])
            ->get(['date', 'lesson_number'])->unique(fn ($lesson) => $lesson->date->toDateString().'|'.$lesson->lesson_number)->count();

        return $teacher->max_hours_per_week - $this->hours->getTeacherWeeklyLoad($teacher, $start) - $pending * 2;
    }

    public function canAdd(int $versionId, Group $group, int $disciplineId, Teacher $teacher, Carbon $date, int $pairs = 1): bool
    {
        $dayPairs = ScheduleLesson::where('version_id', $versionId)->where('group_id', $group->id)
            ->whereDate('date', $date)->where('status', '!=', 'cancelled')->where('is_service_marker', false)
            ->where('is_parallel_secondary', false)->count();
        $maxPairs = app(SchedulingRuleResolver::class)->intParam('pairs_per_day', 'max', 5, $group) ?: 5;

        return $teacher->is_active && $pairs > 0 && $dayPairs + $pairs <= $maxPairs
            && (! $group->isOnPractice($date) || CurriculumDiscipline::find($disciplineId)?->isPracticeCategory())
            && $this->remainingGroup($versionId, $group, $disciplineId, $date) >= $pairs * 2
            && $this->remainingTeacher($versionId, $group, $disciplineId, $teacher, $date) >= $pairs * 2
            && $this->remainingWeek($versionId, $group, $date) >= $pairs * 2
            && $this->remainingTeacherWeek($versionId, $teacher, $date) >= $pairs * 2;
    }

    public function lessonTypeId(int $versionId, Group $group, int $disciplineId, Carbon $date, int $pairs = 1): ?int
    {
        foreach (['lecture', 'practice', 'lab'] as $code) {
            if ($this->remainingGroup($versionId, $group, $disciplineId, $date, $code) >= $pairs * 2) {
                $id = LessonType::where('code', $code)->value('id');
                if ($id) {
                    return (int) $id;
                }
            }
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $rows */
    public function allowsBlock(int $versionId, Group $group, Carbon $date, array $rows): bool
    {
        $primary = collect($rows)->reject(fn ($row) => ! empty($row['is_parallel_secondary']));
        if ($this->remainingWeek($versionId, $group, $date) < $primary->count() * 2) {
            return false;
        }
        foreach ($primary->groupBy('discipline_id') as $disciplineId => $lessons) {
            if (! $disciplineId || $this->remainingGroup($versionId, $group, (int) $disciplineId, $date) < $lessons->count() * 2) {
                return false;
            }
        }
        foreach ($primary->groupBy(fn ($row) => ($row['discipline_id'] ?? 0).'|'.($row['lesson_type_id'] ?? 0)) as $lessons) {
            $row = $lessons->first();
            $type = LessonType::find($row['lesson_type_id'] ?? null)?->code;
            if (in_array($type, ['lecture', 'practice', 'lab'], true)
                && $this->remainingGroup($versionId, $group, (int) $row['discipline_id'], $date, $type) < $lessons->count() * 2) {
                return false;
            }
        }
        foreach (collect($rows)->groupBy('teacher_id') as $teacherId => $lessons) {
            $teacher = Teacher::find($teacherId);
            if (! $teacher || $this->remainingTeacherWeek($versionId, $teacher, $date) < $lessons->count() * 2) {
                return false;
            }
            $day = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacherId)
                ->whereDate('date', $date)->where('status', '!=', 'cancelled')->where('is_service_marker', false)->count();
            if ($day + $lessons->count() > $teacher->maxLessonsOn($date->dayOfWeekIso)) {
                return false;
            }
        }
        foreach (collect($rows)->groupBy(fn ($row) => ($row['discipline_id'] ?? 0).'|'.($row['teacher_id'] ?? 0)) as $lessons) {
            $row = $lessons->first();
            $teacher = Teacher::find($row['teacher_id'] ?? null);
            if (! $teacher || ! $teacher->is_active || empty($row['lesson_type_id'])
                || $this->remainingTeacher($versionId, $group, (int) $row['discipline_id'], $teacher, $date) < $lessons->count() * 2) {
                return false;
            }
        }

        return true;
    }

    /** @return Collection<int, ScheduleLesson> */
    private function pending(int $versionId, Group $group, int $disciplineId, int $semester): Collection
    {

        return $this->untracked($versionId)->with('lessonType')->where('group_id', $group->id)
            ->where('discipline_id', $disciplineId)->whereNotNull('teacher_id')->get()
            ->filter(fn (ScheduleLesson $lesson) => $group->getCurrentSemester($lesson->date) === $semester);
    }

    /** @return Builder<ScheduleLesson> */
    private function untracked(int $versionId): Builder
    {
        return ScheduleLesson::where('version_id', $versionId)->where('status', '!=', 'cancelled')
            ->where('is_service_marker', false)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('hours_tracking')
                ->whereColumn('hours_tracking.schedule_lesson_id', 'schedule_lessons.id')->where('hours_tracking.is_cancelled', false));
    }
}
