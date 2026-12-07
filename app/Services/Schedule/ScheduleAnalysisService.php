<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\Group;
use App\Models\HoursTracking;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Support\SchoolCalendar;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Сервис анализа проблем генерации расписания.
 * Помогает понять, почему есть окна и нехватка часов.
 */
class ScheduleAnalysisService
{
    /**
     * Анализирует группу на наличие проблем.
     *
     * @return array<string, mixed>
     */
    public function analyzeGroup(int $groupId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $group = Group::find($groupId);
        if (! $group) {
            return ['error' => 'Группа не найдена'];
        }

        $issues = [
            'windows' => $this->findWindows($group, $dateFrom, $dateTo),
            'missing_hours' => $this->findMissingHours($group),
            'overloaded_days' => $this->findOverloadedDays($group, $dateFrom, $dateTo),
            'underloaded_days' => $this->findUnderloadedDays($group, $dateFrom, $dateTo),
            'teacher_availability' => $this->analyzeTeacherAvailability($group, $dateFrom, $dateTo),
            'room_availability' => $this->analyzeRoomAvailability($group, $dateFrom, $dateTo),
        ];

        $issues['summary'] = $this->generateSummary($issues);

        return $issues;
    }

    /**
     * Анализирует все версии расписания на наличие проблем.
     *
     * @return array<int, array<string, mixed>>
     */
    public function analyzeAllVersions(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $versions = ScheduleVersion::whereIn('status', ['draft', 'published'])
            ->orderBy('created_at', 'desc')
            ->get();

        $results = [];

        foreach ($versions as $version) {
            $groupIds = ScheduleLesson::where('version_id', $version->id)
                ->where('status', '!=', 'cancelled')
                ->distinct()
                ->pluck('group_id');

            $versionIssues = [
                'version_id' => $version->id,
                'version_name' => $version->name,
                'status' => $version->status,
                'groups' => [],
            ];

            foreach ($groupIds as $groupId) {
                $groupAnalysis = $this->analyzeGroup((int) $groupId, $dateFrom, $dateTo);
                if ($this->hasIssues($groupAnalysis)) {
                    $versionIssues['groups'][] = $groupAnalysis;
                }
            }

            if (! empty($versionIssues['groups'])) {
                $results[] = $versionIssues;
            }
        }

        return $results;
    }

