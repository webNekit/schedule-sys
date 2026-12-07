<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\HoursTracking;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\SchedulingRule;
use App\Models\Teacher;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Сервис умного закрытия окон в расписании.
 * Анализирует окна и предлагает преподавателей, которые могут провести пару.
 */
class WindowCloserService
{
    /**
     * Находит все окна в расписании группы и предлагает преподавателей для заполнения.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findWindowsWithCandidates(
        int $groupId,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): array {
        $group = Group::find($groupId);
        if (! $group) {
            return [];
        }

        $query = ScheduleLesson::where('group_id', $groupId)
            ->where('status', '!=', 'cancelled')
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
                    $fillableSlots = [];
                    for ($slot = $numbers[$i - 1] + 1; $slot < $numbers[$i]; $slot++) {
                        $candidates = $this->findCandidatesForSlot(
                            $group,
                            $date,
                            $slot,
                            $dayLessons
                        );

                        if (! empty($candidates)) {
                            $fillableSlots[] = [
                                'slot' => $slot,
                                'candidates_count' => count($candidates),
                                'candidates' => $candidates,
                            ];
                        }
                    }

                    if (! empty($fillableSlots)) {
                        $windows[] = [
                            'date' => $date,
                            'from_pair' => $numbers[$i - 1],
                            'to_pair' => $numbers[$i],
                            'gap_size' => $gap - 1,
                            'fillable_slots' => $fillableSlots,
                            'total_candidates' => collect($fillableSlots)->sum('candidates_count'),
                        ];
                    }
                }
            }
        }

        // Сортируем: сначала окна с наибольшим количеством кандидатов
        usort($windows, fn ($a, $b) => $b['total_candidates'] <=> $a['total_candidates']);

        return $windows;
    }

    /**
     * Ищет преподавателей, которые могут провести занятие в конкретном слоте.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findCandidatesForSlot(
        Group $group,
        string $date,
        int $lessonNumber,
        Collection $existingLessons,
    ): array {
        $dateObj = Carbon::parse($date);
        $dayOfWeek = SchoolCalendar::weekday($dateObj);

        // Получаем все дисциплины группы
        $disciplines = $this->getSchedulableDisciplines($group, $dateObj);

        $candidates = [];

        foreach ($disciplines as $discipline) {
            // Проверяем, есть ли часы
            $remaining = $this->getRemainingHours($group, $discipline);
            if ($remaining <= 0) {
                continue;
            }

            // Получаем преподавателей по дисциплине
            $teachers = $this->getTeachersForDiscipline($discipline, $group);

            foreach ($teachers as $teacher) {
                // Проверяем все условия
                if (! $this->isTeacherValidCandidate(
                    $teacher,
                    $group,
                    $discipline,
                    $date,
                    $lessonNumber,
                    $dayOfWeek,
                    $existingLessons
                )) {
                    continue;
                }

                // Рассчитываем score кандидата
                $score = $this->calculateCandidateScore(
                    $teacher,
                    $discipline,
                    $group,
                    $date,
                    $lessonNumber,
                    $existingLessons
                );

                $candidates[] = [
                    'teacher_id' => $teacher->id,
                    'teacher_name' => $teacher->short_name,
                    'teacher_last_name' => $teacher->last_name,
                    'discipline_id' => $discipline->id,
                    'discipline_name' => $discipline->display_name,
                    'discipline_code' => $discipline->code,
                    'remaining_hours' => $remaining,
                    'is_primary' => $this->isPrimaryTeacher($teacher, $discipline, $group),
                    'score' => $score,
                    'availability' => [
                        'works_this_day' => $this->teacherWorksThisDay($teacher, $dayOfWeek),
                        'available_at_slot' => $teacher->isAvailableOn($dateObj, $lessonNumber),
                        'no_conflict_in_group' => ! $this->hasConflictInGroup($teacher->id, $group->id, $date, $lessonNumber),
                        'no_conflict_in_other_groups' => ! $this->hasConflictInOtherGroups($teacher->id, $group->id, $date, $lessonNumber),
                        'weekly_load' => $this->getTeacherWeeklyLoad($teacher),
                        'max_weekly_load' => $teacher->max_hours_per_week,
                    ],
                ];
            }
        }

        // Сортируем по score: сначала лучшие кандидаты
        usort($candidates, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $candidates;
    }

    /**
     * Проверяет, является ли преподаватель валидным кандидатом.
     */
    private function isTeacherValidCandidate(
        Teacher $teacher,
        Group $group,
        CurriculumDiscipline $discipline,
        string $date,
        int $lessonNumber,
        int $dayOfWeek,
        Collection $existingLessons,
    ): bool {
        // 1. Преподаватель работает в этот день недели
        if (! $this->teacherWorksThisDay($teacher, $dayOfWeek)) {
            return false;
        }

        // 2. Преподаватель доступен в это время
        if (! $teacher->isAvailableOn(Carbon::parse($date), $lessonNumber)) {
            return false;
        }

        // 3. Нет занятия у группы в это время (проверяем через ConflictChecker)
        $conflictChecker = app(ConflictCheckerService::class);
        if ($conflictChecker->checkGroupConflict($group->id, $date, $lessonNumber)) {
            return false;
        }

        // 4. Нет занятия у преподавателя в это время
        if ($conflictChecker->checkTeacherConflict($teacher->id, $date, $lessonNumber)) {
            return false;
        }

        // 5. Нет занятия у преподавателя в других группах в это время
        if ($this->hasConflictInOtherGroups($teacher->id, $group->id, $date, $lessonNumber)) {
            return false;
        }

        // 6. Преподаватель привязан к дисциплине
        if (! $this->hasTeacherDisciplineLink($teacher, $discipline, $group)) {
            return false;
        }

        // 7. Корпус: группа и преподаватель весь день в одном корпусе,
        // и преподаватель должен работать в корпусе группы.
        $dayBuildingId = $this->groupDayBuildingId($group, $date);
        if ($dayBuildingId && ! $this->teacherCanWorkInBuilding($teacher, $dayBuildingId, $date)) {
            return false;
        }

        // 8. Проверка аудиторий (есть ли подходящая аудитория в корпусе группы)
        if (! $this->hasAvailableRoom($group, $date, $lessonNumber, $discipline)) {
            return false;
        }

        return true;
    }

