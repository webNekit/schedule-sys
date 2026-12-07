<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Group;
use App\Models\Room;
use App\Models\ScheduleLesson;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Группы младших курсов (правило `group_home_room`, по умолчанию 1 курс) весь день сидят
 * в одном кабинете. Для каждого дня группы выбирается кабинет корпуса дня, свободный во все
 * её очные пары (сначала тот, где у группы больше всего пар). Пары группы переезжают туда;
 * если в какую-то пару кабинет занят другой группой — кабинеты меняются местами (время
 * и корпус не меняются, новых конфликтов нет).
 *
 * Не трогаются: физкультура (спортзал/спорткомплекс), «д/о», вторая подгруппа (is_parallel_secondary).
 */
final class GroupHomeRoomAssigner
{
    /** @var array<int, Room> */
    private array $rooms = [];

    public function __construct(private SchedulingRuleResolver $rules) {}

    /**
     * Группы, для которых действует правило.
     *
     * @return array<int, int>
     */
    public function groupIds(): array
    {
        if (! $this->rules->isEnabled('group_home_room')) {
            return [];
        }
        $courses = array_map('intval', $this->rules->arrayParam('group_home_room', 'courses', [1]));

        return Group::whereIn('current_course', $courses)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Пара, которая должна сидеть в кабинете группы.
     */
    public function isHomeLesson(ScheduleLesson $lesson): bool
    {
        return ! $lesson->trashed() && $lesson->status !== 'cancelled' && ! $lesson->is_distance
            && ! $lesson->is_parallel_secondary && $lesson->room_id && $lesson->teacher_id
            && ! $this->isSportRoom((int) $lesson->room_id);
    }

    public function assign(int $versionId): int
    {
        $groupIds = $this->groupIds();
        if (empty($groupIds)) {
            return 0;
        }
        $this->loadRooms(true);

        $all = ScheduleLesson::where('version_id', $versionId)->whereNotNull('room_id')->get();
        $changed = 0;

        foreach ($all->groupBy(fn (ScheduleLesson $l) => Carbon::parse($l->date)->format('Y-m-d')) as $date => $dayLessons) {
            $changed += $this->assignDay($date, $dayLessons, $groupIds, $versionId);
        }

        return $changed;
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $dayLessons
     * @param  array<int, int>  $groupIds
     */
    private function assignDay(string $date, Collection $dayLessons, array $groupIds, int $versionId): int
    {
        // [слот][кабинет] => пара
        $occupied = [];
        foreach ($dayLessons as $lesson) {
            $occupied[(int) $lesson->lesson_number][(int) $lesson->room_id] = $lesson;
        }
        // [слот][кабинет] => true — кабинет уже закреплён за группой 1 курса.
        $reserved = [];
        $changed = 0;

        $groupsDay = $dayLessons->filter(fn (ScheduleLesson $l) => in_array((int) $l->group_id, $groupIds, true) && $this->isHomeLesson($l))
            ->groupBy('group_id')
            ->sortByDesc(fn (Collection $lessons) => $lessons->count());

        foreach ($groupsDay as $lessons) {
            $buildingId = (int) (($this->rooms[(int) $lessons->first()->room_id] ?? null)?->building_id);

            $candidates = $lessons->countBy('room_id')->sortDesc()->keys()->map(fn ($id) => (int) $id)->all();
            foreach ($this->rooms as $room) {
                if ($room->is_active && ! $room->trashed() && (int) $room->building_id === $buildingId
                    && ! $this->isSportRoom((int) $room->id) && ! in_array((int) $room->id, $candidates, true)) {
                    $candidates[] = (int) $room->id;
                }
            }

            foreach ($candidates as $roomId) {
                if (! $this->roomWorks($roomId, $buildingId, $lessons, $occupied, $reserved, $date, $versionId)) {
                    continue;
                }
                foreach ($lessons as $lesson) {
                    $slot = (int) $lesson->lesson_number;
                    $current = (int) $lesson->room_id;
                    if ($current !== $roomId) {
                        $other = $occupied[$slot][$roomId] ?? null;
                        if ($other) {
                            $other->update(['room_id' => null]);
                        }
                        $lesson->update(['room_id' => $roomId]);
                        unset($occupied[$slot][$current]);
                        $occupied[$slot][$roomId] = $lesson;
                        if ($other) {
                            $other->update(['room_id' => $current]);
                            $occupied[$slot][$current] = $other;
                        }
                        $changed++;
                    }
                    $reserved[$slot][$roomId] = true;
                }
                break;
            }
        }

        return $changed;
    }

    /**
     * Кабинет подходит группе на весь день: в каждую её пару он свободен или занят парой,
     * которую можно поменять местами (не закреплённой за другой группой 1 курса, не удалённой).
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @param  array<int, array<int, ScheduleLesson>>  $occupied
     * @param  array<int, array<int, bool>>  $reserved
     */
    private function roomWorks(int $roomId, int $buildingId, Collection $lessons, array $occupied, array $reserved, string $date, int $versionId): bool
    {
        if ((int) (($this->rooms[$roomId] ?? null)?->building_id) !== $buildingId) {
            return false;
        }
        foreach ($lessons as $lesson) {
            $slot = (int) $lesson->lesson_number;
            if (isset($reserved[$slot][$roomId])) {
                return false;
            }
            if ((int) $lesson->room_id === $roomId) {
                continue;
            }
            if (in_array($roomId, PublishedScheduleBusy::roomIds($date, $slot, $versionId), true)) {
                return false;
            }
            $other = $occupied[$slot][$roomId] ?? null;
            if ($other && ($other->trashed() || $other->status === 'cancelled' || (int) $other->group_id === (int) $lesson->group_id)) {
                return false;
            }
        }

        return true;
    }

    private function loadRooms(bool $fresh = false): void
    {
        if ($fresh || empty($this->rooms)) {
            $this->rooms = Room::withTrashed()->with('roomType')->get()->keyBy('id')->all();
        }
    }

    private function isSportRoom(int $roomId): bool
    {
        $this->loadRooms();
        $type = ($this->rooms[$roomId] ?? null)?->roomType;

        return (bool) $type?->is_sport_complex || str_contains(mb_strtolower((string) $type?->name), 'спорт');
    }
}
