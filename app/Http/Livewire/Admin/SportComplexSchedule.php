<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\CurriculumDiscipline;
use App\Models\Department;
use App\Models\Group;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\SportComplexSlot;
use App\Models\TeacherDiscipline;
use App\Services\Schedule\SchedulingRuleResolver;
use App\Services\Schedule\SportComplexPlanner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * «Настройки → Расписание спорткомплекса»: какие группы в какой день и на какие пары едут на
 * физкультуру (генератор ставит физкультуру именно туда).
 *
 * Быстро: «кисть» — выбрать группу слева и щёлкать по парам (сразу сдвоенная пара 1–2 / 3–4,
 * повторный щелчок убирает); или вставить в ячейку список групп; «очистить» — день или всё.
 */
class SportComplexSchedule extends Component
{
    public ?int $brushId = null;

    /** Ставить сдвоенную пару (1–2, 3–4) одним щелчком. */
    public bool $double = true;

    public string $search = '';

    public string $course = '';

    public string $departmentId = '';

    public string $shift = '';

    /** Только группы без дня в спорткомплексе. */
    public bool $onlyFree = false;

    /** @var array<string, string> текст «вставить списком» по ячейке "день-пара" */
    public array $paste = [];

    public ?string $notice = null;

    public ?string $error = null;

    public function pick(int $groupId): void
    {
        $this->brushId = $this->brushId === $groupId ? null : $groupId;
    }

    /** Пары блока: при «сдвоенно» — 1–2 или 3–4, иначе одна пара. @return array<int, int> */
    private function block(int $pair): array
    {
        return $this->double ? ($pair % 2 === 1 ? [$pair, $pair + 1] : [$pair - 1, $pair]) : [$pair];
    }

    private function allowedDay(int $weekday): bool
    {
        return in_array($weekday, app(SchedulingRuleResolver::class)->sportWeekdays(), true);
    }

    /** Щелчок кистью по ячейке: поставить группу на пару (блок) или убрать, если уже стоит. */
    public function paint(int $weekday, int $pair): void
    {
        $this->resetMessages();
        if (! $this->brushId || ! $this->allowedDay($weekday)) {
            return;
        }
        $pairs = $this->block($pair);
        $existing = SportComplexSlot::where('group_id', $this->brushId)->where('weekday', $weekday)->whereIn('lesson_number', $pairs)->get();
        $name = (string) Group::whereKey($this->brushId)->value('name');
        if ($existing->count() === count($pairs) || ($existing->isNotEmpty() && ! $this->double)) {
            $existing->each->delete();
            $this->notice = "{$name}: убрано (".$this->dayName($weekday).', '.implode('–', $pairs).' пара)';

            return;
        }
        foreach ($pairs as $p) {
            SportComplexSlot::firstOrCreate(['group_id' => $this->brushId, 'weekday' => $weekday, 'lesson_number' => $p]);
        }
        $this->notice = "{$name}: ".$this->dayName($weekday).', '.implode('–', $pairs).' пара';
    }

    public function removeSlot(int $slotId): void
    {
        $this->resetMessages();
        $slot = SportComplexSlot::find($slotId);
        if (! $slot) {
            return;
        }
        // Сдвоенно — убираем и вторую пару блока.
        $pairs = $this->double ? $this->block((int) $slot->lesson_number) : [(int) $slot->lesson_number];
        SportComplexSlot::where('group_id', $slot->group_id)->where('weekday', $slot->weekday)->whereIn('lesson_number', $pairs)->get()->each->delete();
    }

