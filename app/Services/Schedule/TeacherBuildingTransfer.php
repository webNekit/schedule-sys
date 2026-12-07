<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Building;
use App\Models\ScheduleLesson;

/**
 * Переезд преподавателя между корпусами в обед (правило `teacher_building_transfer`).
 *
 * Обычно преподаватель весь день в одном корпусе. Исключение — пара корпусов из правила
 * (по умолчанию Титова и Нестерова): до обеда (пары 1..after_pair) один корпус, после обеда —
 * другой, например Титова 1–2, Нестерова 3–4. Переезд только один и только через обед.
 */
final class TeacherBuildingTransfer
{
    /** @var array<int, int>|null */
    private ?array $pairIds = null;

    public function __construct(private SchedulingRuleResolver $rules) {}

    /**
     * Можно ли добавить очную пару в корпусе $buildingId в слот $slot к уже стоящим очным парам
     * преподавателя за день.
     *
     * @param  array<int, int>  $slotBuildings  [номер пары => id корпуса] — очные пары дня (без спорткомплекса)
     */
    public function fits(array $slotBuildings, int $slot, int $buildingId): bool
    {
        $slotBuildings[$slot] = $buildingId;

        return $this->dayIsValid($slotBuildings);
    }

    /**
     * @param  array<int, int>  $slotBuildings  [номер пары => id корпуса]
     */
    public function dayIsValid(array $slotBuildings): bool
    {
        $buildings = array_values(array_unique(array_map('intval', $slotBuildings)));
        if (count($buildings) <= 1) {
            return true;
        }
        if (count($buildings) > 2 || ! $this->rules->isEnabled('teacher_building_transfer')) {
            return false;
        }
        $pair = $this->pairIds();
        if (count($pair) !== 2 || array_diff($buildings, $pair) !== []) {
            return false;
        }

        $after = $this->rules->intParam('teacher_building_transfer', 'after_pair', 2);
        $morning = [];
        $afternoon = [];
        foreach ($slotBuildings as $slot => $buildingId) {
            if ((int) $slot <= $after) {
                $morning[] = (int) $buildingId;
            } else {
                $afternoon[] = (int) $buildingId;
            }
        }

        return count(array_unique($morning)) === 1 && count(array_unique($afternoon)) === 1;
    }

    /**
     * Останется ли день преподавателя допустимым, если его очную пару $lessonId перенести
     * в слот $newSlot того же дня (корпус пары не меняется).
     */
    public function validAfterMove(int $teacherId, int $versionId, string $date, int $lessonId, int $newSlot): bool
    {
        $lessons = ScheduleLesson::with('room.roomType')->where('version_id', $versionId)->where('teacher_id', $teacherId)
            ->whereDate('date', $date)->where('status', '!=', 'cancelled')->where('is_distance', false)->get()
            ->reject(fn (ScheduleLesson $l) => (bool) $l->room?->roomType?->is_sport_complex || ! $l->building_id);
        $slotBuildings = [];
        foreach ($lessons as $lesson) {
            $slot = (int) $lesson->id === $lessonId ? $newSlot : (int) $lesson->lesson_number;
            $slotBuildings[$slot] = (int) $lesson->building_id;
        }

        return $this->dayIsValid($slotBuildings);
    }

    /**
     * Корпуса, в которых преподаватель может оказаться в слоте $slot при уже стоящих парах.
     *
     * @param  array<int, int>  $slotBuildings
     * @param  array<int, int>  $candidates
     * @return array<int, int>
     */
    public function allowedBuildings(array $slotBuildings, int $slot, array $candidates): array
    {
        return array_values(array_filter($candidates, fn ($id) => $this->fits($slotBuildings, $slot, (int) $id)));
    }

    /**
     * @return array<int, int>
     */
    private function pairIds(): array
    {
        if ($this->pairIds === null) {
            $names = $this->rules->arrayParam('teacher_building_transfer', 'buildings', ['Титова', 'Нестерова']);
            $this->pairIds = Building::whereIn('name', $names)->orWhereIn('short_name', $names)
                ->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        return $this->pairIds;
    }
}
