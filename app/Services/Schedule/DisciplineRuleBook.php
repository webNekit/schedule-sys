<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\DisciplineRule;
use App\Models\Group;
use App\Models\ScheduleLesson;
use App\Support\SchoolCalendar;

/**
 * Ограничения дисциплин по названию (DisciplineRule) для генератора и проверок.
 * Читаются один раз за процесс; DisciplineRule::saved/deleted сбрасывает кэш.
 */
final class DisciplineRuleBook
{
    /** @var array<string, DisciplineRule>|null */
    private static ?array $rules = null;

    /** @var array<int, ?DisciplineRule> discipline_id → правило */
    private static array $byDiscipline = [];

    public static function flush(): void
    {
        self::$rules = null;
        self::$byDiscipline = [];
    }

    /** @return array<string, DisciplineRule> */
    public static function all(): array
    {
        if (self::$rules === null) {
            self::$rules = [];
            try {
                foreach (DisciplineRule::all() as $rule) {
                    self::$rules[$rule->name_key] = $rule;
                }
            } catch (\Throwable) {
                // таблицы ещё нет
            }
        }

        return self::$rules;
    }

    public static function for(CurriculumDiscipline|array|null $discipline): ?DisciplineRule
    {
        if (! $discipline) {
            return null;
        }
        $id = is_array($discipline) ? (int) ($discipline['id'] ?? 0) : (int) $discipline->id;
        if ($id && array_key_exists($id, self::$byDiscipline)) {
            return self::$byDiscipline[$id];
        }
        $rules = self::all();
        $rule = null;
        if ($rules) {
            $model = is_array($discipline) ? CurriculumDiscipline::find($id) : $discipline;
            foreach ([$model?->name, $model?->short_name] as $name) {
                if ($name && isset($rules[DisciplineRule::keyFor($name)])) {
                    $rule = $rules[DisciplineRule::keyFor($name)];
                    break;
                }
            }
        }

        return $id ? (self::$byDiscipline[$id] = $rule) : $rule;
    }

    /**
     * Встанут ли пары $newSlots дисциплины в день группы без нарушения её ограничений (с учётом
     * пар этой дисциплины, уже стоящих у группы в этот день). Если правило выключено или
     * нестрогое — всегда да. Для проходов доработки, которые сами добавляют или переносят пары.
     *
     * @param  array<int, int>  $newSlots
     * @param  array<int, int>  $ignoreLessonIds  пары, которые переносятся (их старое место не считается)
     */
    public static function fitsInDay(?Group $group, ?CurriculumDiscipline $discipline, int $versionId, string $date, array $newSlots, SchedulingRuleResolver $rules, array $ignoreLessonIds = []): bool
    {
        if (! $group || ! $discipline || ! $rules->isEnabled('discipline_rules', $group) || $rules->severity('discipline_rules', $group) !== 'hard') {
            return true;
        }
        $rule = self::for($discipline);
        if (! $rule) {
            return true;
        }
        $existing = ScheduleLesson::where('version_id', $versionId)->where('group_id', $group->id)->whereDate('date', $date)
            ->where('discipline_id', $discipline->id)->where('status', '!=', 'cancelled')
            ->when($ignoreLessonIds, fn ($q) => $q->whereNotIn('id', $ignoreLessonIds))
            ->pluck('lesson_number')->map(fn ($n) => (int) $n)->all();

        return self::violations($rule, SchoolCalendar::weekday($date), array_values(array_unique(array_merge($existing, array_map('intval', $newSlots))))) === [];
    }

    /** Можно ли ставить в этот день недели и на эту пару. */
    public static function allows(?DisciplineRule $rule, int $dayOfWeek, int $slot): bool
    {
        if (! $rule) {
            return true;
        }
        $days = array_map('intval', (array) ($rule->allowed_days ?? []));
        $pairs = array_map('intval', (array) ($rule->allowed_pairs ?? []));

        return ($days === [] || in_array($dayOfWeek, $days, true)) && ($pairs === [] || in_array($slot, $pairs, true));
    }

    /**
     * Нарушения правила в дне группы (для проверок и ручной правки).
     *
     * @param  array<int, int>  $slots  пары этой дисциплины в дне
     * @return array<int, string>
     */
    public static function violations(?DisciplineRule $rule, int $dayOfWeek, array $slots): array
    {
        if (! $rule || ! $slots) {
            return [];
        }
        $out = [];
        foreach ($slots as $slot) {
            if (! self::allows($rule, $dayOfWeek, $slot)) {
                $out[] = "«{$rule->title}» не ставится в этот день или на {$slot} пару";
            }
        }
        if ($rule->max_per_day && count($slots) > $rule->max_per_day) {
            $out[] = "«{$rule->title}» больше {$rule->max_per_day} пар в день";
        }
        if ($rule->only_double) {
            sort($slots);
            $runs = [];
            $len = 0;
            foreach ($slots as $i => $slot) {
                $len = ($i > 0 && $slot === $slots[$i - 1] + 1) ? $len + 1 : 1;
                $runs[$i] = $len;
            }
            if (count($slots) % 2 === 1 || in_array(1, array_map(fn ($i) => ($runs[$i] === 1 && (($slots[$i + 1] ?? 0) !== $slots[$i] + 1)) ? 1 : 0, array_keys($slots)), true)) {
                $out[] = "«{$rule->title}» должна идти сдвоенной парой";
            }
        }

        return $out;
    }
}