    /**
     * Находит окна в расписании группы.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findWindows(Group $group, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = ScheduleLesson::where('group_id', $group->id)
            ->where('status', '!=', 'cancelled')
            ->where('is_service_marker', false)
            ->orderBy('date')
            ->orderBy('lesson_number');

        if ($dateFrom) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('date', '<=', $dateTo);
        }

        $lessons = $query->get();
        $windows = [];

        // Группируем по датам
        $byDate = $lessons->groupBy('date');

        foreach ($byDate as $date => $dayLessons) {
            $numbers = $dayLessons->pluck('lesson_number')->sort()->values()->toArray();

            if (count($numbers) < 2) {
                continue;
            }

            // Ищем разрывы между парами
            for ($i = 1; $i < count($numbers); $i++) {
                $gap = $numbers[$i] - $numbers[$i - 1];

                if ($gap > 1) {
                    // Проверяем, есть ли преподаватели, которые могли бы заполнить это окно
                    $fillableTeachers = $this->findFillableTeachersForWindow(
                        $group,
                        $date,
                        $numbers[$i - 1] + 1,
                        $dayLessons
                    );

                    $windows[] = [
                        'date' => $date,
                        'from_pair' => $numbers[$i - 1],
                        'to_pair' => $numbers[$i],
                        'gap_size' => $gap - 1,
                        'fillable' => count($fillableTeachers) > 0,
                        'fillable_teachers_count' => count($fillableTeachers),
                        'fillable_teachers' => $fillableTeachers,
                    ];
                }
            }
        }

        return $windows;
    }

    /**
     * Находит преподавателей, которые могли бы заполнить окно.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findFillableTeachersForWindow(
        Group $group,
        string $date,
        int $lessonNumber,
        Collection $existingLessons,
    ): array {
        $dateObj = Carbon::parse($date);
        $dayOfWeek = SchoolCalendar::weekday($dateObj);

        // Получаем все дисциплины группы
        $disciplines = $group->curriculumPlans()
            ->with('disciplines.semesters')
            ->get()
            ->flatMap(fn ($plan) => $plan->disciplines)
            ->filter(function (CurriculumDiscipline $disc) use ($group, $dateObj) {
                // Только schedulable дисциплины
                if (! $disc->is_schedulable) {
                    return false;
                }

                // Не физкультура и не практика
                if ($disc->isPhysicalEducation() || $disc->isPracticeCategory()) {
                    return false;
                }

                // Проверка на день сессии
                $calendarBlock = $group->getCalendarBlock($dateObj);
                if ($calendarBlock && $calendarBlock->type === 'exam_session') {
                    return $disc->isExamCategory();
                }

                return true;
            });

        $fillable = [];

        foreach ($disciplines as $discipline) {
            // Проверяем, есть ли часы
            $remaining = $this->getRemainingHoursForDiscipline($group, $discipline);
            if ($remaining <= 0) {
                continue;
            }

            // Получаем преподавателей по дисциплине
            $teachers = $this->getTeachersForDiscipline($discipline, $group);

            foreach ($teachers as $teacher) {
                // Проверяем доступность преподавателя
                if (! $this->isTeacherAvailableForWindow(
                    $teacher,
                    $date,
                    $lessonNumber,
                    $dayOfWeek,
                    $existingLessons
                )) {
                    continue;
                }

                // Проверяем, нет ли у преподавателя пар в это время
                if ($this->hasTeacherConflict($teacher->id, $date, $lessonNumber)) {
                    continue;
                }

                // Проверяем, нет ли у преподавателя пар в других группах в это время
                if ($this->hasTeacherOtherGroupConflict($teacher->id, $date, $lessonNumber, $group->id)) {
                    continue;
                }

                $fillable[] = [
                    'teacher_id' => $teacher->id,
                    'teacher_name' => $teacher->short_name,
                    'discipline_id' => $discipline->id,
                    'discipline_name' => $discipline->display_name,
                    'remaining_hours' => $remaining,
                    'is_primary' => $this->isPrimaryTeacher($teacher, $discipline, $group),
                ];
            }
        }

        // Сортируем: сначала основные преподаватели
        usort($fillable, fn ($a, $b) => ($b['is_primary'] ? 1 : 0) - ($a['is_primary'] ? 1 : 0));

        return $fillable;
    }

    /**
     * Проверяет доступность преподавателя для заполнения окна.
     */
    private function isTeacherAvailableForWindow(
        Teacher $teacher,
        string $date,
        int $lessonNumber,
        int $dayOfWeek,
        Collection $existingLessons,
    ): bool {
        // Проверяет ли преподаватель в этот день недели
        $workingDays = $teacher->working_days;
        if (! empty($workingDays) && ! in_array($dayOfWeek, $array = json_decode($workingDays, true) ?? [], true)) {
            return false;
        }

        // Проверяет доступность по времени
        if (! $teacher->isAvailableOn(Carbon::parse($date), $lessonNumber)) {
            return false;
        }

        return true;
    }

