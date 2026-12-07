<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\Holiday;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherDisciplineSemester;
use App\Models\Vacation;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * У группы в учебный день не меньше N пар (правило `group_min_lessons`, обычно 3).
 * Дни практики/экзаменов (служебная отметка без преподавателя и кабинета) не трогаются.
 *
 * Для дня с 1..N-1 парами по порядку:
 *  1) добрать пары вплотную к дню (без окон): очно — преподаватели, которые в этот день
 *     уже в колледже в этом корпусе, или «сдвоенная» пара нового преподавателя; иначе
 *     «д/о» в конце дня (как у диспетчера: очные пары, потом «д/о», без возврата в колледж);
 *  2) перенести пары короткого дня в другие дни группы этой недели (вплотную к их парам);
 *  3) убрать оставшиеся пары короткого дня (пустой день лучше, чем 1–2 пары).
 * Физкультура не переносится; если день физкультуры не добирается до N пар, выезд на этой
 * неделе убирается (физкультура идёт не каждую неделю).
 */
final class GroupMinPairsEnforcer
{
    /** @var array<int, Teacher|null> */
    private array $teachers = [];

    /** @var array<int, ScheduleLesson> Две пары, только что добавленные addDoubleAt. */
    private array $lastDouble = [];

    public function __construct(private SchedulingRuleResolver $rules) {}

    /**
     * @return array{added: int, moved: int, removed: int}
     */
    public function enforce(int $versionId): array
    {
        $this->rules->load();
        $stats = ['added' => 0, 'moved' => 0, 'removed' => 0];

        $lessons = ScheduleLesson::where('version_id', $versionId)->where('status', '!=', 'cancelled')->get();

        foreach ($lessons->groupBy(fn ($l) => $l->group_id.'|'.Carbon::parse($l->date)->format('Y-m-d')) as $key => $dayLessons) {
            [$groupId, $date] = explode('|', $key);
            $group = Group::find((int) $groupId);
            if (! $group || ! $this->rules->isEnabled('group_min_lessons', $group)) {
                continue;
            }
            $min = max(1, $this->rules->intParam('group_min_lessons', 'min', 3, $group));

            // Те же дни, что и в проверке конфликтов (правило «Дни с обязательной проверкой минимума»).
            $weekdays = array_map('intval', $this->rules->arrayParam('min_lessons_check_weekdays', 'days', [1, 2, 3, 4, 5], $group));
            if (! in_array(SchoolCalendar::weekday($date), $weekdays, true) || $group->isOnPractice(Carbon::parse($date))) {
                continue;
            }

            $day = $this->groupDay($versionId, (int) $groupId, $date);
            if ($day->isEmpty() || $this->isServiceDay($day) || $this->slotCount($day) >= $min) {
                continue;
            }

            // 1) Добрать: преподаватели, уже работающие в этот день; затем «сдвоенная пара»
            //    нового преподавателя (2 пары подряд — не поездка ради одной пары).
            $day = $this->extendDay($group, $date, $day, $versionId, $min, $stats);
            if ($this->slotCount($day) >= $min) {
                continue;
            }

            // 2) Очно не набирается — весь день в «д/о» и добор дистанционными парами.
            if ($this->tryConvertToDistance($day, $versionId)) {
                $day = $this->extendDay($group, $date, $this->groupDay($versionId, (int) $groupId, $date), $versionId, $min, $stats);
                if ($this->slotCount($day) >= $min) {
                    continue;
                }
            }

            $stats['moved'] += $this->rebalanceShortDay($group, $date, $versionId, $min);
            $day = $this->groupDay($versionId, $group->id, $date);
            if ($this->slotCount($day) >= $min) {
                continue;
            }

            // День физкультуры, к которому не добрать пар: физкультура идёт не каждую неделю —
            // выезд на этой неделе убираем (группа поедет в другую неделю), остальные пары дня
            // переносим в другие дни.
            foreach ($day->filter(fn ($l) => $l->discipline?->category === 'pe') as $pe) {
                if ($pe->is_auto_generated) {
                    $pe->delete();
                    $stats['removed']++;
                }
            }
            $day = $day->reject(fn ($l) => $l->discipline?->category === 'pe' && $l->trashed());

            // 3) Перенести в другие дни недели, 4) иначе убрать.
            foreach ($day->groupBy('lesson_number')->sortKeysDesc() as $unit) {
                if ($this->tryMoveUnit($group, $unit, $date, $versionId)) {
                    $stats['moved'] += $unit->count();
                } else {
                    foreach ($unit as $lesson) {
                        if ($lesson->is_auto_generated) {
                            $lesson->delete();
                            $stats['removed']++;
                        }
                    }
                }
            }
        }

        // Пустые учебные дни групп (не практика, не каникулы) — собрать день с нуля.
        $this->buildEmptyDays($versionId, $stats);

        return $stats;
    }

