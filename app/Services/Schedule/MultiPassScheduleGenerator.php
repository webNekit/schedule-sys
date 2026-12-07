<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\DTOs\GenerationResult;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\GroupDayBuilding;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\SchedulingRule;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Сервис multi-pass генерации расписания.
 *
 * Решает проблему нехватки часов и окон через:
 * 1. Первичную генерацию со строгими правилами
 * 2. Post-processing для заполнения оставшихся часов
 */
class MultiPassScheduleGenerator
{
    /**
     * Кэш корпусов преподавателя: [teacherId => [buildingId, ...]].
     *
     * @var array<int, array<int, int>>|null
     */
    private ?array $teacherBuildingCache = null;

    /**
     * Корпуса, где уже размещены преподаватели: [teacherId => [date => buildingId]].
     *
     * @var array<int, array<string, int>>|null
     */
    private ?array $teacherDayBuildings = null;

    /**
     * Выполняет multi-pass генерацию расписания.
     *
     * @param  array<int, mixed>  $groupIds
     */
    public function generate(
        ScheduleGeneratorService $generator,
        Carbon $weekStart,
        Carbon $weekEnd,
        array $groupIds = [],
        ?int $seed = null,
    ): GenerationResult {
        $generator->prepareGeneration($seed);
        $this->teacherBuildingCache = null;
        $this->teacherDayBuildings = null;
        $version = $this->createVersion($generator, $weekStart, $weekEnd, $groupIds, $seed);
        $groups = $this->getGroups($generator, $groupIds);

        try {
            return $this->runPasses($generator, $version, $weekStart, $weekEnd, $groups);
        } finally {
            ConflictCheckerService::clearVersionScope();
        }
    }

    /**
     * @param  array<int, mixed>  $groups
     */
    private function runPasses(ScheduleGeneratorService $generator, ScheduleVersion $version, Carbon $weekStart, Carbon $weekEnd, array $groups): GenerationResult
    {

        // Pass 1: Стандартная генерация со строгими правилами
        $totalLessons = 0;
        $conflicts = 0;
        $cursor = $weekStart->copy()->startOfDay();
        while ($cursor->lte($weekEnd)) {
            $endOfWeek = $cursor->copy()->endOfWeek(Carbon::SUNDAY)->min($weekEnd);
            [$weekLessons, $weekConflicts] = $this->callGenerateWeeksIntoVersion($generator, $version, $cursor, $endOfWeek, $groups);
            $totalLessons += $weekLessons;
            $conflicts += $weekConflicts;
            $cursor = $endOfWeek->copy()->addDay()->startOfDay();
        }

        // Pass 2: Post-processing для заполнения оставшихся часов
        $filledLessons = $this->fillRemainingHoursByWeek(
            $generator, $version, $weekStart, $weekEnd, $groups
        );

        $totalLessons += $filledLessons;

        // Pass 3: правила «не одна очная пара у преподавателя» и «без окон у группы» могут
        // убрать часть пар — после них добираем ещё раз (вплотную к парам дня и только тем
        // преподавателям, кто в этот день уже в колледже, поэтому новых нарушений нет).
        // Окна/одиночные пары преподавателей — только в финальном проходе (finalizeVersion).
        app(ScheduleRepairPipeline::class)->run($version->id, resolveIssues: false);
        $totalLessons += $this->fillRemainingHoursByWeek($generator, $version, $weekStart, $weekEnd, $groups);

        return $this->finalizeVersion($generator, $version, $totalLessons, $conflicts);
    }

    /** @param array<int, Group> $groups */
    private function fillRemainingHoursByWeek(ScheduleGeneratorService $generator, ScheduleVersion $version, Carbon $start, Carbon $end, array $groups): int
    {
        $filled = 0;
        $cursor = $start->copy()->startOfDay();
        while ($cursor->lte($end)) {
            $weekEnd = $cursor->copy()->endOfWeek(Carbon::SUNDAY)->min($end);
            $filled += $this->fillRemainingHours($generator, $version, $cursor, $weekEnd, $groups);
            $cursor = $weekEnd->copy()->addDay()->startOfDay();
        }

        return $filled;
    }

