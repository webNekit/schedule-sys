<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Пост-проход «удобство преподавателя»: убирает дни, когда преподаватель приезжает
 * ради одной пары.
 *
 * Пара L преподавателя T, единственная у него в день D, меняется местами с парой L2
 * той же группы в другой день D' той же недели, когда T уже ведёт пары. Набор занятых
 * пар у группы в оба дня не меняется (окон у группы не появляется), корпус группы
 * на день сохраняется. Обмен принимается, только если:
 *  - T свободен в D' на месте L2, преподаватель L2 свободен в D на месте L;
 *  - оба работают в корпусе группы и в этот день не ведут пары в другом корпусе;
 *  - не нарушаются лимит пар в день и запрет окон у преподавателя (если правило включено);
 *  - у группы не появляется повтор дисциплины в день;
 *  - суммарно «одиночных» дней у преподавателей становится меньше.
 * Служебные отметки, физкультура, практика, экзамены и параллельные пары не трогаются.
 */
final class TeacherDayCompactor
{
    /** @var array<int, Teacher|null> */
    private array $teachers = [];

    /** @var array<int, array<int, int>> */
    private array $teacherBuildings = [];

    public function __construct(private SchedulingRuleResolver $rules) {}

    /**
     * @return int Число выполненных обменов
     */
    private int $versionId = 0;

    public function compact(int $versionId, int $maxPasses = 3): int
    {
        $this->versionId = $versionId;
        $this->rules->load();
        $noTeacherWindows = $this->rules->isEnabled('teacher_no_windows');
        $total = 0;

        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $lessons = ScheduleLesson::with('discipline', 'lessonType')
                ->where('version_id', $versionId)
                ->where('status', '!=', 'cancelled')
                ->get();

            $swaps = $this->runPass($lessons, $noTeacherWindows);
            $total += $swaps;
            if ($swaps === 0) {
                break;
            }
        }

        return $total;
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $lessons
     */
    private function runPass(Collection $lessons, bool $noTeacherWindows): int
    {
        $dateKey = fn (ScheduleLesson $l): string => Carbon::parse($l->date)->format('Y-m-d');

        /** @var array<string, array<int, ScheduleLesson>> $byTeacherDay */
        $byTeacherDay = [];
        /** @var array<string, array<int, ScheduleLesson>> $byGroupDay */
        $byGroupDay = [];
        foreach ($lessons as $lesson) {
            if ($lesson->teacher_id) {
                $byTeacherDay[$lesson->teacher_id.'|'.$dateKey($lesson)][$lesson->id] = $lesson;
            }
            $byGroupDay[$lesson->group_id.'|'.$dateKey($lesson)][$lesson->id] = $lesson;
        }

        $swaps = 0;
        // Перебираем ключи и берём актуальное состояние: обмены по ходу меняют карты.
        foreach (array_keys($byTeacherDay) as $key) {
            $dayLessons = $byTeacherDay[$key] ?? [];
            if (count($dayLessons) !== 1) {
                continue;
            }
            $single = reset($dayLessons);
            if (! $this->isMovable($single, $byGroupDay[$single->group_id.'|'.$dateKey($single)] ?? [])) {
                continue;
            }

            [$teacherId, $day] = explode('|', $key);
            $weekStart = Carbon::parse($day)->startOfWeek(Carbon::MONDAY);

            for ($d = 0; $d < 7; $d++) {
                $otherDay = $weekStart->copy()->addDays($d)->format('Y-m-d');
                if ($otherDay === $day || empty($byTeacherDay[$teacherId.'|'.$otherDay])) {
                    continue;
                }

                foreach ($byGroupDay[$single->group_id.'|'.$otherDay] ?? [] as $partner) {
                    if ($this->trySwap($single, $partner, $day, $otherDay, $byTeacherDay, $byGroupDay, $noTeacherWindows)) {
                        $swaps++;

                        continue 3;
                    }
                }
            }
        }

        return $swaps;
    }

