<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use Illuminate\Support\Carbon;

/**
 * Метрики качества версии — для «песочницы»: сгенерировать несколько вариантов (разные профили
 * правил, шаблоны) и сравнить их цифрами. Проблемы считаются той же проверкой, что подсветка
 * «Показать проблемы» в сетке (MovePlanner::problemMap), по неделям версии.
 */
class VersionQualityService
{
    /** Категории проблем: префикс ключа проблемы MovePlanner → категория. */
    public const CATEGORIES = [
        'conflicts' => ['label' => 'Накладки (группа/преподаватель/кабинет заняты)', 'prefixes' => ['g2', 't2', 'r2', 'tp', 'rp', 'ta', 'gs'], 'weight' => 5],
        'windows' => ['label' => 'Окна', 'prefixes' => ['gw', 'tw'], 'weight' => 3],
        'singles' => ['label' => 'Одна пара за день / поездка ради одной пары', 'prefixes' => ['t0', 't1'], 'weight' => 2],
        'buildings' => ['label' => 'Корпуса (разные за день, не разрешён)', 'prefixes' => ['gb', 'tb', 'gB', 'tB', 'gh'], 'weight' => 3],
        'limits' => ['label' => 'Мало/много пар, перегрузка за неделю', 'prefixes' => ['gm', 'gx', 'tx', 'gW', 'tH', 'gp'], 'weight' => 2],
        'distance' => ['label' => '«д/о» вперемешку с очными', 'prefixes' => ['gd', 'tm'], 'weight' => 2],
        'discipline_rules' => ['label' => 'Ограничения дисциплин', 'prefixes' => ['dr'], 'weight' => 2],
        'preferences' => ['label' => 'Пожелания преподавателей', 'prefixes' => ['tP'], 'weight' => 1],
    ];

    public function __construct(private MovePlanner $planner) {}

    /**
     * @return array{
     *     id: int, name: string, notes: ?string, status: string, period: string,
     *     lessons: int, hours: int, groups: int, teachers: int, distance: int, pinned: int, manual: int,
     *     weeks_total: int, weeks_checked: int, bad: int, warn: int,
     *     categories: array<string, int>, score: int
     * }
     */
    public function metrics(ScheduleVersion $version, int $maxWeeks = 6): array
    {
        $base = ScheduleLesson::where('version_id', $version->id);
        $lessons = (clone $base)->count();
        $real = (clone $base)->whereNotNull('discipline_id');
        $dates = (clone $base)->distinct()->orderBy('date')->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->startOfWeek()->toDateString())->unique()->values();

        // Неделя проверки: равномерная выборка, чтобы семестровая версия считалась быстро.
        $weeks = $dates->count() <= $maxWeeks ? $dates
            : collect(range(0, $maxWeeks - 1))->map(fn ($i) => $dates[(int) round($i * ($dates->count() - 1) / ($maxWeeks - 1))])->unique()->values();

        $categories = array_fill_keys(array_keys(self::CATEGORIES), 0);
        $bad = 0;
        $warn = 0;
        foreach ($weeks as $week) {
            $map = $this->planner->problemMap($version->id, $week);
            $bad += $map['counts']['bad'];
            $warn += $map['counts']['warn'];
            foreach ($map['list'] as $item) {
                $prefix = explode('|', (string) ($item['issue'] ?? ''))[0];
                foreach (self::CATEGORIES as $cat => $def) {
                    if (in_array($prefix, $def['prefixes'], true)) {
                        $categories[$cat]++;
                        break;
                    }
                }
            }
        }

        $checked = max(1, $weeks->count());
        $penalty = 0.0;
        foreach (self::CATEGORIES as $cat => $def) {
            $penalty += $categories[$cat] / $checked * $def['weight'];
        }
        $groups = (clone $base)->distinct()->count('group_id');
        // Оценка 0–100: штраф — проблемы в среднем за неделю на одну группу.
        $score = (int) max(0, min(100, round(100 - $penalty / max(1, $groups) * 20)));

        return [
            'id' => $version->id,
            'name' => (string) $version->name,
            'notes' => $version->notes,
            'status' => (string) $version->status,
            'period' => $version->date_from?->format('d.m.Y').' – '.$version->date_to?->format('d.m.Y'),
            'lessons' => $lessons,
            'hours' => (clone $real)->count() * 2,
            'groups' => $groups,
            'teachers' => (clone $base)->whereNotNull('teacher_id')->distinct()->count('teacher_id'),
            'distance' => (clone $base)->where('is_distance', true)->count(),
            'pinned' => (clone $base)->where('is_pinned', true)->count(),
            'manual' => (clone $base)->where('is_auto_generated', false)->where('is_pinned', false)->count(),
            'weeks_total' => $dates->count(),
            'weeks_checked' => $weeks->count(),
            'bad' => $bad,
            'warn' => $warn,
            'categories' => $categories,
            'score' => $score,
        ];
    }
}