    /** «Вставить списком»: названия групп через пробел, запятую или с новой строки. */
    public function pasteInto(int $weekday, int $pair): void
    {
        $this->resetMessages();
        $key = $weekday.'-'.$pair;
        $text = trim((string) ($this->paste[$key] ?? ''));
        if ($text === '' || ! $this->allowedDay($weekday)) {
            return;
        }
        $groups = Group::where('is_active', true)->get(['id', 'name'])
            ->keyBy(fn ($g) => mb_strtolower(str_replace(' ', '', (string) $g->name)));
        $added = [];
        $unknown = [];
        foreach (preg_split('/[\s,;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            $group = $groups[mb_strtolower($token)] ?? null;
            if (! $group) {
                $unknown[] = $token;

                continue;
            }
            foreach ($this->block($pair) as $p) {
                SportComplexSlot::firstOrCreate(['group_id' => $group->id, 'weekday' => $weekday, 'lesson_number' => $p]);
            }
            $added[] = $group->name;
        }
        $this->paste[$key] = $unknown ? implode(' ', $unknown) : '';
        if ($added) {
            $this->notice = 'Добавлено ('.$this->dayName($weekday).', '.implode('–', $this->block($pair)).' пара): '.implode(', ', $added);
        }
        if ($unknown) {
            $this->error = 'Не нашёл группы: '.implode(', ', $unknown).' — проверьте написание (оставил их в поле)';
        }
    }

    public function clearDay(int $weekday): void
    {
        $this->resetMessages();
        $count = DB::transaction(fn () => SportComplexSlot::where('weekday', $weekday)->get()->each->delete()->count());
        $this->notice = $this->dayName($weekday).": очищено ({$count})";
    }

    public function clearAll(): void
    {
        $this->resetMessages();
        $count = DB::transaction(fn () => SportComplexSlot::query()->get()->each->delete()->count());
        $this->notice = "Расписание спорткомплекса очищено ({$count}). Вернуть — «Журнал настроек».";
    }

    public function autoAssign(SportComplexPlanner $planner): void
    {
        $this->resetMessages();
        $result = $planner->assign();
        $this->notice = "Дни физкультуры распределены: групп {$result['groups']}";
        if (! empty($result['overloaded'])) {
            $this->error = 'Перегрузка преподавателей физкультуры: '.count($result['overloaded']).' — проверьте вручную';
        }
    }

    private function resetMessages(): void
    {
        $this->notice = null;
        $this->error = null;
    }

    private function dayName(int $weekday): string
    {
        return [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'][$weekday] ?? (string) $weekday;
    }

    /**
     * Преподаватель физкультуры группы в текущем семестре: id → короткое имя.
     *
     * @param  Collection<int, Group>  $groups
     * @return array<int, array{id: int, name: string}>
     */
    private function peTeachers($groups): array
    {
        $result = [];
        $today = now();
        foreach ($groups as $group) {
            $assignment = $group->getCurriculumAssignmentForDate($today);
            if (! $assignment) {
                continue;
            }
            $semester = $group->getCurrentSemester($today);
            $disciplineIds = CurriculumDiscipline::where('curriculum_plan_id', $assignment->curriculum_plan_id)->where('category', 'pe')
                ->whereHas('semesters', fn ($q) => $q->where('semester_number', $semester))->pluck('id');
            $teacher = TeacherDiscipline::with('teacher:id,short_name,last_name')->whereIn('discipline_id', $disciplineIds)
                ->where('group_id', $group->id)->orderByDesc('is_primary')->first()?->teacher;
            if ($teacher) {
                $result[$group->id] = ['id' => (int) $teacher->id, 'name' => (string) ($teacher->short_name ?: $teacher->last_name)];
            }
        }

        return $result;
    }

    /**
     * Предупреждения по блокам «день, пары»: у преподавателя физкультуры на одной паре больше
     * групп, чем он проведёт (одна группа в неделю, при чередовании — две за две недели);
     * в последней версии расписания у него в этот день пары в другом корпусе.
     *
     * @param  Collection<int, SportComplexSlot>  $slots
     * @param  array<int, array{id: int, name: string}>  $teachers
     * @return array{cells: array<string, array<int, array{level: string, text: string}>>, groups: array<int, string>, summary: array<int, string>}
     */
    private function overload($slots, array $teachers): array
    {
        $days = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];
        $cells = [];
        $risky = [];
        $summary = [];
        $sportBuildings = Room::whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true))->pluck('building_id')->unique()->all();
        $version = ScheduleVersion::orderByRaw("status = 'published' desc")->orderByDesc('id')->first();
        $elsewhere = [];
        if ($version && $teachers) {
            foreach (ScheduleLesson::with('building:id,short_name,name')->where('version_id', $version->id)->whereIn('teacher_id', array_unique(array_column($teachers, 'id')))
                ->where('is_distance', false)->whereNotIn('building_id', $sportBuildings)->get(['teacher_id', 'date', 'building_id']) as $l) {
                $elsewhere[$l->teacher_id][$l->date->dayOfWeekIso] = (string) ($l->building?->short_name ?: $l->building?->name);
            }
        }
        $names = collect($teachers)->pluck('name', 'id')->all();
        $byBlock = [];
        foreach ($slots as $slot) {
            $teacher = $teachers[$slot->group_id] ?? null;
            if ($teacher) {
                $first = (int) $slot->lesson_number % 2 === 1 ? (int) $slot->lesson_number : (int) $slot->lesson_number - 1;
                $byBlock[$slot->weekday.'-'.$first][$teacher['id']][$slot->group_id] = true;
            }
        }
        ksort($byBlock, SORT_NATURAL);
        foreach ($byBlock as $block => $byTeacher) {
            [$weekday, $first] = array_map('intval', explode('-', $block));
            $label = ($days[$weekday] ?? $weekday).' '.$first.'–'.($first + 1);
            foreach ($byTeacher as $teacherId => $groupIds) {
                $short = Str::before($names[$teacherId] ?? '', ' ');
                $n = count($groupIds);
                if ($n > 2) {
                    $cells[$block][] = ['level' => 'bad', 'text' => "{$short}: {$n} гр. — не успеет"];
                    $summary[] = "{$label}: {$short} — {$n} гр. (успеет 2, через неделю)";
                    $risky += array_fill_keys(array_keys($groupIds), "{$short}: {$n} гр. на одной паре");
                } elseif ($n === 2) {
                    $cells[$block][] = ['level' => 'warn', 'text' => "{$short}: 2 гр. — через неделю"];
                }
                if (isset($elsewhere[$teacherId][$weekday])) {
                    $cells[$block][] = ['level' => 'bad', 'text' => "{$short}: в этот день в «{$elsewhere[$teacherId][$weekday]}»"];
                    $summary[] = "{$label}: {$short} в этот день ведёт в «{$elsewhere[$teacherId][$weekday]}»";
                    $risky += array_fill_keys(array_keys($groupIds), "{$short} в этот день в другом корпусе");
                }
            }
        }