    /**
     * Рассчитывает score кандидата (0-100).
     */
    private function calculateCandidateScore(
        Teacher $teacher,
        CurriculumDiscipline $discipline,
        Group $group,
        string $date,
        int $lessonNumber,
        Collection $existingLessons,
    ): int {
        $score = 50; // Базовый score

        // Основные преподаватели получают бонус
        if ($this->isPrimaryTeacher($teacher, $discipline, $group)) {
            $score += 30;
        }

        // Недополненная нагрузка - бонус
        $weeklyLoad = $this->getTeacherWeeklyLoad($teacher);
        $maxLoad = $teacher->max_hours_per_week;
        if ($weeklyLoad < $maxLoad * 0.7) {
            $score += 10; // Недогружен
        } elseif ($weeklyLoad > $maxLoad * 0.9) {
            $score -= 20; // Перегружен
        }

        // Предпочтительные аудитории преподавателя
        if ($this->hasPreferredRoomForSlot($teacher, $group, $date, $lessonNumber)) {
            $score += 10;
        }

        // Ограничиваем диапазон 0-100
        return max(0, min(100, $score));
    }

    /**
     * Получает расписание дисциплин группы.
     *
     * @return Collection<int, CurriculumDiscipline>
     */
    private function getSchedulableDisciplines(Group $group, Carbon $date): Collection
    {
        $assignment = $group->getCurriculumAssignmentForDate($date);
        if (! $assignment) {
            return collect();
        }

        $currentSemester = $group->getCurrentSemester($date);

        return CurriculumDiscipline::where('curriculum_plan_id', $assignment->curriculum_plan_id)
            ->whereHas('semesters', fn ($q) => $q->where('semester_number', $currentSemester))
            ->where('is_schedulable', true)
            ->where('category', '!=', 'pe')
            ->where(function ($q) use ($date) {
                $calendarBlock = $group->getCalendarBlock($date);
                if ($calendarBlock && $calendarBlock->type === 'exam_session') {
                    $q->where('category', 'exam');
                } else {
                    $q->whereNot('category', 'practice')
                        ->whereNot('category', 'exam');
                }
            })
            ->get();
    }