    /**
     * Post-processing: заполнение оставшихся часов.
     *
     * @param  array<int, mixed>  $groups
     */
    private function fillRemainingHours(
        ScheduleGeneratorService $generator,
        ScheduleVersion $version,
        Carbon $weekStart,
        Carbon $weekEnd,
        array $groups,
    ): int {
        $filled = 0;
        $budget = app(ScheduleBudgetService::class);
        // Между проходами доработка переносит пары — корпуса дня преподавателей перечитываем.
        $this->teacherDayBuildings = null;

        foreach ($groups as $group) {
            $maxWeekLessons = intdiv($group->getWeeklyHours(), 2);
            // Проверяем текущую нагрузку группы на неделю
            $currentWeekLessons = ScheduleLesson::where('version_id', $version->id)
                ->where('group_id', $group->id)
                ->whereDate('date', '>=', $weekStart->toDateString())
                ->whereDate('date', '<=', $weekEnd->toDateString())
                ->where('status', '!=', 'cancelled')->where('is_parallel_secondary', false)
                ->count();

            // Если уже достигнут лимит 36 часов (18 пар) — пропускаем группу
            if ($currentWeekLessons >= $maxWeekLessons) {
                continue;
            }

            $disciplinesWithDebt = $this->getDisciplinesWithDebt($group, $weekStart);

            foreach ($disciplinesWithDebt as $discipline) {

                // Слоты пересчитываются после каждой поставленной пары: добирать можно
                // только вплотную к уже стоящим парам дня (без окон).
                do {
                    $placed = false;

                    $currentWeekLessons = ScheduleLesson::where('version_id', $version->id)
                        ->where('group_id', $group->id)
                        ->whereDate('date', '>=', $weekStart->toDateString())
                        ->whereDate('date', '<=', $weekEnd->toDateString())
                        ->where('status', '!=', 'cancelled')
                        ->where('is_parallel_secondary', false)
                        ->count();

                    if ($currentWeekLessons >= $maxWeekLessons) {
                        break;
                    }

                    foreach ($this->findFreeSlotsForDiscipline($group, $version, $weekStart, $weekEnd) as $slot) {
                        if ($this->tryPlaceLesson($version, $group, $discipline, $slot['date'], $slot['lesson_number'])) {
                            $filled++;
                            $placed = true;

                            break;
                        }
                    }
                } while ($placed);
            }
        }

        return $filled;
    }