    private function rebalanceShortDay(Group $group, string $date, int $versionId, int $minimum): int
    {
        $moved = 0;
        $targetDate = Carbon::parse($date);
        for ($attempt = 0; $attempt < $minimum; $attempt++) {
            $day = $this->groupDay($versionId, $group->id, $date);
            $slots = $day->pluck('lesson_number')->unique()->sort()->values();
            if ($slots->isEmpty() || $slots->count() >= $minimum) {
                break;
            }
            $donors = ScheduleLesson::where('version_id', $versionId)->where('group_id', $group->id)
                ->whereBetween('date', [$targetDate->copy()->startOfWeek()->toDateString(), $targetDate->copy()->endOfWeek()->toDateString()])
                ->where('status', '!=', 'cancelled')->whereDate('date', '!=', $date)->get()
                ->groupBy(fn ($lesson) => $lesson->date->toDateString())
                ->filter(fn ($rows) => $rows->pluck('lesson_number')->unique()->count() > $minimum)
                ->sortByDesc(fn ($rows) => $rows->pluck('lesson_number')->unique()->count());
            $placed = false;
            foreach ($donors as $rows) {
                foreach ($rows->where('is_pinned', false)->where('is_parallel_secondary', false) as $lesson) {
                    if ($group->getCurrentSemester($lesson->date) !== $group->getCurrentSemester($targetDate)) {
                        continue;
                    }
                    foreach ([$slots->min() - 1, $slots->max() + 1] as $slot) {
                        if (! $this->slotAllowed($group, $date, $slot)) {
                            continue;
                        }
                        $plan = app(MovePlanner::class)->plan($lesson->id, ['type' => 'move', 'date' => $date, 'slot' => $slot]);
                        if ($plan['status'] === 'bad' || empty($plan['operations'])) {
                            continue;
                        }
                        try {
                            app(ScheduleMutationService::class)->applyPlan($plan['operations'], null, 'Выравнивание нагрузки между длинным и коротким днём');
                        } catch (ValidationException|QueryException) {
                            continue;
                        }
                        $moved++;
                        $placed = true;
                        break 3;
                    }
                }
            }
            if (! $placed) {
                break;
            }
        }

        return $moved;
    }