    /**
     * @param  array<int, ScheduleLesson>  $groupDayLessons
     */
    private function isMovable(ScheduleLesson $lesson, array $groupDayLessons): bool
    {
        // Пары шаблона недели (is_pinned) — как поставил диспетчер.
        if ($lesson->is_pinned || ! $lesson->teacher_id || ! $lesson->room_id || $lesson->is_parallel_secondary || $lesson->subgroup_id) {
            return false;
        }

        $discipline = $lesson->discipline;
        if (! $discipline || in_array($discipline->category, ['pe', 'practice', 'exam'], true)) {
            return false;
        }

        if (in_array($lesson->lessonType?->code, ['exam', 'test', 'diff_test', 'edu_practice', 'prod_practice'], true)) {
            return false;
        }

        // Параллель/подгруппы: в этот слот у группы есть ещё пары — не трогаем.
        foreach ($groupDayLessons as $other) {
            if ($other->id !== $lesson->id && $other->lesson_number === $lesson->lesson_number) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, array<int, ScheduleLesson>>  $byTeacherDay
     * @param  array<string, array<int, ScheduleLesson>>  $byGroupDay
     */
    private function trySwap(
        ScheduleLesson $single,
        ScheduleLesson $partner,
        string $day,
        string $otherDay,
        array &$byTeacherDay,
        array &$byGroupDay,
        bool $noTeacherWindows,
    ): bool {
        $teacherA = (int) $single->teacher_id;
        $teacherB = (int) $partner->teacher_id;
        if ($teacherA === $teacherB || ! $this->isMovable($partner, $byGroupDay[$partner->group_id.'|'.$otherDay] ?? [])) {
            return false;
        }

        $slotA = (int) $single->lesson_number;
        $slotB = (int) $partner->lesson_number;
        $buildingDay = (int) $single->building_id;
        $buildingOther = (int) $partner->building_id;

        // Повтор дисциплины у группы в день.
        foreach ($byGroupDay[$single->group_id.'|'.$otherDay] ?? [] as $l) {
            if ($l->id !== $partner->id && $l->discipline_id === $single->discipline_id) {
                return false;
            }
        }
        foreach ($byGroupDay[$single->group_id.'|'.$day] ?? [] as $l) {
            if ($l->id !== $single->id && $l->discipline_id === $partner->discipline_id) {
                return false;
            }
        }

        $aOther = $byTeacherDay[$teacherA.'|'.$otherDay] ?? [];
        $bDay = $byTeacherDay[$teacherB.'|'.$day] ?? [];
        $bOther = $byTeacherDay[$teacherB.'|'.$otherDay] ?? [];

        // Преподаватель A в D' — на месте L2: слот свободен, тот же корпус, разрешён корпус.
        if (! $this->canTake($teacherA, $aOther, $slotB, $buildingOther, $otherDay, $noTeacherWindows)) {
            return false;
        }
        // Преподаватель B в D — на месте L.
        $bDayWithout = $bDay; // B в D пар L2 не имеет (L2 в D').
        if (! $this->canTake($teacherB, $bDayWithout, $slotA, $buildingDay, $day, $noTeacherWindows)) {
            return false;
        }

        $isSingle = fn (int $n): int => $n === 1 ? 1 : 0;
        $before = 1 + $isSingle(count($aOther)) + $isSingle(count($bDay)) + $isSingle(count($bOther));
        $after = 0 + $isSingle(count($aOther) + 1) + $isSingle(count($bDay) + 1) + $isSingle(count($bOther) - 1);
        if ($after >= $before) {
            return false;
        }

        // Ограничения дисциплин: обе пары на новых местах их не нарушают.
        $fits = fn (ScheduleLesson $l, string $date, int $slot): bool => DisciplineRuleBook::fitsInDay(Group::find($l->group_id), CurriculumDiscipline::find($l->discipline_id),
            (int) $l->version_id, $date, [$slot], $this->rules, [$single->id, $partner->id]);
        if (! $fits($single, $otherDay, $slotB) || ! $fits($partner, $day, $slotA)) {
            return false;
        }

        $roomA = $single->room_id;
        $roomB = $partner->room_id;

        try {
            DB::transaction(function () use ($single, $partner, $day, $otherDay, $slotA, $slotB, $roomA, $roomB, $buildingDay, $buildingOther) {
                // Временный слот снимает уникальные индексы на время обмена.
                $partner->update(['lesson_number' => 99]);
                $single->update(['date' => $otherDay, 'lesson_number' => $slotB, 'room_id' => $roomB, 'building_id' => $buildingOther]);
                $partner->update(['date' => $day, 'lesson_number' => $slotA, 'room_id' => $roomA, 'building_id' => $buildingDay]);
            });
        } catch (\Throwable) {
            // Обмен не сохранился (например, мешает запись вне выборки) — пропускаем.
            $single->refresh();
            $partner->refresh();

            return false;
        }

        // Обновляем индексы в памяти.
        unset($byTeacherDay[$teacherA.'|'.$day][$single->id], $byTeacherDay[$teacherB.'|'.$otherDay][$partner->id]);
        $byTeacherDay[$teacherA.'|'.$otherDay][$single->id] = $single;
        $byTeacherDay[$teacherB.'|'.$day][$partner->id] = $partner;
        unset($byGroupDay[$single->group_id.'|'.$day][$single->id], $byGroupDay[$single->group_id.'|'.$otherDay][$partner->id]);
        $byGroupDay[$single->group_id.'|'.$otherDay][$single->id] = $single;
        $byGroupDay[$single->group_id.'|'.$day][$partner->id] = $partner;

        return true;
    }

    /**
     * Может ли преподаватель взять пару в слот: свободен, доступен, лимит пар, корпус
     * (разрешён и единственный за день), без новых окон (если окна запрещены).
     *
     * @param  array<int, ScheduleLesson>  $teacherDayLessons
     */
    private function canTake(int $teacherId, array $teacherDayLessons, int $slot, int $buildingId, string $date, bool $noTeacherWindows): bool
    {
        $teacher = $this->teacher($teacherId);
        if (! $teacher || ! $teacher->isAvailableOn(Carbon::parse($date), $slot)
            || PublishedScheduleBusy::teacherBusy($teacherId, $date, $slot, $this->versionId)) {
            return false;
        }

        $slots = [];
        $slotBuildings = [];
        foreach ($teacherDayLessons as $l) {
            if ((int) $l->lesson_number === $slot || $l->is_distance) {
                // Слот занят или в этот день преподаватель работает «д/о» (очно и «д/о» не смешиваем).
                return false;
            }
            if ($l->building_id && ! $this->isSportComplexLesson($l)) {
                $slotBuildings[(int) $l->lesson_number] = (int) $l->building_id;
            }
            $slots[] = (int) $l->lesson_number;
        }
        // Один корпус за день; Титова ↔ Нестерова — только переездом в обед.
        if (! app(TeacherBuildingTransfer::class)->fits($slotBuildings, $slot, $buildingId)) {
            return false;
        }

        if (count($slots) + 1 > $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
            return false;
        }

        $allowed = TeacherDayRules::allowedBuildings($teacherId, SchoolCalendar::weekday($date));
        if (! empty($allowed) && ! in_array($buildingId, $allowed, true)) {
            return false;
        }

        if ($noTeacherWindows && ! empty($slots)) {
            $windowsBefore = (max($slots) - min($slots) + 1) - count($slots);
            $withNew = array_merge($slots, [$slot]);
            $windowsAfter = (max($withNew) - min($withNew) + 1) - count($withNew);
            if ($windowsAfter > $windowsBefore) {
                return false;
            }
        }

        return true;
    }

    private function isSportComplexLesson(ScheduleLesson $lesson): bool
    {
        return $lesson->discipline?->category === 'pe';
    }

    private function teacher(int $id): ?Teacher
    {
        return array_key_exists($id, $this->teachers) ? $this->teachers[$id] : ($this->teachers[$id] = Teacher::find($id));
    }
}
