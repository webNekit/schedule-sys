<?php

declare(strict_types=1);

namespace App\Services\Teachers;

use App\Models\Building;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDayRule;
use Illuminate\Support\Facades\DB;

/**
 * «Корпус по дням»: по каждому дню недели — работает ли преподаватель, на каких парах, в каких
 * корпусах и сколько пар максимум. Дни и пары пишутся в рабочий график карточки (working_days,
 * working_lesson_numbers), корпуса и предел пар дня — в teacher_day_rules. Генератор, шаблон
 * недели и проверки учитывают это строго.
 */
class TeacherDayService
{
    public const DAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];

    public function __construct(private WorkScheduleService $schedules) {}

    /**
     * Неделя преподавателя: день → работает, пары, корпуса дня (пусто — все его корпуса), предел пар.
     *
     * general — корпуса из карточки / «Преподаватели по корпусам» (действуют в дни без особого корпуса).
     *
     * @return array<int, array{works: bool, pairs: array<int, int>, buildings: array<int, int>, general: array<int, int>, max: ?int}>
     */
    public function week(Teacher $teacher): array
    {
        $pattern = $this->schedules->teacherPattern($teacher);
        $all = range(1, $this->schedules->maxPair());
        $rules = TeacherDayRule::where('teacher_id', $teacher->id)->get()->keyBy('weekday');
        $general = TeacherBuilding::where('teacher_id', $teacher->id)->pluck('building_id')->map(fn ($id) => (int) $id)->values()->all();
        $week = [];
        foreach (array_keys(self::DAYS) as $day) {
            $rule = $rules[$day] ?? null;
            $week[$day] = [
                'works' => $pattern === null || isset($pattern[$day]),
                'pairs' => $pattern === null ? $all : ($pattern[$day] ?? []),
                'buildings' => array_values(array_map('intval', (array) ($rule?->building_ids ?? []))),
                'general' => $general,
                'max' => $rule?->max_pairs ? (int) $rule->max_pairs : null,
                'template' => (bool) ($rule?->in_template ?? false),
            ];
        }

        return $week;
    }

    /**
     * Сохранить день: не работает (works = false) или пары, корпуса и предел пар.
     *
     * @param  array{works: bool, pairs?: array<int, int>, buildings?: array<int, int>, max?: ?int, template?: bool}  $data
     */
    public function saveDay(Teacher $teacher, int $day, array $data): void
    {
        $all = range(1, $this->schedules->maxPair());
        DB::transaction(function () use ($teacher, $day, $data, $all): void {
            $pattern = $this->schedules->teacherPattern($teacher) ?? array_fill_keys(array_keys(self::DAYS), $all);
            if (! empty($data['works'])) {
                $pairs = array_values(array_unique(array_map('intval', (array) ($data['pairs'] ?? [])))) ?: $all;
                sort($pairs);
                $pattern[$day] = $pairs;
            } else {
                unset($pattern[$day]);
            }
            ksort($pattern);
            $this->schedules->writeTeacher($teacher, $this->schedules->normalize($pattern));

            $buildings = ! empty($data['works']) ? array_values(array_unique(array_map('intval', (array) ($data['buildings'] ?? [])))) : [];
            $max = ! empty($data['works']) && ! empty($data['max']) ? max(1, min(7, (int) $data['max'])) : null;
            $inTemplate = ! empty($data['works']) && ! empty($data['template']);
            $rule = TeacherDayRule::where('teacher_id', $teacher->id)->where('weekday', $day)->first();
            if (! $buildings && ! $max && ! $inTemplate) {
                $rule?->delete();
            } else {
                $rule ??= new TeacherDayRule(['teacher_id' => $teacher->id, 'weekday' => $day]);
                $rule->fill(['building_ids' => $buildings ?: null, 'max_pairs' => $max, 'in_template' => $inTemplate])->save();
                // Корпус дня должен быть среди корпусов преподавателя — добавим, если нет.
                $general = TeacherBuilding::where('teacher_id', $teacher->id)->pluck('building_id')->map(fn ($id) => (int) $id)->all();
                if ($general) {
                    foreach (array_diff($buildings, $general) as $buildingId) {
                        TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $buildingId, 'is_primary' => false]);
                    }
                }
            }
        });
    }

    /** Кратко о дне: «Титова · 3–4 · ≤2». @param array{works: bool, pairs: array<int, int>, buildings: array<int, int>, max: ?int} $day */
    public function label(array $day, array $buildingNames): string
    {
        if (! $day['works']) {
            return 'не работает';
        }
        $ids = $day['buildings'] ?: ($day['general'] ?? []);
        $parts = [$ids ? implode(', ', array_map(fn ($id) => $buildingNames[$id] ?? '?', $ids)) : 'любой корпус'];
        $all = range(1, $this->schedules->maxPair());
        if ($day['pairs'] && $day['pairs'] !== $all) {
            $parts[] = $this->schedules->pairsLabel($day['pairs']);
        }
        if ($day['max']) {
            $parts[] = '≤'.$day['max'].' пар';
        }
        if (! empty($day['template'])) {
            $parts[] = 'в шаблон';
        }

        return implode(' · ', $parts);
    }

    /** @return array<int, string> */
    public function buildingNames(): array
    {
        return Building::orderBy('sort_order')->orderBy('name')->get()->mapWithKeys(fn (Building $b) => [$b->id => (string) ($b->short_name ?: $b->name)])->all();
    }
}
