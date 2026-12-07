<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\DTOs\GenerationResult;
use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\ExamSchedule;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\GroupDayBuilding;
use App\Models\GroupStream;
use App\Models\Holiday;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\SportComplexSlot;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\Vacation;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ScheduleGeneratorService
{
    // ── Состояние сеанса генерации ─────────────────────────────────────────

    /** Физкультура (и выезд в спорткомплекс, и зал корпуса) допускается только на парах 1–4. */
    private const MAX_PE_PAIR = 4;

    private array $groupDayBuildings = [];

    private array $teacherDayBuildings = [];

    /**
     * Очные пары преподавателя за день: [teacher_id][date][номер пары] = id корпуса.
     * Нужны для переезда в обед (TeacherBuildingTransfer).
     *
     * @var array<int, array<string, array<int, int>>>
     */
    private array $teacherDaySlotBuildings = [];

    private ?TeacherBuildingTransfer $buildingTransfer = null;

    private int $budgetVersionId = 0;

    /**
     * Режим дня преподавателя: 'college' (очно) или 'distance' («д/о»). За день — один режим.
     *
     * @var array<int, array<string, string>>
     */
    private array $teacherDayMode = [];

    /** Режим планируемого сейчас дня группы: 'college' или 'distance'. */
    private string $currentDayMode = 'college';

    private array $teacherDayLessons = [];

    /** Кол-во занятий по дисциплине+типу за сеанс: [groupId][discId][typeCode] => count */
    private array $sessionDisciplineTypeHours = [];

    /** Кол-во занятий дисциплиной в текущей неделе группы: [groupId][discId] => count */
    private array $weekDisciplineCount = [];

    /** Последняя дата, когда дисциплина ставилась группе: [groupId][discId] => 'Y-m-d' */
    private array $disciplineLastDate = [];

    /**
     * Шаблон «стабильной недели»: [groupId][dayOfWeek] => [[discId, typeCode], ...]
     * Строится при первой неделе, повторяется в последующих.
     */
    private array $weekTemplate = [];

    /** true — идёт первая (шаблонная) неделя семестровой генерации */
    private bool $isTemplateWeek = false;

    /**
     * Шаблон недели (ручная расстановка): пары, которые ставятся строго в каждую неделю
     * периода (is_pinned) — генератор досоставляет только пустые места. Не сбрасывается в resetSession().
     *
     * @var array<int, array{group_id: int, day_of_week: int, lesson_number: int, subgroup_id: ?int, discipline_id: int, teacher_id: ?int, room_id: ?int, building_id: ?int}>
     */
    private array $pinnedTemplate = [];

    /**
     * Закреплённые пары дня группы: [groupId][Y-m-d] => ['slots' => [пары], 'building' => ?id, 'pe' => bool].
     *
     * @var array<int, array<string, array{slots: array<int, int>, building: ?int, pe: bool, discs: array<int, int>}>>
     */
    private array $pinnedDays = [];

    /** Недельное расписание спорткомплекса: [groupId] => SportComplexSlot. Лениво загружается. */
    private ?Collection $sportSchedule = null;

    /** Предупреждения сеанса (например, не поставленный параллельный преподаватель): [key => текст] */
    private array $generationWarnings = [];

    /** Кэш корпусов преподавателя: [teacherId => [buildingId, ...]]. Пусто = без ограничений. */
    private array $teacherBuildingIds = [];

    /** Кэш типов занятий за сеанс: code => id. */
    private array $lessonTypeIds = [];

    /** Кэш типов занятий за сеанс: id => code. */
    private array $lessonTypeCodesById = [];

    public function __construct(
        private readonly ConflictCheckerService $conflictChecker,
        private readonly HoursTrackingService $hoursTracking,
        private readonly SchedulingRuleResolver $rules,
        private readonly CustomRuleEvaluator $customRules,
    ) {}

    // ── Публичный API ──────────────────────────────────────────────────────

    /**
     * Шаблон недели: его пары ставятся строго (как есть) в каждую неделю периода, генератор
     * заполняет только пустые места. Пара шаблона пропускается (с предупреждением), если в
     * этот день праздник, практика или экзамен, преподаватель недоступен, ячейка занята
     * или часы дисциплины закончились.
     *
     * @param  array<int, array<string, mixed>>  $lessons
     */
    public function usePinnedTemplate(array $lessons): void
    {
        $this->pinnedTemplate = array_values($lessons);
    }

    public function generateForWeek(Carbon $weekStart, array $groupIds = []): GenerationResult
    {
        $weekStart = $weekStart->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);

        $this->resetSession();

        $version = $this->createVersion('week', $weekStart, $weekEnd, $groupIds);
        $groups = $this->getGroups($groupIds);

        [$totalLessons, $conflicts] = $this->generateWeeksIntoVersion($version, $weekStart, $weekEnd, $groups);

        return $this->finalizeVersion($version, $totalLessons, $conflicts);
    }

    public function generateForDay(Carbon $date, array $groupIds = []): GenerationResult
    {
        $this->resetSession();
        $day = $date->copy()->startOfDay();
        $version = $this->createVersion('day', $day, $day, $groupIds);
        $groups = $this->getGroups($groupIds);
        [$totalLessons, $conflicts] = $this->generateWeeksIntoVersion($version, $day, $day, $groups);

        return $this->finalizeVersion($version, $totalLessons, $conflicts);
    }

    public function generateForMonth(int $year, int $month, array $groupIds = []): GenerationResult
    {
        $monthStart = Carbon::create($year, $month, 1)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $this->resetSession();

        $version = $this->createVersion('month', $monthStart, $monthEnd, $groupIds);
        $groups = $this->getGroups($groupIds);

        $totalLessons = 0;
        $conflictsRaw = 0;

        $weekCursor = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
        while ($weekCursor->lessThanOrEqualTo($monthEnd)) {
            [$wLessons, $wConflicts] = $this->generateWeeksIntoVersion(
                $version, $weekCursor->copy(), $weekCursor->copy()->endOfWeek(Carbon::SUNDAY), $groups
            );
            $totalLessons += $wLessons;
            $conflictsRaw += $wConflicts;
            $weekCursor->addWeek();
        }

        return $this->finalizeVersion($version, $totalLessons, $conflictsRaw);
    }

    public function generateForSemester(int $semester, array $groupIds = []): GenerationResult
    {
        $academicYear = AcademicYear::where('is_current', true)->first();
        if (! $academicYear) {
            return GenerationResult::fail('Не найден текущий учебный год');
        }

        $baseStart = Carbon::parse($academicYear->date_start ?? now());

        $start = $semester === 1
            ? ($academicYear->first_semester_start ?? $academicYear->date_start)
            : ($academicYear->second_semester_start ?? $baseStart->copy()->addMonths(6)->toDateString());

        $end = $semester === 1
            ? ($academicYear->first_semester_end ?? $baseStart->copy()->addMonths(5)->toDateString())
            : ($academicYear->second_semester_end ?? $academicYear->date_end);

        if (! $start || ! $end) {
            return GenerationResult::fail('Не заданы даты семестра в учебном году');
        }

        $periodStart = Carbon::parse($start)->startOfDay();
        $periodEnd = Carbon::parse($end)->endOfDay();

        $this->resetSession();

        $version = $this->createVersion(
            'semester', $periodStart, $periodEnd, $groupIds,
            "Семестр {$semester} ({$periodStart->format('d.m.Y')} — {$periodEnd->format('d.m.Y')})"
        );
        $groups = $this->getGroups($groupIds);

        $totalLessons = 0;
        $conflictsRaw = 0;
        $weekCursor = $periodStart->copy()->startOfWeek(Carbon::MONDAY);
        $firstWeek = true;

        while ($weekCursor->lessThanOrEqualTo($periodEnd)) {
            // Первая неделя строит шаблон, последующие его повторяют
            $this->isTemplateWeek = $firstWeek;

            [$wLessons, $wConflicts] = $this->generateWeeksIntoVersion(
                $version, $weekCursor->copy(), $weekCursor->copy()->endOfWeek(Carbon::SUNDAY), $groups
            );
            $totalLessons += $wLessons;
            $conflictsRaw += $wConflicts;
            $weekCursor->addWeek();
            $firstWeek = false;
        }

        return $this->finalizeVersion($version, $totalLessons, $conflictsRaw);
    }

    // ── Ядро генерации ─────────────────────────────────────────────────────

    private function generateWeeksIntoVersion(ScheduleVersion $version, Carbon $weekStart, Carbon $weekEnd, array $groups): array
    {
        $this->budgetVersionId = $version->id;
        $weekStart = $weekStart->copy()->max($version->date_from)->startOfDay();
        $weekEnd = $weekEnd->copy()->min($version->date_to)->endOfDay();
        $totalLessons = 0;
        $conflicts = 0;

        // Занятость считаем только в этой версии (+ опубликованное расписание других групп),
        // а не по всем черновикам на те же даты. Снимается в finalizeVersion().
        ConflictCheckerService::scopeToVersion($version->id, collect($groups)->pluck('id')->all());

        // Пары шаблона недели — до генерации: их ячейки, преподаватели и кабинеты уже заняты.
        $totalLessons += $this->placePinnedLessons($version, $weekStart, $weekEnd, $groups);
        $totalLessons += app(GroupMinPairsEnforcer::class)->completePinnedDays($version->id);
        foreach ($this->pinnedDays as $groupId => $days) {
            foreach ($days as $date => $day) {
                $slots = ScheduleLesson::where('version_id', $version->id)->where('group_id', $groupId)
                    ->whereDate('date', $date)->where('status', '!=', 'cancelled')->pluck('lesson_number')->unique()->map(fn ($slot) => (int) $slot)->all();
                $this->pinnedDays[$groupId][$date]['slots'] = $slots;
            }
        }
        foreach ($version->lessons()->with('discipline', 'room.roomType')->whereNotNull('teacher_id')->where('status', '!=', 'cancelled')->get() as $lesson) {
            $date = $lesson->date->toDateString();
            $teacherId = (int) $lesson->teacher_id;
            $slots = $this->teacherDayLessons[$teacherId][$date] ?? [];
            $this->teacherDayLessons[$teacherId][$date] = array_values(array_unique([...$slots, $lesson->lesson_number]));
            $this->teacherDayMode[$teacherId][$date] = $lesson->is_distance ? 'distance' : 'college';
            if (! $lesson->is_distance && $lesson->building_id && ! $lesson->room?->roomType?->is_sport_complex) {
                $this->teacherDayBuildings[$teacherId][$date] = (int) $lesson->building_id;
                $this->teacherDaySlotBuildings[$teacherId][$date][$lesson->lesson_number] = (int) $lesson->building_id;
            }
        }
        // Сначала физкультура в спорткомплексе для всех групп (преподавателей физкультуры мало,
        // и если ставить её по ходу, первые группы «съедают» их пары). Дальше генератор ставит
        // остальные пары вокруг этих блоков.
        if ($this->rules->boolParam('sport_complex_day', 'pe_first', true)) {
            $totalLessons += $this->placeSportPEFirst($version, $weekStart, $weekEnd, $groups);
        }

        foreach ($groups as $group) {
            $this->weekDisciplineCount[$group->id] = [];
            foreach ($this->pinnedDays[$group->id] ?? [] as $pinnedDate => $pinnedDay) {
                if ($pinnedDate >= $weekStart->format('Y-m-d') && $pinnedDate <= $weekEnd->format('Y-m-d')) {
                    foreach ($pinnedDay['discs'] as $pinnedDisc) {
                        $this->weekDisciplineCount[$group->id][$pinnedDisc] = ($this->weekDisciplineCount[$group->id][$pinnedDisc] ?? 0) + 1;
                    }
                }
            }

            $workingDays = $group->getWorkingDays();
            $dailyQuotas = $this->distributeQuota($group->getWeeklyPairs(), count($workingDays), $group);

            $current = $weekStart->copy();

            while ($current->lessThanOrEqualTo($weekEnd)) {
                $dayOfWeek = SchoolCalendar::weekday($current);

                if ($this->isNonWorkingDay($current)) {
                    $current->addDay();

                    continue;
                }
                if ($group->isOnPractice($current)) {
                    $this->placePracticeMarker($group, $current, $version);
                    $current->addDay();

                    continue;
                }
                if (! in_array($dayOfWeek, $workingDays, true)) {
                    $current->addDay();

                    continue;
                }

                // Неделя экзаменационной сессии: ставим только назначенные экзамены
                // на их точные даты, обычные пары не генерируем.
                $calendarBlock = $group->getCalendarBlock($current);
                if ($calendarBlock && $calendarBlock->type === 'exam_session') {
                    $this->placeScheduledExams($group, $current, $version);
                    $current->addDay();

                    continue;
                }

                // Экзамен, назначенный на эту дату вне формального блока сессии —
                // ставим строго и больше ничего в этот день не генерируем.
                if ($this->placeScheduledExams($group, $current, $version)) {
                    $current->addDay();

                    continue;
                }

                $pairsCountToGenerate = PairSlotPlanner::quotaForWeekday((int) $dayOfWeek, $workingDays, $dailyQuotas,
                    $this->rules->intParam('pairs_per_day', 'base', 3, $group));
                $perDaySlots = $group->getAllowedLessonNumbersForDay($dayOfWeek);
                if (empty($perDaySlots)) {
                    $perDaySlots = $group->shift === 1
                        ? $this->rules->arrayParam('default_slots', 'shift1', [1, 2, 3, 4, 5], $group)
                        : $this->rules->arrayParam('default_slots', 'shift2', [3, 4, 5, 6, 7], $group);
                }

                // День выезда в спорткомплекс: физра стоит на отмеченных диспетчером
                // парах, а обычные пары примыкают к ним ВПЛОТНУЮ (без окон) — перед
                // блоком выезда или после него. Переезд приходится на обеденный разрыв.
                $sportPairs = $this->getSportPairsForGroupDay($group, $current);
                $isSportDay = ! empty($sportPairs) && $this->hasRemainingPE($group, $current);
                if ($isSportDay) {
                    $perDaySlots = PairSlotPlanner::sportComplexDaySlots($perDaySlots, $sportPairs, $pairsCountToGenerate);
                }

                if ($this->hasExamOnDay($group, $current, $version->id)) {
                    $current->addDay();

                    continue;
                }

                // Пары шаблона недели уже стоят: генератор добирает только остальные, вплотную к ним.
                $pinnedDay = $this->pinnedDays[$group->id][$current->format('Y-m-d')] ?? null;
                if ($pinnedDay) {
                    $pairsCountToGenerate = max(0, $pairsCountToGenerate - count($pinnedDay['slots']));
                    $perDaySlots = self::slotsAroundPinned($perDaySlots, $pinnedDay['slots'], $pairsCountToGenerate);
                    if ($pairsCountToGenerate === 0 || empty($perDaySlots)) {
                        $current->addDay();

                        continue;
                    }
                }

                // Шаблон для этого дня (если не первая неделя семестра)
                $templateForDay = (! $this->isTemplateWeek && ! empty($this->weekTemplate[$group->id][$dayOfWeek]))
                    ? $this->weekTemplate[$group->id][$dayOfWeek]
                    : null;

                // Группа весь день в одном корпусе. Пробуем корпуса по порядку
                // (основной первым) и берём первый, где день собирается полностью;
                // если ни в одном — корпус, где удалось поставить больше всего пар.
                $allDayLessons = [];
                $chosenDayBuilding = null;
                $candidateBuildings = $this->dayBuildingCandidates($group, $current, $isSportDay);
                // Корпус дня задали пары шаблона недели — остальные пары дня только там же.
                if (! empty($pinnedDay['building']) && ($pinnedBuilding = $this->cachedBuilding($pinnedDay['building']))) {
                    $candidateBuildings = [$pinnedBuilding];
                }
                $this->currentDayMode = 'college';
                foreach ($candidateBuildings as $candidateBuilding) {
                    $attemptLessons = $this->planGroupDayInBuilding(
                        $version, $group, $current, $candidateBuilding,
                        $perDaySlots, $pairsCountToGenerate, $templateForDay
                    );
                    if (count($attemptLessons) > count($allDayLessons)) {
                        $allDayLessons = $attemptLessons;
                        $chosenDayBuilding = $candidateBuilding;
                    }
                    if (count($allDayLessons) >= $pairsCountToGenerate) {
                        break;
                    }
                }

                // Очно не набирается даже минимум пар (нет аудиторий/преподавателей) — день «д/о».
                // Если минимум очно есть — день очный, недостающее добирается «д/о» в конце дня
                // при доработке (ScheduleRepairPipeline). В день физкультуры «д/о» здесь нет.
                $minPairs = $this->rules->isEnabled('group_min_lessons', $group)
                    ? max(1, $this->rules->intParam('group_min_lessons', 'min', 3, $group)) : 1;
                if (count($allDayLessons) < min($minPairs, $pairsCountToGenerate) && ! $isSportDay
                    && $this->rules->isEnabled('distance_fallback', $group) && ! empty($candidateBuildings)) {
                    $this->currentDayMode = 'distance';
                    $distanceSlots = $pinnedDay
                        ? array_values(array_filter($perDaySlots, fn ($slot) => $slot > max($pinnedDay['slots'])))
                        : $perDaySlots;
                    $distanceLessons = $this->planGroupDayInBuilding(
                        $version, $group, $current, $candidateBuildings[0],
                        $distanceSlots, min($pairsCountToGenerate, count($distanceSlots)), $templateForDay
                    );
                    if (count($distanceLessons) > count($allDayLessons)) {
                        $allDayLessons = $distanceLessons;
                        $chosenDayBuilding = $candidateBuildings[0];
                    }
                    $this->currentDayMode = 'college';
                }

                if (! empty($allDayLessons)) {
                    // Корпус дня — тот, в котором планировали (а не спорткомплекс выезда).
                    $dayBuildingId = $chosenDayBuilding?->id ?? $allDayLessons[0]['building_id'];
                    $this->groupDayBuildings[$group->id][$current->format('Y-m-d')] = $dayBuildingId;

                    $uniqueDiscs = collect($allDayLessons)->pluck('discipline_id')->filter()->unique();
                    foreach ($uniqueDiscs as $discId) {
                        $typeCode = collect($allDayLessons)->firstWhere('discipline_id', $discId)['lesson_type_code'] ?? 'lecture';
                        // Считаем пары (сдвоенная пара = 2), вторичные пары параллели не учитываем.
                        $pairsOfDiscipline = collect($allDayLessons)
                            ->where('discipline_id', $discId)
                            ->reject(fn ($l) => ! empty($l['is_parallel_secondary']))
                            ->count();
                        $this->sessionDisciplineTypeHours[$group->id][$discId][$typeCode] =
                            ($this->sessionDisciplineTypeHours[$group->id][$discId][$typeCode] ?? 0) + max(1, $pairsOfDiscipline);
                        $this->weekDisciplineCount[$group->id][$discId] =
                            ($this->weekDisciplineCount[$group->id][$discId] ?? 0) + 1;
                        $this->disciplineLastDate[$group->id][$discId] = $current->format('Y-m-d');

                        // Записываем шаблон первой недели семестра
                        if ($this->isTemplateWeek) {
                            $this->weekTemplate[$group->id][$dayOfWeek][] = ['discId' => $discId, 'typeCode' => $typeCode];
                        }
                    }

                    foreach ($allDayLessons as $lessonData) {
                        $data = $lessonData;
                        unset($data['lesson_type_code']); // служебное поле, не в БД

                        ScheduleLesson::create(array_merge($data, [
                            'version_id' => $version->id,
                            'date' => $current->toDateString(),
                            'group_id' => $group->id,
                            'is_auto_generated' => true,
                            'status' => 'draft',
                        ]));
                        $totalLessons++;
                        if ($lessonData['teacher_id'] ?? null) {
                            $this->teacherDayMode[$lessonData['teacher_id']][$current->format('Y-m-d')] = ! empty($lessonData['is_distance']) ? 'distance' : 'college';
                        }
                        if (empty($lessonData['is_distance'])) {
                            $this->teacherDayBuildings[$lessonData['teacher_id']][$current->format('Y-m-d')] = $lessonData['building_id'];
                            $this->teacherDaySlotBuildings[$lessonData['teacher_id']][$current->format('Y-m-d')][(int) $lessonData['lesson_number']] = (int) $lessonData['building_id'];
                        }
                        $this->teacherDayLessons[$lessonData['teacher_id']][$current->format('Y-m-d')][] = $lessonData['lesson_number'];
                    }

                    // Распространяем лекции на другие группы потока
                    $this->propagateStreamLessons($version, $group->id, $allDayLessons, $current);

                    $dayConflict = $pairsCountToGenerate - count($allDayLessons);
                    if ($dayConflict > 0) {
                        $conflicts += $dayConflict;
                    }
                } else {
                    $conflicts += $pairsCountToGenerate;
                }

                $current->addDay();
            }
        }

        return [$totalLessons, $conflicts];
    }

    /** @var array<string, float> */
    private array $semesterProgressCache = [];

    /** @var array<int, Building|null> */
    private array $buildingCache = [];

    /** @var array<string, Collection<int, CurriculumDiscipline>> */
    private array $disciplineListCache = [];

    /** @var array<int, Group|null> */
    private array $groupCache = [];

    /** @var array<int, array<int, int>> [teacherId][roomId] => priority */
    private array $teacherRoomPriorityCache = [];

    /** @var array<string, mixed> */
    private array $assignmentCache = [];

    private function cachedBuilding(int|string|null $id): ?Building
    {
        if (! $id) {
            return null;
        }

        return array_key_exists((int) $id, $this->buildingCache)
            ? $this->buildingCache[(int) $id]
            : ($this->buildingCache[(int) $id] = Building::find($id));
    }

    private function cachedGroup(int $id): ?Group
    {
        return array_key_exists($id, $this->groupCache)
            ? $this->groupCache[$id]
            : ($this->groupCache[$id] = Group::with('academicYear')->find($id));
    }

    /** @return array<int, int> [roomId] => priority */
    private function teacherRoomPriorities(Teacher $teacher): array
    {
        return $this->teacherRoomPriorityCache[$teacher->id] ??= $teacher->rooms()->pluck('priority', 'room_id')
            ->map(fn ($p) => (int) $p)->all();
    }

    /** Назначение учебного плана группе на дату — кэш на неделю (меняется только по курсу/году). */
    private function cachedAssignment(Group $group, ?Carbon $date): mixed
    {
        $key = $group->id.'-'.($date ? $date->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d') : 'now');
        if (! array_key_exists($key, $this->assignmentCache)) {
            $this->assignmentCache[$key] = $group->getCurriculumAssignmentForDate($date);
        }

        return $this->assignmentCache[$key];
    }

    /** @var array<string, int> */
    private array $disciplineHoursCache = [];

    /** @var array<string, array<int, int>> */
    private array $disciplineTeachersCache = [];

    /**
     * Доля семестра, прошедшая к концу недели даты (0..1]. Нечётный семестр — первое
     * полугодие учебного года, чётный — второе.
     */
    private function semesterProgress(Carbon $date, int $semesterNumber): float
    {
        $key = $date->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d').'-'.($semesterNumber % 2);
        if (isset($this->semesterProgressCache[$key])) {
            return $this->semesterProgressCache[$key];
        }

        $year = AcademicYear::whereDate('date_start', '<=', $date->toDateString())
            ->whereDate('date_end', '>=', $date->toDateString())
            ->first() ?? AcademicYear::where('is_current', true)->first();
        $isFirstHalf = $semesterNumber % 2 === 1;
        $start = $year ? Carbon::parse($isFirstHalf ? ($year->first_semester_start ?? $year->date_start) : ($year->second_semester_start ?? $year->date_start)) : null;
        $end = $year ? Carbon::parse($isFirstHalf ? ($year->first_semester_end ?? $year->date_end) : ($year->second_semester_end ?? $year->date_end)) : null;

        if (! $start || ! $end || $end->lessThanOrEqualTo($start)) {
            return $this->semesterProgressCache[$key] = 1.0;
        }

        $totalWeeks = max(1, (int) ceil(($start->diffInDays($end) + 1) / 7));
        $elapsedWeeks = (int) floor($start->diffInDays($date->copy()->endOfWeek(Carbon::SUNDAY), false) / 7) + 1;

        return $this->semesterProgressCache[$key] = min(1.0, max(1 / $totalWeeks, $elapsedWeeks / $totalWeeks));
    }

    /** Контактные часы дисциплины в семестре (лекции + практики + лабораторные). */
    private function disciplineSemesterHours(int $disciplineId, int $semesterNumber): int
    {
        $key = $disciplineId.'-'.$semesterNumber;
        if (! isset($this->disciplineHoursCache[$key])) {
            $sem = CurriculumSemester::where('discipline_id', $disciplineId)->where('semester_number', $semesterNumber)->first();
            $this->disciplineHoursCache[$key] = $sem ? (int) ($sem->hours_lecture + $sem->hours_practice + $sem->hours_lab) : 0;
        }

        return $this->disciplineHoursCache[$key];
    }

    /** @var array<int, Teacher|null> */
    private array $preferenceTeachers = [];

    /** Штраф пожеланий преподавателя за пару (0 — пожеланий нет). */
    private function teacherPreferencePenalty(int $teacherId, int $dayOfWeek, int $slot): int
    {
        $teacher = $this->preferenceTeachers[$teacherId] ??= Teacher::find($teacherId);

        return $teacher ? $teacher->preferencePenalty($dayOfWeek, $slot) : 0;
    }

    /** @return array<int, int> Преподаватели, назначенные группе на дисциплину. */
    private function disciplineTeacherIds(int $groupId, int $disciplineId): array
    {
        $key = $groupId.'-'.$disciplineId;

        return $this->disciplineTeachersCache[$key] ??= TeacherDiscipline::where('discipline_id', $disciplineId)
            ->where(fn ($q) => $q->where('group_id', $groupId)->orWhereNull('group_id'))
            ->pluck('teacher_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Превысит ли ещё одна пара недельный лимит часов преподавателя (max_hours_per_week).
     * Пара = 2 академических часа. Учитываются уже поставленные в этом сеансе пары
     * за ту же неделю (пн–вс) и ещё не сохранённые пары текущего дня ($pendingPairs).
     */
    private function exceedsWeeklyHours(Teacher $teacher, Carbon $date, int $pendingPairs = 0): bool
    {
        $maxHours = (int) ($teacher->max_hours_per_week ?: 0);
        if ($maxHours <= 0) {
            return false;
        }

        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY);
        $pairs = $pendingPairs;
        for ($d = 0; $d < 7; $d++) {
            $pairs += count($this->teacherDayLessons[$teacher->id][$weekStart->copy()->addDays($d)->format('Y-m-d')] ?? []);
        }

        return ($pairs + 1) * 2 > $maxHours;
    }

    /**
     * Планирует день группы целиком в одном корпусе (без переходов между корпусами).
     *
     * @param  array<int, int>  $perDaySlots
     * @param  array<int, array<string, mixed>>|null  $templateForDay
     * @return array<int, array<string, mixed>>
     */
    private function planGroupDayInBuilding(
        ScheduleVersion $version,
        Group $group,
        Carbon $current,
        Building $dayBuilding,
        array $perDaySlots,
        int $pairsCountToGenerate,
        ?array $templateForDay,
    ): array {
        $allDayLessons = [];
        $usedDayDisciplines = [];
        $dayUsedTeachers = [];
        $teacherPlannedSlots = [];
        $remainingSlots = $perDaySlots;
        $remainingTarget = $pairsCountToGenerate;

        while ($remainingTarget > 0 && ! empty($remainingSlots)) {
            $isFirstWindow = empty($allDayLessons);
            $templateHint = $templateForDay ? array_shift($templateForDay) : null;

            $windowData = $this->findBestStrictWindow(
                $version, $group, $current, array_values($remainingSlots),
                $remainingTarget, $usedDayDisciplines, $dayUsedTeachers,
                $teacherPlannedSlots,
                anchorStart: ! $isFirstWindow,
                templateHint: $templateHint,
                lockedBuilding: $dayBuilding,
            );

            if (empty($windowData['lessons'])) {
                // Backtracking: попробуем с перемешанным порядком слотов
                $shuffled = $remainingSlots;
                shuffle($shuffled);
                $windowData = $this->findBestStrictWindow(
                    $version, $group, $current, array_values($shuffled),
                    $remainingTarget, $usedDayDisciplines, $dayUsedTeachers,
                    $teacherPlannedSlots,
                    anchorStart: false,
                    templateHint: null,
                    lockedBuilding: $dayBuilding,
                );

                if (empty($windowData['lessons'])) {
                    break;
                }
            }

            if (! empty($windowData['lessons']) && isset($windowData['building'])) {
                $dayBuilding = $windowData['building'];
            }

            foreach ($windowData['lessons'] as $ld) {
                if (isset($ld['sub_lessons'])) {
                    // Несколько уроков на одном слоте (подгруппы/параллель):
                    // первый — основной, остальные помечаем вторичными,
                    // чтобы часы группы по дисциплине не задваивались.
                    foreach ($ld['sub_lessons'] as $subIndex => $sub) {
                        $sub['is_parallel_secondary'] = $subIndex > 0;
                        $allDayLessons[] = $sub;
                        $teacherPlannedSlots[$sub['teacher_id']][] = $sub['lesson_number'];
                    }
                } else {
                    $allDayLessons[] = $ld;
                    $teacherPlannedSlots[$ld['teacher_id']][] = $ld['lesson_number'];
                }
            }
            $remainingSlots = array_values(array_diff($remainingSlots, $windowData['slots']));
            $remainingTarget -= count($windowData['lessons']);

            if ($windowData['is_exam'] ?? false) {
                break;
            }
        }

        $accepted = [];
        foreach (collect($allDayLessons)->groupBy('lesson_number')->sortKeys() as $unit) {
            $candidate = array_merge($accepted, $unit->all());
            if (! app(ScheduleBudgetService::class)->allowsBlock($version->id, $group, $current, $candidate)) {
                continue;
            }
            $accepted = $candidate;
        }

        return $accepted;
    }

    /**
     * Корпуса-кандидаты на день группы. Если диспетчер закрепил корпус на дату
     * или стратегия — чередование, корпус один; при «основном корпусе» —
     * все разрешённые группе корпуса, основной первым.
     *
     * @return array<int, Building>
     */
    private function dayBuildingCandidates(Group $group, Carbon $date, bool $sportDay = false): array
    {
        $candidates = $this->dayBuildingCandidatesBase($group, $date);
        if (! $sportDay) {
            return $candidates;
        }

        // День выезда в спорткомплекс: остальные пары — только в корпусе, откуда
        // удобно ехать (правило sport_complex_day.companion_buildings, напр. Нестерова).
        $companions = $this->rules->sportCompanionBuildingIds($group);
        if (empty($companions)) {
            return $candidates;
        }
        $filtered = array_values(array_filter($candidates, fn (Building $b) => in_array($b->id, $companions, true)));
        if (! empty($filtered)) {
            return $filtered;
        }
        foreach ($this->allowedBuildingIds($group) as $buildingId) {
            if (in_array((int) $buildingId, $companions, true) && ($building = $this->cachedBuilding($buildingId))) {
                return [$building];
            }
        }

        return $candidates;
    }

    /**
     * @return array<int, Building>
     */
    private function dayBuildingCandidatesBase(Group $group, Carbon $date): array
    {
        // У группы в этот день уже есть пары (например, лекция потока) — только тот корпус.
        $alreadyDayBuildingId = $this->groupDayBuildings[$group->id][$date->format('Y-m-d')] ?? null;
        if ($alreadyDayBuildingId && ($building = $this->cachedBuilding($alreadyDayBuildingId))) {
            return [$building];
        }

        $hasFixedDay = GroupDayBuilding::where('group_id', $group->id)
            ->whereDate('date', $date->toDateString())
            ->whereNotNull('building_id')
            ->exists();
        $strategy = $this->rules->param('building_rotation', 'strategy', 'by_weekday', $group);

        if ($hasFixedDay || $strategy !== 'primary_only') {
            $building = $this->pickBuildingForGroupDay($group, $date) ?? Building::where('is_active', true)->first();

            return $building ? [$building] : [];
        }

        $buildings = [];
        foreach ($this->allowedBuildingIds($group) as $buildingId) {
            $building = $this->cachedBuilding($buildingId);
            if ($building) {
                $buildings[] = $building;
            }
        }

        return $buildings ?: array_filter([Building::where('is_active', true)->first()]);
    }

    /**
     * Свободные пары дня вокруг закреплённых: только те, что ближе $need пар к блоку шаблона
     * (и пропуски внутри него) — чтобы добор шёл вплотную, без окон.
     *
     * @param  array<int, int>  $allowed
     * @param  array<int, int>  $pinned
     * @return array<int, int>
     */
    public static function slotsAroundPinned(array $allowed, array $pinned, int $need): array
    {
        if (empty($pinned)) {
            return array_values($allowed);
        }
        $from = min($pinned) - $need;
        $to = max($pinned) + $need;
        $free = array_values(array_filter(array_map('intval', $allowed), fn (int $slot) => ! in_array($slot, $pinned, true) && $slot >= $from && $slot <= $to));
        sort($free);

        return $free;
    }

    /**
     * Ставит пары шаблона недели в неделю версии (is_pinned, не автоматические). Пропускает —
     * молча — выходные, праздники, практику и экзамены группы; с предупреждением — если
     * преподаватель недоступен или занят, ячейка группы занята, нет свободного кабинета,
     * часы дисциплины закончились.
     *
     * @param  array<int, Group>  $groups
     */
    private function placePinnedLessons(ScheduleVersion $version, Carbon $weekStart, Carbon $weekEnd, array $groups): int
    {
        if (empty($this->pinnedTemplate)) {
            return 0;
        }
        $groupsById = collect($groups)->keyBy('id');
        $units = [];
        foreach ($this->pinnedTemplate as $row) {
            if ($groupsById->has((int) $row['group_id'])) {
                $units[$row['group_id'].'|'.$row['day_of_week'].'|'.$row['lesson_number']][] = $row;
            }
        }
        ksort($units, SORT_NATURAL);
        $dayNames = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
        $placed = 0;

        // Период может быть и больше недели (MultiPass на месяц/семестр) — шаблон в каждую неделю.
        $cells = [];
        for ($monday = $weekStart->copy()->startOfWeek(Carbon::MONDAY); $monday->lte($weekEnd); $monday->addWeek()) {
            foreach ($units as $key => $rows) {
                $cells[] = [$monday->copy(), $key, $rows];
            }
        }

        // Физкультура — первой и по очереди: если у преподавателя на паре две группы («через неделю»),
        // раньше ставится та, что сильнее отстаёт по часам (при равенстве — чередование по неделям).
        $peDisciplines = CurriculumDiscipline::whereIn('id', collect($this->pinnedTemplate)->pluck('discipline_id')->unique())
            ->where('category', 'pe')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $order = [];
        foreach ($cells as $i => [$monday, $key, $rows]) {
            [$groupId, $dow] = array_map('intval', explode('|', (string) $key));
            $isPe = in_array((int) $rows[0]['discipline_id'], $peDisciplines, true);
            $deficit = 0.0;
            if ($isPe && ($group = $groupsById[$groupId] ?? null)) {
                $date = $monday->copy()->addDays($dow - 1);
                $semester = $group->getCurrentSemester($date);
                $total = $this->disciplineSemesterHours((int) $rows[0]['discipline_id'], $semester);
                $discipline = CurriculumDiscipline::find((int) $rows[0]['discipline_id']);
                $remaining = $discipline ? $this->hoursTracking->getRemainingHoursByIds($group->id, $discipline->id, $group->getCurrentSemester($date)) : 0;
                $deficit = $total > 0 ? $total * $this->semesterProgress($date, $semester) - ($total - $remaining) : 0;
            }
            $order[$i] = [$monday->format('Y-m-d'), $isPe ? 0 : 1, $isPe ? -round($deficit, 1) : 0, $isPe ? crc32($groupId.'|'.$monday->format('oW')) : 0, $i];
        }
        uksort($cells, fn ($a, $b) => $order[$a] <=> $order[$b]);
        $peTaken = [];

        foreach ($cells as [$monday, $key, $rows]) {
            [$groupId, $dow, $slot] = array_map('intval', explode('|', (string) $key));
            $group = $groupsById[$groupId];
            $date = $monday->copy()->addDays($dow - 1);
            $dateStr = $date->format('Y-m-d');
            if ($date->lt($weekStart->copy()->startOfDay()) || $date->gt($weekEnd) || $this->isNonWorkingDay($date)) {
                continue;
            }
            $dayOff = match (true) {
                $group->isOnPractice($date) => 'практика',
                $group->getCalendarBlock($date)?->type === 'exam_session' || $this->hasExamOnDay($group, $date, $version->id)
                    || ExamSchedule::whereDate('exam_date', $dateStr)->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', $groupId))->exists() => 'экзамены',
                default => null,
            };
            if ($dayOff) {
                // Одна строка на группу и причину — без перечисления каждой пары.
                $this->generationWarnings["pinoff|{$groupId}|{$dayOff}"] = "Шаблон недели: {$group->name} — {$dayOff}, в эти дни пары шаблона не ставились";

                continue;
            }
            $discipline = CurriculumDiscipline::find((int) $rows[0]['discipline_id']);
            if (! $discipline) {
                continue;
            }
            $label = "Шаблон недели: {$group->name}, {$dayNames[$dow]} {$date->format('d.m')}, {$slot} пара ({$discipline->display_short_name})";
            $skip = function (string $why) use ($label, $groupId, $dateStr, $slot): void {
                $this->generationWarnings["pin|{$groupId}|{$dateStr}|{$slot}"] = "{$label} не поставлена: {$why}";
            };

            $isPe = $discipline->category === 'pe';
            if ($isPe && ! $this->hasRemainingPE($group, $date)) {
                // По графику физкультура на этой неделе не нужна (группа идёт с опережением) —
                // это нормально при чередовании «через неделю», без предупреждения.
                $skip($this->remainingPairsToday($group, $discipline->id, $date, 0) < 1
                    ? 'часы физкультуры по плану закончились'
                    : 'по темпу прохождения семестра физкультура на этой неделе не требуется');

                continue;
            }
            if (! $isPe && $this->remainingPairsToday($group, $discipline->id, $date, 0) < 1) {
                $skip('часы дисциплины по плану закончились');

                continue;
            }
            // Чередование: этот блок физкультуры другой группы у преподавателя уже стоит на этой неделе.
            $peTeacherId = $isPe ? (int) ($rows[0]['teacher_id'] ?? 0) : 0;
            if ($isPe && $peTeacherId && isset($peTaken[$peTeacherId.'|'.$dateStr.'|'.$slot]) && $peTaken[$peTeacherId.'|'.$dateStr.'|'.$slot] !== $groupId) {
                $other = $groupsById[$peTaken[$peTeacherId.'|'.$dateStr.'|'.$slot]]->name ?? '';
                $this->generationWarnings["pealt|{$groupId}|{$monday->format('oW')}"] = "Физкультура {$group->name}: на этой неделе её пару занимает {$other} (чередование «через неделю»)";

                continue;
            }
            if ($this->conflictChecker->checkGroupConflict($groupId, $dateStr, $slot)) {
                $skip('у группы в эту пару уже стоит занятие');

                continue;
            }

            $problem = null;
            $prepared = [];
            foreach ($rows as $row) {
                $teacherId = $row['teacher_id'] ? (int) $row['teacher_id'] : null;
                $teacher = $teacherId ? Teacher::find($teacherId) : null;
                if (! $teacher || ! app(ScheduleBudgetService::class)->canAdd($version->id, $group, $discipline->id, $teacher, $date)) {
                    $problem = 'нет активного назначения преподавателя или исчерпан остаток часов/недельная нагрузка';
                    break;
                }
                $roomId = $row['room_id'] ? (int) $row['room_id'] : null;
                $sportRoom = $roomId && Room::whereKey($roomId)->whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true)->orWhere('name', 'like', '%Спорт%'))->exists();
                if ($teacher && ! $teacher->isAvailableOn($date, $slot)) {
                    $problem = ($teacher->short_name ?: $teacher->last_name).' в этот день или пару не работает или отсутствует';
                    break;
                }
                // «Корпус по дням»: в этот день преподаватель работает только в своих корпусах дня.
                $rowBuilding = (int) ($row['building_id'] ?: ($roomId ? Room::whereKey($roomId)->value('building_id') : 0));
                if ($teacher && $rowBuilding && TeacherDayRules::hasDayBuildings($teacher->id, SchoolCalendar::weekday($date))
                    && ! in_array($rowBuilding, TeacherDayRules::allowedBuildings($teacher->id, SchoolCalendar::weekday($date)), true)) {
                    $problem = ($teacher->short_name ?: $teacher->last_name).' в этот день работает только в «'
                        .Building::whereIn('id', TeacherDayRules::allowedBuildings($teacher->id, SchoolCalendar::weekday($date)))->pluck('name')->implode('», «').'» (Корпус по дням)';
                    break;
                }
                if ($teacherId && $this->conflictChecker->checkTeacherConflict($teacherId, $dateStr, $slot)) {
                    $problem = ($teacher?->short_name ?: 'преподаватель').' в эту пару занят';
                    break;
                }
                if ($roomId && $this->conflictChecker->checkRoomConflict($roomId, $dateStr, $slot)) {
                    // Кабинет занят — другой свободный того же корпуса (зал — другой зал).
                    $buildingId = (int) ($row['building_id'] ?: Room::whereKey($roomId)->value('building_id'));
                    $taken = array_column($prepared, 'room_id');
                    $sportType = fn ($q) => $q->where('is_sport_complex', true)->orWhere('name', 'like', '%Спорт%');
                    $roomId = Room::where('building_id', $buildingId)->where('is_active', true)->whereNotIn('id', $taken)
                        ->when($sportRoom, fn ($q) => $q->whereHas('roomType', $sportType), fn ($q) => $q->whereDoesntHave('roomType', $sportType))
                        ->orderBy('sort_order')->get(['id'])
                        ->first(fn (Room $r) => ! $this->conflictChecker->checkRoomConflict($r->id, $dateStr, $slot))?->id;
                    if (! $roomId) {
                        $problem = 'кабинет занят, свободного в корпусе нет';
                        break;
                    }
                }
                $prepared[] = ['row' => $row, 'teacher_id' => $teacherId, 'room_id' => $roomId, 'sport' => $sportRoom,
                    'building_id' => (int) ($row['building_id'] ?: ($roomId ? Room::whereKey($roomId)->value('building_id') : 0)) ?: null];
            }
            if ($problem) {
                $skip($problem);

                continue;
            }

            $semester = $group->getCurrentSemester($date);
            $typeCode = $isPe ? 'practice' : ($this->pickLessonTypeForDiscipline($groupId, $discipline->id, $semester) ?? 'lecture');
            try {
                DB::transaction(function () use ($prepared, $version, $dateStr, $slot, $group, $groupId, $discipline, $typeCode): void {
                    foreach ($prepared as $i => $p) {
                        ScheduleLesson::create([
                            'version_id' => $version->id, 'date' => $dateStr, 'lesson_number' => $slot, 'shift' => $group->shift,
                            'group_id' => $groupId, 'subgroup_id' => $p['row']['subgroup_id'] ?? null, 'is_parallel_secondary' => $i > 0,
                            'discipline_id' => $discipline->id, 'lesson_type_id' => $this->getLessonTypeId($typeCode),
                            'teacher_id' => $p['teacher_id'], 'room_id' => $p['room_id'], 'building_id' => $p['building_id'],
                            'is_distance' => false, 'is_pinned' => true, 'is_auto_generated' => false, 'status' => 'draft',
                        ]);
                    }
                });
            } catch (QueryException) {
                $skip('ячейка, преподаватель или кабинет уже заняты');

                continue;
            }
            if ($isPe && $peTeacherId) {
                $peTaken[$peTeacherId.'|'.$dateStr.'|'.$slot] = $groupId;
            }
            foreach ($prepared as $p) {
                $placed++;
                if ($p['teacher_id']) {
                    $this->teacherDayLessons[$p['teacher_id']][$dateStr][] = $slot;
                    $this->teacherDayMode[$p['teacher_id']][$dateStr] = 'college';
                    if ($p['building_id']) {
                        $this->teacherDayBuildings[$p['teacher_id']][$dateStr] = $p['building_id'];
                        $this->teacherDaySlotBuildings[$p['teacher_id']][$dateStr][$slot] = $p['building_id'];
                    }
                }
            }
            $this->sessionDisciplineTypeHours[$groupId][$discipline->id][$typeCode] = ($this->sessionDisciplineTypeHours[$groupId][$discipline->id][$typeCode] ?? 0) + 1;
            $this->disciplineLastDate[$groupId][$discipline->id] = $dateStr;
            $day = $this->pinnedDays[$groupId][$dateStr] ?? ['slots' => [], 'building' => null, 'pe' => false, 'discs' => []];
            $day['slots'][] = $slot;
            $day['pe'] = $day['pe'] || $isPe;
            $day['discs'] = array_values(array_unique([...$day['discs'], $discipline->id]));
            $firstCollege = collect($prepared)->first(fn ($p) => ! $p['sport'] && $p['building_id']);
            if ($firstCollege && ! $day['building']) {
                $day['building'] = $firstCollege['building_id'];
                $this->groupDayBuildings[$groupId][$dateStr] = $firstCollege['building_id'];
            }
            $this->pinnedDays[$groupId][$dateStr] = $day;
        }

        return $placed;
    }

    /**
     * «Сначала физкультура»: выезды в спорткомплекс по его расписанию для всех групп недели —
     * до остальных пар. Первыми идут группы, которые сильнее отстают от графика по физкультуре
     * (при равенстве — по очереди, разной в разные недели, чтобы при нехватке преподавателей
     * группы чередовались). Преподаватель: на паре одна группа, в этот день — без пар в другом
     * корпусе. Поставленные блоки закрепляются (как пары шаблона) — доработка их не двигает.
     *
     * @param  array<int, Group>  $groups
     */
    private function placeSportPEFirst(ScheduleVersion $version, Carbon $weekStart, Carbon $weekEnd, array $groups): int
    {
        if ($this->getSportSchedule()->isEmpty()) {
            return 0;
        }
        $sportRooms = Room::whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true))->where('is_active', true)->orderBy('sort_order')->get();
        if ($sportRooms->isEmpty()) {
            return 0;
        }
        $dayNames = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
        $typeId = $this->lessonTypeId('practice', 2);
        $placed = 0;

        // Кандидаты: группа × день выезда этой недели. Группы, чья физкультура задана в шаблоне
        // недели, здесь не трогаем — её уже поставил (или по чередованию пропустил) шаблон.
        $sportRoomIds = $sportRooms->pluck('id')->map(fn ($id) => (int) $id)->all();
        $templateGroups = [];
        foreach ($this->pinnedTemplate as $row) {
            if (! empty($row['room_id']) && in_array((int) $row['room_id'], $sportRoomIds, true)) {
                $templateGroups[(int) $row['group_id']] = true;
            }
        }
        $candidates = [];
        foreach ($groups as $group) {
            if (! $this->getSportSchedule()->has($group->id) || isset($templateGroups[$group->id])) {
                continue;
            }
            for ($date = $weekStart->copy()->startOfDay(); $date->lte($weekEnd); $date->addDay()) {
                $dateStr = $date->format('Y-m-d');
                if (! empty($this->pinnedDays[$group->id][$dateStr]['pe']) || $this->isNonWorkingDay($date)
                    || ! in_array(SchoolCalendar::weekday($date), array_map('intval', $group->getWorkingDays()), true)) {
                    continue;
                }
                $pairs = $this->getSportPairsForGroupDay($group, $date);
                if (! $pairs || $this->groupOnPracticeOrExam($group, $date, $version->id) || ! $this->hasRemainingPE($group, $date)) {
                    continue;
                }
                $pe = $this->findPEDiscipline($group, $date);
                $semester = $group->getCurrentSemester($date);
                $total = $pe ? $this->disciplineSemesterHours($pe->id, $semester) : 0;
                $remaining = $pe ? $this->hoursTracking->getRemainingHoursByIds($group->id, $pe->id, $group->getCurrentSemester($date)) : 0;
                $deficit = $total > 0 ? $total * $this->semesterProgress($date, $semester) - ($total - $remaining) : 0;
                $candidates[] = ['group' => $group, 'date' => $date->copy(), 'pairs' => $pairs, 'pe' => $pe,
                    'order' => [-round($deficit, 1), crc32($group->id.'|'.$weekStart->format('oW'))]];
            }
        }
        usort($candidates, fn ($a, $b) => $a['order'] <=> $b['order']);

        $sportBuildingIds = $sportRooms->pluck('building_id')->unique()->map(fn ($id) => (int) $id)->all();
        $peDone = [];
        foreach ($candidates as $c) {
            /** @var Group $group */
            $group = $c['group'];
            $date = $c['date'];
            $dateStr = $date->format('Y-m-d');
            $pairs = $c['pairs'];
            if (! $c['pe'] || isset($peDone[$group->id]) || ! $this->hasRemainingPE($group, $date)) {
                continue;
            }
            if (collect($pairs)->contains(fn ($p) => $this->conflictChecker->checkGroupConflict($group->id, $dateStr, $p))) {
                continue;
            }
            $room = $sportRooms->first(fn (Room $r) => collect($pairs)->every(fn ($p) => ! $this->conflictChecker->checkRoomConflict($r->id, $dateStr, $p)));
            $teacher = $room ? $this->sportPETeacher($c['pe']->id, $group, $date, $pairs, $sportBuildingIds, $version->id) : null;
            if (! $room || ! $teacher || ! app(ScheduleBudgetService::class)->canAdd($version->id, $group, $c['pe']->id, $teacher, $date, count($pairs))) {
                $this->generationWarnings["pefirst|{$group->id}|{$dateStr}"] = "Физкультура: {$group->name}, {$dayNames[$date->dayOfWeekIso]} {$date->format('d.m')} — "
                    .(! $room ? 'все залы спорткомплекса заняты' : 'преподаватель физкультуры занят другой группой или в этот день в другом корпусе');

                continue;
            }
            try {
                DB::transaction(function () use ($pairs, $version, $dateStr, $group, $c, $typeId, $teacher, $room): void {
                    foreach ($pairs as $slot) {
                        ScheduleLesson::create([
                            'version_id' => $version->id, 'date' => $dateStr, 'lesson_number' => $slot, 'shift' => $group->shift,
                            'group_id' => $group->id, 'discipline_id' => $c['pe']->id, 'lesson_type_id' => $typeId,
                            'teacher_id' => $teacher->id, 'room_id' => $room->id, 'building_id' => $room->building_id,
                            'is_distance' => false, 'is_pinned' => true, 'is_auto_generated' => true, 'status' => 'draft',
                        ]);
                    }
                });
            } catch (QueryException) {
                continue;
            }
            $placed += count($pairs);
            $peDone[$group->id] = true;
            foreach ($pairs as $slot) {
                $this->teacherDayLessons[$teacher->id][$dateStr][] = $slot;
                $this->teacherDaySlotBuildings[$teacher->id][$dateStr][$slot] = (int) $room->building_id;
            }
            $this->teacherDayMode[$teacher->id][$dateStr] = 'college';
            $this->teacherDayBuildings[$teacher->id][$dateStr] = (int) $room->building_id;
            $this->sessionDisciplineTypeHours[$group->id][$c['pe']->id]['practice'] = ($this->sessionDisciplineTypeHours[$group->id][$c['pe']->id]['practice'] ?? 0) + count($pairs);
            $this->disciplineLastDate[$group->id][$c['pe']->id] = $dateStr;
            $day = $this->pinnedDays[$group->id][$dateStr] ?? ['slots' => [], 'building' => null, 'pe' => false, 'discs' => []];
            $day['slots'] = array_values(array_unique([...$day['slots'], ...$pairs]));
            $day['pe'] = true;
            $day['discs'] = array_values(array_unique([...$day['discs'], $c['pe']->id]));
            $this->pinnedDays[$group->id][$dateStr] = $day;
        }

        return $placed;
    }

    /**
     * Преподаватель физкультуры группы, свободный на всех парах блока, работающий в этот день
     * и без пар в другом корпусе в этот день (спорткомплекс — один корпус).
     *
     * @param  array<int, int>  $pairs
     * @param  array<int, int>  $sportBuildingIds
     */
    private function sportPETeacher(int $disciplineId, Group $group, Carbon $date, array $pairs, array $sportBuildingIds, int $versionId): ?Teacher
    {
        $dateStr = $date->format('Y-m-d');
        $semester = $group->getCurrentSemester($date);
        $teacherIds = TeacherDisciplineSemester::whereHas('teacherDiscipline', fn ($q) => $q->where('discipline_id', $disciplineId)
            ->where(fn ($q2) => $q2->where('group_id', $group->id)->orWhereNull('group_id')))
            ->whereHas('curriculumSemester', fn ($q) => $q->where('semester_number', $semester))
            ->where('is_active', true)->orderBy('sort_order')->with('teacherDiscipline')->get()
            ->pluck('teacherDiscipline.teacher_id')->filter()->unique()->values();
        if ($teacherIds->isEmpty()) {
            $teacherIds = TeacherDiscipline::where('discipline_id', $disciplineId)->where('group_id', $group->id)->pluck('teacher_id')->unique()->values();
        }
        foreach ($teacherIds as $teacherId) {
            $teacher = Teacher::find($teacherId);
            if (! $teacher || ! $teacher->is_active) {
                continue;
            }
            $free = collect($pairs)->every(fn ($p) => $teacher->isAvailableOn($date, $p) && ! $this->conflictChecker->checkTeacherConflict($teacher->id, $dateStr, $p));
            if (! $free) {
                continue;
            }
            $dayAllowed = TeacherDayRules::allowedBuildings($teacher->id, SchoolCalendar::weekday($date));
            if (TeacherDayRules::hasDayBuildings($teacher->id, SchoolCalendar::weekday($date)) && ! array_intersect($dayAllowed, $sportBuildingIds)) {
                continue;
            }
            $otherBuilding = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)->whereDate('date', $dateStr)
                ->where('is_distance', false)->whereNotNull('building_id')->whereNotIn('building_id', $sportBuildingIds)->exists()
                || collect($this->teacherDaySlotBuildings[$teacher->id][$dateStr] ?? [])->contains(fn ($b) => ! in_array((int) $b, $sportBuildingIds, true));
            if ($otherBuilding) {
                continue;
            }
            $dayCount = count($this->teacherDayLessons[$teacher->id][$dateStr] ?? []) + count($pairs);
            if ($dayCount > $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
                continue;
            }
            if ($this->exceedsWeeklyHours($teacher, $date, count($pairs) - 1)) {
                continue;
            }

            return $teacher;
        }

        return null;
    }

    private function finalizeVersion(ScheduleVersion $version, int $totalLessons, int $conflictsRaw): GenerationResult
    {
        $version->update(['status' => 'draft', 'generated_at' => now()]);

        // Пост-проход: меньше дней, когда преподаватель приезжает ради одной пары.
        // Минимум 2 очные пары у преподавателя, минимум 3 пары у группы, без окон.
        $pinnedRooms = $version->lessons()->where('is_pinned', true)->pluck('room_id', 'id');
        app(ScheduleRepairPipeline::class)->run($version->id);
        foreach ($version->lessons()->with('group')->whereIn('id', $pinnedRooms->keys())->get() as $lesson) {
            if ($pinnedRooms[$lesson->id] != $lesson->room_id) {
                $this->generationWarnings['pinroom|'.$lesson->id] = "Шаблон: {$lesson->group->name} {$lesson->date->format('d.m.Y')}, пара {$lesson->lesson_number} — кабинет изменён при согласовании кабинета группы на день; время и преподаватель сохранены.";
            }
        }

        ConflictCheckerService::clearVersionScope();

        $actualConflicts = $this->conflictChecker->checkVersion($version->id);

        return GenerationResult::success(
            totalLessons: $version->lessons()->where('status', '!=', 'cancelled')->count(),
            conflicts: count($actualConflicts),
            conflictDetails: $actualConflicts,
            message: collect($actualConflicts)->where('severity', 'error')->isNotEmpty()
                ? 'Черновик создан, но перед публикацией необходимо исправить ошибки проверки.'
                : 'Черновик создан и проверен.',
            version: $version,
            warnings: array_values($this->generationWarnings),
        );
    }

    public function prepareGeneration(?int $seed = null): void
    {
        $this->resetSession();
        if ($seed !== null) {
            mt_srand($seed);
        }
    }

    private function resetSession(): void
    {
        $this->disciplineTeachersCache = [];
        $this->sportSchedule = null;
        $this->buildingCache = [];
        $this->disciplineListCache = [];
        $this->groupCache = [];
        $this->teacherRoomPriorityCache = [];
        $this->assignmentCache = [];
        $this->semesterProgressCache = [];
        $this->disciplineHoursCache = [];
        $this->groupDayBuildings = [];
        $this->teacherDayBuildings = [];
        $this->teacherDaySlotBuildings = [];
        $this->teacherDayMode = [];
        $this->currentDayMode = 'college';
        $this->teacherDayLessons = [];
        $this->sessionDisciplineTypeHours = [];
        $this->weekDisciplineCount = [];
        $this->disciplineLastDate = [];
        $this->pinnedDays = [];
        $this->weekTemplate = [];
        $this->isTemplateWeek = false;
        $this->generationWarnings = [];
        $this->teacherBuildingIds = [];

        // Типы занятий не меняются в ходе генерации — грузим один раз за сеанс.
        $types = LessonType::pluck('code', 'id');
        $this->lessonTypeCodesById = $types->map(fn ($code) => (string) $code)->all();
        $this->lessonTypeIds = $types->flip()->map(fn ($id) => (int) $id)->all();

        $this->rules->load();
        $this->customRules->loadPlacementRules();
    }

    /** Id типа занятия по коду из кэша сеанса. */
    private function lessonTypeId(string $code, ?int $default = null): ?int
    {
        return $this->lessonTypeIds[$code] ?? $default;
    }

    /**
     * Корпуса, в которых работает преподаватель (из teacher_buildings).
     * Пустой массив — ограничений нет, преподаватель доступен в любом корпусе.
     *
     * @return array<int, int>
     */
    private function getTeacherBuildingIds(int $teacherId, ?Carbon $date = null): array
    {
        // «Корпус по дням»: в этот день — только корпуса дня; иначе корпуса карточки.
        return TeacherDayRules::allowedBuildings($teacherId, $date ? SchoolCalendar::weekday($date) : null);
    }

    // ── Потоки (совместные лекции нескольких групп) ────────────────────────

    /**
     * После размещения лекций для группы проверяет потоки и
     * добавляет занятия другим группам того же потока.
     */
    private function propagateStreamLessons(ScheduleVersion $version, int $sourceGroupId, array $allDayLessons, Carbon $date): void
    {
        foreach ($allDayLessons as $lessonData) {
            $discId = $lessonData['discipline_id'] ?? null;
            $typeCode = $lessonData['lesson_type_code'] ?? 'lecture';

            if (! $discId || $typeCode !== 'lecture') {
                continue;
            }

            $stream = GroupStream::where('discipline_id', $discId)
                ->where('is_active', true)
                ->whereHas('members', fn ($q) => $q->where('group_id', $sourceGroupId))
                ->first();

            if (! $stream) {
                continue;
            }

            foreach ($stream->groups as $streamGroup) {
                if ($streamGroup->id === $sourceGroupId) {
                    continue;
                }

                $teacherConflict = $this->conflictChecker->checkTeacherConflict(
                    $lessonData['teacher_id'], $date->format('Y-m-d'), $lessonData['lesson_number']
                );
                $groupConflict = $this->conflictChecker->checkGroupConflict(
                    $streamGroup->id, $date->format('Y-m-d'), $lessonData['lesson_number']
                );

                // Корпус лекции должен быть разрешён группе потока и совпадать
                // с её корпусом на этот день (группа весь день в одном корпусе).
                $dateKey = $date->format('Y-m-d');
                $lessonBuildingId = (int) ($lessonData['building_id'] ?? 0);
                $streamAllowed = GroupBuilding::where('group_id', $streamGroup->id)->pluck('building_id')->map(fn ($id) => (int) $id)->all();
                $streamDayBuilding = $this->groupDayBuildings[$streamGroup->id][$dateKey] ?? null;
                $buildingOk = $lessonBuildingId
                    && (empty($streamAllowed) || in_array($lessonBuildingId, $streamAllowed, true))
                    && (! $streamDayBuilding || (int) $streamDayBuilding === $lessonBuildingId);

                if (! $teacherConflict && ! $groupConflict && $buildingOk) {
                    $this->groupDayBuildings[$streamGroup->id][$dateKey] = $lessonBuildingId;
                    $data = $lessonData;
                    unset($data['lesson_type_code']);

                    ScheduleLesson::create(array_merge($data, [
                        'version_id' => $version->id,
                        'date' => $date->toDateString(),
                        'group_id' => $streamGroup->id,
                        'is_auto_generated' => true,
                        'status' => 'draft',
                    ]));
                }
            }
        }
    }

    // ── Экзамены по назначенным датам ──────────────────────────────────────

    /**
     * Ставит экзамены, которым диспетчер назначил эту точную дату (таблица exam_schedules).
     * Возвращает true, если был поставлен хотя бы один экзамен — тогда обычная
     * генерация на этот день пропускается (день полностью отдан под экзамен).
     */
    private function placeScheduledExams(Group $group, Carbon $date, ScheduleVersion $version): bool
    {
        $assignment = $this->cachedAssignment($group, $date);
        if (! $assignment) {
            return false;
        }

        $semester = $group->getCurrentSemester($date);

        $exams = ExamSchedule::with('curriculumSemester')
            ->whereDate('exam_date', $date->toDateString())
            ->where(function ($q) use ($group) {
                $q->whereNull('group_id')->orWhere('group_id', $group->id);
            })
            ->whereHas('curriculumSemester', function ($q) use ($assignment, $group, $semester) {
                $q->where('semester_number', $semester)
                    ->where('course_number', $group->current_course)
                    ->whereHas('discipline', fn ($d) => $d->where('curriculum_plan_id', $assignment->curriculum_plan_id));
            })
            ->get();

        if ($exams->isEmpty()) {
            return false;
        }

        $examTypeId = $this->lessonTypeId('exam') ?? LessonType::first()?->id;
        $building = $this->pickBuildingForGroupDay($group, $date);
        $autoSlot = 1;

        foreach ($exams as $exam) {
            $cs = $exam->curriculumSemester;
            if (! $cs) {
                continue;
            }

            // Преподаватель: назначенный вручную, иначе приоритетный по sort_order
            $teacherId = $exam->teacher_id;
            if (! $teacherId) {
                $tds = TeacherDisciplineSemester::whereHas('teacherDiscipline', function ($q) use ($cs, $group) {
                    $q->where('discipline_id', $cs->discipline_id)
                        ->where(fn ($x) => $x->where('group_id', $group->id)->orWhereNull('group_id'));
                })->where('curriculum_semester_id', $cs->id)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->first();
                $teacherId = $tds?->teacherDiscipline?->teacher_id;
            }

            // Аудитория: назначенная вручную определяет корпус; иначе — корпус,
            // разрешённый и группе, и преподавателю (основной корпус группы первым).
            $roomId = $exam->room_id;
            $buildingId = $building?->id;
            if ($roomId) {
                $buildingId = Room::find($roomId)?->building_id ?? $buildingId;
            } elseif ($teacherId) {
                $teacherAllowed = $this->getTeacherBuildingIds((int) $teacherId, $date);
                $teacherToday = $this->teacherDayBuildings[$teacherId][$date->format('Y-m-d')] ?? null;
                foreach ($this->allowedBuildingIds($group) as $candidateBuildingId) {
                    $candidateBuildingId = (int) $candidateBuildingId;
                    if ((empty($teacherAllowed) || in_array($candidateBuildingId, $teacherAllowed, true))
                        && (! $teacherToday || (int) $teacherToday === $candidateBuildingId)) {
                        $buildingId = $candidateBuildingId;
                        break;
                    }
                }
            }

            ScheduleLesson::create([
                'version_id' => $version->id,
                'date' => $date->toDateString(),
                'group_id' => $group->id,
                'lesson_number' => $exam->lesson_number ?: $autoSlot,
                'discipline_id' => $cs->discipline_id,
                'room_id' => $roomId,
                'teacher_id' => $teacherId,
                'shift' => $group->shift,
                'lesson_type_id' => $examTypeId,
                'building_id' => $buildingId,
                'is_auto_generated' => true,
                'status' => 'draft',
            ]);
            $autoSlot++;
        }

        return true;
    }

    // ── Квота пар ──────────────────────────────────────────────────────────

    private function distributeQuota(int $totalPairs, int $daysCount, ?Group $group = null): array
    {
        $base = $this->rules->intParam('pairs_per_day', 'base', 3, $group);
        $max = $this->rules->intParam('pairs_per_day', 'max', 5, $group);

        return PairSlotPlanner::distributeQuota($totalPairs, $daysCount, $base, $max);
    }

    // ── Проверки на конфликты ──────────────────────────────────────────────

    /** Преподаватель в этот день уже работает в другом режиме (очно / «д/о»). */
    private function transfer(): TeacherBuildingTransfer
    {
        return $this->buildingTransfer ??= app(TeacherBuildingTransfer::class);
    }

    private function teacherModeClashes(int $teacherId, string $dateStr): bool
    {
        // Преподаватель может в один день вести и очные пары, и «д/о» (как у диспетчера).
        return false;
    }

    /**
     * Можно ли поставить пару «д/о» (без аудитории), если свободной аудитории нет.
     * Не для физкультуры, практики и экзаменов. Правило `distance_fallback`.
     */
    private function allowsDistance(CurriculumDiscipline $discipline, string $typeCode, Group $group): bool
    {
        if (! $this->rules->isEnabled('distance_fallback', $group)) {
            return false;
        }

        return ! in_array($discipline->category, ['pe', 'practice', 'exam'], true)
            && ! $discipline->isExamCategory()
            && ! in_array($typeCode, ['exam', 'test', 'diff_test'], true);
    }

    private function hasExamOnDay(Group $group, Carbon $date, int $versionId): bool
    {
        $dateStr = $date->toDateString();

        $inVersion = ScheduleLesson::where('group_id', $group->id)
            ->whereDate('date', $dateStr)->where('version_id', $versionId)
            ->where(function ($q) {
                $q->whereHas('lessonType', fn ($s) => $s->whereIn('code', ['exam', 'test', 'diff_test']))
                    ->orWhereHas('discipline', fn ($s) => $s->where('category', 'exam'));
            })->exists();

        if ($inVersion) {
            return true;
        }

        return ScheduleLesson::where('group_id', $group->id)
            ->whereDate('date', $dateStr)
            ->whereHas('version', fn ($q) => $q->where('status', 'published'))
            ->where(function ($q) {
                $q->whereHas('lessonType', fn ($s) => $s->whereIn('code', ['exam', 'test', 'diff_test']))
                    ->orWhereHas('discipline', fn ($s) => $s->where('category', 'exam'));
            })->exists();
    }

    private function groupOnPracticeOrExam(Group $group, Carbon $date, int $versionId): bool
    {
        return $group->isOnPractice($date) || $this->hasExamOnDay($group, $date, $versionId);
    }

    private function isNonWorkingDay(Carbon $date): bool
    {
        // Перенос рабочего дня (календарь): выходной объявлен рабочим.
        if (SchoolCalendar::isExtraWorkday($date)) {
            return false;
        }
        if ($date->isSunday()) {
            return true;
        }
        if (Holiday::whereDate('date', $date->toDateString())->exists()) {
            return true;
        }

        return Vacation::where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->exists();
    }

    private function placePracticeMarker(Group $group, Carbon $date, ScheduleVersion $version): void
    {
        $block = $group->getCalendarBlock($date);
        if (! $block) {
            return;
        }
        $planner = app(PracticeDayPlanner::class);
        $pairs = $planner->pairsForDay($group->current_course, $block->type, $date);
        if ($pairs === 0) {
            return;
        }
        $candidates = $planner->disciplines($group, $date);
        $type = LessonType::where('code', $block->type)->first()
            ?? LessonType::where('code', 'practice_work')->first()
            ?? LessonType::where('code', 'practice')->first();
        $warning = "Практика {$group->name} {$date->format('d.m.Y')}: ";
        if ($candidates->count() !== 1 || ! $type) {
            $this->generationWarnings["practice|{$group->id}|{$date->toDateString()}"] = $warning.'нужна точная привязка практики к календарному периоду (подходящих дисциплин: '.$candidates->count().').';
            $this->createUnresolvedPractice($version, $group, $date, $type?->id, $candidates->count() === 1 ? $candidates->first()->id : null);

            return;
        }
        $discipline = $candidates->first();
        $assignments = TeacherDisciplineSemester::with('teacherDiscipline.teacher')
            ->whereHas('teacherDiscipline', fn ($query) => $query->where('discipline_id', $discipline->id)->where('group_id', $group->id))
            ->whereHas('curriculumSemester', fn ($query) => $query->where('semester_number', $group->getCurrentSemester($date)))
            ->where('is_active', true)->get();
        $teachers = $assignments->map(fn ($row) => $row->teacherDiscipline?->teacher)->filter()->unique('id')->values();
        if ($block->teacher_id) {
            $practiceTeacher = Teacher::find($block->teacher_id);
            if ($practiceTeacher) {
                $teachers = collect([$practiceTeacher])->concat($teachers)->unique('id')->values();
            }
        }
        $startSlot = $group->shift === 2 ? 3 : 1;
        $rows = [];
        foreach (range($startSlot, $startSlot + $pairs - 1) as $slot) {
            $usedRooms = [];
            foreach ($teachers as $index => $teacher) {
                if (! $teacher->isAvailableOn($date, $slot) || $this->conflictChecker->checkTeacherConflict($teacher->id, $date->toDateString(), $slot)) {
                    $rows = [];
                    break 2;
                }
                $room = null;
                if ($block->type === 'edu_practice') {
                    $room = $this->pickRoomForLessonFallback(max(1, (int) ceil($group->students_count / max(1, $teachers->count()))), $discipline, $date, $slot, $teacher, 'practice', $this->allowedBuildingIds($group), $usedRooms);
                    if (! $room) {
                        $rows = [];
                        break 2;
                    }
                    $usedRooms[] = $room->id;
                }
                $rows[] = [
                    'lesson_number' => $slot, 'shift' => $group->shift, 'discipline_id' => $discipline->id,
                    'teacher_id' => $teacher->id, 'lesson_type_id' => $type->id,
                    'room_id' => $room?->id, 'building_id' => $room?->building_id,
                    'is_parallel_secondary' => $index > 0,
                ];
            }
        }
        if (empty($rows) || ! app(ScheduleBudgetService::class)->allowsBlock($version->id, $group, $date, $rows)) {
            $this->generationWarnings["practice|{$group->id}|{$date->toDateString()}"] = $warning.'не удалось разместить полный день: проверьте назначения, остатки часов, доступность преподавателей и кабинетов.';
            $this->createUnresolvedPractice($version, $group, $date, $type->id, $discipline->id);

            return;
        }
        DB::transaction(function () use ($rows, $version, $group, $date): void {
            foreach ($rows as $row) {
                ScheduleLesson::create($row + ['version_id' => $version->id, 'group_id' => $group->id, 'date' => $date->toDateString(), 'status' => 'draft', 'is_auto_generated' => true]);
            }
        });
    }

    private function createUnresolvedPractice(ScheduleVersion $version, Group $group, Carbon $date, ?int $typeId, ?int $disciplineId): void
    {
        ScheduleLesson::create([
            'version_id' => $version->id, 'group_id' => $group->id, 'date' => $date->toDateString(),
            'lesson_number' => $group->shift === 2 ? 3 : 1, 'shift' => $group->shift,
            'discipline_id' => $disciplineId, 'lesson_type_id' => $typeId,
            'notes' => 'Требуется уточнить практику и нагрузку; часы не списываются.',
            'is_service_marker' => true, 'is_auto_generated' => true, 'status' => 'draft',
        ]);
    }

    // ── Окна (Strict Sliding Window) ───────────────────────────────────────

    private function findBestStrictWindow(
        ScheduleVersion $version,
        Group $group,
        Carbon $date,
        array $allowedSlots,
        int $targetPairs,
        array &$usedDisciplines = [],
        array &$usedTeachers = [],
        array $existingTeacherPlannedSlots = [],
        bool $anchorStart = false,
        ?array $templateHint = null,
        ?Building $lockedBuilding = null,
    ): array {
        $building = $lockedBuilding ?? ($this->pickBuildingForGroupDay($group, $date) ?? Building::where('is_active', true)->first());
        if (! $building) {
            return ['slots' => [], 'lessons' => [], 'building' => $building];
        }
        $n = count($allowedSlots);

        for ($currentLength = min($targetPairs, $n); $currentLength >= 1; $currentLength--) {
            $endIdx = $anchorStart ? 0 : ($n - $currentLength);
            for ($i = 0; $i <= $endIdx; $i++) {
                $windowSlots = array_slice($allowedSlots, $i, $currentLength);

                // Только непрерывные окна
                $isContinuous = true;
                for ($j = 1; $j < count($windowSlots); $j++) {
                    if ($windowSlots[$j] !== $windowSlots[$j - 1] + 1) {
                        $isContinuous = false;
                        break;
                    }
                }
                if (! $isContinuous) {
                    continue;
                }

                $lessonsData = [];
                $windowSuccess = true;
                $skipSlots = 0;
                // физкультура в день — только одна сдвоенная пара (в том числе из шаблона недели)
                $pePlaced = ! empty($this->pinnedDays[$group->id][$date->format('Y-m-d')]['pe']);
                $localBuilding = $building;
                $currentWindowTeacherSlots = $existingTeacherPlannedSlots;
                $typeId = $this->lessonTypeId('lecture', 1);

                // Локальные копии — пополняются по ходу окна и коммитятся в
                // переданные по ссылке массивы ТОЛЬКО при успехе всего окна.
                // Иначе неудачная попытка окна засоряла бы excludeIds для следующих.
                $winUsedDisciplines = $usedDisciplines;
                $winUsedTeachers = $usedTeachers;
                // Дисциплину можно повторить в следующей паре подряд (сдвоенная пара и больше —
                // до discipline_ranking.max_same_day пар в день), не вперемешку с другими.
                $maxSameDay = max(1, $this->rules->intParam('discipline_ranking', 'max_same_day', 2, $group));
                $dayDisciplineCount = [];
                $lastPlacedDiscipline = null;
                $continueTeacher = null;
                $lastIndex = count($windowSlots) - 1;
                // Ограничения дисциплин (карточки дисциплин) и пожелания преподавателей.
                $checkDisciplineRules = $this->rules->isEnabled('discipline_rules', $group);
                $windowDow = SchoolCalendar::weekday($date);
                $forceNextDiscipline = null; // «только сдвоенной»: следующая пара — та же дисциплина

                foreach ($windowSlots as $index => $slot) {
                    $previousDiscipline = $lastPlacedDiscipline;
                    $lastPlacedDiscipline = null;
                    // Преподаватель с одной парой в этот день — следующая пара ему (минимум 2 пары).
                    $preferTeacher = $continueTeacher;
                    $continueTeacher = null;
                    $continueDiscipline = $forceNextDiscipline;
                    $forceNextDiscipline = null;
                    if ($skipSlots > 0) {
                        $skipSlots--;

                        continue;
                    }

                    // Физкультура
                    if ($this->getSportSchedule()->has($group->id)) {
                        // Спорткомплекс: каждая отмеченная пара — отдельное занятие.
                        $sportPairs = $this->getSportPairsForGroupDay($group, $date);
                        // Выезд только в неделю, когда физкультура «по графику» (часы
                        // идут равномерно — сдвоенная пара примерно через неделю). В остальные
                        // недели и если физру поставить не удалось — обычная пара.
                        // Физкультура — только целым блоком (все пары выезда подряд, один
                        // преподаватель, один зал), начиная с первой пары выезда.
                        $blockFits = ! empty($sportPairs) && $slot === min($sportPairs)
                            && array_slice($windowSlots, $index, count($sportPairs)) === array_values($sportPairs);
                        if ($blockFits && ! $pePlaced && $this->hasRemainingPE($group, $date)) {
                            $peBlock = $this->simulateSportPEBlock($group, $date, $sportPairs, $group->shift, $usedTeachers, $currentWindowTeacherSlots);
                            if ($peBlock) {
                                foreach ($peBlock as $peLesson) {
                                    $lessonsData[] = $peLesson;
                                    $currentWindowTeacherSlots[$peLesson['teacher_id']][] = $peLesson['lesson_number'];
                                }
                                $skipSlots = count($peBlock) - 1;
                                $pePlaced = true;

                                continue;
                            }
                        }
                    } elseif (! $pePlaced && $this->currentDayMode !== 'distance' && $this->rules->boolParam('pe_block', 'doubled', true, $group) && $this->shouldGeneratePE($group, $date) && isset($windowSlots[$index + 1]) && $slot <= min($this->rules->intParam('pe_block', 'max_start_slot', 3, $group), $this->rules->intParam('pe_block', 'max_pair', self::MAX_PE_PAIR, $group) - 1)) {
                        // Обычная группа — сдвоенная физра в спортзале своего корпуса в начале дня.
                        $peData = $this->simulatePELessons($version, $group, $date, $slot, $group->shift, $usedTeachers, $currentWindowTeacherSlots, $localBuilding);
                        if ($peData) {
                            $lessonsData[] = $peData[0];
                            $lessonsData[] = $peData[1];
                            $currentWindowTeacherSlots[$peData[0]['teacher_id']][] = $peData[0]['lesson_number'];
                            $currentWindowTeacherSlots[$peData[1]['teacher_id']][] = $peData[1]['lesson_number'];
                            $skipSlots = 1;
                            $pePlaced = true;

                            continue;
                        }
                    }

                    // Выбор дисциплины
                    $discipline = null;
                    $teacher = null;
                    $room = null;
                    $chosenTypeCode = 'lecture';
                    $triedDisciplineIds = [];
                    $isDistance = $this->currentDayMode === 'distance';

                    for ($attempt = 0; $attempt < 10; $attempt++) {
                        $excludeDisciplines = array_merge($winUsedDisciplines, $triedDisciplineIds);
                        if ($previousDiscipline && ! in_array($previousDiscipline, $triedDisciplineIds, true)
                            && ($dayDisciplineCount[$previousDiscipline] ?? 0) < $maxSameDay) {
                            $excludeDisciplines = array_values(array_diff($excludeDisciplines, [$previousDiscipline]));
                        }
                        $candidate = $this->pickDisciplineForGroup(
                            $group,
                            $excludeDisciplines,
                            $date,
                            $attempt === 0 && $continueDiscipline ? ['discId' => $continueDiscipline] : ($attempt === 0 && ! $preferTeacher ? $templateHint : null),
                            $attempt < 3 ? $preferTeacher : null,
                            $index === $lastIndex && ! $preferTeacher,
                            array_keys(array_filter($currentWindowTeacherSlots)),
                            $slot,
                        );

                        if (! $candidate) {
                            break;
                        }

                        // Ограничения дисциплины: дни и пары, «не больше N в день», «только сдвоенной».
                        if ($checkDisciplineRules && ($dRule = DisciplineRuleBook::for($candidate['discipline']))) {
                            $candidateId = $candidate['discipline']->id;
                            $startsDouble = $dRule->only_double && $candidateId !== $previousDiscipline;
                            if (! DisciplineRuleBook::allows($dRule, $windowDow, $slot)
                                || ($dRule->max_per_day && ($dayDisciplineCount[$candidateId] ?? 0) >= $dRule->max_per_day)
                                || ($startsDouble && ($index === $lastIndex || ! DisciplineRuleBook::allows($dRule, $windowDow, $slot + 1)
                                    || $this->remainingPairsToday($group, $candidateId, $date, 0) < 2))) {
                                $triedDisciplineIds[] = $candidateId;

                                continue;
                            }
                        }

                        // Повтор подряд — только если по дисциплине хватает часов ещё на одну пару.
                        if ($candidate['discipline']->id === $previousDiscipline
                            && $this->remainingPairsToday($group, $previousDiscipline, $date, $dayDisciplineCount[$previousDiscipline] ?? 0) < 1) {
                            $triedDisciplineIds[] = $previousDiscipline;

                            continue;
                        }

                        $candidateDisc = $candidate['discipline'];
                        $candidateTypeCode = $candidate['typeCode'];
                        $candidateLessonTypeId = $this->getLessonTypeId($candidateTypeCode);

                        $candidateTeacher = $this->pickTeacherForDiscipline(
                            $candidateDisc->id, $group->id, $date, $slot, $localBuilding,
                            $winUsedTeachers, $currentWindowTeacherSlots
                        );
                        if (! $candidateTeacher && ! $lockedBuilding) {
                            $fallbackResult = $this->pickTeacherForDisciplineFallback(
                                $candidateDisc->id, $group->id, $date, $slot,
                                $winUsedTeachers, $currentWindowTeacherSlots
                            );
                            if ($fallbackResult) {
                                $candidateTeacher = $fallbackResult['teacher'];
                                $localBuilding = $fallbackResult['building'];
                            }
                        }

                        if (! $candidateTeacher) {
                            $triedDisciplineIds[] = $candidateDisc->id;

                            continue;
                        }

                        // День «д/о»: физкультура, практика и экзамены дистанционно не ставятся.
                        if ($isDistance && ! $this->allowsDistance($candidateDisc, $candidateTypeCode, $group)) {
                            $triedDisciplineIds[] = $candidateDisc->id;

                            continue;
                        }

                        // Подгруппы
                        if ($candidateDisc->requires_subgroup) {
                            $subgroups = $group->subgroups()->where('is_active', true)->get();
                            if ($subgroups->count() > 1) {
                                $subLessons = [];
                                $allSubSucceed = true;
                                $tempTeachers = $winUsedTeachers;
                                $tempSlots = $currentWindowTeacherSlots;

                                foreach ($subgroups as $subgroup) {
                                    $subBuilding = $localBuilding;
                                    $st = $this->pickTeacherForDiscipline(
                                        $candidateDisc->id, $group->id, $date, $slot, $subBuilding,
                                        $tempTeachers, $tempSlots, $subgroup->id
                                    );
                                    if (! $st && ! $lockedBuilding) {
                                        $subFallback = $this->pickTeacherForDisciplineFallback(
                                            $candidateDisc->id, $group->id, $date, $slot,
                                            $tempTeachers, $tempSlots
                                        );
                                        if ($subFallback) {
                                            $st = $subFallback['teacher'];
                                            $subBuilding = $subFallback['building'];
                                        }
                                    }
                                    $sr = ($st && ! $isDistance) ? $this->pickRoomForLesson(
                                        $subBuilding->id, $subgroup->students_count,
                                        $candidateDisc, $date, $slot, $st, $candidateTypeCode
                                    ) : null;

                                    if (! $st || (! $sr && ! $isDistance)) {
                                        $allSubSucceed = false;
                                        break;
                                    }

                                    $subLessons[] = [
                                        'lesson_number' => $slot,
                                        'shift' => $group->shift,
                                        'discipline_id' => $candidateDisc->id,
                                        'teacher_id' => $st->id,
                                        'room_id' => $sr?->id,
                                        'building_id' => $sr?->building_id ?? $subBuilding->id,
                                        'is_distance' => $isDistance,
                                        'subgroup_id' => $subgroup->id,
                                        'lesson_type_id' => $candidateLessonTypeId,
                                        'lesson_type_code' => $candidateTypeCode,
                                    ];
                                    $tempTeachers[$st->id] = ($tempTeachers[$st->id] ?? 0) + 1;
                                    $tempSlots[$st->id][] = $slot;
                                }

                                if ($allSubSucceed) {
                                    $lessonsData[] = ['sub_lessons' => $subLessons];
                                    $winUsedDisciplines[] = $candidateDisc->id;
                                    $dayDisciplineCount[$candidateDisc->id] = ($dayDisciplineCount[$candidateDisc->id] ?? 0) + 1;
                                    $lastPlacedDiscipline = $candidateDisc->id;
                                    $winUsedTeachers = $tempTeachers;
                                    $currentWindowTeacherSlots = $tempSlots;

                                    continue 2;
                                } else {
                                    $triedDisciplineIds[] = $candidateDisc->id;

                                    continue;
                                }
                            }
                        }

                        $candidateRoom = $isDistance ? null : $this->pickRoomForLesson(
                            $localBuilding->id, $group->students_count,
                            $candidateDisc, $date, $slot, $candidateTeacher, $candidateTypeCode
                        );
                        if (! $candidateRoom && ! $isDistance) {
                            // Fallback ищет аудиторию в разрешённых корпусах группы,
                            // но ТОЛЬКО в тех, где преподаватель имеет право работать.
                            $teacherAllowed = $this->getTeacherBuildingIds($candidateTeacher->id, $date);
                            $groupAllowed = $this->allowedBuildingIds($group);
                            $validBuildings = empty($teacherAllowed)
                                ? $groupAllowed
                                : array_values(array_intersect($groupAllowed, $teacherAllowed));
                            // День группы закреплён за корпусом — другие корпуса не рассматриваем.
                            if ($lockedBuilding) {
                                $validBuildings = array_values(array_intersect($validBuildings, [$lockedBuilding->id]));
                            }

                            $candidateRoom = $this->pickRoomForLessonFallback(
                                $group->students_count, $candidateDisc, $date, $slot, $candidateTeacher, $candidateTypeCode,
                                $validBuildings
                            );
                        }

                        if (! $candidateRoom && ! $isDistance) {
                            $triedDisciplineIds[] = $candidateDisc->id;

                            continue;
                        }

                        // Жёсткие авторские правила: не принимаем размещение, нарушающее запрет/привязку.
                        if (! $this->customRules->allowsPlacement([
                            'group_id' => $group->id,
                            'teacher_id' => $candidateTeacher->id,
                            'room_id' => $candidateRoom?->id,
                            'building_id' => $candidateRoom?->building_id ?? $localBuilding->id,
                            'room_type_id' => $candidateRoom?->room_type_id,
                            'discipline_id' => $candidateDisc->id,
                            'lesson_type' => $candidateTypeCode,
                            'lesson_number' => $slot,
                            'weekday' => $date->dayOfWeekIso,
                            'date' => $date->toDateString(),
                            'course' => $group->current_course,
                            'shift' => $group->shift,
                        ])) {
                            $triedDisciplineIds[] = $candidateDisc->id;

                            continue;
                        }

                        $discipline = $candidateDisc;
                        $teacher = $candidateTeacher;
                        $room = $candidateRoom;
                        $chosenTypeCode = $candidateTypeCode;
                        if ($room) {
                            $localBuilding = $this->cachedBuilding($room->building_id);
                        }
                        break;
                    }

                    if (! $discipline || ! $teacher) {
                        $windowSuccess = false;
                        break;
                    }

                    $isExamDiscipline = $this->isExam($discipline, $typeId);
                    $finalTypeId = $isExamDiscipline
                        ? $this->lessonTypeId('exam', $typeId)
                        : $this->getLessonTypeId($chosenTypeCode);

                    $primaryLesson = [
                        'lesson_number' => $slot,
                        'shift' => $group->shift,
                        'discipline_id' => $discipline->id,
                        'teacher_id' => $teacher->id,
                        'room_id' => $room?->id,
                        'building_id' => $isDistance ? null : $localBuilding->id,
                        'is_distance' => $isDistance,
                        'lesson_type_id' => $finalTypeId,
                        'lesson_type_code' => $isExamDiscipline ? 'exam' : $chosenTypeCode,
                        'notes' => $isExamDiscipline ? ($discipline->code ?: null) : null,
                    ];

                    // Параллельные занятия: остальные назначенные преподаватели
                    // ведут пару одновременно, но каждый в своей аудитории.
                    $coTeachers = ($discipline->is_parallel && ! $isExamDiscipline)
                        ? $this->pickParallelCoTeachers($discipline->id, $group->id, $date, $slot, $teacher->id, $localBuilding, $winUsedTeachers, $currentWindowTeacherSlots)
                        : [];

                    if (! empty($coTeachers)) {
                        $bundle = [$primaryLesson];
                        $usedRoomIds = $room ? [$room->id] : [];
                        // Группа делится между параллельными преподавателями.
                        $splitCount = (int) ceil($group->students_count / (count($coTeachers) + 1));

                        foreach ($coTeachers as $ct) {
                            $ctAllowed = $this->getTeacherBuildingIds($ct->id, $date);
                            $ctValidBuildings = empty($ctAllowed)
                                ? $this->allowedBuildingIds($group)
                                : array_values(array_intersect($this->allowedBuildingIds($group), $ctAllowed));
                            if ($lockedBuilding) {
                                $ctValidBuildings = array_values(array_intersect($ctValidBuildings, [$lockedBuilding->id]));
                            }

                            $ctRoom = $isDistance ? null : ($this->pickRoomForLesson($localBuilding->id, $splitCount, $discipline, $date, $slot, $ct, $chosenTypeCode, $usedRoomIds)
                                ?? $this->pickRoomForLessonFallback($splitCount, $discipline, $date, $slot, $ct, $chosenTypeCode, $ctValidBuildings, $usedRoomIds));

                            // День «д/о» — подгруппа тоже дистанционно. В очный день без аудитории
                            // со-преподаватель не ставится (смешивать очно и «д/о» нельзя).
                            if ($isDistance) {
                                $bundle[] = array_merge($primaryLesson, [
                                    'teacher_id' => $ct->id,
                                    'room_id' => null,
                                    'building_id' => null,
                                    'is_distance' => true,
                                ]);
                                $winUsedTeachers[$ct->id] = ($winUsedTeachers[$ct->id] ?? 0) + 1;
                                $currentWindowTeacherSlots[$ct->id][] = $slot;

                                continue;
                            }

                            if (! $ctRoom) {
                                // Нет свободной отдельной аудитории — со-преподаватель не поставлен.
                                $wKey = "{$discipline->id}-{$ct->id}-{$date->format('Y-m-d')}-{$slot}";
                                $this->generationWarnings[$wKey] = "Параллель «{$discipline->display_name}»: преподаватель {$ct->short_name} не поставлен {$date->format('d.m.Y')}, пара {$slot} — нет свободной аудитории.";

                                continue;
                            }

                            $bundle[] = array_merge($primaryLesson, [
                                'teacher_id' => $ct->id,
                                'room_id' => $ctRoom->id,
                                'building_id' => $ctRoom->building_id,
                                'is_distance' => false,
                            ]);
                            $usedRoomIds[] = $ctRoom->id;
                            $winUsedTeachers[$ct->id] = ($winUsedTeachers[$ct->id] ?? 0) + 1;
                            $currentWindowTeacherSlots[$ct->id][] = $slot;
                        }

                        $lessonsData[] = count($bundle) > 1 ? ['sub_lessons' => $bundle] : $primaryLesson;
                    } else {
                        $lessonsData[] = $primaryLesson;
                    }

                    $winUsedDisciplines[] = $discipline->id;
                    $dayDisciplineCount[$discipline->id] = ($dayDisciplineCount[$discipline->id] ?? 0) + 1;
                    if ($checkDisciplineRules && $discipline->id !== $previousDiscipline && DisciplineRuleBook::for($discipline)?->only_double) {
                        $forceNextDiscipline = $discipline->id;
                    }
                    $lastPlacedDiscipline = $discipline->id;
                    $winUsedTeachers[$teacher->id] = ($winUsedTeachers[$teacher->id] ?? 0) + 1;
                    $currentWindowTeacherSlots[$teacher->id][] = $slot;
                    // У преподавателя это первая пара за день — следующую пару окна тоже ему.
                    if (empty($this->teacherDayLessons[$teacher->id][$date->format('Y-m-d')]) && count($currentWindowTeacherSlots[$teacher->id]) === 1) {
                        $continueTeacher = $teacher->id;
                    }

                    if ($isExamDiscipline) {
                        // Экзамен — единственная пара дня: коммитим и выходим
                        $usedDisciplines = $winUsedDisciplines;
                        $usedTeachers = $winUsedTeachers;

                        return ['slots' => [$slot], 'lessons' => [end($lessonsData)], 'building' => $localBuilding, 'is_exam' => true];
                    }
                }

                if ($windowSuccess && count($lessonsData) > 0) {
                    // Окно успешно — коммитим использованные дисциплины и преподавателей
                    $usedDisciplines = $winUsedDisciplines;
                    $usedTeachers = $winUsedTeachers;

                    return ['slots' => $windowSlots, 'lessons' => $lessonsData, 'building' => $localBuilding];
                }
            }
        }

        return ['slots' => [], 'lessons' => [], 'building' => $building];
    }

    // ── Физкультура ────────────────────────────────────────────────────────

    /**
     * Авто-физкультура для обычных групп (не ездящих в спорткомплекс):
     * один сдвоенный блок в неделю в спортзале своего корпуса.
     */
    private function shouldGeneratePE(Group $group, Carbon $date): bool
    {
        $peDiscipline = $this->findPEDiscipline($group, $date);

        if (! $peDiscipline) {
            return false;
        }

        // Физкультуру ставим не чаще заданного числа сдвоенных занятий в неделю.
        $maxPerWeek = $this->rules->intParam('pe_block', 'max_per_week', 1, $group);
        if (($this->weekDisciplineCount[$group->id][$peDiscipline->id] ?? 0) >= $maxPerWeek) {
            return false;
        }

        return app(ScheduleBudgetService::class)->remainingGroup($this->budgetVersionId, $group, $peDiscipline->id, $date) >= 4;
    }

    /**
     * Недельное расписание спорткомплекса, сгруппированное по группе.
     * Одна группа может занимать несколько пар. Кэшируется на сеанс генерации.
     *
     * @return Collection<int, Collection<int, SportComplexSlot>>
     */
    private function getSportSchedule(): Collection
    {
        if ($this->sportSchedule === null) {
            // Источник выездов — шаблон недели: его пары физкультуры в залах спорткомплекса. Без
            // таких пар в шаблоне — прежнее «Расписание спорткомплекса» (если оно ещё заполнено).
            $sportRoomIds = Room::whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true))->pluck('id')->map(fn ($id) => (int) $id)->all();
            $fromTemplate = collect($this->pinnedTemplate)
                ->filter(fn ($row) => ! empty($row['room_id']) && in_array((int) $row['room_id'], $sportRoomIds, true))
                ->map(fn ($row) => (new SportComplexSlot)->forceFill([
                    'group_id' => (int) $row['group_id'], 'weekday' => (int) $row['day_of_week'], 'lesson_number' => (int) $row['lesson_number'],
                ]));
            $this->sportSchedule = $fromTemplate->isNotEmpty()
                ? $fromTemplate->groupBy('group_id')
                : SportComplexSlot::get()->groupBy('group_id');
        }

        return $this->sportSchedule;
    }

    /**
     * Пары, на которые группа едет в спорткомплекс в указанный день недели.
     *
     * @return array<int, int>
     */
    private function getSportPairsForGroupDay(Group $group, Carbon $date): array
    {
        $slots = $this->getSportSchedule()->get($group->id);
        if (! $slots || ! in_array(SchoolCalendar::weekday($date), $this->rules->sportWeekdays($group), true)) {
            return [];
        }

        return $slots->where('weekday', SchoolCalendar::weekday($date))
            ->pluck('lesson_number')
            ->filter(fn ($n) => $n >= 1 && $n <= $this->rules->intParam('pe_block', 'max_pair', self::MAX_PE_PAIR, $group)) // физра — только до пары max_pair (обычно 4)
            ->sort()->values()->all();
    }

    /** Есть ли у группы непоставленные часы физкультуры (минимум на одну пару). */
    private function hasRemainingPE(Group $group, Carbon $date): bool
    {
        $pe = $this->findPEDiscipline($group, $date);
        if (! $pe) {
            return false;
        }

        $remaining = app(ScheduleBudgetService::class)->remainingGroup($this->budgetVersionId, $group, $pe->id, $date);
        if ($remaining < 2) {
            return false;
        }

        // Равномерно по семестру: выезд, только если группа отстаёт от графика по физре.
        $semester = $group->getCurrentSemester($date);
        $total = $this->disciplineSemesterHours($pe->id, $semester);
        if ($total <= 0) {
            return true;
        }

        return ($total - $remaining) < $total * $this->semesterProgress($date, $semester);
    }

    private function findPEDiscipline(Group $group, Carbon $date): ?CurriculumDiscipline
    {
        $currentSemester = $group->getCurrentSemester($date);

        return CurriculumDiscipline::whereHas('curriculumPlan.groupAssignments', fn ($q) => $q->where('group_id', $group->id))
            ->whereHas('semesters', fn ($q) => $q->where('semester_number', $currentSemester))
            ->where('category', 'pe')
            ->where('is_schedulable', true)
            ->first();
    }

    /**
     * Блок физкультуры в спорткомплексе: все пары выезда подряд у одного преподавателя
     * в одном зале. Если хотя бы одна пара блока невозможна — блока нет.
     *
     * @param  array<int, int>  $pairs
     * @return array<int, array<string, mixed>>|null
     */
    private function simulateSportPEBlock(Group $group, Carbon $date, array $pairs, int $shift, array &$usedTeachers, array $simulatedWindowSlots = []): ?array
    {
        $pe = $this->findPEDiscipline($group, $date);
        if (! $pe || empty($pairs)) {
            return null;
        }
        sort($pairs);
        $dateStr = $date->format('Y-m-d');

        $sportRooms = Room::whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true))
            ->where('is_active', true)->orderBy('sort_order')->get();

        $typeId = $this->lessonTypeId('practice', 2);

        foreach ($sportRooms as $room) {
            $roomFree = collect($pairs)->every(fn ($p) => ! $this->conflictChecker->checkRoomConflict($room->id, $dateStr, $p));
            if (! $roomFree) {
                continue;
            }

            $teacher = $this->pickTeacherForDiscipline($pe->id, $group->id, $date, $pairs[0], $this->cachedBuilding($room->building_id), $usedTeachers, $simulatedWindowSlots);
            if (! $teacher) {
                continue;
            }
            $teacherFree = collect(array_slice($pairs, 1))->every(fn ($p) => $teacher->isAvailableOn($date, $p)
                && ! $this->conflictChecker->checkTeacherConflict($teacher->id, $dateStr, $p));
            if (! $teacherFree || $this->exceedsWeeklyHours($teacher, $date, ($usedTeachers[$teacher->id] ?? 0) + count($pairs) - 1)) {
                continue;
            }

            $usedTeachers[$teacher->id] = ($usedTeachers[$teacher->id] ?? 0) + count($pairs);

            return array_map(fn ($p) => [
                'lesson_number' => $p, 'shift' => $shift, 'discipline_id' => $pe->id,
                'teacher_id' => $teacher->id, 'room_id' => $room->id, 'building_id' => $room->building_id,
                'lesson_type_id' => $typeId, 'lesson_type_code' => 'practice',
            ], $pairs);
        }

        return null;
    }

    private function simulatePELessons(ScheduleVersion $version, Group $group, Carbon $date, int $startLessonNumber, int $shift, array &$usedTeachers, array $simulatedWindowSlots = [], ?Building $dayBuilding = null): ?array
    {
        $currentSemester = $group->getCurrentSemester($date);
        $peDiscipline = CurriculumDiscipline::whereHas('curriculumPlan.groupAssignments', fn ($q) => $q->where('group_id', $group->id))
            ->whereHas('semesters', fn ($q) => $q->where('semester_number', $currentSemester))
            ->where('category', 'pe')
            ->where('is_schedulable', true)
            ->first();
        if (! $peDiscipline) {
            return null;
        }

        // Обычная группа: только спортзалы обычных корпусов, без спорткомплекса.
        $sportRooms = Room::with('building')->whereHas('roomType', fn ($q) => $q->where('name', 'like', '%Спорт%'))
            ->where('is_active', true)->get()
            ->reject(fn ($r) => $this->isSportComplexRoom($r->id) || ! $r->building)
            // Спортзал только в корпусе, где группа занимается в этот день.
            ->when($dayBuilding, fn ($rooms) => $rooms->where('building_id', $dayBuilding->id))
            ->values();

        $typeId = $this->lessonTypeId('practice', 2);

        foreach ($sportRooms as $sportRoom) {
            $teacher = $this->pickTeacherForDiscipline($peDiscipline->id, $group->id, $date, $startLessonNumber, $sportRoom->building, $usedTeachers, $simulatedWindowSlots);
            if (! $teacher || ! $teacher->isAvailableOn($date, $startLessonNumber + 1)) {
                continue;
            }

            if (
                ! $this->conflictChecker->checkRoomConflict($sportRoom->id, $date->format('Y-m-d'), $startLessonNumber)
                && ! $this->conflictChecker->checkRoomConflict($sportRoom->id, $date->format('Y-m-d'), $startLessonNumber + 1)
            ) {
                $usedTeachers[$teacher->id] = ($usedTeachers[$teacher->id] ?? 0) + 2;

                return [
                    ['lesson_number' => $startLessonNumber, 'shift' => $shift, 'discipline_id' => $peDiscipline->id, 'teacher_id' => $teacher->id, 'room_id' => $sportRoom->id, 'building_id' => $sportRoom->building_id, 'lesson_type_id' => $typeId, 'lesson_type_code' => 'practice'],
                    ['lesson_number' => $startLessonNumber + 1, 'shift' => $shift, 'discipline_id' => $peDiscipline->id, 'teacher_id' => $teacher->id, 'room_id' => $sportRoom->id, 'building_id' => $sportRoom->building_id, 'lesson_type_id' => $typeId, 'lesson_type_code' => 'practice'],
                ];
            }
        }

        return null;
    }

    private function isSportComplexRoom(int $roomId): bool
    {
        $room = Room::find($roomId);

        return $room && $room->roomType && $room->roomType->is_sport_complex;
    }

    // ── Выбор дисциплины ───────────────────────────────────────────────────

    /**
     * Возвращает ['discipline' => CurriculumDiscipline, 'typeCode' => string] или null.
     *
     * Порядок приоритетов:
     * 1. Дисциплины из шаблона недели (templateHint)
     * 2. Малочасовые дисциплины (≤10 ч остатка) — всегда в топ
     * 3. Остальные — по убыванию остатка часов
     * 4. Ограничение: не более 2 раз в неделю
     * 5. Ограничение: минимум 2 дня с последнего занятия
     */
    /**
     * @param  int|null  $preferTeacherId  преподаватель, у которого в этот день пока одна пара, — следующая пара ему
     * @param  bool  $avoidNewTeachers  последняя пара окна: не звать преподавателя, которого в этот день ещё нет
     * @param  array<int, int>  $presentTeacherIds  преподаватели, уже стоящие в этом окне
     */
    private function pickDisciplineForGroup(Group $group, array $excludeIds = [], ?Carbon $date = null, ?array $templateHint = null, ?int $preferTeacherId = null, bool $avoidNewTeachers = false, array $presentTeacherIds = [], ?int $slot = null): ?array
    {
        $assignment = $this->cachedAssignment($group, $date);
        if (! $assignment) {
            return null;
        }

        $currentSemester = $group->getCurrentSemester($date);
        $dayOfWeek = $date ? SchoolCalendar::weekday($date) : null;
        $groupId = $group->id;

        // Если есть подсказка от шаблона — попробуем её в первую очередь
        if ($templateHint) {
            $hintDisc = CurriculumDiscipline::find($templateHint['discId']);
            if ($hintDisc && ! in_array($hintDisc->id, $excludeIds, true) && $this->remainingPairsToday($group, $hintDisc->id, $date ?? Carbon::today(), 0) > 0) {
                $hintType = $this->pickLessonTypeForDiscipline($groupId, $hintDisc->id, $currentSemester);
                if ($hintType) {
                    return ['discipline' => $hintDisc, 'typeCode' => $hintType];
                }
            }
        }

        // ── Жёсткие фильтры ───────────────────────────────────────────────
        // Дисциплина должна иметь преподавателя, работающего в этот день недели —
        // иначе её невозможно поставить и попытки тратятся впустую.
        $query = CurriculumDiscipline::where('curriculum_plan_id', $assignment->curriculum_plan_id)
            ->whereHas('semesters', fn ($q) => $q->where('semester_number', $currentSemester))
            ->where('category', '!=', 'pe')
            ->where('is_schedulable', true);

        $isExamDay = $group->getCalendarBlock($date)?->type === 'exam_session';

        if ($dayOfWeek !== null) {
            $query->whereHas('teacherDisciplines.teacher', function ($q) use ($dayOfWeek) {
                $q->where(function ($sub) use ($dayOfWeek) {
                    $sub->whereJsonContains('working_days', $dayOfWeek)
                        ->orWhereNull('working_days')
                        ->orWhere('working_days', '[]');
                });
            });
        }

        // Список дисциплин плана на семестр/день недели не меняется в ходе генерации — кэшируем,
        // исключения фильтруем в памяти.
        $cacheKey = $assignment->curriculum_plan_id.'-'.$currentSemester.'-'.($dayOfWeek ?? 0);
        $this->disciplineListCache[$cacheKey] ??= $query->get();
        $disciplines = empty($excludeIds)
            ? $this->disciplineListCache[$cacheKey]
            : $this->disciplineListCache[$cacheKey]->reject(fn (CurriculumDiscipline $d) => in_array($d->id, $excludeIds, true))->values();

        // Экзамены/зачёты/аттестации не ставим в обычные недели — только в дни сессии.
        if (! $isExamDay) {
            $disciplines = $disciplines
                ->reject(fn (CurriculumDiscipline $d) => $d->isExamCategory())
                ->values();
        }

        if ($disciplines->isEmpty()) {
            return null;
        }

        // ── Мягкое ранжирование ───────────────────────────────────────────
        // Частота за неделю и интервал между занятиями — это ПРЕДПОЧТЕНИЯ (штрафы),
        // а не жёсткие фильтры. Иначе в дни с малым числом доступных преподавателей
        // (например суббота) расписание оставалось бы пустым.
        $lowHoursThreshold = $this->rules->intParam('discipline_ranking', 'low_hours_threshold', 10, $group);
        $lowHoursBoost = $this->rules->intParam('discipline_ranking', 'low_hours_boost', 1_000_000, $group);
        $repeatWeekPenalty = $this->rules->intParam('discipline_ranking', 'repeat_week_penalty', 5000, $group);
        $minDaysGap = $this->rules->intParam('discipline_ranking', 'min_days_gap', 2, $group);
        $recentGapPenalty = $this->rules->intParam('discipline_ranking', 'recent_gap_penalty', 10000, $group);
        $topNRandom = max(1, $this->rules->intParam('discipline_ranking', 'top_n_random', 3, $group));
        $teacherDayBonus = $this->rules->intParam('discipline_ranking', 'teacher_day_bonus', 8, $group);
        $progress = $date ? $this->semesterProgress($date, $currentSemester) : 1.0;
        $dateKey = $date?->format('Y-m-d');

        $preferencePenalty = $this->rules->isEnabled('teacher_preferences', $group) ? $this->rules->intParam('teacher_preferences', 'penalty', 400, $group) : 0;
        $ranked = $disciplines->map(function (CurriculumDiscipline $disc) use ($groupId, $currentSemester, $date, $dateKey, $progress, $teacherDayBonus, $lowHoursThreshold, $lowHoursBoost, $repeatWeekPenalty, $minDaysGap, $recentGapPenalty, $preferTeacherId, $avoidNewTeachers, $presentTeacherIds, $slot, $dayOfWeek, $preferencePenalty) {
            $remaining = app(ScheduleBudgetService::class)->remainingGroupForSemester($this->budgetVersionId, $this->cachedGroup($groupId), $disc->id, $currentSemester);

            // Равномерный темп: насколько дисциплина отстаёт от графика семестра.
            // Ожидаемо вычитано к концу этой недели = всего × доля прошедших недель.
            $total = $this->disciplineSemesterHours($disc->id, $currentSemester);
            $deficit = $total > 0 ? ($total * $progress) - ($total - $remaining) : $remaining;

            // Базовый счёт — отставание от графика; малочасовые, если отстают, — в приоритете.
            $score = ($remaining <= $lowHoursThreshold && $remaining > 0 && $deficit > 0) ? $lowHoursBoost : $deficit;

            // Преподаватель уже ведёт пары в этот день — меньше «одиночных» выходов.
            if ($dateKey && $teacherDayBonus > 0) {
                foreach ($this->disciplineTeacherIds($groupId, $disc->id) as $teacherId) {
                    if (! empty($this->teacherDayLessons[$teacherId][$dateKey])) {
                        $score += $teacherDayBonus;
                        break;
                    }
                }
            }

            // Штраф за повтор на этой неделе
            $weekCount = $this->weekDisciplineCount[$groupId][$disc->id] ?? 0;
            $score -= $weekCount * $repeatWeekPenalty;

            // Штраф, если дисциплину ставили недавно
            $lastDateStr = $this->disciplineLastDate[$groupId][$disc->id] ?? null;
            if ($lastDateStr && $date && Carbon::parse($lastDateStr)->diffInDays($date) < $minDaysGap) {
                $score -= $recentGapPenalty;
            }

            // Минимум 2 пары у преподавателя в день: продолжаем день того, у кого пока одна пара;
            // на последней паре не зовём того, кого в этот день ещё нет.
            $preferred = false;
            if ($dateKey && ($preferTeacherId || $avoidNewTeachers)) {
                $teacherIds = $this->disciplineTeacherIds($groupId, $disc->id);
                if ($preferTeacherId && in_array($preferTeacherId, $teacherIds, true)) {
                    $preferred = true;
                    $score += 100_000_000;
                } elseif ($avoidNewTeachers && $teacherIds !== []) {
                    $present = false;
                    foreach ($teacherIds as $teacherId) {
                        if (! empty($this->teacherDayLessons[$teacherId][$dateKey]) || in_array($teacherId, $presentTeacherIds, true)) {
                            $present = true;
                            break;
                        }
                    }
                    if (! $present) {
                        $score -= 10_000_000;
                    }
                }
            }

            // Пожелания преподавателя (нежелательная пара, свободный день) — штраф, не запрет.
            if ($slot !== null && $dayOfWeek !== null && $preferencePenalty > 0) {
                $teacherIds = $this->disciplineTeacherIds($groupId, $disc->id);
                if ($teacherIds) {
                    $score -= $preferencePenalty * min(array_map(fn ($t) => $this->teacherPreferencePenalty($t, $dayOfWeek, $slot), $teacherIds));
                }
            }

            return ['disc' => $disc, 'remaining' => $remaining, 'score' => $score, 'preferred' => $preferred];
        })->filter(fn ($item) => $item['remaining'] > 0)
            ->sortByDesc('score')
            ->values();

        if ($ranked->isEmpty()) {
            // Часы по плану вычитаны у всех дисциплин — сверх плана пары не ставим.
            return null;
        }

        // Продолжение дня преподавателя — без случайности; иначе топ-N с небольшой случайностью
        // (среди равных по «присутствию» вариантов), чтобы расписание не было детерминированным.
        if ($ranked->first()['preferred'] ?? false) {
            $picked = $ranked->first();
        } else {
            $top = $ranked->take($topNRandom);
            if ($avoidNewTeachers && $ranked->first()['score'] > -5_000_000) {
                $top = $top->filter(fn ($item) => $item['score'] > -5_000_000);
            }
            $picked = $top->random();
        }
        $typeCode = $this->pickLessonTypeForDiscipline($groupId, $picked['disc']->id, $currentSemester) ?? 'lecture';

        return ['discipline' => $picked['disc'], 'typeCode' => $typeCode];
    }

    /**
     * Сколько пар дисциплины ещё можно поставить сверх уже стоящих сегодня $placedToday (по остатку часов).
     */
    private function remainingPairsToday(Group $group, int $disciplineId, Carbon $date, int $placedToday): int
    {
        $remaining = app(ScheduleBudgetService::class)->remainingGroup($this->budgetVersionId, $group, $disciplineId, $date);

        return intdiv(max(0, $remaining - 2 * $placedToday), 2);
    }

    /**
     * Определяет тип занятия для дисциплины исходя из остатка часов по типам.
     * Порядок приоритета: лекции → практики → лабораторные.
     */
    private function pickLessonTypeForDiscipline(int $groupId, int $disciplineId, int $semesterNum): ?string
    {
        $sem = CurriculumSemester::where('discipline_id', $disciplineId)
            ->where('semester_number', $semesterNum)
            ->first();

        if (! $sem) {
            return 'lecture';
        }

        $order = $this->rules->arrayParam('lesson_type_order', 'order', ['lecture', 'practice', 'lab']);
        foreach ($order as $typeCode) {
            $total = match ($typeCode) {
                'practice' => $sem->hours_practice ?? 0,
                'lab' => $sem->hours_lab ?? 0,
                default => $sem->hours_lecture ?? 0,
            };

            if ($total <= 0) {
                continue;
            }

            $remaining = app(ScheduleBudgetService::class)->remainingGroupForSemester($this->budgetVersionId, $this->cachedGroup($groupId), $disciplineId, $semesterNum, $typeCode);
            if ($remaining >= 2) {
                return $typeCode;
            }
        }

        // Все часы исчерпаны — вернём лекцию (дисциплина будет отфильтрована позже)
        return null;
    }

    private function getLessonTypeId(string $typeCode): int
    {
        return $this->lessonTypeId($typeCode)
            ?? $this->lessonTypeId('lecture')
            ?? 1;
    }

    // ── Выбор преподавателя ────────────────────────────────────────────────

    private function pickTeacherForDiscipline(int $disciplineId, int $groupId, Carbon $date, int $lessonNumber, Building $targetBuilding, array $simulatedTeacherLoads = [], array $simulatedWindowSlotsMap = [], ?int $subgroupId = null, bool $enforceBuilding = true): ?Teacher
    {
        $currentSemesterNum = $this->cachedGroup($groupId)?->getCurrentSemester($date);
        $dateStr = $date->format('Y-m-d');

        $assignments = TeacherDisciplineSemester::whereHas('teacherDiscipline', function ($q) use ($disciplineId, $groupId, $subgroupId) {
            $q->where('discipline_id', $disciplineId)
                ->where(fn ($q2) => $q2->where('group_id', $groupId)->orWhereNull('group_id'))
                ->when($subgroupId, fn ($q3) => $q3->where('subgroup_id', $subgroupId));
        })->whereHas('curriculumSemester', fn ($q) => $q->where('semester_number', $currentSemesterNum))
            ->where('is_active', true)
            ->with('teacherDiscipline.teacher')
            ->orderBy('sort_order', 'asc')
            ->get();

        // Преподаватели идут по sort_order — приоритетный первым.
        // Если приоритетный не может взять конкретный слот (не работает в этот день,
        // конфликт, окно, другой корпус, перегрузка) — пробуем следующего по очереди,
        // а не бросаем дисциплину целиком. Это позволяет заполнять дни (например субботу),
        // когда основной преподаватель не работает.
        foreach ($assignments as $assignment) {
            $teacher = $assignment->teacherDiscipline->teacher;

            // У преподавателя должны оставаться часы по дисциплине
            if (! $teacher || ! $teacher->is_active || app(ScheduleBudgetService::class)->remainingTeacher($this->budgetVersionId, $this->cachedGroup($groupId), $disciplineId, $teacher, $date) < 2) {
                continue;
            }

            if (! $teacher->isAvailableOn($date, $lessonNumber)) {
                continue;
            }
            if ($this->conflictChecker->checkTeacherConflict($teacher->id, $dateStr, $lessonNumber)) {
                continue;
            }

            $teacherSimSlots = $simulatedWindowSlotsMap[$teacher->id] ?? [];
            if (! $this->canAssignToTeacherWithoutWindow($teacher->id, $dateStr, $lessonNumber, $teacherSimSlots)) {
                continue;
            }

            // За день у преподавателя один режим: только очно или только «д/о».
            if ($this->teacherModeClashes($teacher->id, $dateStr)) {
                continue;
            }
            // Корпус: один за день; Титова ↔ Нестерова — только переездом в обед.
            if ($this->currentDayMode !== 'distance'
                && ! $this->transfer()->fits($this->teacherDaySlotBuildings[$teacher->id][$dateStr] ?? [], $lessonNumber, $targetBuilding->id)) {
                continue;
            }

            // Преподаватель должен работать в этом корпусе (если корпуса заданы). «д/о» — из дома.
            if ($enforceBuilding && $this->currentDayMode !== 'distance') {
                $allowed = $this->getTeacherBuildingIds($teacher->id, $date);
                if (! empty($allowed) && ! in_array($targetBuilding->id, $allowed, true)) {
                    continue;
                }
            }

            $dbLoad = count($this->teacherDayLessons[$teacher->id][$dateStr] ?? []);
            $simLoad = $simulatedTeacherLoads[$teacher->id] ?? 0;
            $windowLoad = count($teacherSimSlots);
            if (($dbLoad + $simLoad + $windowLoad) >= $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
                continue;
            }
            if ($this->exceedsWeeklyHours($teacher, $date, $simLoad + $windowLoad)) {
                continue;
            }

            return $teacher;
        }

        return null;
    }

    /**
     * @return array{teacher: Teacher, building: Building}|null
     */
    private function pickTeacherForDisciplineFallback(int $disciplineId, int $groupId, Carbon $date, int $lessonNumber, array $simulatedTeacherLoads = [], array $simulatedWindowSlotsMap = []): ?array
    {
        $group = $this->cachedGroup($groupId);
        if (! $group) {
            return null;
        }

        $allowedBuildingIds = $this->allowedBuildingIds($group);

        foreach ($allowedBuildingIds as $buildingId) {
            $building = $this->cachedBuilding($buildingId);
            if (! $building) {
                continue;
            }

            $teacher = $this->pickTeacherForDiscipline(
                $disciplineId, $groupId, $date, $lessonNumber,
                $building,
                $simulatedTeacherLoads, $simulatedWindowSlotsMap,
                enforceBuilding: true,
            );

            if ($teacher) {
                return ['teacher' => $teacher, 'building' => $building];
            }
        }

        return null;
    }

    /**
     * Параллельные занятия: помимо основного преподавателя, возвращает остальных
     * назначенных на дисциплину преподавателей, свободных на этом слоте. Они ведут
     * пару одновременно, каждый в своей аудитории (не делят часы — каждому полная нагрузка).
     *
     * @return array<int, Teacher>
     */
    private function pickParallelCoTeachers(int $disciplineId, int $groupId, Carbon $date, int $lessonNumber, int $primaryTeacherId, Building $building, array $simulatedTeacherLoads, array $simulatedWindowSlotsMap): array
    {
        $currentSemesterNum = $this->cachedGroup($groupId)?->getCurrentSemester($date);
        $dateStr = $date->format('Y-m-d');

        $assignments = TeacherDisciplineSemester::whereHas('teacherDiscipline', function ($q) use ($disciplineId, $groupId) {
            $q->where('discipline_id', $disciplineId)
                ->where(fn ($q2) => $q2->where('group_id', $groupId)->orWhereNull('group_id'));
        })->whereHas('curriculumSemester', fn ($q) => $q->where('semester_number', $currentSemesterNum))
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with('teacherDiscipline.teacher')
            ->get();

        $result = [];
        $seen = [$primaryTeacherId => true];

        foreach ($assignments as $assignment) {
            $teacher = $assignment->teacherDiscipline->teacher;
            if (! $teacher || isset($seen[$teacher->id])) {
                continue;
            }
            $seen[$teacher->id] = true;
            if (! $teacher->is_active || app(ScheduleBudgetService::class)->remainingTeacher($this->budgetVersionId, $this->cachedGroup($groupId), $disciplineId, $teacher, $date) < 2) {
                continue;
            }

            if (! $teacher->isAvailableOn($date, $lessonNumber)) {
                continue;
            }
            if ($this->conflictChecker->checkTeacherConflict($teacher->id, $dateStr, $lessonNumber)) {
                continue;
            }
            // Корпус дня преподавателя должен совпадать (параллель — в одном корпусе).
            // За день у преподавателя один режим: только очно или только «д/о».
            if ($this->teacherModeClashes($teacher->id, $dateStr)) {
                continue;
            }
            if ($this->currentDayMode !== 'distance'
                && ! $this->transfer()->fits($this->teacherDaySlotBuildings[$teacher->id][$dateStr] ?? [], $lessonNumber, $building->id)) {
                continue;
            }
            // И преподаватель должен работать в этом корпусе.
            $allowed = $this->getTeacherBuildingIds($teacher->id, $date);
            if (! empty($allowed) && ! in_array($building->id, $allowed, true)) {
                continue;
            }
            $simLoad = ($simulatedTeacherLoads[$teacher->id] ?? 0) + count($simulatedWindowSlotsMap[$teacher->id] ?? []);
            $load = count($this->teacherDayLessons[$teacher->id][$dateStr] ?? []) + $simLoad;
            if ($load >= $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
                continue;
            }
            if ($this->exceedsWeeklyHours($teacher, $date, $simLoad)) {
                continue;
            }

            $result[] = $teacher;
        }

        return $result;
    }

    private function canAssignToTeacherWithoutWindow(int $teacherId, string $date, int $lessonNumber, array $additionalSlots = []): bool
    {
        $existing = array_merge($this->teacherDayLessons[$teacherId][$date] ?? [], $additionalSlots);
        if (empty($existing)) {
            return true;
        }

        foreach ($existing as $ex) {
            if (abs($ex - $lessonNumber) === 1) {
                return true;
            }
        }

        return false;
    }

    // ── Выбор аудитории ────────────────────────────────────────────────────

    private function pickRoomForLesson(int $buildingId, int $studentsCount, CurriculumDiscipline $discipline, Carbon $date, int $lessonNumber, ?Teacher $teacher, string $typeCode = 'lecture', array $excludeRoomIds = []): ?Room
    {
        $query = Room::where('building_id', $buildingId)
            ->where('is_active', true)
            ->where('is_available_for_booking', true)
            ->when($this->rules->isEnabled('room_capacity'), fn ($q) => $q->where('capacity', '>=', $studentsCount))
            ->when($excludeRoomIds, fn ($q) => $q->whereNotIn('id', $excludeRoomIds));

        // Лабораторные → аудитория с лабораторным оборудованием
        if ($discipline->requires_lab || $typeCode === 'lab') {
            $query->whereHas('roomType', fn ($q) => $q->where('requires_lab', true));
        }

        // Профиль аудитории: дисциплина требует конкретный тип кабинета
        // (например, «Информатика» → только «Компьютерный класс»).
        // + тип аудитории из ограничений дисциплины (карточка дисциплины), если в плане не задан.
        $requiredRoomType = $discipline->required_room_type_id
            ?: ($this->rules->isEnabled('discipline_rules') ? DisciplineRuleBook::for($discipline)?->room_type_id : null);
        if ($requiredRoomType) {
            $query->where('room_type_id', $requiredRoomType);
        }

        if ($teacher) {
            $personalRoomPriorities = $this->teacherRoomPriorities($teacher);
            $personalRoomIds = array_keys($personalRoomPriorities);
            if (! empty($personalRoomIds)) {
                $caseWhen = 'CASE id';
                foreach ($personalRoomIds as $idx => $roomId) {
                    // 1 — главный кабинет, 2 — запасной…; приоритет 0 — закреплён без ранга.
                    $priority = (int) ($personalRoomPriorities[$roomId] ?? 0);
                    $priority = $priority > 0 ? $priority : 50;
                    $caseWhen .= " WHEN {$roomId} THEN {$priority}";
                }
                $caseWhen .= ' ELSE 1000 END ASC';
                $query->orderByRaw($caseWhen);
            }
        }

        foreach ($query->get() as $room) {
            if (! $this->conflictChecker->checkRoomConflict($room->id, $date->format('Y-m-d'), $lessonNumber)) {
                return $room;
            }
        }

        return null;
    }

    private function pickRoomForLessonFallback(int $studentsCount, CurriculumDiscipline $discipline, Carbon $date, int $lessonNumber, ?Teacher $teacher, string $typeCode = 'lecture', array $allowedBuildingIds = [], array $excludeRoomIds = []): ?Room
    {
        $query = Room::where('is_active', true)
            ->where('is_available_for_booking', true)
            ->when($this->rules->isEnabled('room_capacity'), fn ($q) => $q->where('capacity', '>=', $studentsCount))
            ->when($excludeRoomIds, fn ($q) => $q->whereNotIn('id', $excludeRoomIds));

        // Не выходим за пределы разрешённых корпусов группы
        if (! empty($allowedBuildingIds)) {
            $query->whereIn('building_id', $allowedBuildingIds);
        }

        if ($discipline->requires_lab || $typeCode === 'lab') {
            $query->whereHas('roomType', fn ($q) => $q->where('requires_lab', true));
        }

        // Профиль аудитории: дисциплина требует конкретный тип кабинета.
        // + тип аудитории из ограничений дисциплины (карточка дисциплины), если в плане не задан.
        $requiredRoomType = $discipline->required_room_type_id
            ?: ($this->rules->isEnabled('discipline_rules') ? DisciplineRuleBook::for($discipline)?->room_type_id : null);
        if ($requiredRoomType) {
            $query->where('room_type_id', $requiredRoomType);
        }

        if (! is_null($teacher)) {
            $teacherRoomPriorities = $this->teacherRoomPriorities($teacher);
            $personalRoomIds = array_keys($teacherRoomPriorities);
            if (! empty($personalRoomIds)) {
                $caseWhen = 'CASE id';
                foreach ($personalRoomIds as $idx => $roomId) {
                    // 1 — главный кабинет, 2 — запасной…; приоритет 0 — закреплён без ранга.
                    $priority = (int) ($teacherRoomPriorities[$roomId] ?? 0);
                    $priority = $priority > 0 ? $priority : 50;
                    $caseWhen .= " WHEN {$roomId} THEN {$priority}";
                }
                $caseWhen .= ' ELSE 1000 END ASC';
                $query->orderByRaw($caseWhen);
            }
        }

        foreach ($query->get() as $room) {
            if (! $this->conflictChecker->checkRoomConflict($room->id, $date->format('Y-m-d'), $lessonNumber)) {
                return $room;
            }
        }

        return null;
    }

    /**
     * Разрешённые группе корпуса (из group_buildings, primary первым).
     * Если не заданы — все активные корпуса, кроме спортивных (они для физкультуры).
     *
     * @return array<int>
     */
    private function allowedBuildingIds(Group $group): array
    {
        $ids = GroupBuilding::where('group_id', $group->id)
            ->orderBy('is_primary', 'desc')
            ->pluck('building_id')
            ->all();

        if (! empty($ids)) {
            return $ids;
        }

        return Building::where('is_active', true)
            ->where('name', 'not like', '%спорт%')
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * Определяет корпус для группы на конкретную дату.
     * Порядок:
     *   1) GroupDayBuilding (назначение на конкретную дату вручную/авто),
     *   2) из разрешённых корпусов группы — если их несколько, распределяем по дням недели
     *      (один корпус на день, неделя за неделей одинаково),
     *   3) первый активный корпус.
     */
    private function pickBuildingForGroupDay(Group $group, Carbon $date): Building
    {
        $dayBuilding = GroupDayBuilding::where('group_id', $group->id)
            ->whereDate('date', $date->toDateString())
            ->first();
        if ($dayBuilding && $dayBuilding->building_id) {
            return Building::find($dayBuilding->building_id) ?? Building::where('is_active', true)->first();
        }

        $ids = $this->allowedBuildingIds($group);
        if (empty($ids)) {
            return Building::where('is_active', true)->first();
        }

        // Один корпус — всегда он. Несколько — по стратегии: чередуем по дню недели
        // или всегда основной (primary_only).
        $strategy = $this->rules->param('building_rotation', 'strategy', 'by_weekday', $group);
        $idx = (count($ids) === 1 || $strategy === 'primary_only')
            ? 0
            : (((int) $date->format('N') - 1) % count($ids));

        return Building::find($ids[$idx])
            ?? Building::find($ids[0])
            ?? Building::where('is_active', true)->first();
    }

    // ── Вспомогательные ────────────────────────────────────────────────────

    private function isExam(CurriculumDiscipline $discipline, int $typeId): bool
    {
        $code = $this->lessonTypeCodesById[$typeId] ?? null;
        if ($code && in_array($code, ['exam', 'test', 'diff_test'], true)) {
            return true;
        }

        return $discipline->isExamCategory();
    }

    private function getPracticeDisciplineId(Group $group, ?Carbon $date = null): ?int
    {
        $assignment = $this->cachedAssignment($group, $date);
        if (! $assignment) {
            return null;
        }

        return CurriculumDiscipline::where('curriculum_plan_id', $assignment->curriculum_plan_id)
            ->where('category', 'practice')
            ->first()?->id;
    }

    private function createVersion(string $periodType, Carbon $dateFrom, Carbon $dateTo, array $groupIds, ?string $name = null): ScheduleVersion
    {
        $academicYear = AcademicYear::where('is_current', true)->first();

        return ScheduleVersion::create([
            'name' => $name ?? 'Автогенерация ('.$dateFrom->format('d.m').' - '.$dateTo->format('d.m').')',
            'academic_year_id' => $academicYear?->id,
            'date_from' => $dateFrom->toDateString(),
            'date_to' => $dateTo->toDateString(),
            'period_type' => $periodType,
            'status' => 'generating',
            'generation_type' => 'auto',
            'created_by' => auth()->id(),
        ]);
    }

    private function getGroups(array $groupIds): array
    {
        if (empty($groupIds)) {
            return Group::with('academicYear')->where('is_active', true)->where('status', 'active')->get()->all();
        }

        return Group::with('academicYear')->whereIn('id', $groupIds)->get()->all();
    }
}
