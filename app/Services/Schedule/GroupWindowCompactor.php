<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Последний проход: у группы не должно быть окон (пустых пар между занятиями).
 *
 * Для каждого дня группы, пока есть окно:
 *  1) последняя пара дня переезжает в окно (если преподаватель и кабинет свободны);
 *  2) иначе первая пара дня переезжает в окно;
 *  3) иначе убирается меньший из двух кусков дня (лучше 3 пары подряд, чем окно).
 * Пара = все уроки группы в этом слоте (основной + параллельные подгруппы).
 * Сдвоенная физкультура (спорткомплекс) не двигается и не удаляется.
 *
 * Также чистит дни практики/экзаменов: если в дне стоит служебная отметка
 * (без преподавателя и кабинета), автоматически поставленные обычные пары убираются.
 */
final class GroupWindowCompactor
{
    /** @var array<int, Teacher|null> */
    private array $teachers = [];

    /**
     * @return array{moved: int, removed: int, cleaned: int}
     */
    public function compact(int $versionId): array
    {
        $stats = ['moved' => 0, 'removed' => 0, 'cleaned' => 0];

        $lessons = ScheduleLesson::with('discipline', 'lessonType')
            ->where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')
            ->get();

        foreach ($lessons->groupBy(fn (ScheduleLesson $l) => $l->group_id.'|'.Carbon::parse($l->date)->format('Y-m-d')) as $dayLessons) {
            $date = Carbon::parse($dayLessons->first()->date)->format('Y-m-d');

            // День практики/экзамена: остаётся только отметка и ручные пары.
            if ($dayLessons->contains(fn (ScheduleLesson $l) => $this->isMarker($l))) {
                foreach ($dayLessons as $lesson) {
                    if (! $this->isMarker($lesson) && $lesson->is_auto_generated && ! $this->isExam($lesson)) {
                        $lesson->delete();
                        $stats['cleaned']++;
                    }
                }

                continue;
            }

            /** @var array<int, Collection<int, ScheduleLesson>> $slots */
            $slots = $dayLessons->groupBy(fn (ScheduleLesson $l) => (int) $l->lesson_number)->all();
            ksort($slots);

            for ($guard = 0; $guard < 10; $guard++) {
                $gap = $this->firstGap(array_keys($slots));
                if ($gap === null) {
                    break;
                }

                $numbers = array_keys($slots);
                $last = max($numbers);
                $first = min($numbers);

                if ($this->keepsDistanceAtEnd($slots, $last, $gap) && $this->tryMove($slots[$last], $gap, $versionId, $date)) {
                    $slots[$gap] = $slots[$last];
                    unset($slots[$last]);
                    $stats['moved']++;
                } elseif ($first < $gap && $this->keepsDistanceAtEnd($slots, $first, $gap) && $this->tryMove($slots[$first], $gap, $versionId, $date)) {
                    $slots[$gap] = $slots[$first];
                    unset($slots[$first]);
                    $stats['moved']++;
                } else {
                    $before = array_filter($slots, fn ($n) => $n < $gap, ARRAY_FILTER_USE_KEY);
                    $after = array_filter($slots, fn ($n) => $n > $gap, ARRAY_FILTER_USE_KEY);
                    $beforeHasPe = $this->containsPe($before);
                    $afterHasPe = $this->containsPe($after);

                    $dropAfter = $beforeHasPe || (! $afterHasPe && count($after) <= count($before));
                    // Пары шаблона недели (is_pinned) не удаляем: убираем другую сторону окна,
                    // а если закреплённые с обеих сторон — окно остаётся.
                    $afterPinned = $this->containsPinned($after);
                    $beforePinned = $this->containsPinned($before);
                    if ($afterPinned && $beforePinned) {
                        break;
                    }
                    if ($afterPinned || $beforePinned) {
                        $dropAfter = $beforePinned;
                    }
                    $drop = $dropAfter ? $after : $before;

                    foreach ($drop as $number => $unit) {
                        foreach ($unit as $lesson) {
                            $lesson->delete();
                            $stats['removed']++;
                        }
                        unset($slots[$number]);
                    }
                }

                ksort($slots);
            }
        }

        return $stats;
    }

    /**
     * После переноса пары из слота $from в $to «д/о» остаётся только в конце дня
     * (после дистанционной пары очных нет).
     *
     * @param  array<int, Collection<int, ScheduleLesson>>  $slots
     */
    private function keepsDistanceAtEnd(array $slots, int $from, int $to): bool
    {
        $modes = [];
        foreach ($slots as $number => $unit) {
            $modes[$number === $from ? $to : $number] = $unit->every(fn (ScheduleLesson $l) => (bool) $l->is_distance);
        }
        ksort($modes);
        $seenDistance = false;
        foreach ($modes as $isDistance) {
            if ($seenDistance && ! $isDistance) {
                return false;
            }
            $seenDistance = $seenDistance || $isDistance;
        }

        return true;
    }