    /**
     * Проверяет, есть ли у преподавателя конфликт с существующими уроками.
     */
    private function hasTeacherConflict(
        int $teacherId,
        string $date,
        int $lessonNumber,
    ): bool {
        return ScheduleLesson::where('teacher_id', $teacherId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->exists();
    }

    /**
     * Проверяет, есть ли у преподавателя пары в других группах в это время.
     */
    private function hasTeacherOtherGroupConflict(
        int $teacherId,
        string $date,
        int $lessonNumber,
        int $excludeGroupId,
    ): bool {
        return ScheduleLesson::where('teacher_id', $teacherId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('group_id', '!=', $excludeGroupId)
            ->where('status', '!=', 'cancelled')
            ->exists();
    }

    /**
     * Находит нехватку часов по дисциплинам.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findMissingHours(Group $group): array
    {
        $disciplines = $group->curriculumPlans()
            ->with('disciplines.semesters')
            ->get()
            ->flatMap(fn ($plan) => $plan->disciplines);

        $missing = [];

        foreach ($disciplines as $discipline) {
            $remaining = $this->getRemainingHoursForDiscipline($group, $discipline);

            if ($remaining <= 0) {
                continue;
            }

            // Проверяем, есть ли уже поставленные часы
            $placed = $this->getPlacedHoursForDiscipline($group, $discipline);
            $totalPlanned = $this->getTotalPlannedHours($group, $discipline);

            $missing[] = [
                'discipline_id' => $discipline->id,
                'discipline_name' => $discipline->display_name,
                'total_planned' => $totalPlanned,
                'placed' => $placed,
                'missing' => $remaining,
                'completion_percent' => $totalPlanned > 0
                    ? round(($placed / $totalPlanned) * 100, 2)
                    : 0,
                'has_teachers' => $this->hasTeachersForDiscipline($discipline, $group),
                'is_schedulable' => $discipline->is_schedulable,
            ];
        }

        // Сортируем по убыванию нехватки
        usort($missing, fn ($a, $b) => $b['missing'] <=> $a['missing']);

        return $missing;
    }

    /**
     * Находит перегруженные дни (больше максимума пар).
     *
     * @return array<int, array<string, mixed>>
     */
    private function findOverloadedDays(Group $group, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = ScheduleLesson::where('group_id', $group->id)
            ->where('status', '!=', 'cancelled');

        if ($dateFrom) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('date', '<=', $dateTo);
        }

        $lessons = $query->get();
        $overloaded = [];

        // Группируем вручную в PHP
        $byDate = $lessons->groupBy('date');

        foreach ($byDate as $date => $dayLessons) {
            $lessonCount = $dayLessons->count();
            $maxPairs = $group->getAllowedLessonNumbersForDay(
                (int) Carbon::parse($date)->format('N')
            );

            if ($lessonCount > count($maxPairs)) {
                $overloaded[] = [
                    'date' => $date,
                    'lesson_count' => $lessonCount,
                    'max_allowed' => count($maxPairs),
                ];
            }
        }

        return $overloaded;
    }

    /**
     * Находит недогруженные дни (меньше минимума пар).
     *
     * @return array<int, array<string, mixed>>
     */
    private function findUnderloadedDays(Group $group, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = ScheduleLesson::where('group_id', $group->id)
            ->where('status', '!=', 'cancelled');

        if ($dateFrom) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('date', '<=', $dateTo);
        }

        $lessons = $query->get();
        $underloaded = [];

        // Группируем вручную в PHP
        $byDate = $lessons->groupBy('date');

        foreach ($byDate as $date => $dayLessons) {
            $lessonCount = $dayLessons->count();
            $allowedSlots = $group->getAllowedLessonNumbersForDay(
                (int) Carbon::parse($date)->format('N')
            );

            $minPairs = 2; // Минимум пар в день
            if ($lessonCount < $minPairs && count($allowedSlots) >= $minPairs) {
                $underloaded[] = [
                    'date' => $date,
                    'lesson_count' => $lessonCount,
                    'min_recommended' => $minPairs,
                    'allowed_slots' => count($allowedSlots),
                ];
            }
        }

        return $underloaded;
    }

