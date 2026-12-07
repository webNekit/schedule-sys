<?php

declare(strict_types=1);

namespace App\Services\Teachers;

use App\Models\BellSchedule;
use App\Models\Teacher;
use App\Models\WorkSchedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * «Рабочий график»: преподаватели, сгруппированные по одинаковой сетке «дни × пары».
 *
 * Источник правды — поля преподавателя working_days / working_lesson_numbers (их читает
 * генератор). График — именованная сетка; преподаватель входит в график с такой же сеткой.
 * Новые сетки (поменяли дни в карточке преподавателя) превращаются в графики автоматически.
 */
class WorkScheduleService
{
    public const DAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];

    public const COLORS = ['indigo', 'emerald', 'amber', 'sky', 'rose', 'violet', 'teal', 'orange', 'lime', 'fuchsia', 'cyan', 'pink'];

    /** Ключ «без ограничений» (у преподавателя не заданы ни дни, ни пары). */
    public const FREE = 'free';

    public function maxPair(): int
    {
        return max(5, (int) (BellSchedule::max('lesson_number') ?: 7));
    }

    /**
     * Сетка преподавателя: [день => [пары]] (только рабочие дни) или null — без ограничений.
     *
     * @return array<int, array<int, int>>|null
     */
    public function teacherPattern(Teacher $teacher): ?array
    {
        $days = array_values(array_filter(array_map('intval', (array) ($teacher->working_days ?? []))));
        $lessons = (array) ($teacher->working_lesson_numbers ?? []);
        $all = range(1, $this->maxPair());

        if ($days === [] && $lessons === []) {
            return null;
        }

        $isPerDay = $lessons !== [] && is_array(reset($lessons));
        if ($days === []) {
            $days = $isPerDay ? array_map('intval', array_keys($lessons)) : array_keys(self::DAYS);
        }

        $pattern = [];
        foreach ($days as $day) {
            $pairs = match (true) {
                $lessons === [] => $all,
                $isPerDay => array_key_exists($day, $lessons) ? (array) $lessons[$day] : [],
                default => $lessons,
            };
            $pairs = array_values(array_unique(array_map('intval', $pairs)));
            sort($pairs);
            if ($pairs !== []) {
                $pattern[$day] = $pairs;
            }
        }

        return $this->normalize($pattern);
    }

    /**
     * Приводит сетку к виду [день => отсортированные пары] без пустых дней.
     *
     * @param  array<int|string, array<int, int|string>>  $pattern
     * @return array<int, array<int, int>>
     */
    public function normalize(array $pattern): array
    {
        $max = $this->maxPair();
        $result = [];
        foreach ($pattern as $day => $pairs) {
            $day = (int) $day;
            if (! isset(self::DAYS[$day])) {
                continue;
            }
            $pairs = array_values(array_unique(array_filter(array_map('intval', (array) $pairs), fn ($p) => $p >= 1 && $p <= $max)));
            sort($pairs);
            if ($pairs !== []) {
                $result[$day] = $pairs;
            }
        }
        ksort($result);

        return $result;
    }

    /** @param  array<int, array<int, int>>|null  $pattern */
    public function key(?array $pattern): string
    {
        if ($pattern === null) {
            return self::FREE;
        }

        return collect($pattern)->map(fn ($pairs, $day) => $day.':'.implode(',', $pairs))->implode('|');
    }

    /**
     * Понятное название сетки: «Пн–Пт · 1–5», «Вт–Пт 3–7, Сб 1–5».
     *
     * @param  array<int, array<int, int>>  $pattern
     */
    public function autoName(array $pattern): string
    {
        if ($pattern === []) {
            return 'Пустой график';
        }
        // Дни с одинаковыми парами — вместе.
        $byPairs = [];
        foreach ($pattern as $day => $pairs) {
            $byPairs[implode(',', $pairs)][] = $day;
        }
        $parts = [];
        foreach ($byPairs as $pairs => $days) {
            $parts[] = [$days[0], $this->daysLabel($days), $this->pairsLabel(array_map('intval', explode(',', (string) $pairs)))];
        }
        usort($parts, fn ($a, $b) => $a[0] <=> $b[0]);

        if (count($parts) === 1) {
            return $parts[0][1].' · '.$parts[0][2];
        }

        return implode(', ', array_map(fn ($p) => $p[1].' '.$p[2], $parts));
    }

    /** @param  array<int, int>  $days */
    public function daysLabel(array $days): string
    {
        return $this->ranges($days, fn ($d) => self::DAYS[$d] ?? (string) $d);
    }

    /** @param  array<int, int>  $pairs */
    public function pairsLabel(array $pairs): string
    {
        return $this->ranges($pairs, fn ($p) => (string) $p);
    }

    /**
     * Графики с преподавателями. Новые сетки преподавателей сразу становятся графиками.
     *
     * @return array{schedules: array<int, array<string, mixed>>, free: array<int, array<string, mixed>>}
     */
    public function overview(): array
    {
        $teachers = Teacher::with('department')->where('is_active', true)->orderBy('last_name')->orderBy('first_name')->get();
        $byKey = [];
        foreach ($teachers as $teacher) {
            $byKey[$this->key($this->teacherPattern($teacher))][] = $teacher;
        }

        $this->createMissing($teachers);

        $schedules = WorkSchedule::orderBy('sort_order')->orderBy('id')->get();
        $rows = $schedules->map(fn (WorkSchedule $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'color' => $s->color,
            'auto_name' => $s->auto_name,
            'pattern' => $this->normalize($s->pattern),
            'summary' => $this->autoName($this->normalize($s->pattern)),
            'teachers' => array_map(fn (Teacher $t) => $this->teacherRow($t), $byKey[$s->pattern_key] ?? []),
        ])->all();

        return [
            'schedules' => $rows,
            'free' => array_map(fn (Teacher $t) => $this->teacherRow($t), $byKey[self::FREE] ?? []),
        ];
    }

    /**
     * Создаёт графики для сеток преподавателей, которых ещё нет.
     *
     * @param  Collection<int, Teacher>|null  $teachers
     * @return int сколько создано
     */
    public function createMissing(?Collection $teachers = null): int
    {
        $teachers ??= Teacher::where('is_active', true)->get();
        $known = WorkSchedule::pluck('pattern_key')->flip();
        $created = 0;
        $counts = [];
        $patterns = [];
        foreach ($teachers as $teacher) {
            $pattern = $this->teacherPattern($teacher);
            $key = $this->key($pattern);
            if ($pattern === null || $known->has($key)) {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $patterns[$key] = $pattern;
        }
        arsort($counts);
        foreach (array_keys($counts) as $key) {
            $this->create($patterns[$key]);
            $created++;
        }

        return $created;
    }

    /**
     * Новый график. Если такая сетка уже есть — возвращает существующий.
     *
     * @param  array<int|string, array<int, int|string>>  $pattern
     */
    public function create(array $pattern, ?string $name = null): WorkSchedule
    {
        $pattern = $this->normalize($pattern);
        if ($pattern === []) {
            throw new InvalidArgumentException('Отметьте хотя бы одну пару.');
        }
        $key = $this->key($pattern);
        if ($existing = WorkSchedule::where('pattern_key', $key)->first()) {
            return $existing;
        }
        $count = WorkSchedule::count();
        $name = trim((string) $name);

        return WorkSchedule::create([
            'name' => $name !== '' ? $name : $this->autoName($pattern),
            'auto_name' => $name === '',
            'pattern' => $pattern,
            'pattern_key' => $key,
            'color' => self::COLORS[$count % count(self::COLORS)],
            'sort_order' => (int) WorkSchedule::max('sort_order') + 1,
        ]);
    }

    /**
     * Меняет сетку графика у всех его преподавателей. Если новая сетка совпала с другим
     * графиком — преподаватели переходят туда, а этот график удаляется.
     *
     * @param  array<int|string, array<int, int|string>>  $pattern
     * @return array{schedule: WorkSchedule, merged: bool, teachers: int}
     */
    public function updatePattern(WorkSchedule $schedule, array $pattern): array
    {
        $pattern = $this->normalize($pattern);
        if ($pattern === []) {
            throw new InvalidArgumentException('Отметьте хотя бы одну пару.');
        }
        $key = $this->key($pattern);

        return DB::transaction(function () use ($schedule, $pattern, $key) {
            $teachers = $this->teachersOf($schedule->pattern_key);
            foreach ($teachers as $teacher) {
                $this->writeTeacher($teacher, $pattern);
            }

            $other = WorkSchedule::where('pattern_key', $key)->where('id', '!=', $schedule->id)->first();
            if ($other) {
                $schedule->delete();

                return ['schedule' => $other, 'merged' => true, 'teachers' => $teachers->count()];
            }

            $schedule->update([
                'pattern' => $pattern,
                'pattern_key' => $key,
                'name' => $schedule->auto_name ? $this->autoName($pattern) : $schedule->name,
            ]);

            return ['schedule' => $schedule, 'merged' => false, 'teachers' => $teachers->count()];
        });
    }

    /**
     * Переводит преподавателей в график (null — без ограничений).
     *
     * @param  array<int, int>  $teacherIds
     */
    public function assign(array $teacherIds, ?WorkSchedule $schedule): int
    {
        $pattern = $schedule ? $this->normalize($schedule->pattern) : null;
        $teachers = Teacher::whereIn('id', array_map('intval', $teacherIds))->get();
        DB::transaction(function () use ($teachers, $pattern) {
            foreach ($teachers as $teacher) {
                $this->writeTeacher($teacher, $pattern);
            }
        });

        return $teachers->count();
    }

    public function rename(WorkSchedule $schedule, string $name): void
    {
        $name = trim($name);
        $schedule->update($name === ''
            ? ['name' => $this->autoName($this->normalize($schedule->pattern)), 'auto_name' => true]
            : ['name' => mb_substr($name, 0, 120), 'auto_name' => false]);
    }

    /**
     * Удаляет график. Преподаватели переходят в другой график (или без ограничений).
     */
    public function delete(WorkSchedule $schedule, ?WorkSchedule $moveTo = null): int
    {
        return DB::transaction(function () use ($schedule, $moveTo) {
            $ids = $this->teachersOf($schedule->pattern_key)->pluck('id')->all();
            $moved = $ids ? $this->assign($ids, $moveTo) : 0;
            $schedule->delete();

            return $moved;
        });
    }

    /** @return Collection<int, Teacher> */
    public function teachersOf(string $key): Collection
    {
        return Teacher::where('is_active', true)->get()
            ->filter(fn (Teacher $t) => $this->key($this->teacherPattern($t)) === $key)
            ->values();
    }

    /** @param  array<int, array<int, int>>|null  $pattern */
    public function writeTeacher(Teacher $teacher, ?array $pattern): void
    {
        $teacher->forceFill([
            'working_days' => $pattern === null ? null : array_keys($pattern),
            'working_lesson_numbers' => $pattern === null ? null : $pattern,
        ])->save();
    }

    /** @return array{id: int, name: string, dept: string, dept_id: int|null, search: string} */
    private function teacherRow(Teacher $teacher): array
    {
        $name = $teacher->short_name ?: trim($teacher->last_name.' '.$teacher->first_name);

        return [
            'id' => $teacher->id,
            'name' => $name,
            'dept' => (string) ($teacher->department?->short_name ?: $teacher->department?->name ?? ''),
            'dept_id' => $teacher->department_id,
            'search' => mb_strtolower(trim($teacher->last_name.' '.$teacher->first_name.' '.$teacher->middle_name.' '.$name)),
        ];
    }

    /**
     * «1, 2, 3, 5» → «1–3, 5».
     *
     * @param  array<int, int>  $values
     */
    private function ranges(array $values, callable $label): string
    {
        $values = array_values(array_unique($values));
        sort($values);
        $out = [];
        $start = $prev = null;
        foreach ([...$values, PHP_INT_MAX] as $v) {
            if ($start === null) {
                $start = $prev = $v;

                continue;
            }
            if ($v === $prev + 1) {
                $prev = $v;

                continue;
            }
            $out[] = match (true) {
                $start === $prev => $label($start),
                $prev === $start + 1 => $label($start).', '.$label($prev),
                default => $label($start).'–'.$label($prev),
            };
            $start = $prev = $v;
        }

        return implode(', ', $out);
    }
}
