<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomUnavailability;
use App\Models\ScheduleConflict;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\SportComplexSlot;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ConflictCheckerService
{
    /**
     * Версия, которую сейчас строит генератор или правит автоисправление.
     * Пока она задана, занятость преподавателя/группы/кабинета считается только
     * по парам этой версии и по опубликованному расписанию групп, которые не
     * перестраиваются. Иначе старые черновики на те же даты «занимают» всех.
     *
     * @var array{version_id: int, group_ids: array<int, int>}|null
     */
    private static ?array $versionScope = null;

    /**
     * @param  array<int, int>  $groupIds  Группы, чьё расписание перестраивается в версии
     */
    public static function scopeToVersion(int $versionId, array $groupIds): void
    {
        self::$versionScope = ['version_id' => $versionId, 'group_ids' => array_values(array_map('intval', $groupIds))];
    }

    public static function clearVersionScope(): void
    {
        self::$versionScope = null;
    }

    /**
     * @return array{version_id: int, group_ids: array<int, int>}|null
     */
    public static function currentVersionScope(): ?array
    {
        return self::$versionScope;
    }

    /**
     * @param  Builder<ScheduleLesson>  $query
     * @return Builder<ScheduleLesson>
     */
    private function applyVersionScope(Builder $query): Builder
    {
        $scope = self::$versionScope;
        if ($scope === null) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($scope) {
            $q->where('version_id', $scope['version_id'])
                ->orWhere(function (Builder $published) use ($scope) {
                    $published->whereIn('version_id', ScheduleVersion::where('status', 'published')
                        ->where('id', '!=', $scope['version_id'])
                        ->select('id'))
                        ->whereNotIn('group_id', $scope['group_ids']);
                });
        });
    }

    public function __construct(
        private readonly SchedulingRuleResolver $rules,
        private readonly CustomRuleEvaluator $customRules,
    ) {}

    /**
     * Уровень конфликта из жёсткости правила: hard → error, иначе warning.
     */
    private function severityLevel(string $key, ?Group $group = null): string
    {
        return $this->rules->severity($key, $group) === 'hard' ? 'error' : 'warning';
    }

    public function checkVersion(int $versionId): array
    {
        return $this->checkVersionForRange($versionId);
    }

    public function checkVersionForRange(
        int $versionId,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $persist = true
    ): array {
        ScheduleVersion::findOrFail($versionId);
        $this->rules->load();
        $query = ScheduleLesson::with([
            'group',
            'teacher',
            'building',
            'room.building',
            'room.roomType',
            'discipline',
            'lessonType',
        ])
            ->where('version_id', $versionId)
            ->where('status', '!=', 'cancelled');

        if ($dateFrom !== null) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->whereDate('date', '<=', $dateTo);
        }

        $lessons = $query
            ->orderBy('date')
            ->orderBy('lesson_number')
            ->get();

        $conflicts = [];

        // ── Группировка по дате для ежедневных проверок ──────────────────────
        $groupedByDate = $lessons->groupBy('date');

        foreach ($groupedByDate as $date => $dayLessons) {
            $dateStr = is_string($date) ? $date : $date->format('Y-m-d');

            // 1. Проверка пересечений (Коллизии ресурсов)
            $this->checkCollisions($dayLessons, $dateStr, $versionId, $conflicts);

            // 2. Проверки преподавателей
            foreach ($dayLessons->groupBy('teacher_id') as $teacherId => $teacherLessons) {
                if ($teacherId) {
                    $this->checkTeacherRules($teacherLessons, $dateStr, $versionId, $conflicts);
                }
            }

            // 3. Проверки групп
            foreach ($dayLessons->groupBy('group_id') as $groupId => $groupLessons) {
                if ($groupId) {
                    $this->checkGroupRules($groupLessons, $dateStr, $versionId, $conflicts);
                }
            }

            // 4. Проверки аудиторий
            foreach ($dayLessons->groupBy('room_id') as $roomId => $roomLessons) {
                if ($roomId) {
                    $this->checkRoomRules($roomLessons, $dateStr, $versionId, $conflicts);
                }
            }

            // 5. Конфликты корпусов
            $this->checkBuildingConflicts($dayLessons, $dateStr, $versionId, $conflicts);
        }

        // 6. Недельные проверки
        $groupedByWeek = $lessons->groupBy(
            fn ($l) => Carbon::parse($l->date)->startOfWeek(Carbon::MONDAY)->format('Y-m-d')
        );
        foreach ($groupedByWeek as $weekStart => $weekLessons) {
            $this->checkWeeklyHoursLimit(collect($weekLessons), $weekStart, $versionId, $conflicts);
        }

        // 7. Авторские (пользовательские) правила
        $this->customRules->evaluate($lessons, $versionId, $conflicts);

        // 8. Резерв пар под выезд в спорткомплекс
        $this->checkSportComplexReservation($lessons, $versionId, $conflicts);

        $accountingIssues = app(SchedulePublicationValidator::class)->accountingIssues(ScheduleVersion::findOrFail($versionId));
        $conflicts = array_merge($conflicts, array_values(array_filter($accountingIssues, fn ($issue) => ($dateFrom === null || $issue['date'] >= $dateFrom) && ($dateTo === null || $issue['date'] <= $dateTo))));
        if (! $persist) {
            return $conflicts;
        }

        $this->saveConflicts($versionId, $conflicts, $dateFrom, $dateTo);

        return ScheduleConflict::where('version_id', $versionId)->where('is_resolved', false)
            ->when($dateFrom, fn ($q) => $q->whereDate('date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('date', '<=', $dateTo))
            ->orderBy('date')
            ->orderBy('lesson_number')
            ->get()
            ->toArray();
    }

    /**
     * Проверка коллизий: один ресурс в одно время.
     */
    private function checkCollisions(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        foreach ($dayLessons->groupBy('lesson_number') as $num => $lessons) {
            // а) Преподаватель в разных местах
            foreach ($lessons->groupBy('teacher_id') as $tId => $tLessons) {
                if (! $tId || $tLessons->count() <= 1) {
                    continue;
                }

                $uniqueCombo = $tLessons->map(fn ($l) => "{$l->discipline_id}-{$l->room_id}")->unique();
                if ($uniqueCombo->count() > 1) {
                    $teacher = $tLessons->first()->teacher;
                    $conflicts[] = [
                        'version_id' => $versionId, 'conflict_type' => 'teacher_parallel', 'severity' => 'error',
                        'date' => $date, 'lesson_number' => (int) $num, 'teacher_id' => (int) $tId,
                        'description' => "Преподаватель {$teacher?->short_name} ведет разные пары одновременно ({$num}-я пара)",
                        'suggestion' => 'Перенести одну из пар на другое время',
                        'is_resolved' => false,
                    ];
                }
            }

            // б) Группа на разных парах
            foreach ($lessons->groupBy('group_id') as $gId => $gLessons) {
                if (! $gId || $gLessons->count() <= 1) {
                    continue;
                }

                $hasDifferentSubgroups = $gLessons->pluck('subgroup_id')->filter()->unique()->count() > 1;
                $hasNullSubgroup = $gLessons->contains(fn ($l) => is_null($l->subgroup_id));

                // Параллельное занятие: одна дисциплина, одна основная пара + вторичные
                // (каждая подгруппа со своим преподавателем в своём кабинете) — это норма.
                $isParallelBundle = $gLessons->pluck('discipline_id')->unique()->count() === 1
                    && $gLessons->where('is_parallel_secondary', false)->count() === 1
                    && $gLessons->pluck('teacher_id')->unique()->count() === $gLessons->count();

                if (! $isParallelBundle && ! ($hasDifferentSubgroups && ! $hasNullSubgroup)) {
                    $group = $gLessons->first()->group;
                    $conflicts[] = [
                        'version_id' => $versionId, 'conflict_type' => 'group_parallel', 'severity' => 'error',
                        'date' => $date, 'lesson_number' => (int) $num, 'group_id' => (int) $gId,
                        'description' => "Группа {$group->name} стоит на нескольких парах одновременно ({$num}-я пара)",
                        'suggestion' => 'Проверьте подгруппы или перенесите одну из пар',
                        'is_resolved' => false,
                    ];
                }
            }

            // в) Аудитория занята разными преподами
            foreach ($lessons->groupBy('room_id') as $rId => $rLessons) {
                if (! $rId || $rLessons->count() <= 1) {
                    continue;
                }

                $uniqueTeachers = $rLessons->pluck('teacher_id')->unique();
                if ($uniqueTeachers->count() > 1) {
                    $room = $rLessons->first()->room;
                    $conflicts[] = [
                        'version_id' => $versionId, 'conflict_type' => 'room_multi_group', 'severity' => 'error',
                        'date' => $date, 'lesson_number' => (int) $num, 'room_id' => (int) $rId,
                        'description' => "Аудитория {$room?->number} занята разными преподавателями ({$num}-я пара)",
                        'suggestion' => 'Перенести одну из пар в другую аудиторию',
                        'is_resolved' => false,
                    ];
                }
            }
        }
    }

    /**
     * Проверка правил для преподавателя.
     */
    private function checkTeacherRules(Collection $lessons, string $date, int $versionId, array &$conflicts): void
    {
        $teacher = $lessons->first()->teacher;
        if (! $teacher) {
            return;
        }

        // 1. Доступность (график, отгулы, метод.день)
        foreach ($lessons as $lesson) {
            if (! $teacher->isAvailableOn($date, $lesson->lesson_number)) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'teacher_unavailability', 'severity' => 'error',
                    'date' => $date, 'lesson_number' => $lesson->lesson_number, 'teacher_id' => $teacher->id,
                    'description' => "Преподаватель {$teacher->short_name} недоступен на {$lesson->lesson_number}-й паре (согласно графику или заявкам)",
                    'suggestion' => 'Перенести пару или изменить настройки графика преподавателя',
                    'is_resolved' => false,
                ];
            }
        }

        // 2. Соответствие дисциплине
        $this->checkTeacherDisciplineMatch($lessons, $date, $teacher, $versionId, $conflicts);

        // 3. Окна
        $this->checkTeacherWindows($lessons, $date, $teacher, $versionId, $conflicts);

        // 4. Минимум пар
        $this->checkTeacherMinPairs($lessons, $date, $teacher, $versionId, $conflicts);
    }

    /**
     * Проверка правил для группы.
     */
    private function checkGroupRules(Collection $lessons, string $date, int $versionId, array &$conflicts): void
    {
        $group = $lessons->first()->group;
        if (! $group) {
            return;
        }

        // 1. Соответствие графику (смена, разрешенные пары)
        $this->checkGroupShift($lessons, $date, $group, $versionId, $conflicts);

        // 2. Проверка практики (календарный график)
        $this->checkGroupPracticeOverlap($lessons, $date, $group, $versionId, $conflicts);

        // 3. Окна
        $this->checkGroupWindows($lessons, $date, $group, $versionId, $conflicts);

        // 4. Физкультура
        $this->checkPhysicalEducation($lessons, $date, $group, $versionId, $conflicts);

        // 5. Минимум пар
        $this->checkGroupMinPairs($lessons, $date, $group, $versionId, $conflicts);
    }

    /**
     * Проверка правил для аудитории.
     */
    private function checkRoomRules(Collection $lessons, string $date, int $versionId, array &$conflicts): void
    {
        $room = $lessons->first()->room;
        if (! $room) {
            return;
        }

        foreach ($lessons as $lesson) {
            $group = $lesson->group;

            // Профиль аудитории: дисциплина требует конкретный тип кабинета
            // (например, «Информатика» → «Компьютерный класс»).
            if ($this->rules->isEnabled('room_type_match', $group)) {
                $requiredTypeId = $lesson->discipline?->required_room_type_id;
                if ($requiredTypeId && (int) $room->room_type_id !== (int) $requiredTypeId) {
                    $requiredName = $lesson->discipline?->requiredRoomType?->name ?? 'требуемый тип';
                    $conflicts[] = [
                        'version_id' => $versionId, 'conflict_type' => 'room_type_mismatch', 'severity' => $this->severityLevel('room_type_match', $group),
                        'date' => $date, 'lesson_number' => $lesson->lesson_number, 'room_id' => $room->id,
                        'discipline_id' => $lesson->discipline_id,
                        'description' => "Аудитория {$room->number} не подходит дисциплине «{$lesson->discipline?->display_name}» (требуется: {$requiredName})",
                        'suggestion' => 'Перенести занятие в кабинет требуемого типа',
                        'is_resolved' => false,
                    ];
                }
            }

            if (! $this->rules->isEnabled('room_capacity', $group)) {
                continue;
            }
            $studentsCount = $group?->students_count ?? 0;
            if ($room->capacity > 0 && $studentsCount > $room->capacity) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'room_capacity', 'severity' => $this->severityLevel('room_capacity', $group),
                    'date' => $date, 'lesson_number' => $lesson->lesson_number, 'room_id' => $room->id,
                    'description' => "Аудитория {$room->number} (вмест. {$room->capacity}) мала для группы {$lesson->group?->name} ({$studentsCount} чел.)",
                    'suggestion' => 'Подобрать более просторную аудиторию',
                    'is_resolved' => false,
                ];
            }
        }
    }

    // ── Детальные методы проверок ──────────────────────────────────────────

    private function checkTeacherDisciplineMatch(Collection $lessons, string $date, Teacher $teacher, int $versionId, array &$conflicts): void
    {
        if (! $this->rules->isEnabled('teacher_discipline_match')) {
            return;
        }
        $teacherDisciplineIds = TeacherDiscipline::where('teacher_id', $teacher->id)->pluck('discipline_id')->unique()->toArray();
        foreach ($lessons as $lesson) {
            if ($lesson->discipline_id && ! in_array($lesson->discipline_id, $teacherDisciplineIds, true)) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'teacher_discipline_mismatch', 'severity' => $this->severityLevel('teacher_discipline_match'),
                    'date' => $date, 'lesson_number' => $lesson->lesson_number, 'teacher_id' => $teacher->id,
                    'description' => "Преподаватель {$teacher->short_name} не привязан к дисциплине «{$lesson->discipline?->display_name}»",
                    'suggestion' => "Назначить другого преподавателя или добавить дисциплину {$teacher->last_name}",
                    'is_resolved' => false,
                ];
            }
        }
    }

    private function checkTeacherWindows(Collection $lessons, string $date, Teacher $teacher, int $versionId, array &$conflicts): void
    {
        if (! $this->rules->isEnabled('teacher_no_windows')) {
            return;
        }
        $numbers = $lessons->pluck('lesson_number')->unique()->sort()->values()->toArray();
        if (count($numbers) < 2) {
            return;
        }

        for ($i = 1; $i < count($numbers); $i++) {
            if ($numbers[$i] - $numbers[$i - 1] > 1) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'teacher_window', 'severity' => $this->severityLevel('teacher_no_windows'),
                    'date' => $date, 'lesson_number' => $numbers[$i], 'teacher_id' => $teacher->id,
                    'description' => "Окно у преподавателя {$teacher->short_name}: между {$numbers[$i - 1]}-й и {$numbers[$i]}-й парой",
                    'suggestion' => 'Уплотнить расписание преподавателя',
                    'is_resolved' => false,
                ];
            }
        }
    }

    private function checkTeacherMinPairs(Collection $lessons, string $date, Teacher $teacher, int $versionId, array &$conflicts): void
    {
        if (! $this->rules->isEnabled('teacher_min_lessons')) {
            return;
        }

        // Минимум проверяем только в выбранные дни недели
        if (! in_array(SchoolCalendar::weekday($date), $this->rules->arrayParam('min_lessons_check_weekdays', 'days', [1, 2, 3, 4, 5]), true)) {
            return;
        }

        // Если есть практика — не проверяем минимум
        if ($lessons->contains(fn ($l) => $this->isPracticeLesson($l))) {
            return;
        }

        $min = $this->rules->intParam('teacher_min_lessons', 'min', 2);
        $count = $lessons->pluck('lesson_number')->unique()->count();
        if ($count > 0 && $count < $min) {
            $conflicts[] = [
                'version_id' => $versionId, 'conflict_type' => 'teacher_min_lessons', 'severity' => $this->severityLevel('teacher_min_lessons'),
                'date' => $date, 'lesson_number' => $lessons->first()->lesson_number, 'teacher_id' => $teacher->id,
                'description' => "Мало пар у преподавателя {$teacher->short_name}: всего {$count} (минимум {$min})",
                'suggestion' => 'Добавить еще пары или перенести на другой день',
                'is_resolved' => false,
            ];
        }
    }

    private function checkGroupShift(Collection $lessons, string $date, Group $group, int $versionId, array &$conflicts): void
    {
        $shiftLabel = $group->shift === 1 ? '1-я смена' : '2-я смена';
        foreach ($lessons as $lesson) {
            if ($this->isServiceMarker($lesson)) {
                continue;
            }
            $practiceType = $lesson->lessonType?->code;
            $practicePairs = in_array($practiceType, ['edu_practice', 'prod_practice'], true)
                ? app(PracticeDayPlanner::class)->pairsForDay($group->current_course, $practiceType, Carbon::parse($date)) : 0;
            $startSlot = $group->shift === 2 ? 3 : 1;
            $practiceSlot = $practicePairs > 0 && $lesson->lesson_number >= $startSlot && $lesson->lesson_number < $startSlot + $practicePairs;
            if (! $practiceSlot && ! $group->isAvailableOn($date, $lesson->lesson_number)) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_shift_mismatch', 'severity' => 'error',
                    'date' => $date, 'lesson_number' => $lesson->lesson_number, 'group_id' => $group->id,
                    'description' => "Несоответствие графику: группа {$group->name} ({$shiftLabel}) не может заниматься на {$lesson->lesson_number}-й паре",
                    'suggestion' => 'Перенести в разрешенный слот или изменить настройки графиков пар/курсов',
                    'is_resolved' => false,
                ];
            }
        }
    }

    private function checkGroupPracticeOverlap(Collection $lessons, string $date, Group $group, int $versionId, array &$conflicts): void
    {
        $carbonDate = Carbon::parse($date);
        $isOnPractice = $group->isOnPractice($carbonDate);

        if ($isOnPractice) {
            foreach ($lessons as $lesson) {
                if (! $this->isPracticeLesson($lesson)) {
                    $conflicts[] = [
                        'version_id' => $versionId, 'conflict_type' => 'group_practice_overlap', 'severity' => 'error',
                        'date' => $date, 'lesson_number' => $lesson->lesson_number, 'group_id' => $group->id,
                        'description' => "Группа {$group->name} находится на практике по графику, но ей поставлено теоретическое занятие",
                        'suggestion' => 'Удалите теорию или проверьте даты практики в учебном плане',
                        'is_resolved' => false,
                    ];
                }
            }
        }
    }

    private function checkGroupWindows(Collection $lessons, string $date, Group $group, int $versionId, array &$conflicts): void
    {
        if (! $this->rules->isEnabled('group_no_windows', $group)) {
            return;
        }
        $numbers = $lessons->pluck('lesson_number')->unique()->sort()->values()->toArray();
        if (count($numbers) < 2) {
            return;
        }

        for ($i = 1; $i < count($numbers); $i++) {
            if ($numbers[$i] - $numbers[$i - 1] > 1) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_window', 'severity' => $this->severityLevel('group_no_windows', $group),
                    'date' => $date, 'lesson_number' => $numbers[$i], 'group_id' => $group->id,
                    'description' => "Окно у группы {$group->name}: между {$numbers[$i - 1]}-й и {$numbers[$i]}-й парой",
                    'suggestion' => 'Перенести одну из пар для устранения окна',
                    'is_resolved' => false,
                ];
            }
        }
    }

    private function checkGroupMinPairs(Collection $lessons, string $date, Group $group, int $versionId, array &$conflicts): void
    {
        if (! $this->rules->isEnabled('group_min_lessons', $group)) {
            return;
        }

        // Минимум проверяем только в выбранные дни недели
        if (! in_array(SchoolCalendar::weekday($date), $this->rules->arrayParam('min_lessons_check_weekdays', 'days', [1, 2, 3, 4, 5], $group), true)) {
            return;
        }

        // Если в этот день есть ПРАКТИКА (либо в расписании, либо по календарю) — не проверяем минимум
        if ($lessons->contains(fn ($l) => $this->isPracticeLesson($l)) || $group->isOnPractice(Carbon::parse($date))) {
            return;
        }

        $min = $this->rules->intParam('group_min_lessons', 'min', 3, $group);
        $count = $lessons->pluck('lesson_number')->unique()->count();
        if ($count > 0 && $count < $min) {
            $conflicts[] = [
                'version_id' => $versionId, 'conflict_type' => 'group_min_lessons', 'severity' => $this->severityLevel('group_min_lessons', $group),
                'date' => $date, 'group_id' => $group->id,
                'description' => "Мало пар у группы {$group->name}: всего {$count} в день (минимум {$min})",
                'suggestion' => 'Добавить еще пары',
                'is_resolved' => false,
            ];
        }
    }

    private function checkPhysicalEducation(Collection $lessons, string $date, Group $group, int $versionId, array &$conflicts): void
    {
        if (! $this->rules->isEnabled('pe_grouping', $group)) {
            return;
        }
        $peLessonTypeIds = LessonType::whereIn('code', ['physical_education', 'swimming'])->pluck('id');
        $isPe = fn ($l) => ($peLessonTypeIds->isNotEmpty() && in_array($l->lesson_type_id ?? 0, $peLessonTypeIds->toArray(), true))
            || (bool) $l->discipline?->isPhysicalEducation();
        $peNumbers = $lessons->filter($isPe)->pluck('lesson_number')->sort()->values();
        $nonPeNumbers = $lessons->reject($isPe)->pluck('lesson_number')->toArray();
        if ($peNumbers->count() < 2) {
            return;
        }

        $min = $peNumbers->min();
        $max = $peNumbers->max();
        foreach ($nonPeNumbers as $nonPe) {
            if ($nonPe > $min && $nonPe < $max) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'pe_grouping', 'severity' => $this->severityLevel('pe_grouping', $group),
                    'date' => $date, 'group_id' => $group->id,
                    'description' => "Физкультура не сдвоена у группы {$group->name}: разбита другими занятиями",
                    'suggestion' => 'Сдвоить физкультуру в начале или конце дня',
                    'is_resolved' => false,
                ];

                return;
            }
        }
    }

    private function checkBuildingConflicts(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        $this->checkForbiddenBuildings($dayLessons, $date, $versionId, $conflicts);
        $this->checkSportComplexCompanion($dayLessons, $date, $versionId, $conflicts);
        $this->checkDistanceDayMixing($dayLessons, $date, $versionId, $conflicts);
        $this->checkPePerDay($dayLessons, $date, $versionId, $conflicts);
        $this->checkGroupHomeRoom($dayLessons, $date, $versionId, $conflicts);

        // Группы
        foreach ($dayLessons->groupBy('group_id') as $groupId => $groupLessons) {
            $group = $groupLessons->first()->group;
            if (! $this->rules->isEnabled('one_building_per_day_group', $group)) {
                continue;
            }
            // «д/о» ведётся не в корпусе — в переходах между корпусами не участвует.
            $buildings = $groupLessons->filter(fn ($l) => ! $this->isSportRoom($l) && ! $l->is_distance)->pluck('building_id')->filter()->unique();
            if ($buildings->count() > 1) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_building_conflict', 'severity' => $this->severityLevel('one_building_per_day_group', $group),
                    'date' => $date, 'group_id' => (int) $groupId,
                    'description' => "Группа {$group?->name} в течение дня находится в нескольких корпусах",
                    'suggestion' => 'Перенести все пары группы в один корпус',
                    'is_resolved' => false,
                ];
            }
        }
        // Преподаватели
        if (! $this->rules->isEnabled('one_building_per_day_teacher')) {
            return;
        }
        foreach ($dayLessons->groupBy('teacher_id') as $teacherId => $teacherLessons) {
            if (! $teacherId) {
                continue;
            }
            // Пары «д/о» ведутся из дома — корпус для преподавателя не важен.
            // Титова ↔ Нестерова допустимо, если переезд в обед (до обеда один корпус, после — другой).
            $college = $teacherLessons->filter(fn ($l) => ! $this->isSportRoom($l) && ! $l->is_distance && $l->building_id);
            $slotBuildings = $college->mapWithKeys(fn ($l) => [(int) $l->lesson_number => (int) $l->building_id])->all();
            if (! app(TeacherBuildingTransfer::class)->dayIsValid($slotBuildings)) {
                $teacher = $teacherLessons->first()->teacher;
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'teacher_building_conflict', 'severity' => $this->severityLevel('one_building_per_day_teacher'),
                    'date' => $date, 'teacher_id' => (int) $teacherId,
                    'description' => "Преподаватель {$teacher?->short_name} в течение дня ведет пары в разных корпусах",
                    'suggestion' => 'Перенести все пары преподавателя в один корпус (Титова ↔ Нестерова — только переездом в обед)',
                    'is_resolved' => false,
                ];
            }
        }
    }

    /**
     * Пара стоит в корпусе, который не разрешён группе (group_buildings)
     * или преподавателю (teacher_buildings). Пустой список — без ограничений.
     */
    private function checkForbiddenBuildings(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        $reported = [];
        foreach ($dayLessons as $lesson) {
            if (! $lesson->building_id || $this->isSportRoom($lesson) || $lesson->is_distance) {
                continue; // «д/о» ведётся не в корпусе
            }
            $buildingId = (int) $lesson->building_id;

            $groupAllowed = $this->allowedGroupBuildingIds((int) $lesson->group_id);
            $groupKey = 'g'.$lesson->group_id.'-'.$buildingId;
            if ($groupAllowed && ! in_array($buildingId, $groupAllowed, true) && ! isset($reported[$groupKey])) {
                $reported[$groupKey] = true;
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_building_forbidden', 'severity' => 'error',
                    'date' => $date, 'group_id' => (int) $lesson->group_id, 'lesson_number' => $lesson->lesson_number,
                    'description' => "Группа {$lesson->group?->name} поставлена в корпус «{$lesson->building?->name}», который ей не разрешён",
                    'suggestion' => 'Перенести пару в разрешённый корпус группы',
                    'is_resolved' => false,
                ];
            }

            if (! $lesson->teacher_id || $lesson->is_distance) {
                continue;
            }
            $teacherAllowed = $this->allowedTeacherBuildingIds((int) $lesson->teacher_id, $lesson->date);
            $teacherKey = 't'.$lesson->teacher_id.'-'.$buildingId;
            if ($teacherAllowed && ! in_array($buildingId, $teacherAllowed, true) && ! isset($reported[$teacherKey])) {
                $reported[$teacherKey] = true;
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'teacher_building_forbidden', 'severity' => 'error',
                    'date' => $date, 'teacher_id' => (int) $lesson->teacher_id, 'lesson_number' => $lesson->lesson_number,
                    'description' => "Преподаватель {$lesson->teacher?->short_name} поставлен в корпус «{$lesson->building?->name}», где он не работает",
                    'suggestion' => 'Поставить пару в корпус преподавателя или заменить преподавателя',
                    'is_resolved' => false,
                ];
            }
        }
    }

    /**
     * В день выезда в спорткомплекс остальные пары группы должны быть только
     * в корпусах, откуда удобно ехать (sport_complex_day.companion_buildings).
     */
    private function checkSportComplexCompanion(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        foreach ($dayLessons->groupBy('group_id') as $groupId => $groupLessons) {
            if (! $groupLessons->contains(fn ($l) => $this->isSportComplexLesson($l))) {
                continue;
            }
            $group = $groupLessons->first()->group;
            $companions = $this->rules->sportCompanionBuildingIds($group);
            if (empty($companions)) {
                continue;
            }
            $bad = $groupLessons
                ->reject(fn ($l) => $this->isSportComplexLesson($l) || $this->isServiceMarker($l) || ! $l->building_id || $l->is_distance)
                ->first(fn ($l) => ! in_array((int) $l->building_id, $companions, true));
            if ($bad) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'sport_complex_far_building', 'severity' => 'error',
                    'date' => $date, 'group_id' => (int) $groupId, 'lesson_number' => $bad->lesson_number,
                    'description' => "Группа {$group?->name} в день выезда в спорткомплекс учится в корпусе «{$bad->building?->name}» — далеко ехать",
                    'suggestion' => 'В день физкультуры ставить остальные пары в корпус рядом со спорткомплексом',
                    'is_resolved' => false,
                ];
            }
        }
    }

    /**
     * Группы 1 курса (правило `group_home_room`) весь день в одном кабинете.
     */
    private function checkGroupHomeRoom(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        $assigner = app(GroupHomeRoomAssigner::class);
        $groupIds = $assigner->groupIds();
        if (empty($groupIds)) {
            return;
        }
        foreach ($dayLessons->groupBy('group_id') as $groupId => $groupLessons) {
            if (! in_array((int) $groupId, $groupIds, true)) {
                continue;
            }
            $rooms = $groupLessons->filter(fn ($l) => $assigner->isHomeLesson($l))->pluck('room_id')->unique();
            if ($rooms->count() > 1) {
                $group = $groupLessons->first()->group;
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_home_room', 'severity' => $this->severityLevel('group_home_room', $group),
                    'date' => $date, 'group_id' => (int) $groupId,
                    'description' => "Группа {$group?->name} в течение дня в {$rooms->count()} кабинетах",
                    'suggestion' => 'Группа 1 курса весь день сидит в одном кабинете',
                    'is_resolved' => false,
                ];
            }
        }
    }

    /**
     * Физкультура у группы — не больше одной сдвоенной пары (2 пары) в день.
     */
    private function checkPePerDay(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        foreach ($dayLessons->groupBy('group_id') as $groupId => $groupLessons) {
            $pePairs = $groupLessons->filter(fn ($l) => $l->discipline?->category === 'pe')->pluck('lesson_number')->unique()->count();
            if ($pePairs > 2) {
                $group = $groupLessons->first()->group;
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'pe_too_many_per_day', 'severity' => 'error',
                    'date' => $date, 'group_id' => (int) $groupId,
                    'description' => "У группы {$group?->name} физкультура {$pePairs} пары в день",
                    'suggestion' => 'Физкультура — не больше одной сдвоенной пары (2 пары) в день',
                    'is_resolved' => false,
                ];
            }
        }
    }

    /**
     * «д/о» у группы — только в конце дня: после дистанционной пары очных пар нет
     * (в колледж после «д/о» не возвращаются). У преподавателя смешение допустимо.
     */
    private function checkDistanceDayMixing(Collection $dayLessons, string $date, int $versionId, array &$conflicts): void
    {
        $real = $dayLessons->reject(fn ($l) => $this->isServiceMarker($l));

        foreach ($real->groupBy('group_id') as $groupId => $groupLessons) {
            $firstDistance = $groupLessons->filter(fn ($l) => $l->is_distance)->min('lesson_number');
            if ($firstDistance === null) {
                continue;
            }
            if ($groupLessons->contains(fn ($l) => ! $l->is_distance && (int) $l->lesson_number > (int) $firstDistance)) {
                $group = $groupLessons->first()->group;
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_day_mixed_distance', 'severity' => 'error',
                    'date' => $date, 'group_id' => (int) $groupId,
                    'description' => "У группы {$group?->name} очная пара после «д/о»",
                    'suggestion' => 'Ставить «д/о» только в конце дня (после очных пар)',
                    'is_resolved' => false,
                ];
            }
        }
    }

    /** @var array<int, array<int, int>> */
    private array $groupBuildingCache = [];

    /** @var array<int, array<int, int>> */
    private array $teacherBuildingCache = [];

    /** @return array<int, int> */
    private function allowedGroupBuildingIds(int $groupId): array
    {
        return $this->groupBuildingCache[$groupId] ??= GroupBuilding::where('group_id', $groupId)
            ->pluck('building_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, int> */
    private function allowedTeacherBuildingIds(int $teacherId, mixed $date = null): array
    {
        return TeacherDayRules::allowedBuildings($teacherId, $date ? SchoolCalendar::weekday($date) : null);
    }

    /**
     * Можно ли поставить пару в корпус: корпус разрешён группе и преподавателю,
     * и в этот день у них нет пар в другом корпусе (один корпус на день).
     */
    private function canPlaceInBuilding(ScheduleLesson $lesson, int $buildingId, string $date, bool $checkGroupDay = true, bool $checkTeacherDay = true): bool
    {
        $groupAllowed = $this->allowedGroupBuildingIds((int) $lesson->group_id);
        if ($groupAllowed && ! in_array($buildingId, $groupAllowed, true)) {
            return false;
        }

        $sameDayElsewhere = fn (string $column, int $value): bool => ScheduleLesson::where('version_id', $lesson->version_id)
            ->whereDate('date', $date)
            ->where($column, $value)
            ->where('id', '!=', $lesson->id)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('building_id')
            ->where('building_id', '!=', $buildingId)
            ->exists();

        if ($checkGroupDay && $sameDayElsewhere('group_id', (int) $lesson->group_id)) {
            return false;
        }

        if ($lesson->teacher_id) {
            $teacherAllowed = $this->allowedTeacherBuildingIds((int) $lesson->teacher_id, $lesson->date);
            if ($teacherAllowed && ! in_array($buildingId, $teacherAllowed, true)) {
                return false;
            }
            if ($checkTeacherDay && $sameDayElsewhere('teacher_id', (int) $lesson->teacher_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Пары, отмеченные в «Расписании спорткомплекса», зарезервированы под выезд:
     * на них не должно стоять обычное (не спортивное) занятие.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @param  array<int, array<string, mixed>>  $conflicts
     */
    private function checkSportComplexReservation(Collection $lessons, int $versionId, array &$conflicts): void
    {
        // Физкультура допускается только на парах 1–4 — спортивное занятие
        // (выезд или зал) после 4-й пары запрещено.
        foreach ($lessons as $lesson) {
            if ($this->isSportRoom($lesson) && (int) $lesson->lesson_number > 4) {
                $dateStr = $lesson->date instanceof Carbon ? $lesson->date->format('Y-m-d') : (string) $lesson->date;
                $conflicts[] = [
                    'version_id' => $versionId,
                    'conflict_type' => 'pe_after_fourth_pair',
                    'severity' => 'error',
                    'date' => $dateStr,
                    'lesson_number' => $lesson->lesson_number,
                    'group_id' => $lesson->group_id,
                    'discipline_id' => $lesson->discipline_id,
                    'description' => "Физкультура стоит на {$lesson->lesson_number}-й паре — допускаются только пары 1–4 (группа {$lesson->group?->name})",
                    'suggestion' => 'Перенесите физкультуру на пары 1–4.',
                    'is_resolved' => false,
                ];
            }
        }

        $sportSchedule = SportComplexSlot::get()->groupBy('group_id');
        if ($sportSchedule->isEmpty()) {
            return;
        }

        foreach ($lessons->groupBy('group_id') as $groupId => $groupLessons) {
            $slots = $sportSchedule->get($groupId);
            if (! $slots) {
                continue;
            }
            $group = $groupLessons->first()->group;

            foreach ($groupLessons->groupBy('date') as $date => $dayLessons) {
                $dateStr = is_string($date) ? $date : Carbon::parse($date)->format('Y-m-d');
                $weekday = SchoolCalendar::weekday($dateStr);
                $reservedPairs = $slots->where('weekday', $weekday)->pluck('lesson_number')->all();
                if ($reservedPairs === []) {
                    continue;
                }
                // Физкультура идёт через неделю: резерв действует только в день,
                // когда группа действительно едет в спорткомплекс.
                if (! $dayLessons->contains(fn ($l) => $this->isSportComplexLesson($l))) {
                    continue;
                }

                foreach ($dayLessons as $lesson) {
                    if (in_array($lesson->lesson_number, $reservedPairs, true) && ! $this->isSportComplexLesson($lesson)) {
                        $conflicts[] = [
                            'version_id' => $versionId,
                            'conflict_type' => 'sport_complex_reserved',
                            'severity' => 'error',
                            'date' => $dateStr,
                            'lesson_number' => $lesson->lesson_number,
                            'group_id' => (int) $groupId,
                            'discipline_id' => $lesson->discipline_id,
                            'description' => "Пара {$lesson->lesson_number} зарезервирована под выезд в спорткомплекс, но занята обычным занятием (группа {$group?->name})",
                            'suggestion' => 'Освободите пару под физкультуру в спорткомплексе или снимите отметку в расписании спорткомплекса.',
                            'is_resolved' => false,
                        ];
                    }
                }
            }
        }
    }

    private function checkWeeklyHoursLimit(Collection $weekLessons, string $weekStartDate, int $versionId, array &$conflicts): void
    {
        foreach ($weekLessons->groupBy('group_id') as $groupId => $groupLessons) {
            $group = $groupLessons->first()->group;
            if (! $this->rules->isEnabled('group_weekly_overload', $group)) {
                continue;
            }
            $maxHoursGroup = $this->rules->intParam('group_weekly_overload', 'max_hours', 36, $group);
            $maxLessonsGroup = (int) ($maxHoursGroup / 2);
            // Вторичные пары параллели и служебные отметки практики часов группе не добавляют.
            $count = $groupLessons->reject(fn ($l) => $l->is_parallel_secondary || $this->isServiceMarker($l))->count();
            if ($count > $maxLessonsGroup) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'group_overload', 'severity' => $this->severityLevel('group_weekly_overload', $group),
                    'date' => $weekStartDate, 'group_id' => (int) $groupId,
                    'description' => "Группа {$group?->name}: превышена недельная нагрузка — ".($count * 2)." ч (макс {$maxHoursGroup})",
                    'suggestion' => 'Убрать лишние пары',
                    'is_resolved' => false,
                ];
            }
        }
        if (! $this->rules->isEnabled('teacher_weekly_overload')) {
            return;
        }
        foreach ($weekLessons->groupBy('teacher_id') as $teacherId => $teacherLessons) {
            if (! $teacherId) {
                continue;
            }
            $teacher = $teacherLessons->first()->teacher;
            // Лимит преподавателя: личное поле, иначе значение из правила.
            $maxWeekHours = $teacher?->max_hours_per_week ?? $this->rules->intParam('teacher_weekly_overload', 'max_hours', 36);
            $maxLessons = (int) ($maxWeekHours / 2);
            $count = $teacherLessons->count();
            if ($count > $maxLessons) {
                $conflicts[] = [
                    'version_id' => $versionId, 'conflict_type' => 'teacher_overload', 'severity' => $this->severityLevel('teacher_weekly_overload'),
                    'date' => $weekStartDate, 'teacher_id' => (int) $teacherId,
                    'description' => "Преподаватель {$teacher?->short_name}: превышена нагрузка — ".($count * 2)." ч/нед (макс {$maxWeekHours})",
                    'suggestion' => 'Убрать лишние пары',
                    'is_resolved' => false,
                ];
            }
        }
    }

    // ── Вспомогательные методы ──────────────────────────────────────────────

    /** Пара в спорткомплексе (отдельный корпус), а не в спортзале своего корпуса. */
    private function isSportComplexLesson($lesson): bool
    {
        $this->loadRoom($lesson);

        return (bool) ($lesson->room?->roomType?->is_sport_complex ?? false);
    }

    private function isSportRoom($lesson): bool
    {
        $this->loadRoom($lesson);
        $typeName = $lesson->room?->roomType?->name ?? '';

        return mb_stripos($typeName, 'спорт') !== false;
    }

    /**
     * Автоисправление берёт пары без связей — догружаем кабинет и его тип.
     */
    private function loadRoom($lesson): void
    {
        if ($lesson instanceof ScheduleLesson && $lesson->room_id && ! $lesson->relationLoaded('room')) {
            $lesson->load('room.roomType');
        }
    }

    /**
     * Служебная отметка «группа на практике/сессии»: без преподавателя и кабинета.
     */
    private function isServiceMarker($lesson): bool
    {
        return method_exists($lesson, 'isServiceMarker')
            ? $lesson->isServiceMarker()
            : (! $lesson->teacher_id && ! $lesson->room_id);
    }

    /**
     * Учебная/производственная практика (или её служебная отметка). Тип пары «практическое
     * занятие» (code = practice, «ПР») — это обычная пара, а не практика.
     */
    private function isPracticeLesson($lesson): bool
    {
        $code = $lesson->lessonType?->code ?? '';
        if (in_array($code, ['edu_practice', 'prod_practice'], true)) {
            return true;
        }

        return (bool) $lesson->discipline?->isPracticeCategory() || $this->isServiceMarker($lesson);
    }

    private function saveConflicts(int $versionId, array $conflicts, ?string $dateFrom = null, ?string $dateTo = null): void
    {
        $query = ScheduleConflict::where('version_id', $versionId);
        if ($dateFrom && $dateTo) {
            $query->whereBetween('date', [$dateFrom, $dateTo]);
        } elseif ($dateFrom) {
            $query->whereDate('date', $dateFrom);
        }
        $query->where('is_resolved', false)->update(['is_resolved' => true]);
        foreach ($conflicts as $conflict) {
            $identity = array_intersect_key($conflict, array_flip(['version_id', 'conflict_type', 'date', 'lesson_number', 'group_id', 'teacher_id', 'room_id', 'discipline_id', 'description']));
            $identity['date'] = (new ScheduleConflict(['date' => $identity['date']]))->getAttributes()['date'];
            ScheduleConflict::updateOrCreate($identity, $conflict);
        }
    }

    public function autoFix(int $versionId): array
    {
        ScheduleVersion::findOrFail($versionId);

        $previousScope = self::$versionScope;
        self::scopeToVersion($versionId, ScheduleLesson::where('version_id', $versionId)->distinct()->pluck('group_id')->all());

        try {
            return $this->runAutoFix($versionId);
        } finally {
            self::$versionScope = $previousScope;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runAutoFix(int $versionId): array
    {

        $conflicts = collect($this->checkVersion($versionId));
        $fixed = 0;
        $skipped = 0;
        $details = [];

        // Сначала ошибки, потом предупреждения
        foreach ($conflicts->sortBy(fn ($c) => $c['severity'] === 'error' ? 0 : 1) as $conflict) {
            $result = match ($conflict['conflict_type']) {
                'room_multi_group' => $this->fixRoomMultiGroup($conflict, $versionId),
                'room_capacity' => $this->fixRoomCapacity($conflict, $versionId),
                'room_type_mismatch' => $this->fixRoomTypeMismatch($conflict, $versionId),
                'group_building_conflict', 'group_building_forbidden' => $this->fixGroupBuildingConflict($conflict, $versionId),
                'teacher_building_conflict' => $this->fixTeacherBuildingConflict($conflict, $versionId),
                'teacher_window', 'group_window' => $this->fixWindow($conflict, $versionId),
                'teacher_parallel' => $this->fixTeacherParallel($conflict, $versionId),
                'group_parallel' => $this->fixGroupParallel($conflict, $versionId),
                'teacher_discipline_mismatch' => $this->fixTeacherDisciplineMismatch($conflict, $versionId),
                'group_shift_mismatch' => $this->fixGroupShiftMismatch($conflict, $versionId),
                'group_practice_overlap' => $this->fixGroupPracticeOverlap($conflict, $versionId),
                'sport_complex_reserved' => $this->fixSportComplexReserved($conflict, $versionId),
                'pe_after_fourth_pair' => $this->fixPEAfterFourthPair($conflict, $versionId),
                default => false,
            };

            if ($result) {
                $fixed++;
                $details[] = "Исправлено: {$conflict['conflict_type']} ({$conflict['date']})";
            } else {
                $skipped++;
            }
        }

        // Исправления могли сдвинуть или убрать пары: одиночные очные пары преподавателей
        // убираем, затем закрываем окна у групп.
        app(ScheduleRepairPipeline::class)->run($versionId, compactTeacherDays: false);

        $remaining = count($this->checkVersion($versionId));

        return [
            'fixed' => $fixed,
            'skipped' => $skipped,
            'message' => "Исправлено: {$fixed}, пропущено: {$skipped}, осталось конфликтов: {$remaining}",
            'details' => $details,
        ];
    }

    // ── AutoFix: конкретные исправления ───────────────────────────────────

    /**
     * Находит свободную аудиторию для второго занятия в той же паре.
     */
    private function fixRoomMultiGroup(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $roomId = $conflict['room_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $roomId || ! $lessonNumber) {
            return false;
        }

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('room_id', $roomId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->get();

        if ($lessons->count() <= 1) {
            return false;
        }

        foreach ($lessons->skip(1) as $lesson) {
            $studentsCount = $lesson->group?->students_count ?? 0;
            $buildingId = $lesson->building_id;

            $newRoom = $this->findFreeRoom($studentsCount, $lesson->discipline, $date, $lessonNumber, $lesson->id, $buildingId);

            if ($newRoom) {
                $lesson->update(['room_id' => $newRoom->id, 'building_id' => $newRoom->building_id]);

                return true;
            }
        }

        return false;
    }

    /**
     * Заменяет аудиторию на более вместительную.
     */
    private function fixRoomCapacity(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $roomId = $conflict['room_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $roomId || ! $lessonNumber) {
            return false;
        }

        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('room_id', $roomId)
            ->where('lesson_number', $lessonNumber)
            ->first();

        if (! $lesson) {
            return false;
        }

        $studentsCount = $lesson->group?->students_count ?? 0;
        $newRoom = $this->findFreeRoom($studentsCount, $lesson->discipline, $date, $lessonNumber, $lesson->id, $lesson->building_id);

        if ($newRoom) {
            $lesson->update(['room_id' => $newRoom->id, 'building_id' => $newRoom->building_id]);

            return true;
        }

        return false;
    }

    /**
     * Заменяет аудиторию на подходящую по типу для дисциплины.
     */
    private function fixRoomTypeMismatch(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $roomId = $conflict['room_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $roomId || ! $lessonNumber) {
            return false;
        }

        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('room_id', $roomId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->first();

        if (! $lesson) {
            return false;
        }

        $studentsCount = $lesson->group?->students_count ?? 0;
        $newRoom = $this->findFreeRoom($studentsCount, $lesson->discipline, $date, $lessonNumber, $lesson->id, $lesson->building_id);

        if ($newRoom) {
            $lesson->update(['room_id' => $newRoom->id, 'building_id' => $newRoom->building_id]);

            return true;
        }

        return false;
    }

    /**
     * Переносит все пары группы в её основной корпус.
     */
    private function fixGroupBuildingConflict(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $groupId = $conflict['group_id'] ?? null;

        if (! $groupId) {
            return false;
        }

        $group = Group::find($groupId);
        if (! $group) {
            return false;
        }

        $primaryBuildingId = $group->groupBuildings()->where('is_primary', true)->first()?->building_id
            ?? $group->groupBuildings()->first()?->building_id;

        if (! $primaryBuildingId) {
            return false;
        }

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('group_id', $groupId)
            ->where('building_id', '!=', $primaryBuildingId)
            ->where('status', '!=', 'cancelled')
            ->whereHas('room', fn ($q) => $q->whereDoesntHave('roomType', fn ($rt) => $rt->where('name', 'like', '%спорт%')))
            ->get();

        $anyFixed = false;
        foreach ($lessons as $lesson) {
            if (! $this->canPlaceInBuilding($lesson, (int) $primaryBuildingId, $date, checkGroupDay: false)) {
                continue;
            }
            $newRoom = $this->findFreeRoom(
                $group->students_count,
                $lesson->discipline,
                $date,
                $lesson->lesson_number,
                $lesson->id,
                $primaryBuildingId
            );

            if ($newRoom) {
                $lesson->update(['room_id' => $newRoom->id, 'building_id' => $newRoom->building_id]);
                $anyFixed = true;
            }
        }

        return $anyFixed;
    }

    /**
     * Переносит пары преподавателя в один корпус (в тот, где их больше).
     */
    private function fixTeacherBuildingConflict(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $teacherId = $conflict['teacher_id'] ?? null;

        if (! $teacherId) {
            return false;
        }

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('teacher_id', $teacherId)
            ->where('status', '!=', 'cancelled')
            ->get();

        // Определяем «победный» корпус (наибольшее количество пар)
        $lessons = $lessons->reject(fn ($l) => $l->is_distance); // «д/о» — не в корпусе
        $buildingCounts = $lessons->filter(fn ($l) => ! $this->isSportRoom($l))
            ->groupBy('building_id')
            ->map->count();

        if ($buildingCounts->isEmpty()) {
            return false;
        }

        $targetBuildingId = $buildingCounts->sortDesc()->keys()->first();
        $anyFixed = false;

        foreach ($lessons->filter(fn ($l) => ! $this->isSportRoom($l) && $l->building_id !== $targetBuildingId) as $lesson) {
            if (! $this->canPlaceInBuilding($lesson, (int) $targetBuildingId, $date, checkTeacherDay: false)) {
                continue;
            }
            $studentsCount = $lesson->group?->students_count ?? 0;
            $newRoom = $this->findFreeRoom($studentsCount, $lesson->discipline, $date, $lesson->lesson_number, $lesson->id, $targetBuildingId);

            if ($newRoom) {
                $lesson->update(['room_id' => $newRoom->id, 'building_id' => $newRoom->building_id]);
                $anyFixed = true;
            }
        }

        return $anyFixed;
    }

    /**
     * Устраняет окно: пытается сдвинуть «изолированную» пару ближе к основному блоку.
     */
    private function fixWindow(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $lessonNumber) {
            return false;
        }

        // Работаем с полем group_id или teacher_id в зависимости от типа конфликта
        $isGroup = $conflict['conflict_type'] === 'group_window';
        $entityId = $isGroup ? ($conflict['group_id'] ?? null) : ($conflict['teacher_id'] ?? null);

        if (! $entityId) {
            return false;
        }

        $query = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled');

        if ($isGroup) {
            $query->where('group_id', $entityId);
        } else {
            $query->where('teacher_id', $entityId);
        }

        $lessons = $query->orderBy('lesson_number')->get();
        $numbers = $lessons->pluck('lesson_number')->sort()->values()->toArray();

        if (count($numbers) < 2) {
            return false;
        }

        // Ищем первое окно и пытаемся сдвинуть пару после него на слот до окна
        for ($i = 1; $i < count($numbers); $i++) {
            if ($numbers[$i] - $numbers[$i - 1] <= 1) {
                continue;
            }

            $targetSlot = $numbers[$i - 1] + 1; // Слот, закрывающий окно
            $lessonToMove = $lessons->firstWhere('lesson_number', $numbers[$i]);

            if (! $lessonToMove) {
                continue;
            }

            // Проверяем, что целевой слот свободен для преподавателя, группы и аудитории
            $teacherBusy = $this->checkTeacherConflict($lessonToMove->teacher_id, $date, $targetSlot, $lessonToMove->id);
            $groupBusy = $this->checkGroupConflict($lessonToMove->group_id, $date, $targetSlot, $lessonToMove->id);
            $roomBusy = $lessonToMove->room_id
                ? $this->checkRoomConflict($lessonToMove->room_id, $date, $targetSlot, $lessonToMove->id)
                : false;

            if (! $teacherBusy && ! $groupBusy && ! $roomBusy) {
                $lessonToMove->update(['lesson_number' => $targetSlot]);

                return true;
            }
        }

        return false;
    }

    /**
     * Исправляет параллельное занятие преподавателя — переносит одну из пар в свободный слот.
     */
    private function fixTeacherParallel(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $teacherId = $conflict['teacher_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $teacherId || ! $lessonNumber) {
            return false;
        }

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('teacher_id', $teacherId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->get();

        if ($lessons->count() <= 1) {
            return false;
        }

        // Переносим второе занятие на ближайший свободный слот
        $lessonToMove = $lessons->skip(1)->first();
        if (! $lessonToMove) {
            return false;
        }

        $newSlot = $this->findNextFreeSlot($date, $teacherId, $lessonToMove->group_id, $lessonNumber, $lessonToMove->id);
        if ($newSlot) {
            $lessonToMove->update(['lesson_number' => $newSlot]);

            return true;
        }

        return false;
    }

    /**
     * Исправляет параллельное занятие группы — переносит одну из пар в свободный слот.
     */
    private function fixGroupParallel(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $groupId = $conflict['group_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $groupId || ! $lessonNumber) {
            return false;
        }

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('group_id', $groupId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->get();

        if ($lessons->count() <= 1) {
            return false;
        }

        $lessonToMove = $lessons->skip(1)->first();
        if (! $lessonToMove) {
            return false;
        }

        $newSlot = $this->findNextFreeSlot($date, $lessonToMove->teacher_id, $groupId, $lessonNumber, $lessonToMove->id);
        if ($newSlot) {
            $lessonToMove->update(['lesson_number' => $newSlot]);

            return true;
        }

        return false;
    }

    /**
     * Исправляет несоответствие дисциплины преподавателя — ищет подходящего преподавателя.
     */
    private function fixTeacherDisciplineMismatch(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $disciplineId = $conflict['discipline_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $disciplineId || ! $lessonNumber) {
            return false;
        }

        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('discipline_id', $disciplineId)
            ->where('status', '!=', 'cancelled')
            ->first();

        if (! $lesson) {
            return false;
        }

        // Ищем преподавателя, привязанного к этой дисциплине
        $validTeacherId = $this->findValidTeacherForDiscipline($disciplineId, $lesson->group_id, $date, $lessonNumber, $lesson->id);
        if ($validTeacherId && $validTeacherId !== $lesson->teacher_id) {
            $candidate = clone $lesson;
            $candidate->teacher_id = $validTeacherId;
            if ($lesson->building_id && ! $this->canPlaceInBuilding($candidate, (int) $lesson->building_id, $date, checkGroupDay: false)) {
                return false;
            }
            $lesson->update(['teacher_id' => $validTeacherId]);

            return true;
        }

        return false;
    }

    /**
     * Исправляет несоответствие смены группы — переносит занятие на допустимую пару.
     */
    private function fixGroupShiftMismatch(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $groupId = $conflict['group_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $groupId || ! $lessonNumber) {
            return false;
        }

        $group = Group::find($groupId);
        if (! $group) {
            return false;
        }

        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('group_id', $groupId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->first();

        if (! $lesson) {
            return false;
        }

        // Ищем допустимую пару для этой группы в этот день
        $allowedSlots = $group->getAllowedLessonNumbersForDay(SchoolCalendar::weekday($date));
        foreach ($allowedSlots as $slot) {
            if ($slot !== $lessonNumber
                && ! $this->checkGroupConflict($groupId, $date, $slot, $lesson->id)
                && ! $this->checkTeacherConflict($lesson->teacher_id, $date, $slot, $lesson->id)
                && ! $this->checkRoomConflict($lesson->room_id, $date, $slot, $lesson->id)) {
                $lesson->update(['lesson_number' => $slot]);

                return true;
            }
        }

        return false;
    }

    /**
     * Исправляет наложение практики — переносит теоретическое занятие.
     */
    private function fixGroupPracticeOverlap(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $groupId = $conflict['group_id'] ?? null;

        if (! $groupId) {
            return false;
        }

        $group = Group::find($groupId);
        if (! $group || ! $group->isOnPractice(Carbon::parse($date))) {
            return false;
        }

        // Удаляем все теоретические занятия у группы в день практики
        $affected = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('group_id', $groupId)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) {
                $q->whereHas('lessonType', fn ($q2) => $q2->whereNotIn('code', ['practice', 'physical_education', 'swimming']))
                    ->orWhereHas('discipline', fn ($q2) => $q2->whereNot('category', 'practice'));
            })
            ->delete();

        return $affected > 0;
    }

    /**
     * Исправляет зарезервированные слоты спорткомплекса — удаляет обычные занятия.
     */
    private function fixSportComplexReserved(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $groupId = $conflict['group_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $groupId || ! $lessonNumber) {
            return false;
        }

        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('group_id', $groupId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->first();

        if (! $lesson || $this->isSportRoom($lesson)) {
            return false;
        }

        // Удаляем обычное занятие, оставляя слот свободным для физкультуры
        $lesson->update(['status' => 'cancelled']);

        return true;
    }

    /**
     * Исправляет физкультуру после 4-й пары — переносит на допустимую пару.
     */
    private function fixPEAfterFourthPair(array $conflict, int $versionId): bool
    {
        $date = $this->conflictDate($conflict);
        $groupId = $conflict['group_id'] ?? null;
        $lessonNumber = $conflict['lesson_number'] ?? null;

        if (! $groupId || ! $lessonNumber) {
            return false;
        }

        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->whereDate('date', $date)
            ->where('group_id', $groupId)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->first();

        if (! $lesson || ! $this->isSportRoom($lesson)) {
            return false;
        }

        $group = Group::find($groupId);
        if (! $group) {
            return false;
        }

        // Ищем свободную пару в диапазоне 1-4
        for ($slot = 1; $slot <= 4; $slot++) {
            if ($slot !== $lessonNumber
                && ! $this->checkGroupConflict($groupId, $date, $slot, $lesson->id)
                && ! $this->checkTeacherConflict($lesson->teacher_id, $date, $slot, $lesson->id)
                && ! $this->checkRoomConflict($lesson->room_id, $date, $slot, $lesson->id)) {
                $lesson->update(['lesson_number' => $slot]);

                return true;
            }
        }

        return false;
    }

    /**
     * Находит ближайший свободный слот после заданного номера.
     */
    private function findNextFreeSlot(string $date, ?int $teacherId, int $groupId, int $fromSlot, ?int $excludeLessonId): ?int
    {
        $group = Group::find($groupId);
        if (! $group) {
            return null;
        }

        $allowedSlots = $group->getAllowedLessonNumbersForDay(SchoolCalendar::weekday($date));

        foreach ($allowedSlots as $slot) {
            if ($slot <= $fromSlot) {
                continue;
            }

            if ($this->checkGroupConflict($groupId, $date, $slot, $excludeLessonId)) {
                continue;
            }

            if ($teacherId && $this->checkTeacherConflict($teacherId, $date, $slot, $excludeLessonId)) {
                continue;
            }

            return $slot;
        }

        return null;
    }

    /**
     * Находит допустимого преподавателя для дисциплины в указанный слот.
     */
    private function findValidTeacherForDiscipline(int $disciplineId, ?int $groupId, string $date, int $lessonNumber, ?int $excludeLessonId): ?int
    {
        $validTeacherIds = TeacherDiscipline::where('discipline_id', $disciplineId)
            ->pluck('teacher_id')
            ->toArray();

        foreach ($validTeacherIds as $teacherId) {
            if ($this->checkTeacherConflict($teacherId, $date, $lessonNumber, $excludeLessonId)) {
                continue;
            }

            $teacher = Teacher::find($teacherId);
            if ($teacher && ! $teacher->isAvailableOn($date, $lessonNumber)) {
                continue;
            }

            return $teacherId;
        }

        return null;
    }

    // ── Вспомогательные для autoFix ───────────────────────────────────────

    private function findFreeRoom(int $studentsCount, ?object $discipline, string $date, int $lessonNumber, int $excludeLessonId, ?int $preferBuildingId = null): ?Room
    {
        $query = Room::where('is_active', true)
            ->where('is_available_for_booking', true)
            ->when($this->rules->isEnabled('room_capacity'), fn ($q) => $q->where('capacity', '>=', $studentsCount));

        if ($discipline?->requires_lab) {
            $query->whereHas('roomType', fn ($q) => $q->where('requires_lab', true));
        }

        if ($discipline?->required_room_type_id) {
            $query->where('room_type_id', $discipline->required_room_type_id);
        }

        if (! $preferBuildingId) {
            return null;
        }
        $query->where('building_id', $preferBuildingId);

        foreach ($query->get() as $room) {
            if (! $this->checkRoomConflict($room->id, $date, $lessonNumber, $excludeLessonId)) {
                return $room;
            }
        }

        // В другие корпуса не уходим: корпус пары определяют разрешения группы
        // и преподавателя и правило «один корпус на день».
        return null;
    }

    private function conflictDate(array $conflict): string
    {
        $date = $conflict['date'];

        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        // checkVersion() отдаёт конфликты уже сериализованными (toArray), поэтому
        // дата приходит строкой ISO-8601 и её нельзя подставлять в SQL как есть.
        return Carbon::parse((string) $date)->format('Y-m-d');
    }

    // Публичные методы для генератора
    public function checkTeacherConflict(?int $teacherId, string $date, int $lessonNumber, ?int $excludeLessonId = null): bool
    {
        // Пара без ресурса (служебная пара практики/экзамена) ни с чем не пересекается.
        if (! $teacherId) {
            return false;
        }

        $teacher = Teacher::find($teacherId);
        if ($teacher && ! $teacher->isAvailableOn($date, $lessonNumber)) {
            return true;
        }

        return $this->applyVersionScope(ScheduleLesson::where('teacher_id', $teacherId))
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->when($excludeLessonId, fn ($q) => $q->where('id', '!=', $excludeLessonId))
            ->exists();
    }

    public function checkGroupConflict(?int $groupId, string $date, int $lessonNumber, ?int $excludeLessonId = null): bool
    {
        // Пара без ресурса (служебная пара практики/экзамена) ни с чем не пересекается.
        if (! $groupId) {
            return false;
        }

        $group = Group::find($groupId);
        if ($group && ! $group->isAvailableOn($date, $lessonNumber)) {
            return true;
        }

        return $this->applyVersionScope(ScheduleLesson::where('group_id', $groupId))
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->when($excludeLessonId, fn ($q) => $q->where('id', '!=', $excludeLessonId))
            ->exists();
    }

    public function checkRoomConflict(?int $roomId, string $date, int $lessonNumber, ?int $excludeLessonId = null): bool
    {
        // Пара без ресурса (служебная пара практики/экзамена) ни с чем не пересекается.
        if (! $roomId) {
            return false;
        }

        if ($this->isRoomUnavailable($roomId, $date)) {
            return true;
        }

        return $this->applyVersionScope(ScheduleLesson::where('room_id', $roomId))
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->when($excludeLessonId, fn ($q) => $q->where('id', '!=', $excludeLessonId))
            ->exists();
    }

    private function isRoomUnavailable(int $roomId, string $date): bool
    {
        return RoomUnavailability::where('room_id', $roomId)
            ->whereDate('date_from', '<=', $date)
            ->whereDate('date_to', '>=', $date)
            ->exists();
    }
}