    /**
     * @param  array<int, int>  $numbers
     */
    private function firstGap(array $numbers): ?int
    {
        if (count($numbers) < 2) {
            return null;
        }
        sort($numbers);
        for ($n = $numbers[0]; $n <= end($numbers); $n++) {
            if (! in_array($n, $numbers, true)) {
                return $n;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $unit
     */
    private function tryMove(Collection $unit, int $toSlot, int $versionId, string $date): bool
    {
        if ($unit->contains(fn (ScheduleLesson $l) => $l->discipline?->category === 'pe' || $l->is_pinned)) {
            return false;
        }

        $ids = $unit->pluck('id')->all();
        $roomPlan = [];

        // Ограничения дисциплины (день/пары/лимит/сдвоенная) — перенос не должен их нарушить.
        foreach ($unit as $lesson) {
            if (! DisciplineRuleBook::fitsInDay(Group::find($lesson->group_id), CurriculumDiscipline::find($lesson->discipline_id), $versionId, $date, [$toSlot], app(SchedulingRuleResolver::class), $ids)) {
                return false;
            }
        }

        foreach ($unit as $lesson) {
            if ($lesson->teacher_id) {
                $teacher = $this->teacher((int) $lesson->teacher_id);
                if (! $teacher || ! $teacher->isAvailableOn($date, $toSlot)) {
                    return false;
                }
                $busy = ScheduleLesson::where('version_id', $versionId)
                    ->where('teacher_id', $lesson->teacher_id)
                    ->whereDate('date', $date)
                    ->where('lesson_number', $toSlot)
                    ->where('status', '!=', 'cancelled')
                    ->whereNotIn('id', $ids)
                    ->exists();
                if ($busy || PublishedScheduleBusy::teacherBusy((int) $lesson->teacher_id, $date, $toSlot, $versionId)) {
                    return false;
                }
                // Переезд Титова ↔ Нестерова — только в обед: перенос не должен его сломать.
                if (! $lesson->is_distance && ! app(TeacherBuildingTransfer::class)->validAfterMove((int) $lesson->teacher_id, $versionId, $date, (int) $lesson->id, $toSlot)) {
                    return false;
                }
            }

            if ($lesson->room_id) {
                $roomId = $this->freeRoom($lesson, $toSlot, $versionId, $date, $ids, $roomPlan);
                if ($roomId === null) {
                    return false;
                }
                $roomPlan[$lesson->id] = $roomId;
            }
        }

        foreach ($unit as $lesson) {
            $lesson->update([
                'lesson_number' => $toSlot,
                'room_id' => $roomPlan[$lesson->id] ?? $lesson->room_id,
            ]);
        }

        return true;
    }

    /**
     * Тот же кабинет, если свободен; иначе свободный кабинет того же корпуса и типа.
     *
     * @param  array<int, int>  $excludeIds
     * @param  array<int, int>  $taken
     */
    private function freeRoom(ScheduleLesson $lesson, int $slot, int $versionId, string $date, array $excludeIds, array $taken): ?int
    {
        $published = PublishedScheduleBusy::roomIds($date, $slot, $versionId);
        $isFree = fn (int $roomId): bool => ! in_array($roomId, $taken, true) && ! in_array($roomId, $published, true) && ! ScheduleLesson::where('version_id', $versionId)
            ->where('room_id', $roomId)
            ->whereDate('date', $date)
            ->where('lesson_number', $slot)
            ->where('status', '!=', 'cancelled')
            ->whereNotIn('id', $excludeIds)
            ->exists();

        if ($isFree((int) $lesson->room_id)) {
            return (int) $lesson->room_id;
        }

        $current = Room::find($lesson->room_id);
        if (! $current) {
            return null;
        }

        $candidates = Room::where('building_id', $current->building_id)
            ->where('room_type_id', $current->room_type_id)
            ->where('is_active', true)
            ->where('id', '!=', $current->id)
            ->orderBy('sort_order')
            ->pluck('id');

        foreach ($candidates as $roomId) {
            if ($isFree((int) $roomId)) {
                return (int) $roomId;
            }
        }

        return null;
    }

    /**
     * @param  array<int, Collection<int, ScheduleLesson>>  $units
     */
    /**
     * @param  array<int, Collection<int, ScheduleLesson>>  $units
     */
    private function containsPinned(array $units): bool
    {
        foreach ($units as $unit) {
            if ($unit->contains(fn (ScheduleLesson $l) => $l->is_pinned)) {
                return true;
            }
        }

        return false;
    }

    private function containsPe(array $units): bool
    {
        foreach ($units as $unit) {
            if ($unit->contains(fn (ScheduleLesson $l) => $l->discipline?->category === 'pe')) {
                return true;
            }
        }

        return false;
    }

    private function isExam(ScheduleLesson $lesson): bool
    {
        return in_array($lesson->lessonType?->code, ['exam', 'test', 'diff_test'], true)
            || ($lesson->discipline?->isExamCategory() ?? false);
    }

    private function isMarker(ScheduleLesson $lesson): bool
    {
        return ! $lesson->teacher_id && ! $lesson->room_id;
    }

    private function teacher(int $id): ?Teacher
    {
        return array_key_exists($id, $this->teachers) ? $this->teachers[$id] : ($this->teachers[$id] = Teacher::find($id));
    }
}
