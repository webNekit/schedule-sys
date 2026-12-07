<?php

declare(strict_types=1);

namespace App\Services\Schedule;

/**
 * Склеивает для показа параллельные пары одного слота группы — например, иностранный
 * язык в двух подгруппах у двух преподавателей — в одну карточку:
 * «Петрунина Н.П. / Ульянова Л.В.», «Ауд. 36 / 37».
 *
 * Работает с массивами уроков (как в scheduleData Livewire-компонентов). Основной урок
 * (не is_parallel_secondary) остаётся карточкой, в него добавляется ключ `merged`:
 * ['ids' => [...], 'teachers' => [...], 'rooms' => [...], 'buildings' => [...]].
 */
final class ParallelLessonMerger
{
    /**
     * @param  array<int|string, array<string, mixed>>  $lessons  Уроки одной ячейки (или любого набора)
     * @return array<int, array<string, mixed>>
     */
    public static function merge(array $lessons): array
    {
        $buckets = [];
        foreach ($lessons as $lesson) {
            $key = implode('|', [
                $lesson['group_id'] ?? '',
                $lesson['date'] ?? '',
                $lesson['lesson_number'] ?? '',
                $lesson['discipline_id'] ?? ('lesson-'.($lesson['id'] ?? '')),
            ]);
            $buckets[$key][] = $lesson;
        }

        $result = [];
        foreach ($buckets as $bucket) {
            if (count($bucket) === 1) {
                $result[] = $bucket[0];

                continue;
            }

            usort($bucket, fn (array $a, array $b) => (int) ! empty($a['is_parallel_secondary']) <=> (int) ! empty($b['is_parallel_secondary']));

            $primary = $bucket[0];
            $primary['merged'] = [
                'ids' => array_map(fn (array $l) => $l['id'] ?? null, $bucket),
                'teachers' => array_values(array_unique(array_filter(array_map(fn (array $l) => self::teacherShortName($l['teacher'] ?? null), $bucket)))),
                'rooms' => array_values(array_unique(array_filter(array_map(fn (array $l) => ! empty($l['is_distance']) ? 'д/о' : (string) ($l['room']['number'] ?? $l['room']['name'] ?? ''), $bucket)))),
                'buildings' => array_values(array_unique(array_filter(array_map(fn (array $l) => (string) ($l['room']['building']['short_name'] ?? $l['room']['building']['name'] ?? ''), $bucket)))),
            ];
            $result[] = $primary;
        }

        return $result;
    }

    /**
     * «Петрунина Н.П.»
     *
     * @param  array<string, mixed>|null  $teacher
     */
    public static function teacherShortName(?array $teacher): string
    {
        if (! $teacher) {
            return '';
        }

        $lastName = trim((string) ($teacher['last_name'] ?? ''));
        $first = trim((string) ($teacher['first_name'] ?? ''));
        $middle = trim((string) ($teacher['middle_name'] ?? ''));

        return trim($lastName.' '.($first !== '' ? mb_substr($first, 0, 1).'.' : '').($middle !== '' ? mb_substr($middle, 0, 1).'.' : ''));
    }
}