    /**
     * Получает преподавателей по дисциплине.
     *
     * @return Collection<int, Teacher>
     */
    private function getTeachersForDiscipline(
        CurriculumDiscipline $discipline,
        Group $group,
    ): Collection {
        return $discipline->teacherDisciplines()
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->with('teacher')
            ->get()
            ->pluck('teacher')
            ->filter(fn ($t) => $t && $t->is_active);
    }

    /**
     * Проверяет, работает ли преподаватель в этот день недели.
     */
    private function teacherWorksThisDay(Teacher $teacher, int $dayOfWeek): bool
    {
        $workingDays = $teacher->working_days;
        if (empty($workingDays) || $workingDays === '[]' || $workingDays === '[""]') {
            return true; // Нет ограничений - работает всегда
        }

        $days = json_decode($workingDays, true) ?? [];

        return empty($days) || in_array($dayOfWeek, $days, true);
    }

    /**
     * Проверяет, есть ли конфликт у преподавателя в этой группе.
     */
    private function hasConflictInGroup(
        int $teacherId,
        int $groupId,
        string $date,
        int $lessonNumber,
    ): bool {
        return ScheduleLesson::where('teacher_id', $teacherId)
            ->where('group_id', $groupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->exists();
    }

    /**
     * Проверяет, есть ли конфликт у преподавателя в других группах.
     */
    private function hasConflictInOtherGroups(
        int $teacherId,
        int $excludeGroupId,
        string $date,
        int $lessonNumber,
    ): bool {
        return ScheduleLesson::where('teacher_id', $teacherId)
            ->where('group_id', '!=', $excludeGroupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->exists();
    }

    /**
     * Проверяет, есть ли связь преподаватель-дисциплина.
     */
    private function hasTeacherDisciplineLink(
        Teacher $teacher,
        CurriculumDiscipline $discipline,
        Group $group,
    ): bool {
        return $discipline->teacherDisciplines()
            ->where('teacher_id', $teacher->id)
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->exists();
    }

    /**
     * Проверяет, есть ли доступная аудитория.
     */
    private function hasAvailableRoom(
        Group $group,
        string $date,
        int $lessonNumber,
        CurriculumDiscipline $discipline,
    ): bool {
        return $this->findFreeRoomInDayBuilding($group, $date, $lessonNumber, $discipline) !== null;
    }

    /**
     * Свободная аудитория в корпусе группы на этот день.
     */
    private function findFreeRoomInDayBuilding(
        Group $group,
        string $date,
        int $lessonNumber,
        CurriculumDiscipline $discipline,
    ): ?Room {
        $conflictChecker = app(ConflictCheckerService::class);

        $query = Room::where('is_active', true)
            ->where('is_available_for_booking', true)
            ->when(
                (bool) SchedulingRule::where('key', 'room_capacity')->where('scope', 'global')->value('is_enabled'),
                fn ($q) => $q->where('capacity', '>=', $group->students_count)
            );

        $dayBuildingId = $this->groupDayBuildingId($group, $date);
        if ($dayBuildingId) {
            $query->where('building_id', $dayBuildingId);
        }

        if ($discipline->requires_lab) {
            $query->whereHas('roomType', fn ($q) => $q->where('requires_lab', true));
        }

        return $query->get()->first(fn ($room) => ! $conflictChecker->checkRoomConflict($room->id, $date, $lessonNumber));
    }

    /**
     * Корпус группы на день: где уже стоят её пары, иначе основной разрешённый корпус.
     */
    private function groupDayBuildingId(Group $group, string $date): ?int
    {
        $existing = ScheduleLesson::where('group_id', $group->id)
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('building_id')
            ->value('building_id');
        if ($existing) {
            return (int) $existing;
        }

        $primary = GroupBuilding::where('group_id', $group->id)->orderByDesc('is_primary')->value('building_id');

        return $primary ? (int) $primary : null;
    }

    /**
     * Преподаватель может работать в корпусе: корпус разрешён и в этот день
     * у него нет пар в другом корпусе.
     */
    private function teacherCanWorkInBuilding(Teacher $teacher, int $buildingId, string $date): bool
    {
        $allowed = TeacherDayRules::allowedBuildings($teacher->id, SchoolCalendar::weekday($date));
        if (! empty($allowed) && ! in_array($buildingId, $allowed, true)) {
            return false;
        }

        return ! ScheduleLesson::where('teacher_id', $teacher->id)
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('building_id')
            ->where('building_id', '!=', $buildingId)
            ->exists();
    }

    /**
     * Проверяет, есть ли предпочтительная аудитория у преподавателя.
     */
    private function hasPreferredRoomForSlot(
        Teacher $teacher,
        Group $group,
        string $date,
        int $lessonNumber,
    ): bool {
        $conflictChecker = app(ConflictCheckerService::class);
        $preferredRooms = $teacher->rooms()->get();

        foreach ($preferredRooms as $room) {
            if (! $conflictChecker->checkRoomConflict($room->id, $date, $lessonNumber)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Получает оставшиеся часы по дисциплине.
     */
    private function getRemainingHours(Group $group, CurriculumDiscipline $discipline): int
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
     * Проверяет, является ли преподаватель основным.
     */
    private function isPrimaryTeacher(
        Teacher $teacher,
        CurriculumDiscipline $discipline,
        Group $group,
    ): bool {
        return $discipline->teacherDisciplines()
            ->where('teacher_id', $teacher->id)
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->where('is_primary', true)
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

    /**
     * Автоматически закрывает окно, выбирая лучшего кандидата.
     *
     * @return array{success: bool, lesson_id: int|null, candidate: array<string, mixed>|null}
     */
    public function autoCloseWindow(
        int $groupId,
        string $date,
        int $lessonNumber,
    ): array {
        $group = Group::find($groupId);
        if (! $group) {
            return ['success' => false, 'lesson_id' => null, 'candidate' => null];
        }

        $candidates = $this->findCandidatesForSlot($group, $date, $lessonNumber, collect());

        if (empty($candidates)) {
            return ['success' => false, 'lesson_id' => null, 'candidate' => null];
        }

        // Выбираем лучшего кандидата
        $best = $candidates[0];

        // Проверяем, нет ли уже занятия
        $existing = ScheduleLesson::where('group_id', $groupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->first();

        if ($existing) {
            return ['success' => false, 'lesson_id' => $existing->id, 'candidate' => null];
        }

        // Создаём занятие
        $discipline = CurriculumDiscipline::find($best['discipline_id']);
        $room = $discipline ? $this->findFreeRoomInDayBuilding($group, $date, $lessonNumber, $discipline) : null;

        $lesson = ScheduleLesson::create([
            'version_id' => $this->getActiveVersionId(),
            'date' => $date,
            'lesson_number' => $lessonNumber,
            'group_id' => $groupId,
            'discipline_id' => $best['discipline_id'],
            'teacher_id' => $best['teacher_id'],
            'room_id' => $room?->id,
            'building_id' => $room?->building_id ?? $this->groupDayBuildingId($group, $date),
            'shift' => $group->shift,
            'status' => 'draft',
            'is_auto_generated' => false,
        ]);

        return [
            'success' => true,
            'lesson_id' => $lesson->id,
            'candidate' => $best,
        ];
    }

    /**
     * Получает ID активной версии расписания.
     */
    private function getActiveVersionId(): ?int
    {
        return ScheduleLesson::where('status', '!=', 'cancelled')
            ->orderBy('created_at', 'desc')
            ->value('version_id');
    }
}
