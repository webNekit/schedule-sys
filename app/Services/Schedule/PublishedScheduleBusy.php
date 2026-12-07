<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use Illuminate\Database\Eloquent\Builder;

/**
 * Занятость из опубликованного расписания других групп: когда версия генерируется
 * только для части групп (например, 1 курс после опубликованных 2–4 курсов), доработка
 * версии не должна ставить преподавателя или аудиторию на время, уже занятое там.
 */
final class PublishedScheduleBusy
{
    public static function teacherBusy(int $teacherId, string $date, int $slot, int $versionId): bool
    {
        return self::query($date, $slot, $versionId)->where('teacher_id', $teacherId)->exists();
    }

    /**
     * @return array<int, int>
     */
    public static function roomIds(string $date, int $slot, int $versionId): array
    {
        return self::query($date, $slot, $versionId)->whereNotNull('room_id')
            ->pluck('room_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return Builder<ScheduleLesson>
     */
    private static function query(string $date, int $slot, int $versionId): Builder
    {
        return ScheduleLesson::query()
            ->whereIn('version_id', ScheduleVersion::where('status', 'published')->where('id', '!=', $versionId)->select('id'))
            ->whereNotIn('group_id', ScheduleLesson::where('version_id', $versionId)->select('group_id'))
            ->whereDate('date', $date)
            ->where('lesson_number', $slot)
            ->where('status', '!=', 'cancelled');
    }
}