    public function completePinnedDays(int $versionId): int
    {
        $this->rules->load();
        $stats = ['added' => 0, 'moved' => 0, 'removed' => 0];
        $days = ScheduleLesson::with('group', 'discipline', 'lessonType')->where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')->get()
            ->groupBy(fn ($lesson) => $lesson->group_id.'|'.$lesson->date->toDateString())
            ->filter(fn ($day) => $day->contains('is_pinned', true));
        foreach ($days as $day) {
            $group = $day->first()->group;
            $date = $day->first()->date->toDateString();
            if (! $group || $group->isOnPractice(Carbon::parse($date)) || $this->isServiceDay($day)) {
                continue;
            }
            $slots = $day->pluck('lesson_number')->unique()->sort()->values();
            $gaps = array_values(array_diff(range($slots->min(), $slots->max()), $slots->all()));
            foreach ($gaps as $gap) {
                $current = $this->groupDay($versionId, $group->id, $date);
                if ($current->contains('lesson_number', $gap)) {
                    continue;
                }
                $buildingId = $this->dayBuilding($current);
                if (in_array($gap + 1, $gaps, true) && $this->slotAllowed($group, $date, $gap)
                    && $this->slotAllowed($group, $date, $gap + 1)
                    && $this->addDoubleAt($group, $date, [$gap, $gap + 1], false, $buildingId, $versionId)) {
                    $stats['added'] += 2;
                } else {
                    $stats['added'] += $this->tryAddPair($group, $date, $current, $versionId, false, true, [$gap]);
                }
            }
            if ($this->rules->isEnabled('group_min_lessons', $group)) {
                $minimum = max(1, $this->rules->intParam('group_min_lessons', 'min', 3, $group));
                $this->extendDay($group, $date, $this->groupDay($versionId, $group->id, $date), $versionId, $minimum, $stats);
            }
        }

        return $stats['added'];
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $day
     * @param  array{added: int, moved: int, removed: int}  $stats
     * @return Collection<int, ScheduleLesson>
     */
    private function extendDay(Group $group, string $date, Collection $day, int $versionId, int $min, array &$stats): Collection
    {
        // У преподавателя минимум 2 пары в день: одну пару — только тому, кто в этот день уже
        // работает; новому в этот день преподавателю — сразу 2 пары подряд у этой группы (очно
        // или «д/о»-хвост). Если по недельным часам группы остаётся место только на одну пару,
        // сдвоенная пара всё равно лучше одиночной: группа получает одну пару сверх плана недели
        // (часы дисциплины не превышаются). Одиночная «д/о» новому преподавателю — только в
        // крайнем случае (иначе у группы < 3 пар).
        for ($guard = 0; $guard < 6 && $this->slotCount($day) < $min; $guard++) {
            $added = $this->tryAddPair($group, $date, $day, $versionId, false)
                ?: $this->tryAddDouble($group, $date, $day, $versionId)
                ?: $this->tryAddPair($group, $date, $day, $versionId, true)
                ?: $this->tryAddDouble($group, $date, $day, $versionId, true)
                ?: $this->tryAddDouble($group, $date, $day, $versionId, false, overflow: 1)
                ?: $this->tryAddDouble($group, $date, $day, $versionId, true, overflow: 1)
                ?: $this->tryAddPair($group, $date, $day, $versionId, true, allowNewTeacher: true);
            if ($added === 0) {
                break;
            }
            $stats['added'] += $added;
            $day = $this->groupDay($versionId, $group->id, $date);
        }

        return $day;
    }

    /**
     * Новый в этот день преподаватель группы ведёт 2 пары подряд вплотную к дню.
     *
     * @param  Collection<int, ScheduleLesson>  $day
     */
    private function tryAddDouble(Group $group, string $date, Collection $day, int $versionId, bool $distanceTail = false, int $overflow = 0): int
    {
        if ($distanceTail && ! $this->rules->isEnabled('distance_fallback', $group)) {
            return 0;
        }
        $allDistance = $day->every(fn ($l) => (bool) $l->is_distance);
        // $distanceTail — сдвоенная «д/о» в конец дня (после очных пар «д/о» можно).
        $isDistance = $distanceTail || $allDistance;
        $buildingId = $this->dayBuilding($day);
        $slots = $day->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
        $max = $this->rules->intParam('pairs_per_day', 'max', 5, $group) ?: 5;
        if ($slots->count() + 2 > $max || ! $this->groupHasWeekCapacity($group, $date, $versionId, 2, $overflow)) {
            return 0;
        }

        // После «д/о» в колледж не возвращаются: очная пара в конец — только если последняя пара очная.
        // «д/о»-хвост — только в конец (в начало — если весь день «д/о»).
        $pairs = $isDistance && ! $allDistance ? [] : [[$slots->min() - 2, $slots->min() - 1]];
        if ($isDistance || ! $this->lastIsDistance($day)) {
            array_unshift($pairs, [$slots->max() + 1, $slots->max() + 2]);
        }

        foreach ($pairs as $pair) {
            if (! $this->slotAllowed($group, $date, $pair[0]) || ! $this->slotAllowed($group, $date, $pair[1])) {
                continue;
            }
            if ($this->addDoubleAt($group, $date, $pair, $isDistance, $buildingId, $versionId)) {
                // Сверх недельного лимита группы — убрать крайнюю пару в другом длинном дне недели.
                if ($overflow > 0 && ! $this->groupHasWeekCapacity($group, $date, $versionId, 0)) {
                    if (! $this->trimWeek($group, $date, $versionId)) {
                        foreach ($this->lastDouble as $created) {
                            $created->delete();
                        }

                        continue;
                    }

                    return 1;
                }

                return 2;
            }
        }

        return 0;
    }

    /**
     * @param  array{0: int, 1: int}  $pair
     */
    private function addDoubleAt(Group $group, string $date, array $pair, bool $isDistance, int $buildingId, int $versionId): bool
    {
        foreach ($this->teacherCandidates($group, $date) as [$teacher, $discipline]) {
            if (! app(ScheduleBudgetService::class)->canAdd($versionId, $group, $discipline->id, $teacher, Carbon::parse($date), 2)
                || ! app(ScheduleBudgetService::class)->lessonTypeId($versionId, $group, $discipline->id, Carbon::parse($date), 2)
                || ! $this->disciplineFits($group, $discipline, $date, [$pair[0], $pair[1]], $versionId)) {
                continue;
            }
            if (! $this->teacherCanTake($teacher, $date, $pair[0], $isDistance, $buildingId, $versionId, true, 2)
                || ! $this->teacherCanTake($teacher, $date, $pair[1], $isDistance, $buildingId, $versionId, true, 2)) {
                continue;
            }
            if (! $isDistance && ! $this->teacherWorksInBuilding($teacher, $buildingId, $date)) {
                continue;
            }
            $room1 = $isDistance ? null : $this->freeRoom($buildingId, $date, $pair[0], $versionId);
            $room2 = $isDistance ? null : $this->freeRoom($buildingId, $date, $pair[1], $versionId);
            if (! $isDistance && (! $room1 || ! $room2)) {
                continue;
            }
            $this->lastDouble = [
                $this->createLesson($versionId, $group, $date, $pair[0], $discipline, $teacher, $room1, $buildingId, $isDistance),
                $this->createLesson($versionId, $group, $date, $pair[1], $discipline, $teacher, $room2, $buildingId, $isDistance),
            ];

            return true;
        }

        return false;
    }

    /**
     * Весь день группы → «д/о», если в нём нет физкультуры и у его преподавателей нет других
     * очных пар в этот день.
     *
     * @param  Collection<int, ScheduleLesson>  $day
     */
    private function tryConvertToDistance(Collection $day, int $versionId): bool
    {
        if ($day->isEmpty() || $day->first()->is_distance || ! $this->rules->isEnabled('distance_fallback')
            || $day->contains(fn ($l) => ! $l->is_auto_generated || $l->discipline?->category === 'pe' || $l->is_pinned)) {
            return false;
        }
        $date = Carbon::parse($day->first()->date)->format('Y-m-d');
        $ids = $day->pluck('id')->all();
        foreach ($day->pluck('teacher_id')->filter()->unique() as $teacherId) {
            $otherCollege = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacherId)
                ->whereDate('date', $date)->where('status', '!=', 'cancelled')->where('is_distance', false)
                ->whereNotIn('id', $ids)->exists();
            if ($otherCollege) {
                return false;
            }
        }
        foreach ($day as $lesson) {
            $lesson->update(['is_distance' => true, 'room_id' => null, 'building_id' => null]);
        }

        return true;
    }

