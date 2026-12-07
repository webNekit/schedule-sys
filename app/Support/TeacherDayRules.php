<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\TeacherBuilding;
use App\Models\TeacherDayRule;

/**
 * Кэш «корпус преподавателя по дням» и разрешённых корпусов (на запрос / сеанс генерации).
 * Корпуса в день: из правила дня (если задано), иначе — корпуса карточки преподавателя.
 * Пустой результат — без ограничений (любой корпус).
 */
final class TeacherDayRules
{
    /** @var array<int, array<int, array{buildings: array<int, int>, max: ?int, template: bool}>>|null */
    private static ?array $rules = null;

    /** @var array<int, array<int, int>> */
    private static array $general = [];

    public static function flush(): void
    {
        self::$rules = null;
        self::$general = [];
    }

    /** @return array<int, array<int, array{buildings: array<int, int>, max: ?int, template: bool}>> */
    private static function rules(): array
    {
        if (self::$rules === null) {
            self::$rules = [];
            try {
                foreach (TeacherDayRule::all() as $rule) {
                    self::$rules[(int) $rule->teacher_id][(int) $rule->weekday] = [
                        'buildings' => array_values(array_map('intval', (array) ($rule->building_ids ?? []))),
                        'max' => $rule->max_pairs ? (int) $rule->max_pairs : null,
                        'template' => (bool) ($rule->in_template ?? false),
                    ];
                }
            } catch (\Throwable) {
                // таблицы ещё нет (до миграции)
            }
        }

        return self::$rules;
    }

    /**
     * Корпуса, где преподаватель может вести пары в этот день недели ([] — любой).
     *
     * @return array<int, int>
     */
    public static function allowedBuildings(int $teacherId, ?int $weekday = null): array
    {
        if ($weekday !== null && ! empty(self::rules()[$teacherId][$weekday]['buildings'])) {
            return self::rules()[$teacherId][$weekday]['buildings'];
        }

        return self::$general[$teacherId] ??= TeacherBuilding::where('teacher_id', $teacherId)->pluck('building_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Корпус задан именно на этот день (тогда спорткомплекс не исключение). */
    public static function hasDayBuildings(int $teacherId, int $weekday): bool
    {
        return ! empty(self::rules()[$teacherId][$weekday]['buildings']);
    }

    /** Предел пар в этот день недели (null — как в карточке). */
    public static function maxPairs(int $teacherId, int $weekday): ?int
    {
        return self::rules()[$teacherId][$weekday]['max'] ?? null;
    }

    /**
     * Дни, в которые преподавателя ставить в шаблон недели (галочка «Ставить в шаблон»); [] — не задано.
     *
     * @return array<int, int>
     */
    public static function templateDays(int $teacherId): array
    {
        $days = array_keys(array_filter(self::rules()[$teacherId] ?? [], fn ($r) => ! empty($r['template'])));
        sort($days);

        return array_map('intval', $days);
    }

    /** @return array<int, int> преподаватели с отмеченными днями «Ставить в шаблон» */
    public static function templateTeachers(): array
    {
        return array_map('intval', array_keys(array_filter(self::rules(), fn ($days) => (bool) array_filter($days, fn ($r) => ! empty($r['template'])))));
    }

    /** @return array<int, array{buildings: array<int, int>, max: ?int, template: bool}> */
    public static function forTeacher(int $teacherId): array
    {
        return self::rules()[$teacherId] ?? [];
    }
}
