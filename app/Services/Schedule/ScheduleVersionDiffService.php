<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;

/**
 * Сервис сравнения двух версий расписания.
 * Позволяет увидеть разницу между версиями: добавленные, удалённые, изменённые уроки.
 */
class ScheduleVersionDiffService
{
    /**
     * Сравнивает две версии расписания.
     *
     * @param  array<string, mixed>  $versionAData
     * @param  array<string, mixed>  $versionBData
     * @return array<string, mixed>
     */
    public function diff(int $versionAId, int $versionBId): array
    {
        $versionA = ScheduleVersion::findOrFail($versionAId);
        $versionB = ScheduleVersion::findOrFail($versionBId);

        $lessonsA = $this->getLessonsArray($versionA);
        $lessonsB = $this->getLessonsArray($versionB);

        $added = [];
        $removed = [];
        $modified = [];

        // Ищем добавленные и удалённые уроки по ключу group_date_lesson_number
        foreach ($lessonsB as $key => $lessonB) {
            if (isset($lessonsA[$key])) {
                // Урок есть в обеих версиях — проверяем изменения
                if ($this->lessonsDiffer($lessonsA[$key], $lessonB)) {
                    $modified[] = [
                        'key' => $key,
                        'before' => $lessonsA[$key],
                        'after' => $lessonB,
                        'changes' => $this->getChanges($lessonsA[$key], $lessonB),
                    ];
                }
            } else {
                // Урок добавлен в версии B
                $added[] = $lessonB;
            }
        }

        // Уроки, которые есть в A, но нет в B — удалены
        foreach ($lessonsA as $key => $lessonA) {
            if (! isset($lessonsB[$key])) {
                $removed[] = $lessonA;
            }
        }

        return [
            'version_a' => [
                'id' => $versionA->id,
                'name' => $versionA->name,
                'status' => $versionA->status,
                'date_from' => $versionA->date_from,
                'date_to' => $versionA->date_to,
                'total_lessons' => count($lessonsA),
            ],
            'version_b' => [
                'id' => $versionB->id,
                'name' => $versionB->name,
                'status' => $versionB->status,
                'date_from' => $versionB->date_from,
                'date_to' => $versionB->date_to,
                'total_lessons' => count($lessonsB),
            ],
            'summary' => [
                'added' => count($added),
                'removed' => count($removed),
                'modified' => count($modified),
                'total_changes' => count($added) + count($removed) + count($modified),
            ],
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
        ];
    }

    /**
     * Получает уроки версии, индексированные по ключу.
     *
     * @return array<string, array<string, mixed>>
     */
    private function getLessonsArray(ScheduleVersion $version): array
    {
        $lessons = ScheduleLesson::where('version_id', $version->id)
            ->where('status', '!=', 'cancelled')
            ->with(['group', 'teacher', 'room', 'discipline', 'lessonType'])
            ->get();

        $indexed = [];
        foreach ($lessons as $lesson) {
            $key = $this->lessonKey($lesson);
            $indexed[$key] = [
                'id' => $lesson->id,
                'group_id' => $lesson->group_id,
                'group_name' => $lesson->group?->name ?? 'N/A',
                'date' => $lesson->date,
                'lesson_number' => $lesson->lesson_number,
                'teacher_id' => $lesson->teacher_id,
                'teacher_name' => $lesson->teacher?->short_name ?? 'N/A',
                'room_id' => $lesson->room_id,
                'room_number' => $lesson->room?->number ?? 'N/A',
                'discipline_id' => $lesson->discipline_id,
                'discipline_name' => $lesson->discipline?->display_name ?? 'N/A',
                'lesson_type_id' => $lesson->lesson_type_id,
                'building_id' => $lesson->building_id,
            ];
        }

        return $indexed;
    }

    /**
     * Создаёт уникальный ключ для урока.
     */
    private function lessonKey(ScheduleLesson $lesson): string
    {
        return implode('|', [
            (string) $lesson->group_id,
            (string) $lesson->date,
            (string) $lesson->lesson_number,
            (string) ($lesson->subgroup_id ?? ''),
        ]);
    }

    /**
     * Проверяет, отличаются ли два урока.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function lessonsDiffer(array $a, array $b): bool
    {
        $fields = ['teacher_id', 'room_id', 'discipline_id', 'lesson_type_id', 'building_id'];

        foreach ($fields as $field) {
            if (($a[$field] ?? null) !== ($b[$field] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Возвращает список конкретных изменений между двумя уроками.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function getChanges(array $before, array $after): array
    {
        $changes = [];
        $fields = [
            'teacher_name' => 'Преподаватель',
            'room_number' => 'Аудитория',
            'discipline_name' => 'Дисциплина',
            'building_id' => 'Корпус',
        ];

        foreach ($fields as $field => $label) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$label] = [
                    'from' => $before[$field] ?? '—',
                    'to' => $after[$field] ?? '—',
                ];
            }
        }

        return $changes;
    }

    /**
     * Получает статистiku по изменениям для каждой группы.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getChangesByGroup(int $versionAId, int $versionBId): array
    {
        $diff = $this->diff($versionAId, $versionBId);
        $byGroup = [];

        // Изменённые уроки
        foreach ($diff['modified'] as $modification) {
            $groupId = $modification['after']['group_id'];
            if (! isset($byGroup[$groupId])) {
                $byGroup[$groupId] = [
                    'group_id' => $groupId,
                    'group_name' => $modification['after']['group_name'],
                    'added' => 0,
                    'removed' => 0,
                    'modified' => 0,
                    'changes' => [],
                ];
            }
            $byGroup[$groupId]['modified']++;
            $byGroup[$groupId]['changes'][] = [
                'type' => 'modified',
                'date' => $modification['after']['date'],
                'lesson_number' => $modification['after']['lesson_number'],
                'details' => $modification['changes'],
            ];
        }

        // Добавленные уроки
        foreach ($diff['added'] as $lesson) {
            $groupId = $lesson['group_id'];
            if (! isset($byGroup[$groupId])) {
                $byGroup[$groupId] = [
                    'group_id' => $groupId,
                    'group_name' => $lesson['group_name'],
                    'added' => 0,
                    'removed' => 0,
                    'modified' => 0,
                    'changes' => [],
                ];
            }
            $byGroup[$groupId]['added']++;
            $byGroup[$groupId]['changes'][] = [
                'type' => 'added',
                'date' => $lesson['date'],
                'lesson_number' => $lesson['lesson_number'],
                'details' => [
                    'Преподаватель' => ['from' => '—', 'to' => $lesson['teacher_name']],
                    'Аудитория' => ['from' => '—', 'to' => $lesson['room_number']],
                ],
            ];
        }

        // Удалённые уроки
        foreach ($diff['removed'] as $lesson) {
            $groupId = $lesson['group_id'];
            if (! isset($byGroup[$groupId])) {
                $byGroup[$groupId] = [
                    'group_id' => $groupId,
                    'group_name' => $lesson['group_name'],
                    'added' => 0,
                    'removed' => 0,
                    'modified' => 0,
                    'changes' => [],
                ];
            }
            $byGroup[$groupId]['removed']++;
            $byGroup[$groupId]['changes'][] = [
                'type' => 'removed',
                'date' => $lesson['date'],
                'lesson_number' => $lesson['lesson_number'],
                'details' => [
                    'Преподаватель' => ['from' => $lesson['teacher_name'], 'to' => '—'],
                    'Аудитория' => ['from' => $lesson['room_number'], 'to' => '—'],
                ],
            ];
        }

        return array_values($byGroup);
    }
}