    /**
     * Получает оставшиеся часы по дисциплине.
     */
    private function getDisciplineRemainingHours(Group $group, CurriculumDiscipline $discipline, Carbon $date): int
    {
        $currentSemesterNum = $group->getCurrentSemester($date);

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
     * Получает дисциплины с задолженностью по часам.
     *
     * @return Collection<int, CurriculumDiscipline>
     */
    private function getDisciplinesWithDebt(Group $group, Carbon $date): Collection
    {
        $disciplines = $group->curriculumPlans()
            ->with('disciplines.semesters')
            ->get()
            ->flatMap(fn ($plan) => $plan->disciplines);

        return $disciplines->filter(function (CurriculumDiscipline $discipline) {
            // Физкультура ставится только блоком в спорткомплексе, практика — отметкой дня:
            // добор обычными парами их не трогает.
            if (! $discipline->is_schedulable || in_array($discipline->category, ['pe', 'practice'], true)) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * Находит свободные слоты для дисциплины.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findFreeSlotsForDiscipline(
        Group $group,
        ScheduleVersion $version,
        Carbon $weekStart,
        Carbon $weekEnd,
    ): array {
        $slots = [];
        $current = $weekStart->copy();
        $maxPerDay = (int) (app(SchedulingRuleResolver::class)->intParam('pairs_per_day', 'max', 5, $group) ?: 5);

        while ($current->lessThanOrEqualTo($weekEnd)) {
            $dayOfWeek = SchoolCalendar::weekday($current);
            $date = $current->toDateString();
            $current->addDay();

            if (! in_array($dayOfWeek, array_map('intval', $group->getWorkingDays()), true) || $group->isOnPractice(Carbon::parse($date))) {
                continue;
            }

            $dayLessons = ScheduleLesson::where('version_id', $version->id)
                ->where('group_id', $group->id)
                ->whereDate('date', $date)
                ->where('status', '!=', 'cancelled')
                ->get(['teacher_id', 'room_id', 'lesson_number', 'is_parallel_secondary']);

            // День практики/экзамена (служебная отметка без преподавателя и кабинета) и пустой
            // день не добираем: в первом группа не на парах, во втором вышла бы одна пара.
            if ($dayLessons->isEmpty() || $dayLessons->contains(fn ($l) => ! $l->teacher_id && ! $l->room_id)) {
                continue;
            }

            $occupied = $dayLessons->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
            if ($occupied->count() >= $maxPerDay) {
                continue;
            }

            $allowedSlots = array_map('intval', $group->getAllowedLessonNumbersForDay($dayOfWeek));
            if (empty($allowedSlots)) {
                $allowedSlots = $group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7];
            }

            // Только вплотную к парам дня: сразу после последней или перед первой.
            foreach ([$occupied->max() + 1, $occupied->min() - 1] as $lessonNumber) {
                if ($lessonNumber >= 1 && in_array($lessonNumber, $allowedSlots, true)) {
                    $slots[] = [
                        'date' => $date,
                        'lesson_number' => $lessonNumber,
                        'weekday' => $dayOfWeek,
                    ];
                }
            }
        }

        return $slots;
    }

    /**
     * Пробует поставить занятие.
     */
    private function tryPlaceLesson(
        ScheduleVersion $version,
        Group $group,
        CurriculumDiscipline $discipline,
        string $date,
        int $lessonNumber,
    ): bool {
        $budget = app(ScheduleBudgetService::class);
        $lessonDate = Carbon::parse($date);
        $typeId = $budget->lessonTypeId($version->id, $group, $discipline->id, $lessonDate);
        if (! $typeId || ! DisciplineRuleBook::fitsInDay($group, $discipline, $version->id, $date, [$lessonNumber], app(SchedulingRuleResolver::class))) {
            return false;
        }

        $existingBuilding = ScheduleLesson::where('version_id', $version->id)
            ->where('group_id', $group->id)
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')
            ->value('building_id');

        $groupBuilding = $existingBuilding
            ? Building::find($existingBuilding) ?? $this->pickBuildingForGroupDay($group, Carbon::parse($date))
            : $this->pickBuildingForGroupDay($group, Carbon::parse($date));

        // Режим пары: «д/о» в колледж не возвращает — после «д/о» только «д/о»;
        // весь день «д/о» — тоже «д/о». Иначе очно.
        $groupDayModes = ScheduleLesson::where('version_id', $version->id)
            ->where('group_id', $group->id)
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')
            ->get(['lesson_number', 'is_distance']);
        $groupDayDistance = $groupDayModes->contains(fn ($l) => $l->is_distance && (int) $l->lesson_number < $lessonNumber)
            || ($groupDayModes->isNotEmpty() && $groupDayModes->every(fn ($l) => (bool) $l->is_distance));

        $teachers = $discipline->teacherDisciplines()
            ->where(function ($q) use ($group) {
                $q->where('group_id', $group->id)->orWhereNull('group_id');
            })
            ->with('teacher')
            ->get()
            ->pluck('teacher')
            ->filter();

        $allowedBuildingIds = GroupBuilding::where('group_id', $group->id)
            ->pluck('building_id')
            ->all();

        if (empty($allowedBuildingIds)) {
            $allowedBuildingIds = Building::where('is_active', true)
                ->where('name', 'not like', '%спорт%')
                ->pluck('id')
                ->all();
        }

        foreach ($teachers as $teacher) {
            if (! $budget->canAdd($version->id, $group, $discipline->id, $teacher, $lessonDate)
                || ! $teacher->isAvailableOn($lessonDate, $lessonNumber)) {
                continue;
            }

            // Лимиты преподавателя: пар в день и часов в неделю (пара = 2 часа).
            $dayPairs = ScheduleLesson::where('version_id', $version->id)
                ->where('teacher_id', $teacher->id)
                ->whereDate('date', $date)
                ->where('status', '!=', 'cancelled')
                ->count();
            if ($dayPairs >= $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
                continue;
            }
            $maxWeekHours = (int) ($teacher->max_hours_per_week ?: 0);
            if ($maxWeekHours > 0) {
                $weekStart = Carbon::parse($date)->startOfWeek(Carbon::MONDAY);
                $weekPairs = ScheduleLesson::where('version_id', $version->id)
                    ->where('teacher_id', $teacher->id)
                    ->whereDate('date', '>=', $weekStart->toDateString())
                    ->whereDate('date', '<=', $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->toDateString())
                    ->where('status', '!=', 'cancelled')
                    ->count();
                if (($weekPairs + 1) * 2 > $maxWeekHours) {
                    continue;
                }
            }

            // Очно — не одна пара за день: добором очную пару даём только тому, кто в этот
            // день уже ведёт очные пары. «д/о» — любому свободному.
            $teacherDay = ScheduleLesson::where('version_id', $version->id)
                ->where('teacher_id', $teacher->id)
                ->whereDate('date', $date)
                ->where('status', '!=', 'cancelled')
                ->get(['is_distance']);
            if (! $groupDayDistance && ! $teacherDay->contains(fn ($l) => ! $l->is_distance)) {
                continue;
            }

            if ($groupDayDistance) {
                $candidateBuilding = $groupBuilding;
            } else {
                // Один корпус за день; Титова ↔ Нестерова — только переездом в обед.
                $slotBuildings = ScheduleLesson::with('room.roomType')->where('version_id', $version->id)
                    ->where('teacher_id', $teacher->id)->whereDate('date', $date)
                    ->where('status', '!=', 'cancelled')->where('is_distance', false)->get()
                    ->reject(fn ($l) => (bool) $l->room?->roomType?->is_sport_complex)
                    ->mapWithKeys(fn ($l) => [(int) $l->lesson_number => (int) $l->building_id])->all();

                $candidateBuilding = app(TeacherBuildingTransfer::class)->fits($slotBuildings, $lessonNumber, $groupBuilding->id)
                    ? $this->resolveBuildingForTeacher($teacher, $groupBuilding, null, $allowedBuildingIds, $date)
                    : null;
            }

            if (! $candidateBuilding) {
                continue;
            }

            $conflictChecker = app(ConflictCheckerService::class);
            if ($conflictChecker->checkTeacherConflict($teacher->id, $date, $lessonNumber)) {
                continue;
            }

            if ($conflictChecker->checkGroupConflict($group->id, $date, $lessonNumber)) {
                continue;
            }

            $room = $groupDayDistance ? null : $this->findAvailableRoom($group, $candidateBuilding, $date, $lessonNumber, $discipline, $teacher);
            if (! $room && ! $groupDayDistance) {
                continue;
            }

            ScheduleLesson::create([
                'version_id' => $version->id,
                'date' => $date,
                'lesson_number' => $lessonNumber,
                'group_id' => $group->id,
                'discipline_id' => $discipline->id,
                'teacher_id' => $teacher->id,
                'room_id' => $room?->id,
                'building_id' => $groupDayDistance ? null : ($room?->building_id ?? $candidateBuilding->id),
                'is_distance' => $groupDayDistance,
                'shift' => $group->shift,
                'lesson_type_id' => $typeId,
                'status' => 'draft',
                'is_auto_generated' => true,
            ]);

            if (! $groupDayDistance) {
                $this->rememberTeacherDayBuilding($teacher->id, $date, $candidateBuilding->id);
            }

            return true;
        }

        return false;
    }

    /**
     * Корпус для добираемой пары: только корпус группы на этот день. Группа и
     * преподаватель весь день работают в одном корпусе, поэтому если преподаватель
     * сегодня уже в другом корпусе или не может работать в корпусе группы — пары нет.
     *
     * @param  array<int, int>  $allowedBuildingIds
     */
    private function resolveBuildingForTeacher(
        Teacher $teacher,
        Building $groupBuilding,
        ?int $teacherDayBuilding,
        array $allowedBuildingIds,
        ?string $date = null,
    ): ?Building {
        if ($teacherDayBuilding && $teacherDayBuilding !== $groupBuilding->id) {
            return null;
        }

        if (! empty($allowedBuildingIds) && ! in_array($groupBuilding->id, $allowedBuildingIds, true)) {
            return null;
        }

        return $this->checkTeacherBuildingRestriction($teacher, $groupBuilding->id, $date) ? $groupBuilding : null;
    }

    private function getTeacherBuildingIds(int $teacherId): array
    {
        if (! array_key_exists($teacherId, $this->teacherBuildingCache ?? [])) {
            $this->teacherBuildingCache[$teacherId] = TeacherBuilding::where('teacher_id', $teacherId)
                ->pluck('building_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return $this->teacherBuildingCache[$teacherId] ?? [];
    }

    /**
     * Находит доступную аудиторию в указанном корпусе.
     */
    private function findAvailableRoom(
        Group $group,
        Building $building,
        string $date,
        int $lessonNumber,
        CurriculumDiscipline $discipline,
        ?Teacher $teacher = null,
    ): ?Room {
        $query = Room::where('building_id', $building->id)
            ->where('is_active', true)
            ->where('is_available_for_booking', true)
            ->when(
                (bool) SchedulingRule::where('key', 'room_capacity')->where('scope', 'global')->value('is_enabled'),
                fn ($q) => $q->where('capacity', '>=', $group->students_count)
            );

        if ($discipline->requires_lab) {
            $query->whereHas('roomType', fn ($q) => $q->where('requires_lab', true));
        }

        if ($teacher) {
            $teacherRoomPriorities = $teacher->rooms()->pluck('priority', 'room_id')->toArray();
            $personalRoomIds = $teacher->rooms()->pluck('room_id')->toArray();
            if (! empty($personalRoomIds)) {
                $caseWhen = 'CASE id';
                foreach ($personalRoomIds as $roomId) {
                    // 1 — главный кабинет, 2 — запасной…; приоритет 0 — закреплён без ранга.
                    $priority = (int) ($teacherRoomPriorities[$roomId] ?? 0);
                    $priority = $priority > 0 ? $priority : 50;
                    $caseWhen .= " WHEN {$roomId} THEN {$priority}";
                }
                $caseWhen .= ' ELSE 1000 END ASC';
                $query->orderByRaw($caseWhen);
            }
        }

        $conflictChecker = app(ConflictCheckerService::class);

        foreach ($query->get() as $room) {
            if (! $conflictChecker->checkRoomConflict($room->id, $date, $lessonNumber)) {
                return $room;
            }
        }

        return null;
    }

    /**
     * Определяет корпус для группы на конкретную дату.
     * Порядок:
     *   1) GroupDayBuilding (назначение на конкретную дату),
     *   2) из разрешённых корпусов группы — чередуем по дням недели,
     *   3) первый активный корпус.
     */
    private function pickBuildingForGroupDay(Group $group, Carbon $date): Building
    {
        // Проверяем ручное назначение на дату
        $dayBuilding = GroupDayBuilding::where('group_id', $group->id)
            ->whereDate('date', $date->toDateString())
            ->first();
        if ($dayBuilding && $dayBuilding->building_id) {
            return Building::find($dayBuilding->building_id)
                ?? Building::where('is_active', true)->first()
                ?? Building::create(['name' => 'Неизвестно', 'is_active' => true]);
        }

        // Получаем разрешённые корпуса группы
        $ids = GroupBuilding::where('group_id', $group->id)
            ->orderBy('is_primary', 'desc')
            ->pluck('building_id')
            ->all();

        if (empty($ids)) {
            return Building::where('is_active', true)
                ->where('name', 'not like', '%спорт%')
                ->first()
                ?? Building::create(['name' => 'Неизвестно', 'is_active' => true]);
        }

        // Один корпус — всегда он. Несколько — по стратегии из правила building_rotation
        // (by_weekday — чередуем по дню недели, primary_only — всегда основной).
        $strategy = SchedulingRule::where('key', 'building_rotation')->where('scope', 'global')->value('params')['strategy'] ?? 'by_weekday';
        $idx = (count($ids) === 1 || $strategy === 'primary_only')
            ? 0
            : (((int) $date->format('N') - 1) % count($ids));

        return Building::find($ids[$idx])
            ?? Building::find($ids[0])
            ?? Building::create(['name' => 'Неизвестно', 'is_active' => true]);
    }

    /**
     * Проверяет, может ли преподаватель работать в указанном корпусе.
     *
     * @return bool true если преподаватель может работать в корпусе
     */
    private function checkTeacherBuildingRestriction(Teacher $teacher, int $buildingId, ?string $date = null): bool
    {
        // Разрешённые корпуса преподавателя: «Корпус по дням» на этот день, иначе карточка.
        $allowedBuildingIds = TeacherDayRules::allowedBuildings($teacher->id, $date ? SchoolCalendar::weekday($date) : null);

        // Пустой массив = ограничений нет, преподаватель работает в любом корпусе
        if (empty($allowedBuildingIds)) {
            return true;
        }

        // Есть ограничения — проверяем, входит ли корпус в разрешённые
        return in_array($buildingId, $allowedBuildingIds, true);
    }

    /**
     * Получает корпус, где уже размещён преподаватель в этот день.
     */
    private function getTeacherDayBuilding(int $teacherId, string $date, ?int $versionId = null): ?int
    {
        // Кэш по преподавателю И дате: раньше грузилась только первая запрошенная дата,
        // и для остальных дней корпус преподавателя считался неизвестным.
        if (! array_key_exists($date, $this->teacherDayBuildings[$teacherId] ?? [])) {
            // Корпус дня — по очным парам (не «д/о»: она ведётся из дома).
            $existing = ScheduleLesson::where('teacher_id', $teacherId)
                ->whereDate('date', $date)
                ->where('status', '!=', 'cancelled')
                ->where('is_distance', false)
                ->when($versionId, fn ($q) => $q->where('version_id', $versionId))
                ->first();
            $this->teacherDayBuildings[$teacherId][$date] = $existing?->building_id;
        }

        return $this->teacherDayBuildings[$teacherId][$date];
    }

    /**
     * Запоминает, что преподаватель размещён в корпусе в этот день.
     */
    private function rememberTeacherDayBuilding(int $teacherId, string $date, int $buildingId): void
    {
        $this->teacherDayBuildings[$teacherId][$date] = $buildingId;
    }

    /**
     * Получает lesson_type_id для дисциплины.
     */
    private function getLessonTypeId(CurriculumDiscipline $discipline): ?int
    {
        if ($discipline->isPhysicalEducation()) {
            return LessonType::where('code', 'physical_education')->value('id')
                ?? LessonType::where('code', 'practice')->value('id');
        }

        if ($discipline->isPracticeCategory()) {
            return LessonType::where('code', 'practice')->value('id');
        }

        if ($discipline->isExamCategory()) {
            return LessonType::where('code', 'exam')->value('id');
        }

        // По умолчанию - лекция
        return LessonType::where('code', 'lecture')->value('id');
    }

    /**
     * Создаёт версию расписания.
     *
     * @param  array<int, mixed>  $groupIds
     */
    private function createVersion(
        ScheduleGeneratorService $generator,
        Carbon $weekStart,
        Carbon $weekEnd,
        array $groupIds,
        ?int $seed,
    ): ScheduleVersion {
        // Используем reflection для вызова приватного метода
        $reflection = new \ReflectionClass($generator);
        $method = $reflection->getMethod('createVersion');

        return $method->invoke(
            $generator,
            $weekStart->isSameDay($weekEnd) ? 'day' : 'week',
            $weekStart,
            $weekEnd,
            $groupIds,
            'Multi-pass generation (seed: '.($seed ?? 'random').')'
        );
    }

    /**
     * Получает группы.
     *
     * @param  array<int, mixed>  $groupIds
     * @return array<int, mixed>
     */
    private function getGroups(
        ScheduleGeneratorService $generator,
        array $groupIds,
    ): array {
        $reflection = new \ReflectionClass($generator);
        $method = $reflection->getMethod('getGroups');

        return $method->invoke($generator, $groupIds);
    }

    /**
     * Вызывает приватный метод generateWeeksIntoVersion.
     *
     * @param  array<int, mixed>  $groups
     * @return array{int, int}
     */
    private function callGenerateWeeksIntoVersion(
        ScheduleGeneratorService $generator,
        ScheduleVersion $version,
        Carbon $weekStart,
        Carbon $weekEnd,
        array $groups,
    ): array {
        $reflection = new \ReflectionClass($generator);
        $method = $reflection->getMethod('generateWeeksIntoVersion');

        return $method->invoke($generator, $version, $weekStart, $weekEnd, $groups);
    }

    /**
     * Финализирует версию.
     */
    private function finalizeVersion(
        ScheduleGeneratorService $generator,
        ScheduleVersion $version,
        int $totalLessons,
        int $conflicts,
    ): GenerationResult {
        $reflection = new \ReflectionClass($generator);
        $method = $reflection->getMethod('finalizeVersion');

        return $method->invoke($generator, $version, $totalLessons, $conflicts);
    }
}