    /**
     * Анализирует доступность преподавателей.
     *
     * @return array<string, mixed>
     */
    private function analyzeTeacherAvailability(Group $group, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $teachers = $group->curriculumPlans()
            ->with('disciplines.teacherDisciplines.teacher')
            ->get()
            ->flatMap(fn ($plan) => $plan->disciplines)
            ->flatMap(fn ($disc) => $disc->teacherDisciplines)
            ->pluck('teacher')
            ->filter()
            ->unique('id');

        $issues = [
            'total_teachers' => $teachers->count(),
            'teachers_with_no_schedule' => 0,
            'teachers_with_conflicts' => 0,
            'overloaded_teachers' => [],
        ];

        foreach ($teachers as $teacher) {
            $query = ScheduleLesson::where('teacher_id', $teacher->id)
                ->where('status', '!=', 'cancelled');

            if ($dateFrom) {
                $query->whereDate('date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $query->whereDate('date', '<=', $dateTo);
            }

            $lessons = $query->count();

            if ($lessons === 0) {
                $issues['teachers_with_no_schedule']++;
            }

            // Проверяем перегрузку
            $weeklyLoad = $this->getTeacherWeeklyLoad($teacher);
            if ($weeklyLoad > ($teacher->max_hours_per_week ?? 36)) {
                $issues['overloaded_teachers'][] = [
                    'teacher_id' => $teacher->id,
                    'teacher_name' => $teacher->short_name,
                    'weekly_hours' => $weeklyLoad,
                    'max_hours' => $teacher->max_hours_per_week,
                ];
            }
        }

        return $issues;
    }

    /**
     * Анализирует доступность аудиторий.
     *
     * @return array<string, mixed>
     */
    private function analyzeRoomAvailability(Group $group, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $lessons = ScheduleLesson::where('group_id', $group->id)
            ->where('status', '!=', 'cancelled')
            ->when($dateFrom, fn ($q) => $q->whereDate('date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('date', '<=', $dateTo))
            ->get();

        $roomConflicts = $lessons->groupBy(['date', 'lesson_number'])
            ->filter(fn ($group) => $group->count() > 1);

        return [
            'total_rooms_used' => $lessons->pluck('room_id')->unique()->count(),
            'room_conflicts' => $roomConflicts->count(),
            'conflict_details' => $roomConflicts->map(fn ($group) => [
                'date' => $group->first()->date,
                'lesson_number' => $group->first()->lesson_number,
                'rooms' => $group->pluck('room.number')->toArray(),
            ])->toArray(),
        ];
    }

    /**
     * Генерирует сводку по проблемам.
     *
     * @param  array<string, mixed>  $issues
     */
    private function generateSummary(array $issues): array
    {
        $totalWindows = count($issues['windows']);
        $fillableWindows = collect($issues['windows'])->filter(fn ($w) => $w['fillable'])->count();
        $totalMissingHours = collect($issues['missing_hours'])->sum('missing');
        $totalOverloaded = count($issues['overloaded_days']);
        $totalUnderloaded = count($issues['underloaded_days']);

        return [
            'total_windows' => $totalWindows,
            'fillable_windows' => $fillableWindows,
            'non_fillable_windows' => $totalWindows - $fillableWindows,
            'total_missing_hours' => $totalMissingHours,
            'total_overloaded_days' => $totalOverloaded,
            'total_underloaded_days' => $totalUnderloaded,
            'severity' => $this->calculateSeverity($issues),
            'recommendations' => $this->generateRecommendations($issues),
        ];
    }

    /**
     * Рассчитывает общую серьёзность проблем.
     */
    private function calculateSeverity(array $issues): string
    {
        $score = 0;

        $score += count($issues['windows']) * 2;
        $score += collect($issues['missing_hours'])->sum('missing');
        $score += count($issues['overloaded_days']) * 3;
        $score += count($issues['underloaded_days']) * 1;

        if ($score > 50) {
            return 'critical';
        }

        if ($score > 20) {
            return 'warning';
        }

        if ($score > 5) {
            return 'minor';
        }

        return 'good';
    }

    /**
     * Генерирует рекомендации по исправлению.
     *
     * @return array<string>
     */
    private function generateRecommendations(array $issues): array
    {
        $recommendations = [];

        if (count($issues['windows']) > 0) {
            $fillable = collect($issues['windows'])->filter(fn ($w) => $w['fillable'])->count();
            if ($fillable > 0) {
                $recommendations[] = "Есть {$fillable} окон, которые можно заполнить доступными преподавателями";
            } else {
                $recommendations[] = 'Окна не могут быть заполнены - нет доступных преподавателей или часы исчерпаны';
            }
        }

        if (count($issues['missing_hours']) > 0) {
            $hasTeachers = collect($issues['missing_hours'])->filter(fn ($m) => ! $m['has_teachers'])->count();
            if ($hasTeachers > 0) {
                $recommendations[] = "По {$hasTeachers} дисциплинам не назначены преподаватели";
            }

            $notSchedulable = collect($issues['missing_hours'])->filter(fn ($m) => ! $m['is_schedulable'])->count();
            if ($notSchedulable > 0) {
                $recommendations[] = "{$notSchedulable} дисциплин помечены как не подлежащие расписанию";
            }
        }

        if (count($issues['overloaded_days']) > 0) {
            $recommendations[] = 'Есть перегруженные дни - рассмотрите перенос部分 занятий';
        }

        if (count($issues['underloaded_days']) > 0) {
            $recommendations[] = 'Есть недогруженные дни - рассмотрите добавление занятий';
        }

        if (empty($recommendations)) {
            $recommendations[] = 'Проблем не обнаружено';
        }

        return $recommendations;
    }

    /**
     * Проверяет, есть ли проблемы.
     */
    private function hasIssues(array $issues): bool
    {
        return ! empty($issues['windows'])
            || ! empty($issues['missing_hours'])
            || ! empty($issues['overloaded_days'])
            || ! empty($issues['underloaded_days']);
    }

    /**
     * Получает оставшиеся часы по дисциплине.
     */
    private function getRemainingHoursForDiscipline(Group $group, CurriculumDiscipline $discipline): int
    {
        $currentSemesterNum = $group->getCurrentSemester();

        $totalHours = CurriculumSemester::where('discipline_id', $discipline->id)
            ->where('semester_number', $currentSemesterNum)
            ->sum('hours_total');

        $conductedHours = HoursTracking::where('group_id', $group->id)
            ->where('discipline_id', $discipline->id)
            ->where('semester_id', function ($q) use ($discipline, $currentSemesterNum) {
                $q->select('id')->from('curriculum_semesters')
                    ->where('discipline_id', $discipline->id)
                    ->where('semester_number', $currentSemesterNum);
            })
            ->where('is_cancelled', false)
            ->where('counts_for_group', true)
            ->sum('hours_conducted');

        return max(0, $totalHours - (int) $conductedHours);
    }

    /**
     * Получает поставленные часы по дисциплине.
     */
    private function getPlacedHoursForDiscipline(Group $group, CurriculumDiscipline $discipline): int
    {
        return HoursTracking::where('group_id', $group->id)
            ->where('discipline_id', $discipline->id)
            ->where('is_cancelled', false)
            ->where('counts_for_group', true)
            ->sum('hours_conducted');
    }

    /**
     * Получает запланированные часы по дисциплине.
     */
    private function getTotalPlannedHours(Group $group, CurriculumDiscipline $discipline): int
    {
        $currentSemesterNum = $group->getCurrentSemester();

        return (int) CurriculumSemester::where('discipline_id', $discipline->id)
            ->where('semester_number', $currentSemesterNum)
            ->sum('hours_total');
    }

    /**
     * Получает преподавателей по дисциплине.
     *
     * @return Collection<int, Teacher>
     */
    private function getTeachersForDiscipline(CurriculumDiscipline $discipline, Group $group): Collection
    {
        return $discipline->teacherDisciplines()
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->with('teacher')
            ->get()
            ->pluck('teacher')
            ->filter();
    }

    /**
     * Проверяет, является ли преподаватель основным.
     */
    private function isPrimaryTeacher(Teacher $teacher, CurriculumDiscipline $discipline, Group $group): bool
    {
        return $discipline->teacherDisciplines()
            ->where('teacher_id', $teacher->id)
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->where('is_primary', true)
            ->exists();
    }

    /**
     * Проверяет, есть ли преподаватели по дисциплине.
     */
    private function hasTeachersForDiscipline(CurriculumDiscipline $discipline, Group $group): bool
    {
        return $discipline->teacherDisciplines()
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->whereHas('teacher', fn ($q) => $q->where('is_active', true))
            ->exists();
    }

    /**
     * Получает недельную нагрузку преподавателя.
     */
    private function getTeacherWeeklyLoad(Teacher $teacher): int
    {
        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);

        return (int) HoursTracking::where('teacher_id', $teacher->id)
            ->where('is_cancelled', false)
            ->whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])
            ->sum('hours_conducted');
    }
}
