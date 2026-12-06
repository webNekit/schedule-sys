<?php

declare(strict_types=1);

namespace App\Services\Schedule;

/**
 * Чистая логика раскладки учебных пар по дням недели и слотам дня.
 *
 * Не обращается к БД и не хранит состояние — вынесена из
 * ScheduleGeneratorService, чтобы тестироваться в изоляции.
 */
final class PairSlotPlanner
{
    /**
     * @param  array<int, int>  $workingDays
     * @param  array<int, int>  $quotas
     */
    public static function quotaForWeekday(int $weekday, array $workingDays, array $quotas, int $fallback): int
    {
        $index = array_search($weekday, array_map('intval', $workingDays), true);

        return $index !== false ? ($quotas[$index] ?? $fallback) : $fallback;
    }

    /**
     * Распределяет пары по учебным дням недели.
     *
     * Если часов не хватает на все учебные дни, сначала формируются блоки
     * минимум по две пары. Одиночный день остаётся только когда это
     * математически неизбежно (например, всего одна пара на неделю).
     *
     * @return array<int, int> Квоты по дням, отсортированные по убыванию
     */
    public static function distributeQuota(int $totalPairs, int $daysCount, int $base, int $max): array
    {
        if ($daysCount <= 0) {
            return [];
        }

        if ($totalPairs <= 0) {
            return array_fill(0, $daysCount, 0);
        }

        $minimumBlock = min(2, $max);

        // При небольшом недельном объёме не размазываем пары по одному на
        // каждый день: 5 пар превращаются в 3+2, а 2 пары — в 2+0.
        if ($totalPairs < $daysCount * $minimumBlock) {
            $quotas = array_fill(0, $daysCount, 0);
            $fullDays = intdiv($totalPairs, $minimumBlock);
            $remainder = $totalPairs % $minimumBlock;

            for ($i = 0; $i < $fullDays; $i++) {
                $quotas[$i] = $minimumBlock;
            }

            if ($remainder > 0) {
                if ($fullDays > 0 && $max >= $quotas[$fullDays - 1] + $remainder) {
                    // Остаток присоединяем к существующему блоку, чтобы не
                    // создавать отдельный день с одной парой.
                    $quotas[$fullDays - 1] += $remainder;
                } elseif ($fullDays < $daysCount) {
                    $quotas[$fullDays] = $remainder;
                }
            }

            rsort($quotas);

            return $quotas;
        }

        $quotas = array_fill(0, $daysCount, $minimumBlock);
        $remaining = $totalPairs - ($daysCount * $minimumBlock);
        $targetBase = max($minimumBlock, min($base, $max));

        $i = 0;
        $guard = 0;
        while ($remaining > 0 && $i < $daysCount && $guard < $daysCount * $max) {
            if ($quotas[$i] < $targetBase) {
                $quotas[$i]++;
                $remaining--;
            }
            $i = ($i + 1) % $daysCount;
            $guard++;
        }

        $i = 0;
        $guard = 0;
        while ($remaining > 0 && $guard < $daysCount * $max) {
            if ($quotas[$i] < $max) {
                $quotas[$i]++;
                $remaining--;
            }
            $i = ($i + 1) % $daysCount;
            $guard++;
        }
        rsort($quotas);

        return $quotas;
    }

    /**
     * Слоты дня, когда часть пар — выезд в спорткомплекс: обычные пары
     * ставятся вплотную к блоку выезда (без окон), в пределах 1..7.
     *
     * @param  array<int, int>  $allowedSlots  Разрешённые номера пар в дне
     * @param  array<int, int>  $sportPairs  Номера пар, занятые выездом
     * @param  int  $totalPairs  Всего пар в дне (выезд + обычные)
     * @return array<int, int>
     */
    public static function sportComplexDaySlots(array $allowedSlots, array $sportPairs, int $totalPairs): array
    {
        $minSport = min($sportPairs);
        $maxSport = max($sportPairs);
        $firstSlot = empty($allowedSlots) ? $minSport : min($allowedSlots);
        $regularCount = max(0, $totalPairs - count($sportPairs));

        if ($minSport <= $firstSlot) {
            // Выезд в начале дня — обычные пары следом.
            $from = $minSport;
            $to = $maxSport + $regularCount;
        } else {
            // Выезд позже — обычные пары вплотную перед ним.
            $from = $minSport - $regularCount;
            $to = $maxSport;
        }

        $candidate = range(max(1, $from), min(7, $to));

        return array_values(array_intersect($candidate, $allowedSlots) ?: $allowedSlots);
    }
}
