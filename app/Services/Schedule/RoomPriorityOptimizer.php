<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\TeacherRoom;
use Carbon\Carbon;

/**
 * Последний проход: преподаватели — в своих кабинетах (teacher_rooms, приоритет 1, затем 2).
 *
 * В каждом слоте (дата + пара) очная пара переезжает в кабинет своего преподавателя того же
 * корпуса: если он свободен — просто переезд, если занят парой преподавателя, для которого
 * этот кабинет не приоритетнее, — обмен кабинетами. Время, корпус и преподаватели не меняются,
 * поэтому новых конфликтов не появляется. Спортивные залы и «д/о» не трогаются.
 */
final class RoomPriorityOptimizer
{
    private const NO_PRIORITY = 9;

    /** @var array<int, array<int, int>> teacher_id => [room_id => priority] */
    private array $priorities = [];

    /** @var array<int, Room> */
    private array $rooms = [];

    /** @var array<int, int> группы с «кабинетом на весь день» (1 курс) — их пары не двигаем */
    private array $homeGroups = [];

    public function __construct(private GroupHomeRoomAssigner $homeRooms) {}

    public function optimize(int $versionId): int
    {
        $this->homeGroups = $this->homeRooms->groupIds();
        $this->priorities = [];
        foreach (TeacherRoom::all() as $teacherRoom) {
            $this->priorities[(int) $teacherRoom->teacher_id][(int) $teacherRoom->room_id] = (int) ($teacherRoom->priority ?: 1);
        }
        if (empty($this->priorities)) {
            return 0;
        }
        $this->rooms = Room::with('roomType')->where('is_active', true)->get()
            ->reject(fn (Room $room) => (bool) $room->roomType?->is_sport_complex || str_contains(mb_strtolower((string) $room->roomType?->name), 'спорт'))
            ->keyBy('id')->all();

        $lessons = ScheduleLesson::query()
            ->where('version_id', $versionId)
            ->whereNotNull('room_id')
            ->get();

        $changed = 0;
        foreach ($lessons->groupBy(fn (ScheduleLesson $l) => Carbon::parse($l->date)->format('Y-m-d').'|'.$l->lesson_number) as $key => $slotLessons) {
            [$date, $slot] = explode('|', $key);
            $published = PublishedScheduleBusy::roomIds($date, (int) $slot, $versionId);
            $changed += $this->optimizeSlot($slotLessons->all(), $published);
        }

        return $changed;
    }

    /**
     * @param  array<int, ScheduleLesson>  $slotLessons
     * @param  array<int, int>  $published  кабинеты, занятые опубликованным расписанием других групп
     */
    private function optimizeSlot(array $slotLessons, array $published): int
    {
        /** @var array<int, ScheduleLesson> $byRoom */
        $byRoom = [];
        foreach ($slotLessons as $lesson) {
            $byRoom[(int) $lesson->room_id] = $lesson;
        }
        $movable = fn (ScheduleLesson $l): bool => ! $l->trashed() && $l->status !== 'cancelled' && ! $l->is_distance && ! $l->is_pinned
            && ! in_array((int) $l->group_id, $this->homeGroups, true);
        $slotLessons = array_values(array_filter($slotLessons, $movable));

        $changed = 0;
        for ($pass = 0; $pass < 4; $pass++) {
            $passChanges = 0;
            foreach ($slotLessons as $lesson) {
                $teacherId = (int) $lesson->teacher_id;
                $current = (int) $lesson->room_id;
                if (! $teacherId || empty($this->priorities[$teacherId]) || ! isset($this->rooms[$current])) {
                    continue;
                }
                $currentRank = $this->rank($teacherId, $current);
                $own = $this->priorities[$teacherId];
                asort($own);

                foreach ($own as $roomId => $rank) {
                    if ($rank >= $currentRank) {
                        break;
                    }
                    $room = $this->rooms[$roomId] ?? null;
                    if (! $room || (int) $room->building_id !== (int) $this->rooms[$current]->building_id || in_array($roomId, $published, true)) {
                        continue;
                    }

                    $other = $byRoom[$roomId] ?? null;
                    if ($other === null) {
                        $lesson->update(['room_id' => $roomId]);
                        unset($byRoom[$current]);
                        $byRoom[$roomId] = $lesson;
                        $passChanges++;

                        break;
                    }

                    if (! $movable($other)) {
                        continue;
                    }
                    $otherTeacher = (int) $other->teacher_id;
                    $before = $currentRank + $this->rank($otherTeacher, $roomId);
                    $after = $rank + $this->rank($otherTeacher, $current);
                    if ($after < $before) {
                        // Обмен через «пустой» кабинет — уникальный индекс (версия, кабинет, дата, пара).
                        $other->update(['room_id' => null]);
                        $lesson->update(['room_id' => $roomId]);
                        $other->update(['room_id' => $current]);
                        $byRoom[$roomId] = $lesson;
                        $byRoom[$current] = $other;
                        $passChanges++;

                        break;
                    }
                }
            }
            $changed += $passChanges;
            if ($passChanges === 0) {
                break;
            }
        }

        return $changed;
    }

    private function rank(int $teacherId, int $roomId): int
    {
        return $teacherId ? ($this->priorities[$teacherId][$roomId] ?? self::NO_PRIORITY) : self::NO_PRIORITY;
    }
}