        return ['cells' => $cells, 'groups' => $risky, 'summary' => array_values(array_unique($summary))];
    }

    public function render()
    {
        $slots = SportComplexSlot::with('group:id,name')->orderBy('id')->get();
        $teachers = $this->peTeachers(Group::where('is_active', true)->whereIn('id', $slots->pluck('group_id')->unique())->get());
        $overload = $this->overload($slots, $teachers);
        $byGroup = $slots->groupBy('group_id');
        $groups = Group::where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'current_course', 'shift', 'department_id'])
            ->map(function (Group $g) use ($byGroup) {
                $mine = $byGroup[$g->id] ?? collect();
                $summary = $mine->groupBy('weekday')->sortKeys()
                    ->map(fn ($s, $d) => $this->dayName((int) $d).' '.$s->pluck('lesson_number')->sort()->implode(','))->implode('; ');

                return ['id' => $g->id, 'name' => (string) $g->name, 'course' => (int) $g->current_course, 'shift' => (int) $g->shift,
                    'dept' => (int) $g->department_id, 'summary' => $summary];
            });
        $needle = mb_strtolower(trim($this->search));
        $visible = $groups->filter(fn ($g) => ($needle === '' || str_contains(mb_strtolower($g['name']), $needle))
            && ($this->course === '' || $g['course'] === (int) $this->course)
            && ($this->shift === '' || $g['shift'] === (int) $this->shift)
            && ($this->departmentId === '' || $g['dept'] === (int) $this->departmentId)
            && (! $this->onlyFree || $g['summary'] === ''))->values();

        return view('livewire.admin.sport-complex-schedule', [
            'cells' => $slots->groupBy(fn ($s) => $s->weekday.'-'.$s->lesson_number),
            'peTeachers' => $teachers,
            'warnings' => $overload['cells'],
            'risky' => $overload['groups'],
            'overloadSummary' => $overload['summary'],
            'groups' => $visible,
            'freeCount' => $groups->where('summary', '')->count(),
            'brush' => $groups->firstWhere('id', $this->brushId),
            'weekdays' => app(SchedulingRuleResolver::class)->sportWeekdays(),
            'pairs' => range(1, 4),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'dayLabels' => [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'],
        ]);
    }
}
