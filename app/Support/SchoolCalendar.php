<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CalendarDay;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Календарь колледжа для генератора и проверок: перенос рабочего дня (суббота работает как
 * понедельник — для правил берётся день недели «понедельник») и звонки на день.
 * Особые дни читаются один раз за процесс; при сохранении CalendarDay кэш сбрасывается.
 */
final class SchoolCalendar
{
    /** @var array<string, array{type: string, as_weekday: ?int, bell_profile_id: ?int}>|null */
    private static ?array $days = null;

    public static function flush(): void
    {
        self::$days = null;
    }

    /** @return array<string, array{type: string, as_weekday: ?int, bell_profile_id: ?int}> */
    private static function days(): array
    {
        if (self::$days === null) {
            self::$days = [];
            try {
                foreach (CalendarDay::all() as $day) {
                    self::$days[$day->date->format('Y-m-d')] = ['type' => (string) $day->type, 'as_weekday' => $day->as_weekday, 'bell_profile_id' => $day->bell_profile_id];
                }
            } catch (\Throwable) {
                // До миграции таблицы нет — календарь без особых дней.
            }
        }

        return self::$days;
    }

    private static function key(CarbonInterface|string $date): string
    {
        return $date instanceof CarbonInterface ? $date->format('Y-m-d') : Carbon::parse($date)->format('Y-m-d');
    }

    /** День недели для правил (1 = Пн … 7 = Вс) с учётом переноса рабочего дня. */
    public static function weekday(CarbonInterface|string $date): int
    {
        $day = self::days()[self::key($date)] ?? null;
        if ($day && $day['type'] === 'workday' && $day['as_weekday']) {
            return (int) $day['as_weekday'];
        }

        return $date instanceof CarbonInterface ? $date->dayOfWeekIso : Carbon::parse($date)->dayOfWeekIso;
    }

    /** Выходной (воскресенье и т. п.), объявленный рабочим днём. */
    public static function isExtraWorkday(CarbonInterface|string $date): bool
    {
        $day = self::days()[self::key($date)] ?? null;

        return $day !== null && $day['type'] === 'workday';
    }

    public static function bellProfileId(CarbonInterface|string $date): ?int
    {
        return self::days()[self::key($date)]['bell_profile_id'] ?? null;
    }
}