    /**
     * Учебный день группы без пар (не практика, не каникулы/праздник) — собрать с нуля:
     * сначала очно в основном корпусе, иначе «д/о». Если меньше минимума не собрать — откат.
     *
     * @param  array{added: int, moved: int, removed: int}  $stats
     */
    private function buildEmptyDays(int $versionId, array &$stats): void
    {
        $version = ScheduleVersion::find($versionId);
        if (! $version?->date_from || ! $version->date_to) {
            return;
        }
        $from = Carbon::parse($version->date_from)->startOfDay();
        $to = Carbon::parse($version->date_to)->startOfDay();

        $groupIds = ScheduleLesson::where('version_id', $versionId)->distinct()->pluck('group_id');
        foreach (Group::whereIn('id', $groupIds)->where('is_active', true)->get() as $group) {
            if (! $this->rules->isEnabled('group_min_lessons', $group)) {
                continue;
            }
            $min = max(1, $this->rules->intParam('group_min_lessons', 'min', 3, $group));
            $weekdays = array_map('intval', $this->rules->arrayParam('min_lessons_check_weekdays', 'days', [1, 2, 3, 4, 5], $group));
            $working = array_map('intval', $group->getWorkingDays());

            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $date = $d->format('Y-m-d');
                if (! in_array(SchoolCalendar::weekday($d), $working, true) || ! in_array(SchoolCalendar::weekday($d), $weekdays, true)
                    || $group->isOnPractice($d) || $this->isHoliday($date)
                    || ScheduleLesson::where('version_id', $versionId)->where('group_id', $group->id)->whereDate('date', $date)->exists()) {
                    continue;
                }

                $allowed = array_map('intval', $group->getAllowedLessonNumbersForDay(SchoolCalendar::weekday($d)));
                if (empty($allowed)) {
                    $allowed = $group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7];
                }
                sort($allowed);
                $primary = (int) (GroupBuilding::where('group_id', $group->id)->orderByDesc('is_primary')->value('building_id') ?? 0);

                foreach ([false, true] as $isDistance) {
                    if ($isDistance && ! $this->rules->isEnabled('distance_fallback', $group)) {
                        continue;
                    }
                    if (! $isDistance && ! $primary) {
                        continue;
                    }
                    // Первая пара дня — «сдвоенная» (2 пары подряд с первого разрешённого слота).
                    if (count($allowed) < 2) {
                        continue;
                    }
                    if (! $this->groupHasWeekCapacity($group, $date, $versionId, 2)) {
                        break; // часы недели уже набраны — ниже перераспределим из длинных дней
                    }
                    if (! $this->addDoubleAt($group, $date, [$allowed[0], $allowed[1]], $isDistance, $primary, $versionId)) {
                        continue;
                    }
                    $day = $this->extendDay($group, $date, $this->groupDay($versionId, $group->id, $date), $versionId, $min, $stats);
                    if ($this->slotCount($day) >= $min) {
                        $stats['added'] += 2;
                        break;
                    }
                    // Не собрали — откат.
                    $day->each->delete();
                }

                // Часы недели уже набраны в других днях (по 4–5 пар) — переносим крайние пары
                // длинных дней в пустой день: лучше 4-4-4-3-3, чем 5-5-4-4 и пустой день.
                if (! ScheduleLesson::where('version_id', $versionId)->where('group_id', $group->id)->whereDate('date', $date)->exists()) {
                    // Сначала очно (+ «д/о» в конце); если очно выходят поездки ради одной пары —
                    // весь день «д/о».
                    $stats['moved'] += $this->rebalanceIntoDay($group, $date, $allowed, $min, $versionId)
                        ?: $this->rebalanceIntoDay($group, $date, $allowed, $min, $versionId, true);
                }
            }
        }
    }

    /**
     * Переносит крайние пары длинных дней группы (больше минимума) в пустой день подряд
     * с первой разрешённой пары. Если минимум не набирается — всё возвращается назад.
     *
     * @param  array<int, int>  $allowed
     */
    private function rebalanceIntoDay(Group $group, string $date, array $allowed, int $min, int $versionId, bool $onlyDistance = false): int
    {
        if ($onlyDistance && ! $this->rules->isEnabled('distance_fallback', $group)) {
            return 0;
        }
        $from = Carbon::parse($date)->startOfWeek();
        $primary = (int) (GroupBuilding::where('group_id', $group->id)->orderByDesc('is_primary')->value('building_id') ?? 0);
        $moved = []; // [lesson, original attributes]
        $nextIndex = 0;
        $dayMode = null; // [isDistance, buildingId]

        for ($guard = 0; $guard < 10 && $nextIndex < count($allowed); $guard++) {
            $slot = $allowed[$nextIndex];
            $placed = false;

            // Доноры: другие дни недели этой группы, где пар больше минимума (сначала самые длинные).
            $donors = collect(range(0, 6))->map(fn ($i) => $from->copy()->addDays($i)->format('Y-m-d'))
                ->reject(fn ($d) => $d === $date)
                ->map(fn ($d) => [$d, $this->groupDay($versionId, $group->id, $d)])
                ->filter(fn ($x) => ! $x[1]->isEmpty() && ! $this->isServiceDay($x[1]) && $this->slotCount($x[1]) > $min)
                ->sortByDesc(fn ($x) => $this->slotCount($x[1]));

            // Кандидаты — крайние пары доноров. Сначала пары преподавателей, у которых в новом
            // дне пока одна пара (чтобы никто не ехал ради одной пары).
            $movedTeachers = collect($moved)->map(fn ($m) => (int) $m[0]->teacher_id)->countBy();
            $candidates = [];
            foreach ($donors as [$donorDate, $donorDay]) {
                $units = $donorDay->groupBy('lesson_number');
                $maxSlot = (int) $units->keys()->max();
                $minSlot = (int) $units->keys()->min();
                foreach (array_unique([$maxSlot, $minSlot]) as $edge) {
                    $unit = $units->get($edge);
                    if ($unit) {
                        $teacherId = (int) $unit->first()->teacher_id;
                        $candidates[] = [($movedTeachers[$teacherId] ?? 0) === 1 ? 0 : 1, $unit, null];
                    }
                }
                // Вторая от края пара: её место занимает крайняя пара (окно не появляется).
                foreach ([[$maxSlot - 1, $maxSlot], [$minSlot + 1, $minSlot]] as [$inner, $edge]) {
                    if ($inner !== $edge && $units->has($inner) && $units->has($edge)) {
                        $teacherId = (int) $units->get($inner)->first()->teacher_id;
                        $candidates[] = [($movedTeachers[$teacherId] ?? 0) === 1 ? 2 : 3, $units->get($inner), $units->get($edge)];
                    }
                }
            }
            usort($candidates, fn ($a, $b) => $a[0] <=> $b[0]);

            foreach ($candidates as [, $unit, $shiftUnit]) {
                if ($shiftUnit && $shiftUnit->contains(fn ($l) => $l->discipline?->category === 'pe' || ! $l->teacher_id || $l->is_pinned)) {
                    continue;
                }
                if (! $unit || $unit->contains(fn ($l) => $l->discipline?->category === 'pe' || ! $l->teacher_id || $l->is_pinned)) {
                    continue;
                }
                // Сначала очно (если день ещё не ушёл в «д/о»), иначе «д/о» в конце дня.
                $buildingId = $dayMode[1] ?? ($unit->first()->is_distance ? $primary : (int) $unit->first()->building_id);
                $modes = ($onlyDistance || ($dayMode[0] ?? false)) ? [true] : [false, true];
                $ok = false;
                foreach ($modes as $isDistance) {
                    if ($isDistance && ! $this->rules->isEnabled('distance_fallback', $group)) {
                        continue;
                    }
                    $rooms = [];
                    $ok = true;
                    foreach ($unit as $lesson) {
                        $teacher = $this->teacher((int) $lesson->teacher_id);
                        if (! $teacher || ! $this->teacherCanTake($teacher, $date, $slot, $isDistance, $buildingId, $versionId, true, 1, true)
                            || (! $isDistance && ! $this->teacherWorksInBuilding($teacher, $buildingId, $date))) {
                            $ok = false;
                            break;
                        }
                        if (! $isDistance) {
                            $roomId = $this->freeRoom($buildingId, $date, $slot, $versionId, $rooms);
                            if (! $roomId) {
                                $ok = false;
                                break;
                            }
                            $rooms[$lesson->id] = $roomId;
                        }
                    }
                    if ($ok) {
                        break;
                    }
                }
                if (! $ok) {
                    continue;
                }

                $movedBefore = count($moved);
                $vacated = (int) $unit->first()->lesson_number;
                $donorDate = Carbon::parse($unit->first()->date)->format('Y-m-d');
                foreach ($unit as $lesson) {
                    $moved[] = [$lesson, $lesson->only(['date', 'lesson_number', 'room_id', 'building_id', 'is_distance'])];
                    $lesson->update([
                        'date' => $date, 'lesson_number' => $slot, 'room_id' => $rooms[$lesson->id] ?? null,
                        'building_id' => $isDistance ? null : $buildingId, 'is_distance' => $isDistance,
                    ]);
                }
                if ($shiftUnit && ! $this->shiftInto($shiftUnit, $donorDate, $vacated, $versionId, $moved)) {
                    foreach (array_reverse(array_slice($moved, $movedBefore)) as [$lesson, $original]) {
                        $lesson->update($original);
                    }
                    $moved = array_slice($moved, 0, $movedBefore);

                    continue;
                }
                $dayMode = [$isDistance, $buildingId];
                $placed = true;
                break;
            }

            if (! $placed) {
                break;
            }
            $nextIndex++;
            if ($this->slotCount($this->groupDay($versionId, $group->id, $date)) >= $min && $this->noSingleTrips($date, $versionId, $moved)) {
                return count($moved);
            }
        }

        // Минимум не набрался — возвращаем всё на место.
        foreach (array_reverse($moved) as [$lesson, $original]) {
            $lesson->update($original);
        }

        return 0;
    }

    /**
     * Сдвигает пару дня на освободившийся соседний слот (преподаватель свободен и работает,
     * кабинет — тот же или свободный в том же корпусе).
     *
     * @param  Collection<int, ScheduleLesson>  $unit
     * @param  array<int, array{0: ScheduleLesson, 1: array<string, mixed>}>  $moved
     */
    private function shiftInto(Collection $unit, string $date, int $slot, int $versionId, array &$moved): bool
    {
        if ($unit->contains(fn ($l) => $l->is_pinned)) {
            return false;
        }
        $ids = $unit->pluck('id')->all();
        $rooms = [];
        foreach ($unit as $lesson) {
            $teacher = $this->teacher((int) $lesson->teacher_id);
            if (! $teacher || ! $teacher->isAvailableOn(Carbon::parse($date), $slot)) {
                return false;
            }
            $busy = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)
                ->whereDate('date', $date)->where('lesson_number', $slot)->where('status', '!=', 'cancelled')
                ->whereNotIn('id', $ids)->exists();
            if ($busy || PublishedScheduleBusy::teacherBusy($teacher->id, $date, $slot, $versionId)
                || (! $lesson->is_distance && ! app(TeacherBuildingTransfer::class)->validAfterMove($teacher->id, $versionId, $date, (int) $lesson->id, $slot))) {
                return false;
            }
            if (! $lesson->is_distance) {
                $roomBusy = ScheduleLesson::where('version_id', $versionId)->where('room_id', $lesson->room_id)
                    ->whereDate('date', $date)->where('lesson_number', $slot)->where('status', '!=', 'cancelled')
                    ->whereNotIn('id', $ids)->exists();
                $roomBusy = $roomBusy || in_array((int) $lesson->room_id, PublishedScheduleBusy::roomIds($date, $slot, $versionId), true);
                $roomId = $roomBusy ? $this->freeRoom((int) $lesson->building_id, $date, $slot, $versionId, $rooms) : (int) $lesson->room_id;
                if (! $roomId) {
                    return false;
                }
                $rooms[$lesson->id] = $roomId;
            }
        }
        foreach ($unit as $lesson) {
            $moved[] = [$lesson, $lesson->only(['date', 'lesson_number', 'room_id', 'building_id', 'is_distance'])];
            $lesson->update(['lesson_number' => $slot, 'room_id' => $rooms[$lesson->id] ?? null]);
        }

        return true;
    }

    /**
     * У каждого преподавателя перенесённых очных пар в этот день не меньше 2 очных пар.
     *
     * @param  array<int, array{0: ScheduleLesson, 1: array<string, mixed>}>  $moved
     */
    private function noSingleTrips(string $date, int $versionId, array $moved): bool
    {
        foreach (collect($moved)->map(fn ($m) => $m[0])->filter(fn ($l) => Carbon::parse($l->date)->format('Y-m-d') === $date && ! $l->is_distance)->pluck('teacher_id')->unique() as $teacherId) {
            $count = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacherId)
                ->whereDate('date', $date)->where('status', '!=', 'cancelled')->where('is_distance', false)->count();
            if ($count < 2) {
                return false;
            }
        }

        return true;
    }

    /**
     * Корпус очных пар дня (без физкультуры и «д/о»).
     *
     * @param  Collection<int, ScheduleLesson>  $day
     */
    private function dayBuilding(Collection $day): int
    {
        return (int) ($day->reject(fn ($l) => $l->discipline?->category === 'pe' || $l->is_distance)->first()?->building_id
            ?? $day->reject(fn ($l) => $l->is_distance)->first()?->building_id
            ?? $day->first()?->building_id);
    }

    /** @param Collection<int, ScheduleLesson> $day */
    private function lastIsDistance(Collection $day): bool
    {
        return (bool) $day->sortBy('lesson_number')->last()?->is_distance;
    }

    /**
     * Ограничения дисциплины (Управление → Ограничения дисциплин): день, пары, «не больше N в день»,
     * «только сдвоенной» — с учётом пар этой дисциплины, уже стоящих у группы в этот день.
     *
     * @param  array<int, int>  $newSlots
     */
    private function disciplineFits(Group $group, mixed $discipline, string $date, array $newSlots, int $versionId): bool
    {
        return DisciplineRuleBook::fitsInDay($group, $discipline instanceof CurriculumDiscipline ? $discipline : null, $versionId, $date, $newSlots, $this->rules);
    }

    private function isHoliday(string $date): bool
    {
        if (SchoolCalendar::isExtraWorkday($date)) {
            return false;
        }

        return Holiday::whereDate('date', $date)->exists()
            || Vacation::where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists();
    }

    private function teacherWorksInBuilding(Teacher $teacher, int $buildingId, string $date): bool
    {
        $allowed = TeacherDayRules::allowedBuildings($teacher->id, SchoolCalendar::weekday($date));

        return empty($allowed) || in_array($buildingId, $allowed, true);
    }

    /**
     * @return Collection<int, ScheduleLesson>
     */
    private function groupDay(int $versionId, int $groupId, string $date): Collection
    {
        return ScheduleLesson::with('discipline', 'lessonType')->where('version_id', $versionId)->where('group_id', $groupId)
            ->whereDate('date', $date)->where('status', '!=', 'cancelled')->get();
    }

    /** @param Collection<int, ScheduleLesson> $day */
    private function slotCount(Collection $day): int
    {
        return $day->pluck('lesson_number')->unique()->count();
    }

    /** @param Collection<int, ScheduleLesson> $day */
    private function isServiceDay(Collection $day): bool
    {
        return $day->contains(fn ($l) => (! $l->teacher_id && ! $l->room_id)
            || in_array($l->lessonType?->code, ['exam', 'test', 'diff_test', 'edu_practice', 'prod_practice'], true)
            || in_array($l->discipline?->category, ['practice', 'exam'], true));
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $day
     */
    private function tryAddPair(Group $group, string $date, Collection $day, int $versionId, bool $isDistance, bool $allowNewTeacher = false, ?array $slotsOverride = null): int
    {
        if ($isDistance && ! $this->rules->isEnabled('distance_fallback', $group)) {
            return 0;
        }
        $buildingId = $this->dayBuilding($day);
        $slots = $day->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();

        $max = $this->rules->intParam('pairs_per_day', 'max', 5, $group) ?: 5;
        if ($slots->count() >= $max || ! $this->groupHasWeekCapacity($group, $date, $versionId)) {
            return 0;
        }

        // Очно: в начало дня или в конец, если последняя пара очная.
        // «д/о»: в конец дня (хвост), в начало — только если весь день «д/о».
        $allDistance = $day->every(fn ($l) => (bool) $l->is_distance);
        $candidateSlots = $isDistance
            ? array_filter([$slots->max() + 1, $allDistance ? $slots->min() - 1 : null])
            : array_filter([$this->lastIsDistance($day) ? null : $slots->max() + 1, $slots->min() - 1]);

        $candidateSlots = $slotsOverride ?? $candidateSlots;

        foreach ($candidateSlots as $slot) {
            if (! $this->slotAllowed($group, $date, $slot)) {
                continue;
            }
            foreach ($this->teacherCandidates($group, $date) as [$teacher, $discipline]) {
                if (! app(ScheduleBudgetService::class)->canAdd($versionId, $group, $discipline->id, $teacher, Carbon::parse($date))
                    || ! app(ScheduleBudgetService::class)->lessonTypeId($versionId, $group, $discipline->id, Carbon::parse($date))
                    || ! $this->disciplineFits($group, $discipline, $date, [$slot], $versionId)) {
                    continue;
                }
                // Одна пара — только тому, кто в этот день уже ведёт пары (очно — уже в колледже);
                // новому в этот день преподавателю — только в крайнем случае ($allowNewTeacher, «д/о»).
                if (! $this->teacherCanTake($teacher, $date, $slot, $isDistance, $buildingId, $versionId, $allowNewTeacher)) {
                    continue;
                }
                $roomId = $isDistance ? null : $this->freeRoom($buildingId, $date, $slot, $versionId);
                if (! $isDistance && ! $roomId) {
                    continue;
                }
                $this->createLesson($versionId, $group, $date, $slot, $discipline, $teacher, $roomId, $buildingId, $isDistance);

                return 1;
            }
        }

        return 0;
    }

    /**
     * Переносит пару (основная + подгруппы слота) в другой день группы этой недели.
     *
     * @param  Collection<int, ScheduleLesson>  $unit
     */
    private function tryMoveUnit(Group $group, Collection $unit, string $fromDate, int $versionId): bool
    {
        if ($unit->contains(fn ($l) => $l->is_pinned)) {
            return false; // пары шаблона недели — на своих местах
        }
        $from = Carbon::parse($fromDate);
        for ($d = 0; $d < 7; $d++) {
            $date = $from->copy()->startOfWeek()->addDays($d)->format('Y-m-d');
            if ($date === $fromDate) {
                continue;
            }
            $target = $this->groupDay($versionId, $group->id, $date);
            $min = max(1, $this->rules->intParam('group_min_lessons', 'min', 3, $group));
            $max = $this->rules->intParam('pairs_per_day', 'max', 5, $group) ?: 5;
            if ($target->isEmpty() || $this->isServiceDay($target) || $this->slotCount($target) < $min || $this->slotCount($target) >= $max) {
                continue;
            }
            $buildingId = $this->dayBuilding($target);
            $slots = $target->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
            $sorted = $target->sortBy('lesson_number');

            foreach ([$slots->max() + 1, $slots->min() - 1] as $slot) {
                if (! $this->slotAllowed($group, $date, $slot)) {
                    continue;
                }
                // Режим соседней пары: в конце — как последняя, в начале — как первая.
                $isDistance = (bool) ($slot > $slots->max() ? $sorted->last() : $sorted->first())->is_distance;
                $rooms = [];
                $ok = true;
                foreach ($unit as $lesson) {
                    $teacher = $lesson->teacher_id ? $this->teacher((int) $lesson->teacher_id) : null;
                    if (! $teacher || ! $this->teacherCanTake($teacher, $date, $slot, $isDistance, $buildingId, $versionId, false, 1, true)) {
                        $ok = false;
                        break;
                    }
                    if (! $isDistance) {
                        $roomId = $this->freeRoom($buildingId, $date, $slot, $versionId, $rooms);
                        if (! $roomId) {
                            $ok = false;
                            break;
                        }
                        $rooms[$lesson->id] = $roomId;
                    }
                }
                if (! $ok) {
                    continue;
                }
                foreach ($unit as $lesson) {
                    $lesson->update([
                        'date' => $date, 'lesson_number' => $slot, 'is_distance' => $isDistance,
                        'room_id' => $rooms[$lesson->id] ?? null, 'building_id' => $buildingId,
                    ]);
                }

                return true;
            }
        }

        return false;
    }

    private function slotAllowed(Group $group, string $date, int $slot): bool
    {
        if ($slot < 1) {
            return false;
        }
        $allowed = array_map('intval', $group->getAllowedLessonNumbersForDay(SchoolCalendar::weekday($date)));
        if (empty($allowed)) {
            $allowed = $group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7];
        }

        return in_array($slot, $allowed, true);
    }

    public function groupHasWeekCapacity(Group $group, string $date, int $versionId, int $adding = 1, int $overflow = 0): bool
    {
        return app(ScheduleBudgetService::class)->remainingWeek($versionId, $group, Carbon::parse($date)) >= ($adding - $overflow) * 2;
    }

    /**
     * Преподаватель может взять пару: работает в этот день/пару, свободен, лимиты; за день
     * один режим (очно/«д/о») и один корпус; без новой поездки ради одной пары
     * (очно — только если в этот день он уже ведёт очные пары в этом корпусе).
     */
    private function teacherCanTake(Teacher $teacher, string $date, int $slot, bool $isDistance, int $buildingId, int $versionId, bool $allowNewDay, int $adding = 1, bool $sameWeekMove = false): bool
    {
        if (! $teacher->isAvailableOn(Carbon::parse($date), $slot)) {
            return false;
        }
        $day = ScheduleLesson::with('discipline')->where('version_id', $versionId)->where('teacher_id', $teacher->id)
            ->whereDate('date', $date)->where('status', '!=', 'cancelled')->get();
        if ($day->contains(fn ($l) => (int) $l->lesson_number === $slot)
            || PublishedScheduleBusy::teacherBusy($teacher->id, $date, $slot, $versionId)) {
            return false;
        }
        if ($day->count() + $adding > $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
            return false;
        }
        // Новый в этот день преподаватель ради одной пары (в т.ч. «д/о») — только если разрешено.
        if ($day->isEmpty() && ! $allowNewDay && $adding < 2) {
            return false;
        }
        if (! $isDistance) {
            // Очно: один корпус за день; без новой поездки ради одной пары.
            // Один корпус за день; Титова ↔ Нестерова — только переездом в обед.
            $college = $day->reject(fn ($l) => $l->discipline?->category === 'pe' || $l->is_distance);
            $slotBuildings = $college->mapWithKeys(fn ($l) => [(int) $l->lesson_number => (int) $l->building_id])->all();
            if (! app(TeacherBuildingTransfer::class)->fits($slotBuildings, $slot, $buildingId)) {
                return false;
            }
            if ($day->reject(fn ($l) => $l->is_distance)->isEmpty() && ! $allowNewDay) {
                return false;
            }
        }
        $maxWeek = (int) ($teacher->max_hours_per_week ?: 0);
        if ($maxWeek > 0) {
            $d = Carbon::parse($date);
            $week = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)
                ->whereDate('date', '>=', $d->copy()->startOfWeek()->toDateString())
                ->whereDate('date', '<=', $d->copy()->endOfWeek()->toDateString())
                ->where('status', '!=', 'cancelled')->count();
            // Перенос внутри недели часов преподавателю не добавляет.
            if (($week + ($sameWeekMove ? 0 : $adding)) * 2 > $maxWeek) {
                return false;
            }
        }

        return true;
    }

    /**
     * Преподаватели группы с их обычной дисциплиной текущего семестра (больше часов — раньше).
     *
     * @return array<int, array{0: Teacher, 1: CurriculumDiscipline}>
     */
    private function teacherCandidates(Group $group, string $date): array
    {
        $semester = $group->getCurrentSemester(Carbon::parse($date));
        $rows = TeacherDisciplineSemester::with('teacherDiscipline.discipline', 'teacherDiscipline.teacher')
            ->whereHas('teacherDiscipline', fn ($q) => $q->where('group_id', $group->id))
            ->whereHas('curriculumSemester', fn ($q) => $q->where('semester_number', $semester))
            ->where('is_active', true)
            ->orderByDesc('planned_hours')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $discipline = $row->teacherDiscipline?->discipline;
            $teacher = $row->teacherDiscipline?->teacher;
            if (! $discipline || ! $teacher || ! $teacher->is_active || ! $discipline->is_schedulable
                || in_array($discipline->category, ['pe', 'practice', 'exam'], true) || $discipline->isExamCategory()) {
                continue;
            }
            $result[] = [$teacher, $discipline];
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $taken
     */
    private function freeRoom(int $buildingId, string $date, int $slot, int $versionId, array $taken = []): ?int
    {
        $busy = ScheduleLesson::where('version_id', $versionId)->whereDate('date', $date)->where('lesson_number', $slot)
            ->where('status', '!=', 'cancelled')->whereNotNull('room_id')->pluck('room_id')->all();
        $busy = array_merge($busy, PublishedScheduleBusy::roomIds($date, $slot, $versionId));

        return Room::where('building_id', $buildingId)->where('is_active', true)
            ->whereNotIn('id', array_merge($busy, array_values($taken)))
            ->whereHas('roomType', fn ($q) => $q->where('name', 'not like', '%Спорт%'))
            ->orderBy('sort_order')->value('id');
    }

    private function createLesson(int $versionId, Group $group, string $date, int $slot, CurriculumDiscipline $discipline, Teacher $teacher, ?int $roomId, int $buildingId, bool $isDistance): ScheduleLesson
    {
        return ScheduleLesson::create([
            'version_id' => $versionId, 'date' => $date, 'lesson_number' => $slot, 'shift' => $group->shift,
            'group_id' => $group->id, 'discipline_id' => $discipline->id,
            'lesson_type_id' => app(ScheduleBudgetService::class)->lessonTypeId($versionId, $group, $discipline->id, Carbon::parse($date)),
            'teacher_id' => $teacher->id, 'room_id' => $roomId, 'building_id' => $buildingId,
            'is_distance' => $isDistance, 'is_auto_generated' => true, 'status' => 'draft',
        ]);
    }

    /**
     * Убирает одну пару группы в другой день этой недели, чтобы вернуться в недельный лимит:
     * только из дня, где у группы ≥ 4 пар; только крайнюю пару дня (без окна); не физкультуру,
     * практику и не пару по подгруппам; у её преподавателя в этот день остаётся ≥ 2 пар без окна.
     */
    public function trimWeek(Group $group, string $date, int $versionId, bool $dryRun = false): bool
    {
        $d = Carbon::parse($date);
        $week = ScheduleLesson::with(['discipline', 'lessonType'])->where('version_id', $versionId)->where('group_id', $group->id)
            ->whereDate('date', '>=', $d->copy()->startOfWeek()->toDateString())
            ->whereDate('date', '<=', $d->copy()->endOfWeek()->toDateString())
            ->where('status', '!=', 'cancelled')->get()
            ->groupBy(fn ($l) => Carbon::parse($l->date)->format('Y-m-d'))
            ->sortByDesc(fn ($day) => $day->pluck('lesson_number')->unique()->count());

        foreach ($week as $dayDate => $day) {
            if ($dayDate === $d->format('Y-m-d') || $this->isServiceDay($day)) {
                continue;
            }
            $slots = $day->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
            $min = max(1, $this->rules->intParam('group_min_lessons', 'min', 3, $group));
            if ($slots->count() - 1 < max($min, 3)) {
                continue;
            }
            foreach ([$slots->max(), $slots->min()] as $slot) {
                $unit = $day->filter(fn ($l) => (int) $l->lesson_number === $slot);
                $lesson = $unit->first();
                if ($unit->count() !== 1 || ! $lesson->teacher_id || $lesson->is_pinned
                    || in_array($lesson->discipline?->category, ['pe', 'practice', 'exam'], true)) {
                    continue;
                }
                $teacherSlots = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $lesson->teacher_id)
                    ->whereDate('date', $dayDate)->where('status', '!=', 'cancelled')->pluck('lesson_number')
                    ->map(fn ($n) => (int) $n)->unique()->sort()->values();
                if ($teacherSlots->count() < 3 || ! in_array($slot, [$teacherSlots->min(), $teacherSlots->max()], true)) {
                    continue;
                }
                if (! $dryRun) {
                    $lesson->delete();
                }

                return true;
            }
        }

        return false;
    }

    private function teacher(int $id): ?Teacher
    {
        return array_key_exists($id, $this->teachers) ? $this->teachers[$id] : ($this->teachers[$id] = Teacher::find($id));
    }
}
