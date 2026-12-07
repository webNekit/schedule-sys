<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Group;
use App\Models\ScheduleLesson;
use Illuminate\Support\Collection;

/**
 * Сервис стабильности расписания при регенерации.
 * Позволяет сохранить существующие размещения уроков при повторной генерации.
 */
class ScheduleStabilityService
{
    /**
     * Загружает существующие размещения из опубликованной версии.
     *
     * @return array<string, array<string, mixed>>
     */
    public function loadExistingPlacements(int $versionId): array
    {
        $placements = [];

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')
            ->where('is_auto_generated', true)
            ->with(['group', 'teacher', 'room', 'discipline'])
            ->get();

        foreach ($lessons as $lesson) {
            $key = $this->placementKey($lesson);
            $placements[$key] = [
                'teacher_id' => $lesson->teacher_id,
                'room_id' => $lesson->room_id,
                'discipline_id' => $lesson->discipline_id,
                'building_id' => $lesson->building_id,
                'lesson_type_id' => $lesson->lesson_type_id,
            ];
        }

        return $placements;
    }

    /**
     * Проверяет, есть ли существующее размещение для заданного слота.
     */
    public function hasExistingPlacement(
        int $versionId,
        int $groupId,
        string $date,
        int $lessonNumber,
    ): bool {
        return ScheduleLesson::where('version_id', $versionId)
            ->where('group_id', $groupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->where('is_auto_generated', true)
            ->exists();
    }

    /**
     * Получает существующее размещение для заданного слота.
     *
     * @return array<string, mixed>|null
     */
    public function getExistingPlacement(
        int $versionId,
        int $groupId,
        string $date,
        int $lessonNumber,
    ): ?array {
        $lesson = ScheduleLesson::where('version_id', $versionId)
            ->where('group_id', $groupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->where('is_auto_generated', true)
            ->first();

        if (! $lesson) {
            return null;
        }

        return [
            'teacher_id' => $lesson->teacher_id,
            'room_id' => $lesson->room_id,
            'discipline_id' => $lesson->discipline_id,
            'building_id' => $lesson->building_id,
            'lesson_type_id' => $lesson->lesson_type_id,
        ];
    }

    /**
     * Создаёт уникальный ключ для размещения.
     */
    private function placementKey(ScheduleLesson $lesson): string
    {
        return implode('|', [
            (string) $lesson->group_id,
            (string) $lesson->date,
            (string) $lesson->lesson_number,
        ]);
    }

    /**
     * Создаёт ключ размещения из параметров.
     */
    public static function placementKeyString(int $groupId, string $date, int $lessonNumber): string
    {
        return "{$groupId}|{$date}|{$lessonNumber}";
    }

    /**
     * Проверяет, соответствует ли новое размещение существующему.
     *
     * @param  array<string, mixed>  $newPlacement
     * @param  array<string, mixed>  $existingPlacement
     */
    public function placementsMatch(array $newPlacement, array $existingPlacement): bool
    {
        // Проверяем совпадение ключевых полей
        $fields = ['teacher_id', 'room_id', 'discipline_id', 'building_id'];

        foreach ($fields as $field) {
            $newVal = $newPlacement[$field] ?? null;
            $existingVal = $existingPlacement[$field] ?? null;

            // Null совпадает с null
            if ($newVal === null && $existingVal === null) {
                continue;
            }

            // Если хотя бы одно null — не совпадает
            if ($newVal === null || $existingVal === null) {
                return false;
            }

            // Сравниваем значения
            if ((int) $newVal !== (int) $existingVal) {
                return false;
            }
        }

        return true;
    }

    /**
     * Получает список групп, у которых есть размещения в версии.
     */
    public function getGroupsWithPlacements(int $versionId): Collection
    {
        return ScheduleLesson::where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')
            ->where('is_auto_generated', true)
            ->distinct()
            ->pluck('group_id')
            ->map(fn ($id) => Group::find($id))
            ->filter();
    }

    /**
     * Подсчитывает процент сохранённых размещений.
     */
    public function calculateStabilityScore(int $versionId, array $expectedPlacements): float
    {
        if (empty($expectedPlacements)) {
            return 100.0;
        }

        $preserved = 0;

        foreach ($expectedPlacements as $key => $placement) {
            [$groupId, $date, $lessonNumber] = explode('|', $key);

            $existing = $this->getExistingPlacement(
                $versionId,
                (int) $groupId,
                $date,
                (int) $lessonNumber
            );

            if ($existing && $this->placementsMatch($placement, $existing)) {
                $preserved++;
            }
        }

        return $expectedPlacements ? round(($preserved / count($expectedPlacements)) * 100, 2) : 100.0;
    }

    /**
     * Получает статистику по размещением для каждой группы.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPlacementStats(int $versionId): array
    {
        $stats = [];

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')
            ->where('is_auto_generated', true)
            ->with('group')
            ->get();

        foreach ($lessons as $lesson) {
            $groupId = $lesson->group_id;

            if (! isset($stats[$groupId])) {
                $stats[$groupId] = [
                    'group_id' => $groupId,
                    'group_name' => $lesson->group?->name ?? 'N/A',
                    'total_lessons' => 0,
                    'has_teacher' => 0,
                    'has_room' => 0,
                    'has_discipline' => 0,
                ];
            }

            $stats[$groupId]['total_lessons']++;
            if ($lesson->teacher_id) {
                $stats[$groupId]['has_teacher']++;
            }
            if ($lesson->room_id) {
                $stats[$groupId]['has_room']++;
            }
            if ($lesson->discipline_id) {
                $stats[$groupId]['has_discipline']++;
            }
        }

        // Вычисляем заполненность
        foreach ($stats as &$groupStats) {
            if ($groupStats['total_lessons'] > 0) {
                $groupStats['completeness'] = round(
                    (($groupStats['has_teacher'] + $groupStats['has_room'] + $groupStats['has_discipline'])
                        / ($groupStats['total_lessons'] * 3)) * 100,
                    2
                );
            } else {
                $groupStats['completeness'] = 0.0;
            }
        }

        return array_values($stats);
    }
}
