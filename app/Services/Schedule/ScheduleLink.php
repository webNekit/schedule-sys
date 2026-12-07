<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleVersion;
use Carbon\Carbon;

/**
 * Ссылка на сетку расписания группы / преподавателя / аудитории на неделю даты:
 * опубликованная версия этой недели, иначе самый новый черновик этой недели,
 * иначе просто сетка без версии.
 */
final class ScheduleLink
{
    /** @var array<string, ?int> */
    private static array $versionCache = [];

    public static function url(string $viewMode, int $id, Carbon|string|null $date = null): string
    {
        $week = Carbon::parse($date ?? Carbon::today())->startOfWeek();
        $versionId = self::versionFor($week);
        $params = ['viewMode' => $viewMode, 'viewId' => $id, 'weekStart' => $week->format('Y-m-d')];

        return $versionId ? route('schedule.view', ['version' => $versionId] + $params) : route('schedule.view', $params);
    }

    public static function versionFor(Carbon $weekStart): ?int
    {
        $key = $weekStart->format('Y-m-d');
        if (! array_key_exists($key, self::$versionCache)) {
            $end = $weekStart->copy()->endOfWeek()->toDateString();
            $base = fn () => ScheduleVersion::whereDate('date_from', '<=', $end)->whereDate('date_to', '>=', $key);
            self::$versionCache[$key] = $base()->where('status', 'published')->orderByDesc('id')->value('id')
                ?? $base()->where('status', 'draft')->orderByDesc('id')->value('id');
        }

        return self::$versionCache[$key];
    }
}
