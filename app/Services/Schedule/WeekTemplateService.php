<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\Room;
use App\Models\SportComplexSlot;
use App\Models\Subgroup;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDisciplineSemester;
use App\Models\User;
use App\Models\WeekTemplate;
use App\Models\WeekTemplateLesson;
use App\Services\Curriculum\CurriculumProgressService;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Шаблон недели — ручная расстановка на полотне «группы × Пн–Сб × пары» без дат.
 * Кисть — дисциплина группы с преподавателем, «Физкультура» или «Иностранный язык» (для них
 * преподаватель, подгруппы, кабинет и корпус подбираются сами). Каждая ячейка проверяется теми
 * же правилами, что и ручная правка (MovePlanner в режиме шаблона): ok / warn / bad.
 * Генератор ставит пары шаблона строго (ScheduleGeneratorService::usePinnedTemplate).
 */
class WeekTemplateService
{
    public const DAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];

    /** @var array<int, Group> */
    private array $groupCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $disciplineCache = [];

    private ?int $loadedTemplateId = null;

    /** @var array<int, array<string, mixed>> пары загруженного шаблона */
    private array $rows = [];

    private bool $directoriesLoaded = false;

    /** @var array<int, int> */
    private array $sportBuildings = [];

    /** @var array<int, array<int, int>> */
    private array $groupBuildings = [];

    /** @var array<int, array<int, int>> */
    private array $teacherBuildings = [];

    /** @var Collection<int, Room> */
    private Collection $sportComplexRooms;

    /** @var Collection<int, Room> */
    private Collection $gyms;

    /** @var array<int, Collection<int, Subgroup>> */
    private array $subgroupCache = [];

    public function __construct(private MovePlanner $planner, private HoursTrackingService $hours) {}

    public function create(string $name, ?string $anyDateOfWeek, ?User $user = null): WeekTemplate
    {
        $week = Carbon::parse($anyDateOfWeek ?: Carbon::today())->startOfWeek();

        return WeekTemplate::create([
            'name' => mb_substr(trim($name) ?: 'Шаблон недели', 0, 120),
            'week_start' => $week->toDateString(),
            'created_by' => $user?->id,
        ]);
    }

    public function duplicate(WeekTemplate $template, ?User $user = null): WeekTemplate
    {
        return DB::transaction(function () use ($template, $user): WeekTemplate {
            $copy = WeekTemplate::create([
                'name' => mb_substr($template->name.' (копия)', 0, 120),
                'week_start' => $template->week_start?->toDateString(),
                'created_by' => $user?->id,
            ]);
            foreach ($template->lessons as $lesson) {
                $copy->lessons()->create($lesson->only(['group_id', 'day_of_week', 'lesson_number', 'subgroup_id', 'discipline_id', 'teacher_id', 'room_id', 'building_id']));
            }

            return $copy;
        });
    }

    /** Неделя проверки: по ней берутся семестр групп, часы и отсутствия. */
    public function referenceWeek(WeekTemplate $template): Carbon
    {
        return ($template->week_start ? $template->week_start->copy() : Carbon::today())->startOfWeek();
    }

    /**
     * Пары шаблона для генератора.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rowsForGenerator(WeekTemplate $template): array
    {
        return $template->lessons()->orderBy('id')->get()
            ->map(fn (WeekTemplateLesson $l) => $l->only(['group_id', 'day_of_week', 'lesson_number', 'subgroup_id', 'discipline_id', 'teacher_id', 'room_id', 'building_id']))
            ->all();
    }

    // ── Полотно ─────────────────────────────────────────────────────────

    /**
     * Активные группы: кафедра, курс, смена, рабочие дни и пары по дням.
     *
     * @return array<int, array<string, mixed>>
     */
    public function groups(): array
    {
        return Group::with('department', 'specialty.department')->where('is_active', true)->orderBy('current_course')->orderBy('name')->get()
            ->map(function (Group $g) {
                $this->groupCache[$g->id] = $g;
                $department = $g->department ?? $g->specialty?->department;
                $slots = [];
                foreach (array_keys(self::DAYS) as $dow) {
                    $allowed = array_map('intval', $g->getAllowedLessonNumbersForDay($dow));
                    $slots[$dow] = $allowed ?: ($g->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7]);
                }

                return [
                    'id' => $g->id, 'name' => $g->name, 'course' => (int) $g->current_course, 'shift' => (int) $g->shift,
                    'department_id' => $department?->id, 'department' => (string) ($department?->short_name ?: $department?->name),
                    'days' => array_values(array_map('intval', $g->getWorkingDays())), 'slots' => $slots,
                ];
            })->all();
    }

    /**
     * Ячейки шаблона: "группа|день|пара" → пары (у ин. языка — по подгруппам).
     *
     * @param  array<int, int>|null  $groupIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function cells(WeekTemplate $template, ?array $groupIds = null): array
    {
        $lessons = $template->lessons()->with('discipline:id,name,short_name,code,category,requires_subgroup', 'teacher:id,last_name,first_name,middle_name,short_name', 'subgroup:id,name,number', 'room.building')
            ->when($groupIds !== null, fn ($q) => $q->whereIn('group_id', $groupIds))
            ->orderBy('id')->get();
        $cells = [];
        foreach ($lessons as $l) {
            $cells[$l->group_id.'|'.$l->day_of_week.'|'.$l->lesson_number][] = [
                'id' => $l->id,
                'd' => (string) ($l->discipline?->display_short_name ?? '—'),
                'dn' => (string) ($l->discipline?->display_name ?? ''),
                'did' => (int) $l->discipline_id,
                't' => (string) ($l->teacher?->short_name ?: $l->teacher?->last_name ?? ''),
                'tid' => $l->teacher_id ? (int) $l->teacher_id : null,
                'r' => $l->room ? trim($l->room->number.' '.($l->room->building?->short_name ?? '')) : '',
                'sg' => $l->subgroup ? (string) ($l->subgroup->name ?: $l->subgroup->number.' п/г') : '',
                'k' => $this->kindOf($l->discipline),
            ];
        }

        return $cells;
    }

    /**
     * Для поиска в шаблоне: группа → строка (нижний регистр) с дисциплинами плана семестра и их преподавателями.
     *
     * @return array<int, string>
     */
    public function planIndex(WeekTemplate $template): array
    {
        $date = $this->referenceWeek($template);
        $index = [];
        foreach (Group::where('is_active', true)->get() as $group) {
            $this->groupCache[$group->id] = $group;
            $parts = [];
            foreach ($this->semesterDisciplines($group, $date) as $item) {
                $parts[] = $item['discipline']->display_name.' '.$item['discipline']->display_short_name.' '.$item['discipline']->code;
                foreach ($item['teachers'] as $t) {
                    $parts[] = $t['name'];
                }
            }
            $index[$group->id] = mb_strtolower(implode(' | ', $parts));
        }

        return $index;
    }

    /**
     * Дисциплины группы текущего семестра (неделя проверки) с преподавателями; физкультура и
     * ин. язык — отдельно (вкладка «Физ-ра и ин. яз»).
     *
     * @return array<int, array<string, mixed>>
     */
    public function groupDisciplines(WeekTemplate $template, Group $group): array
    {
        $date = $this->referenceWeek($template);
        $semester = $group->getCurrentSemester($date);
        $weeksLeft = max(1, (int) (app(CurriculumProgressService::class)->period($date)['weeksLeft'] ?? 1));
        $placed = $template->lessons()->where('group_id', $group->id)->get()
            ->groupBy('discipline_id')->map(fn ($rows) => $rows->unique(fn ($r) => $r->day_of_week.'|'.$r->lesson_number)->count());
        $teacherPairs = $template->lessons()->whereNotNull('teacher_id')->get()
            ->groupBy('teacher_id')->map(fn ($rows) => $rows->count());

        $result = [];
        foreach ($this->semesterDisciplines($group, $date) as $item) {
            /** @var CurriculumDiscipline $discipline */
            $discipline = $item['discipline'];
            $remaining = $this->hours->getRemainingHoursByIds($group->id, $discipline->id, $semester);
            $result[] = [
                'id' => $discipline->id,
                'name' => $discipline->display_name,
                'short' => $discipline->display_short_name,
                'code' => (string) $discipline->code,
                'kind' => $this->kindOf($discipline),
                'teachers' => array_map(fn ($t) => $t + ['pairs' => (int) ($teacherPairs[$t['id']] ?? 0)], $item['teachers']),
                'remaining' => $remaining,
                'perWeek' => $remaining > 0 ? (int) ceil($remaining / 2 / $weeksLeft) : 0,
                'placed' => (int) ($placed[$discipline->id] ?? 0),
            ];
        }
        usort($result, fn ($a, $b) => ($a['kind'] === 'regular' ? 0 : 1) <=> ($b['kind'] === 'regular' ? 0 : 1));

        return $result;
    }

    // ── Расстановка ─────────────────────────────────────────────────────

    /**
     * Пары ячейки для кисти: дисциплина, преподаватели (ин. язык — по подгруппам), корпус, кабинеты.
     *
     * @param  array<string, mixed>  $brush  ['type' => 'disc', 'discipline_id', 'teacher_id'] | ['type' => 'pe'|'lang']
     * @return array{rows: array<int, array<string, mixed>>, error: ?string}
     */
    public function buildRows(WeekTemplate $template, array $brush, int $groupId, int $dow, int $slot): array
    {
        $group = $this->group($groupId);
        if (! $group) {
            return ['rows' => [], 'error' => 'Группа не найдена'];
        }
        $this->ensureLoaded($template);
        $date = $this->referenceWeek($template);
        $type = (string) ($brush['type'] ?? 'disc');

        // Кисть «преподаватель»: его дисциплина у этой группы (которой в шаблоне меньше всего относительно плана).
        if ($type === 'teacher') {
            $resolved = $this->teacherBrushFor($template, $group, (int) ($brush['teacher_id'] ?? 0));
            if (! $resolved) {
                return ['rows' => [], 'error' => 'У преподавателя нет дисциплин в этой группе'];
            }

            return $this->buildRows($template, $resolved, $groupId, $dow, $slot) + ['label' => $resolved['label']];
        }

        if ($type === 'disc') {
            $item = collect($this->semesterDisciplines($group, $date))->first(fn ($i) => $i['discipline']->id === (int) ($brush['discipline_id'] ?? 0));
            if (! $item) {
                return ['rows' => [], 'error' => 'Дисциплины нет у группы в этом семестре'];
            }
            $teacherId = (int) ($brush['teacher_id'] ?? 0) ?: ($item['teachers'][0]['id'] ?? null);
            if (! $teacherId) {
                return ['rows' => [], 'error' => 'У дисциплины нет преподавателя — назначьте на странице «Статистика»'];
            }
            $assignments = [['teacher_id' => $teacherId, 'subgroup_id' => null]];
        } else {
            $item = collect($this->semesterDisciplines($group, $date))->first(fn ($i) => $this->kindOf($i['discipline']) === $type);
            if (! $item) {
                return ['rows' => [], 'error' => ($type === 'pe' ? 'Физкультуры' : 'Иностранного языка').' нет у группы в этом семестре'];
            }
            if (empty($item['teachers'])) {
                return ['rows' => [], 'error' => 'У дисциплины нет преподавателя — назначьте на странице «Статистика»'];
            }
            $assignments = $type === 'lang' ? $this->languageAssignments($group, $item['teachers']) : [['teacher_id' => $item['teachers'][0]['id'], 'subgroup_id' => null]];
        }
        /** @var CurriculumDiscipline $discipline */
        $discipline = $item['discipline'];
        $base = ['group_id' => $groupId, 'day_of_week' => $dow, 'lesson_number' => $slot, 'discipline_id' => $discipline->id, 'category' => $discipline->category];

        if ($type === 'pe') {
            $room = $this->peRoom($template, $group, $dow, $slot, (int) $assignments[0]['teacher_id'], (string) ($brush['place'] ?? ''));
            if (! $room) {
                return ['rows' => [], 'error' => 'Нет спортзала для группы'];
            }

            return ['rows' => [$base + ['teacher_id' => (int) $assignments[0]['teacher_id'], 'subgroup_id' => null, 'room_id' => $room->id, 'building_id' => (int) $room->building_id]], 'error' => null];
        }

        $buildingId = $this->dayBuilding($template, $group, $dow, array_column($assignments, 'teacher_id'));
        if (! $buildingId) {
            return ['rows' => [], 'error' => 'Не задан корпус группы'];
        }
        $rows = [];
        $taken = [];
        foreach ($assignments as $a) {
            $row = $base + ['teacher_id' => (int) $a['teacher_id'], 'subgroup_id' => $a['subgroup_id'], 'building_id' => $buildingId];
            $roomId = $this->planner->templatePickRoom($row, $buildingId, $taken);
            if (! $roomId) {
                return ['rows' => [], 'error' => 'В корпусе нет свободного кабинета на эту пару'];
            }
            $taken[] = $roomId;
            $rows[] = $row + ['room_id' => $roomId];
        }

        return ['rows' => $rows, 'error' => null];
    }

    /**
     * Статус ячеек для кисти: "группа|день|пара" → ['s' => ok|warn|bad|busy, 'm' => [сообщения]].
     *
     * @param  array<string, mixed>  $brush
     * @param  array<int, int>  $groupIds
     * @return array<string, array{s: string, m: array<int, array<string, string>>}>
     */
    public function heat(WeekTemplate $template, array $brush, array $groupIds): array
    {
        $this->ensureLoaded($template, true);
        $occupied = [];
        foreach ($template->lessons()->whereIn('group_id', $groupIds)->get(['group_id', 'day_of_week', 'lesson_number']) as $l) {
            $occupied[$l->group_id.'|'.$l->day_of_week.'|'.$l->lesson_number] = true;
        }
        $type = (string) ($brush['type'] ?? 'disc');
        if ($type === 'teacher') {
            $groupIds = array_values(array_intersect($groupIds, $this->teacherGroupIds($template, (int) ($brush['teacher_id'] ?? 0))));
        }
        $result = [];
        foreach ($groupIds as $groupId) {
            $group = $this->group((int) $groupId);
            if (! $group) {
                continue;
            }
            $days = array_map('intval', $group->getWorkingDays());
            foreach (array_keys(self::DAYS) as $dow) {
                $allowed = array_map('intval', $group->getAllowedLessonNumbersForDay($dow)) ?: ($group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7]);
                for ($slot = 1; $slot <= 7; $slot++) {
                    $key = "{$groupId}|{$dow}|{$slot}";
                    if (isset($occupied[$key])) {
                        continue;
                    }
                    if (! in_array($dow, $days, true) || ! in_array($slot, $allowed, true)) {
                        $result[$key] = ['s' => 'off', 'm' => []];

                        continue;
                    }
                    if ($type === 'pe' && $slot > 4) {
                        $result[$key] = ['s' => 'bad', 'm' => [['level' => 'bad', 'text' => 'Физкультура — только 1–4 пары']]];

                        continue;
                    }
                    $built = $this->buildRows($template, $brush, (int) $groupId, $dow, $slot);
                    if ($built['error']) {
                        $result[$key] = ['s' => 'bad', 'm' => [['level' => 'bad', 'text' => $built['error']]]];

                        continue;
                    }
                    $check = $this->planner->templateEvaluate($built['rows']);
                    $messages = array_map(fn ($m) => ['level' => $m['level'], 'text' => $this->dateless($m['text'])], $check['messages']);
                    if (! empty($built['label'])) {
                        array_unshift($messages, ['level' => 'info', 'text' => 'Встанет: '.$built['label']]);
                    }
                    if ($type === 'pe') {
                        $messages = array_merge($this->peHints($template, $group, $dow, $slot, $built['rows'][0]), $messages);
                    }
                    $result[$key] = ['s' => $check['status'], 'm' => $messages];
                }
            }
        }

        return $result;
    }

    /**
     * Поставить пару кистью. Красную ячейку — только с $force.
     *
     * @param  array<string, mixed>  $brush
     * @return array{ok: bool, error: ?string, status: string, messages: array<int, array<string, mixed>>}
     */
    public function place(WeekTemplate $template, array $brush, int $groupId, int $dow, int $slot, bool $force = false, bool $replace = false): array
    {
        if ($dow < 1 || $dow > 6 || $slot < 1 || $slot > 7) {
            return ['ok' => false, 'error' => 'Нет такой ячейки', 'status' => 'bad', 'messages' => []];
        }
        $existing = $template->lessons()->where('group_id', $groupId)->where('day_of_week', $dow)->where('lesson_number', $slot)->get();
        if ($existing->isNotEmpty() && ! $replace) {
            return ['ok' => false, 'error' => 'Ячейка уже занята — сначала очистите её', 'status' => 'bad', 'messages' => []];
        }
        // Замена: старая пара снимается, новая проверяется без неё; не вышло — старая возвращается.
        $restore = $existing->map(fn (WeekTemplateLesson $l) => $l->only(['group_id', 'day_of_week', 'lesson_number', 'subgroup_id', 'discipline_id', 'teacher_id', 'room_id', 'building_id']))->all();
        $template->lessons()->whereIn('id', $existing->pluck('id'))->delete();
        $fail = function (array $result) use ($template, $restore): array {
            foreach ($restore as $row) {
                $template->lessons()->create($row);
            }
            $this->loadedTemplateId = null;

            return $result;
        };
        $this->ensureLoaded($template, true);
        $built = $this->buildRows($template, $brush, $groupId, $dow, $slot);
        if ($built['error']) {
            return $fail(['ok' => false, 'error' => $built['error'], 'status' => 'bad', 'messages' => []]);
        }
        $check = $this->planner->templateEvaluate($built['rows']);
        if ($check['status'] === 'bad' && ! $force) {
            $why = collect($check['messages'])->where('level', 'bad')->pluck('text')->map(fn ($t) => $this->dateless($t))->implode('; ');

            return $fail(['ok' => false, 'error' => 'Так поставить нельзя: '.$why, 'status' => 'bad', 'messages' => $check['messages']]);
        }
        DB::transaction(function () use ($template, $built): void {
            foreach ($built['rows'] as $row) {
                $template->lessons()->create(collect($row)->except('category')->all());
            }
        });
        $template->touch();
        $this->loadedTemplateId = null;

        return ['ok' => true, 'error' => null, 'status' => $check['status'],
            'messages' => array_map(fn ($m) => ['text' => $this->dateless($m['text'])] + $m, $check['messages'])];
    }

    public function erase(WeekTemplate $template, int $groupId, int $dow, int $slot): int
    {
        $deleted = $template->lessons()->where('group_id', $groupId)->where('day_of_week', $dow)->where('lesson_number', $slot)->delete();
        $template->touch();
        $this->loadedTemplateId = null;

        return $deleted;
    }

    /** Очистить день группы (или всю неделю группы, если $dow = null). */
    public function clearGroup(WeekTemplate $template, int $groupId, ?int $dow = null): int
    {
        $deleted = $template->lessons()->where('group_id', $groupId)->when($dow, fn ($q) => $q->where('day_of_week', $dow))->delete();
        $template->touch();
        $this->loadedTemplateId = null;

        return $deleted;
    }

    /**
     * Меню ячейки: все дисциплины группы (с каждым преподавателем), физкультура и ин. язык —
     * проверенные для этой ячейки; сначала можно, затем с предупреждением, затем нельзя;
     * среди равных — у кого в шаблоне меньше всего относительно плана.
     *
     * @return array<int, array<string, mixed>>
     */
    public function cellOptions(WeekTemplate $template, int $groupId, int $dow, int $slot): array
    {
        $group = $this->group($groupId);
        if (! $group) {
            return [];
        }
        $this->ensureLoaded($template, true);
        $date = $this->referenceWeek($template);
        $options = [];
        foreach ($this->semesterDisciplines($group, $date) as $item) {
            /** @var CurriculumDiscipline $discipline */
            $discipline = $item['discipline'];
            $kind = $this->kindOf($discipline);
            $brushes = $kind === 'regular'
                ? array_map(fn ($t) => ['type' => 'disc', 'discipline_id' => $discipline->id, 'teacher_id' => $t['id'], 'teacher' => $t['name']], $item['teachers'])
                : [['type' => $kind, 'discipline_id' => null, 'teacher_id' => null, 'teacher' => implode(' / ', array_unique(array_column($item['teachers'], 'name')))]];
            $placed = $this->placedCount($group->id, $discipline->id);
            $perWeek = $this->perWeek($group, $discipline->id, $date);
            foreach ($brushes as $brush) {
                if (! $item['teachers']) {
                    break;
                }
                $built = $kind === 'pe' && $slot > 4
                    ? ['rows' => [], 'error' => 'Физкультура — только 1–4 пары']
                    : $this->buildRows($template, $brush, $groupId, $dow, $slot);
                $check = $built['error'] ? ['status' => 'bad', 'messages' => [['level' => 'bad', 'text' => $built['error']]]] : $this->planner->templateEvaluate($built['rows']);
                $options[] = [
                    'brush' => ['type' => $brush['type'], 'discipline_id' => $brush['discipline_id'], 'teacher_id' => $brush['teacher_id']],
                    'name' => $discipline->display_name, 'short' => $discipline->display_short_name, 'did' => $discipline->id, 'kind' => $kind,
                    'teacher' => $brush['teacher'], 'placed' => $placed, 'perWeek' => $perWeek,
                    'status' => $check['status'],
                    'messages' => array_values(array_map(fn ($m) => ['level' => $m['level'], 'text' => $this->dateless($m['text'])],
                        array_filter($check['messages'], fn ($m) => $m['level'] !== 'info'))),
                ];
            }
        }
        $rank = ['ok' => 0, 'warn' => 1, 'bad' => 2];
        usort($options, fn ($a, $b) => [$rank[$a['status']] ?? 3, $a['placed'] >= $a['perWeek'] ? 1 : 0, $a['placed'] - $a['perWeek']]
            <=> [$rank[$b['status']] ?? 3, $b['placed'] >= $b['perWeek'] ? 1 : 0, $b['placed'] - $b['perWeek']]);

        return $options;
    }

    /**
     * Группы, где у преподавателя есть дисциплины в семестре недели проверки.
     *
     * @return array<int, int>
     */
    public function teacherGroupIds(WeekTemplate $template, int $teacherId): array
    {
        $date = $this->referenceWeek($template);
        $ids = TeacherDisciplineSemester::where('is_active', true)
            ->whereHas('teacherDiscipline', fn ($q) => $q->where('teacher_id', $teacherId)->whereNotNull('group_id'))
            ->with('teacherDiscipline:id,group_id')->get()->pluck('teacherDiscipline.group_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();

        return array_values(array_filter($ids, function (int $groupId) use ($date, $teacherId) {
            $group = $this->group($groupId);

            return $group && $group->is_active && collect($this->semesterDisciplines($group, $date))
                ->contains(fn ($i) => in_array($teacherId, array_column($i['teachers'], 'id'), true));
        }));
    }

    /**
     * Кисть «преподаватель» в группе: его дисциплина, которой в шаблоне меньше всего относительно плана.
     *
     * @return array<string, mixed>|null
     */
    private function teacherBrushFor(WeekTemplate $template, Group $group, int $teacherId): ?array
    {
        $date = $this->referenceWeek($template);
        $best = null;
        foreach ($this->semesterDisciplines($group, $date) as $item) {
            if (! in_array($teacherId, array_column($item['teachers'], 'id'), true)) {
                continue;
            }
            $discipline = $item['discipline'];
            $score = $this->placedCount($group->id, $discipline->id) - $this->perWeek($group, $discipline->id, $date);
            if ($best === null || $score < $best[0]) {
                $kind = $this->kindOf($discipline);
                $best = [$score, [
                    'type' => $kind === 'regular' ? 'disc' : $kind,
                    'discipline_id' => $discipline->id, 'teacher_id' => $teacherId, 'label' => $discipline->display_name,
                ]];
            }
        }

        return $best[1] ?? null;
    }

    /** Сколько пар дисциплины у группы уже в шаблоне (подгруппы — одна пара). */
    private function placedCount(int $groupId, int $disciplineId): int
    {
        $cells = [];
        foreach ($this->rows as $row) {
            if ((int) $row['group_id'] === $groupId && (int) $row['discipline_id'] === $disciplineId) {
                $cells[$row['day_of_week'].'|'.$row['lesson_number']] = true;
            }
        }

        return count($cells);
    }

    /** @var array<string, int> */
    private array $perWeekCache = [];

    /** Пар в неделю при равномерном темпе: остаток часов / оставшиеся недели. */
    private function perWeek(Group $group, int $disciplineId, Carbon $date): int
    {
        return $this->perWeekCache[$group->id.'|'.$disciplineId.'|'.$date->toDateString()] ??= (function () use ($group, $disciplineId, $date): int {
            $remaining = $this->hours->getRemainingHoursByIds($group->id, $disciplineId, $group->getCurrentSemester($date));
            $weeksLeft = max(1, (int) (app(CurriculumProgressService::class)->period($date)['weeksLeft'] ?? 1));

            return $remaining > 0 ? (int) ceil($remaining / 2 / $weeksLeft) : 0;
        })();
    }

    /**
     * Нарушения шаблона: ошибки, затем предупреждения; у каждого — ячейки "группа|день|пара".
     *
     * @return array<int, array{level: string, text: string, cells: array<int, string>}>
     */
    public function issues(WeekTemplate $template): array
    {
        $this->ensureLoaded($template, true);
        $rows = $template->lessons()->get(['id', 'group_id', 'day_of_week', 'lesson_number'])->keyBy('id');
        $list = [];
        foreach ($this->planner->templateIssues() as $issue) {
            $cells = [];
            foreach ($issue['lessons'] ?? [] as $id) {
                if ($row = $rows[$id] ?? null) {
                    $cells[] = $row->group_id.'|'.$row->day_of_week.'|'.$row->lesson_number;
                }
            }
            $list[] = ['level' => $issue['level'], 'text' => $this->dateless($issue['text']), 'cells' => array_values(array_unique($cells))];
        }
        usort($list, fn ($a, $b) => [$a['level'] === 'bad' ? 0 : 1, $a['text']] <=> [$b['level'] === 'bad' ? 0 : 1, $b['text']]);

        return $list;
    }

    // ── Физкультура ─────────────────────────────────────────────────────

    /**
     * Подсказки к ячейке для кисти «Физкультура»: преподаватель и зал, его группы на этой паре
     * (через неделю / не успеет), пары в другом корпусе в этот день, часы и практика группы.
     *
     * @param  array<string, mixed>  $row  пара, которую поставит кисть
     * @return array<int, array{level: string, text: string}>
     */
    public function peHints(WeekTemplate $template, Group $group, int $dow, int $slot, array $row): array
    {
        $this->loadDirectories();
        $teacherId = (int) ($row['teacher_id'] ?? 0);
        $teacher = $teacherId ? ($this->teacherNames[$teacherId] ??= (string) (Teacher::whereKey($teacherId)->value('short_name') ?? '')) : '';
        $room = Room::with('building')->find((int) ($row['room_id'] ?? 0));
        $inSk = $room && in_array((int) $room->building_id, $this->sportBuildings, true);
        $hints = [['level' => 'info', 'text' => 'Преподаватель: '.($teacher ?: '—').' · '.($inSk ? 'спорткомплекс, '.$room->number : 'спортзал '.($room?->building?->short_name ?: $room?->building?->name ?? ''))]];

        $same = collect($this->rows)->filter(fn ($r) => (int) $r['teacher_id'] === $teacherId && (int) $r['day_of_week'] === $dow
            && (int) $r['lesson_number'] === $slot && (int) $r['group_id'] !== $group->id);
        if ($same->isNotEmpty()) {
            $names = $same->map(fn ($r) => $this->group((int) $r['group_id'])?->name)->filter()->unique()->implode(', ');
            $hints[] = $same->pluck('group_id')->unique()->count() >= 2
                ? ['level' => 'bad', 'text' => "У {$teacher} на этой паре уже: {$names} — третья группа не успеет"]
                : ['level' => 'warn', 'text' => "У {$teacher} на этой паре уже {$names} — будут чередоваться через неделю"];
        }
        $elsewhere = collect($this->rows)->filter(fn ($r) => (int) $r['teacher_id'] === $teacherId && (int) $r['day_of_week'] === $dow
            && $r['building_id'] && (int) $r['building_id'] !== (int) ($room?->building_id ?? 0))
            ->map(fn ($r) => $this->buildingName((int) $r['building_id']).' '.$r['lesson_number'].' п.')->unique()->implode(', ');
        if ($elsewhere !== '') {
            $hints[] = ['level' => 'warn', 'text' => "У {$teacher} в этот день пары в другом корпусе: {$elsewhere}"];
        }
        $partner = $slot % 2 === 1 ? $slot + 1 : $slot - 1;
        if (! collect($this->rows)->contains(fn ($r) => (int) $r['group_id'] === $group->id && (int) $r['day_of_week'] === $dow && (int) $r['lesson_number'] === $partner)) {
            $hints[] = ['level' => 'info', 'text' => 'Сдвоенно: встанут '.min($slot, $partner).'–'.max($slot, $partner).' пары'];
        }
        $date = $this->referenceWeek($template);
        $hoursHint = $this->peHoursHint[$group->id] ??= (function () use ($group, $date): ?array {
            $pe = collect($this->semesterDisciplines($group, $date))->first(fn ($i) => $this->kindOf($i['discipline']) === 'pe');
            if (! $pe) {
                return null;
            }
            $remaining = $this->hours->getRemainingHoursByIds($group->id, $pe['discipline']->id, $group->getCurrentSemester($date));
            $weeks = max(1, (int) (app(CurriculumProgressService::class)->period($date)['weeksLeft'] ?? 1));

            $blocks = (int) ceil($remaining / 4);

            return $remaining > 0
                ? ['level' => 'info', 'text' => "Физкультуры осталось {$remaining} ч — ≈{$blocks} сдвоенных за {$weeks} нед. (".($blocks >= $weeks ? 'каждую неделю' : 'генератор ставит, когда группа отстаёт от графика').')']
                : ['level' => 'warn', 'text' => 'Часы физкультуры по плану уже выданы'];
        })();
        if ($hoursHint) {
            $hints[] = $hoursHint;
        }
        $dayDate = $date->copy()->addDays($dow - 1);
        if ($this->practiceCache[$group->id.'|'.$dow] ??= $group->isOnPractice($dayDate)) {
            $hints[] = ['level' => 'warn', 'text' => 'В неделю проверки группа на практике — в такие недели пара не ставится'];
        }

        return $hints;
    }

    /** @var array<int, string> */
    private array $teacherNames = [];

    /** @var array<int, array{level: string, text: string}|null> */
    private array $peHoursHint = [];

    /** @var array<string, bool> */
    private array $practiceCache = [];

    private function buildingName(int $id): string
    {
        return $this->buildingNames[$id] ??= (string) (Building::whereKey($id)->value('short_name') ?: Building::whereKey($id)->value('name'));
    }

    /** @var array<int, string> */
    private array $buildingNames = [];

    /**
     * Сводка по физкультуре: группы с физкультурой в семестре (где стоит в шаблоне, кто ведёт,
     * спорткомплекс или свой зал) и загрузка преподавателей физкультуры по парам.
     *
     * @return array{groups: array<int, array<string, mixed>>, teachers: array<int, array<string, mixed>>, legacy: int}
     */
    public function peOverview(WeekTemplate $template): array
    {
        $this->ensureLoaded($template, true);
        $this->loadDirectories();
        $date = $this->referenceWeek($template);
        $groups = [];
        $byTeacher = [];
        foreach (Group::where('is_active', true)->orderBy('current_course')->orderBy('name')->get() as $group) {
            $this->groupCache[$group->id] = $group;
            $pe = collect($this->semesterDisciplines($group, $date))->first(fn ($i) => $this->kindOf($i['discipline']) === 'pe');
            if (! $pe) {
                continue;
            }
            $rows = collect($this->rows)->filter(fn ($r) => (int) $r['group_id'] === $group->id && (int) $r['discipline_id'] === $pe['discipline']->id);
            $cells = $rows->groupBy('day_of_week')->sortKeys()->map(fn ($r, $d) => self::DAYS[(int) $d].' '.$r->pluck('lesson_number')->sort()->implode('–'))->values()->all();
            $teacher = $pe['teachers'][0]['name'] ?? '';
            foreach ($rows as $r) {
                if ($r['teacher_id']) {
                    $byTeacher[(int) $r['teacher_id']][(int) $r['day_of_week'].'|'.(int) $r['lesson_number']][$group->id] = $group->name;
                }
            }
            $groups[] = [
                'id' => $group->id, 'name' => $group->name, 'course' => (int) $group->current_course,
                'teacher' => $teacher, 'place' => $this->pePlace($group), 'cells' => $cells,
                'practice' => $group->isOnPractice($date->copy()->addDays(2)),
            ];
        }
        $teachers = [];
        foreach ($byTeacher as $teacherId => $slots) {
            $conflicts = [];
            foreach ($slots as $cell => $names) {
                if (count($names) > 1) {
                    [$d, $p] = explode('|', $cell);
                    $conflicts[] = ['cell' => self::DAYS[(int) $d].' '.$p.' п.', 'groups' => array_values($names), 'bad' => count($names) > 2];
                }
            }
            $teachers[] = [
                'name' => $this->teacherNames[$teacherId] ??= (string) (Teacher::whereKey($teacherId)->value('short_name') ?? ''),
                'pairs' => count($slots), 'groups' => count(array_unique(array_merge(...array_map('array_keys', array_values($slots))))),
                'conflicts' => $conflicts,
            ];
        }
        usort($teachers, fn ($a, $b) => $b['pairs'] <=> $a['pairs']);

        return ['groups' => $groups, 'teachers' => $teachers, 'legacy' => SportComplexSlot::count()];
    }

    // ── Авторасстановка физкультуры и ин. языка ────────────────────────

    /**
     * Кого можно расставить: преподаватели физкультуры, ин. языка и «отмеченные» (галочка «Ставить в шаблон»
     * в «Корпус по дням»), с числом групп, днями и группами без пары в шаблоне.
     *
     * @return array<string, array<int, array{id: int, name: string, groups: int, missing: int, days: string}>>
     */
    public function autoFillCandidates(WeekTemplate $template): array
    {
        $result = ['pe' => [], 'lang' => [], 'marked' => []];
        foreach ($this->autoFillNeeds($template) as $need) {
            foreach ($need['teachers'] as $teacherId => $name) {
                $days = TeacherDayRules::templateDays($teacherId);
                $row = $result[$need['kind']][$teacherId] ??= ['id' => $teacherId, 'name' => $name, 'groups' => 0, 'missing' => 0,
                    'days' => implode(', ', array_map(fn ($d) => self::DAYS[$d] ?? '', $days))];
                $row['groups']++;
                $row['missing'] += $need['count'] > 0 ? 1 : 0;
                $result[$need['kind']][$teacherId] = $row;
            }
        }
        foreach ($result as $kind => $rows) {
            usort($rows, fn ($a, $b) => $a['name'] <=> $b['name']);
            $result[$kind] = $rows;
        }

        return $result;
    }

    /**
     * Расставить физкультуру (одна сдвоенная пара в неделю), ин. язык и предметы «отмеченных» преподавателей
     * (по часам плана) группам, у которых в шаблоне их ещё не хватает, — только в ячейки без ошибок:
     * сначала «зелёные», потом с предупреждениями. Соблюдает всё, что и кисть: «Корпус по дням», рабочие дни
     * и пары, спорткомплекс, не больше 2 групп на паре. Если у преподавателя отмечены дни «Ставить в шаблон» —
     * только в эти дни.
     *
     * @param  array<int, string>  $kinds  pe | lang | marked
     * @param  array<int, int>  $teacherIds  пусто — все
     * @return array{placed: int, groups: int, skipped: array<int, string>}
     */
    public function autoFill(WeekTemplate $template, array $kinds, array $teacherIds = []): array
    {
        $teacherIds = array_map('intval', $teacherIds);
        $placed = 0;
        $groups = [];
        $skipped = [];
        $needs = array_values(array_filter($this->autoFillNeeds($template), fn ($n) => in_array($n['kind'], $kinds, true) && $n['count'] > 0
            && (! $teacherIds || array_intersect(array_keys($n['teachers']), $teacherIds))));
        // Сначала физкультура (её мало где можно поставить), потом отмеченные (у них мало дней), внутри — больший долг.
        $order = ['pe' => 0, 'marked' => 1, 'lang' => 2];
        usort($needs, fn ($a, $b) => [$order[$a['kind']], -$a['remaining']] <=> [$order[$b['kind']], -$b['remaining']]);

        foreach ($needs as $need) {
            $group = $this->group($need['group_id']);
            $brush = $need['brush'];
            $got = 0;
            for ($i = 0; $i < $need['count']; $i++) {
                $cell = $this->autoFillCell($template, $group, $brush, $need['days']);
                if (! $cell) {
                    break;
                }
                [$dow, $slot] = $cell;
                $first = $this->place($template, $brush, $group->id, $dow, $slot);
                if (! $first['ok']) {
                    break;
                }
                if ($brush['type'] === 'pe') {
                    $partner = $slot % 2 === 1 ? $slot + 1 : $slot - 1;
                    $second = $this->place($template, $brush, $group->id, $dow, $partner);
                    if (! $second['ok']) {
                        $this->erase($template, $group->id, $dow, $slot);
                        break;
                    }
                    $placed++;
                }
                $placed++;
                $got++;
            }
            if ($got > 0) {
                $groups[$group->id] = true;
            }
            if ($got < $need['count']) {
                $daysNote = $need['days'] ? ' (дни: '.implode(', ', array_map(fn ($d) => self::DAYS[$d] ?? '', $need['days'])).')' : '';
                $skipped[] = $group->name.' — '.$need['label']
                    .($got ? " (поставлено {$got} из {$need['count']})" : '').': нет свободной ячейки без ошибок у '.implode(', ', $need['teachers']).$daysNote;
            }
        }

        return ['placed' => $placed, 'groups' => count($groups), 'skipped' => $skipped];
    }

    /**
     * Что не хватает в шаблоне: группа × предмет → сколько ещё поставить.
     * Физкультура — 1 сдвоенная, если часы остались; ин. язык и предметы отмеченных — пар в неделю
     * по остатку часов минус уже стоящие. days — дни «Ставить в шаблон» преподавателя (null — любые).
     *
     * @return array<int, array{group_id: int, kind: string, label: string, brush: array<string, mixed>, count: int, remaining: float, teachers: array<int, string>, days: ?array<int, int>}>
     */
    private function autoFillNeeds(WeekTemplate $template): array
    {
        $this->ensureLoaded($template, true);
        $date = $this->referenceWeek($template);
        $weeksLeft = max(1, (int) (app(CurriculumProgressService::class)->period($date)['weeksLeft'] ?? 1));
        $marked = TeacherDayRules::templateTeachers();
        $needs = [];
        foreach (Group::where('is_active', true)->orderBy('current_course')->orderBy('name')->get() as $group) {
            $this->groupCache[$group->id] = $group;
            if ($group->isOnPractice($date->copy()->addDays(2))) {
                continue;
            }
            foreach ($this->semesterDisciplines($group, $date) as $item) {
                if (empty($item['teachers'])) {
                    continue;
                }
                $kind = $this->kindOf($item['discipline']);
                if ($kind === 'regular') {
                    $teacher = collect($item['teachers'])->first(fn ($t) => in_array((int) $t['id'], $marked, true));
                    if (! $teacher) {
                        continue;
                    }
                    $kind = 'marked';
                    $teachers = [(int) $teacher['id'] => (string) $teacher['name']];
                    $brush = ['type' => 'disc', 'discipline_id' => $item['discipline']->id, 'teacher_id' => (int) $teacher['id']];
                    $label = (string) ($item['discipline']->display_short_name ?: $item['discipline']->name);
                } else {
                    $teachers = [];
                    foreach ($kind === 'lang' ? $item['teachers'] : [$item['teachers'][0]] as $t) {
                        $teachers[(int) $t['id']] = (string) $t['name'];
                    }
                    $brush = ['type' => $kind];
                    $label = $kind === 'pe' ? 'физкультура' : 'ин. язык';
                }
                // Дни: пересечение отмеченных дней преподавателей, у которых они заданы.
                $days = null;
                foreach (array_keys($teachers) as $teacherId) {
                    $own = TeacherDayRules::templateDays($teacherId);
                    if ($own) {
                        $days = $days === null ? $own : array_values(array_intersect($days, $own));
                    }
                }
                $remaining = (float) $this->hours->getRemainingHoursByIds($group->id, $item['discipline']->id, $group->getCurrentSemester($date));
                $have = collect($this->rows)->filter(fn ($r) => (int) $r['group_id'] === $group->id && (int) $r['discipline_id'] === $item['discipline']->id)
                    ->unique(fn ($r) => $r['day_of_week'].'|'.$r['lesson_number'])->count();
                $count = $kind === 'pe'
                    ? ($remaining > 0 && $have === 0 ? 1 : 0)
                    : max(0, ($remaining > 0 ? (int) ceil($remaining / 2 / $weeksLeft) : 0) - $have);
                $needs[] = ['group_id' => $group->id, 'kind' => $kind, 'label' => $label, 'brush' => $brush, 'count' => $count,
                    'remaining' => $remaining, 'teachers' => $teachers, 'days' => $days];
            }
        }

        return $needs;
    }

    /**
     * Лучшая свободная ячейка группы для кисти: без ошибок, «зелёная» раньше жёлтой; дни, где у группы
     * меньше пар (и нет того же предмета), — раньше. Физкультура — начало сдвоенной пары (1 или 3).
     *
     * @param  array<string, mixed>  $brush
     * @param  array<int, int>|null  $onlyDays  дни «Ставить в шаблон» (null — любые)
     * @return array{0: int, 1: int}|null
     */
    private function autoFillCell(WeekTemplate $template, Group $group, array $brush, ?array $onlyDays = null): ?array
    {
        $this->ensureLoaded($template, true);
        $type = (string) $brush['type'];
        $mine = collect($this->rows)->filter(fn ($r) => (int) $r['group_id'] === $group->id);
        $taken = $mine->map(fn ($r) => $r['day_of_week'].'|'.$r['lesson_number'])->flip();
        $days = array_map('intval', $group->getWorkingDays());
        if ($onlyDays !== null) {
            $days = array_values(array_intersect($days, $onlyDays));
        }
        $candidates = [];
        foreach ($days as $dow) {
            $allowed = array_map('intval', $group->getAllowedLessonNumbersForDay($dow)) ?: ($group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7]);
            $dayRows = $mine->where('day_of_week', $dow);
            $sameKind = $type === 'disc'
                ? $dayRows->contains(fn ($r) => (int) $r['discipline_id'] === (int) $brush['discipline_id'])
                : $dayRows->contains(fn ($r) => $this->kindOfId((int) $r['discipline_id']) === $type);
            foreach ($allowed as $slot) {
                if ($type === 'pe' && ($slot > 4 || $slot % 2 === 0 || ! in_array($slot + 1, $allowed, true) || isset($taken[$dow.'|'.($slot + 1)]))) {
                    continue;
                }
                if (isset($taken[$dow.'|'.$slot])) {
                    continue;
                }
                $built = $this->buildRows($template, $brush, $group->id, $dow, $slot);
                if ($built['error']) {
                    continue;
                }
                $rows = $built['rows'];
                if ($type === 'pe') {
                    $second = $rows[0];
                    $second['lesson_number'] = $slot + 1;
                    $rows[] = $second;
                }
                $status = $this->planner->templateEvaluate($rows)['status'];
                if ($type === 'pe' && $status !== 'bad') {
                    // Подсказки кисти: третья группа у преподавателя на паре — нельзя, вторая — чередование.
                    $hints = collect($this->peHints($template, $group, $dow, $slot, $built['rows'][0]))->pluck('level');
                    $status = $hints->contains('bad') ? 'bad' : ($hints->contains('warn') ? 'warn' : $status);
                }
                if ($status === 'bad') {
                    continue;
                }
                $candidates[] = ['cell' => [$dow, $slot], 'rank' => [$status === 'ok' ? 0 : 1, $sameKind ? 1 : 0, $dayRows->count(), $slot]];
            }
        }
        usort($candidates, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return $candidates[0]['cell'] ?? null;
    }

    /** @var array<int, string> */
    private array $kindById = [];

    private function kindOfId(int $disciplineId): string
    {
        return $this->kindById[$disciplineId] ??= $this->kindOf(CurriculumDiscipline::find($disciplineId));
    }

    /** Убрать физкультуру из шаблона: в один день или всю. */
    public function clearPe(WeekTemplate $template, ?int $dow = null): int
    {
        $peIds = CurriculumDiscipline::where('category', 'pe')->pluck('id');
        $deleted = $template->lessons()->whereIn('discipline_id', $peIds)->when($dow, fn ($q) => $q->where('day_of_week', $dow))->delete();
        $template->touch();
        $this->loadedTemplateId = null;

        return $deleted;
    }

    /**
     * Перенести прежнее «Расписание спорткомплекса» (Настройки) в шаблон: каждая отметка —
     * пара физкультуры в зале спорткомплекса (занятые ячейки шаблона пропускаются). После
     * переноса прежнее расписание очищается — источником становится шаблон (откат — журнал настроек).
     *
     * @return array{placed: int, skipped: array<int, string>}
     */
    public function importSportComplex(WeekTemplate $template): array
    {
        $placed = 0;
        $skipped = [];
        $slots = SportComplexSlot::with('group')->orderBy('weekday')->orderBy('lesson_number')->get();
        foreach ($slots as $slot) {
            $group = $slot->group;
            if (! $group || ! $group->is_active) {
                continue;
            }
            $this->ensureLoaded($template, true);
            if ($template->lessons()->where('group_id', $group->id)->where('day_of_week', $slot->weekday)->where('lesson_number', $slot->lesson_number)->exists()) {
                $skipped[] = $group->name.' '.(self::DAYS[$slot->weekday] ?? $slot->weekday).' '.$slot->lesson_number.' п.: ячейка уже занята';

                continue;
            }
            $built = $this->buildRows($template, ['type' => 'pe', 'place' => 'sk'], $group->id, (int) $slot->weekday, (int) $slot->lesson_number);
            if ($built['error']) {
                $skipped[] = $group->name.': '.$built['error'];

                continue;
            }
            foreach ($built['rows'] as $row) {
                $template->lessons()->create(collect($row)->except('category')->all());
            }
            $placed++;
        }
        if ($placed > 0) {
            SportComplexSlot::query()->get()->each->delete();
        }
        $template->touch();
        $this->loadedTemplateId = null;

        return ['placed' => $placed, 'skipped' => array_values(array_unique($skipped))];
    }

    // ── Вспомогательные ─────────────────────────────────────────────────

    /** Тексты планировщика содержат даты недели проверки («Пн 09.11») — в шаблоне только день недели. */
    public function dateless(string $text): string
    {
        return (string) preg_replace('/\b(Пн|Вт|Ср|Чт|Пт|Сб|Вс) \d{2}\.\d{2}\b/u', '$1', $text);
    }

    private function ensureLoaded(WeekTemplate $template, bool $fresh = false): void
    {
        if (! $fresh && $this->loadedTemplateId === $template->id) {
            return;
        }
        $this->directoriesLoaded = false;
        $rows = $template->lessons()->with('discipline:id,category')->orderBy('id')->get()
            ->map(fn (WeekTemplateLesson $l) => $l->only(['id', 'group_id', 'day_of_week', 'lesson_number', 'subgroup_id', 'discipline_id', 'teacher_id', 'room_id', 'building_id'])
                + ['category' => $l->discipline?->category])->all();
        $this->rows = $rows;
        $this->planner->loadTemplate($rows, $this->referenceWeek($template)->toDateString());
        $this->loadedTemplateId = $template->id;
    }

    private function group(int $id): ?Group
    {
        return $this->groupCache[$id] ??= Group::find($id);
    }

    public function kindOf(?CurriculumDiscipline $discipline): string
    {
        if (! $discipline) {
            return 'regular';
        }
        if ($discipline->category === 'pe') {
            return 'pe';
        }
        if ($discipline->requires_subgroup || mb_stripos((string) $discipline->name, 'иностран') !== false) {
            return 'lang';
        }

        return 'regular';
    }

    /**
     * Дисциплины плана группы в семестре (без практик и экзаменов) и их преподаватели.
     *
     * @return array<int, array{discipline: CurriculumDiscipline, teachers: array<int, array{id: int, name: string, subgroup_id: ?int}>}>
     */
    private function semesterDisciplines(Group $group, Carbon $date): array
    {
        $semester = $group->getCurrentSemester($date);
        $key = $group->id.'|'.$date->toDateString();
        if (isset($this->disciplineCache[$key])) {
            return $this->disciplineCache[$key];
        }
        $assignment = $group->getCurriculumAssignmentForDate($date);
        $disciplines = $assignment
            ? CurriculumDiscipline::where('curriculum_plan_id', $assignment->curriculum_plan_id)
                ->whereHas('semesters', fn ($q) => $q->where('semester_number', $semester))
                ->where('is_schedulable', true)->whereNotIn('category', ['practice', 'exam'])
                ->orderBy('sort_order')->get()
                ->reject(fn (CurriculumDiscipline $d) => $d->isExamCategory())
            : collect();

        $teachers = TeacherDisciplineSemester::with('teacherDiscipline.teacher')
            ->whereHas('teacherDiscipline', fn ($q) => $q->where('group_id', $group->id)->whereIn('discipline_id', $disciplines->pluck('id')))
            ->whereHas('curriculumSemester', fn ($q) => $q->where('semester_number', $semester))
            ->where('is_active', true)->get();
        $byDiscipline = [];
        foreach ($teachers as $row) {
            $td = $row->teacherDiscipline;
            $teacher = $td?->teacher;
            if (! $teacher || ! $teacher->is_active) {
                continue;
            }
            $byDiscipline[(int) $td->discipline_id][$teacher->id.'|'.($td->subgroup_id ?? 0)] = [
                'id' => (int) $teacher->id, 'name' => (string) ($teacher->short_name ?: $teacher->last_name), 'subgroup_id' => $td->subgroup_id ? (int) $td->subgroup_id : null,
            ];
        }

        return $this->disciplineCache[$key] = $disciplines->map(fn (CurriculumDiscipline $d) => [
            'discipline' => $d, 'teachers' => array_values($byDiscipline[$d->id] ?? []),
        ])->values()->all();
    }

    /**
     * Ин. язык: преподаватель каждой активной подгруппы (по закреплению за подгруппой, иначе по порядку).
     *
     * @param  array<int, array{id: int, name: string, subgroup_id: ?int}>  $teachers
     * @return array<int, array{teacher_id: int, subgroup_id: ?int}>
     */
    private function languageAssignments(Group $group, array $teachers): array
    {
        $subgroups = $this->subgroupCache[$group->id] ??= $group->subgroups()->where('is_active', true)->orderBy('number')->orderBy('id')->get();
        if ($subgroups->count() < 2) {
            return [['teacher_id' => $teachers[0]['id'], 'subgroup_id' => null]];
        }
        $free = collect($teachers)->whereNull('subgroup_id')->values();
        $result = [];
        foreach ($subgroups as $i => $subgroup) {
            $teacher = collect($teachers)->firstWhere('subgroup_id', $subgroup->id) ?? $free->get($i) ?? $free->first() ?? $teachers[0];
            $result[] = ['teacher_id' => (int) $teacher['id'], 'subgroup_id' => (int) $subgroup->id];
        }

        return $result;
    }

    /**
     * Корпус дня группы: как у её других пар этого дня в шаблоне; иначе разрешённый группе корпус,
     * где работают преподаватели (основной первым).
     *
     * @param  array<int, int>  $teacherIds
     */
    private function dayBuilding(WeekTemplate $template, Group $group, int $dow, array $teacherIds): ?int
    {
        $this->loadDirectories();
        foreach ($this->rows as $row) {
            if ((int) $row['group_id'] === $group->id && (int) $row['day_of_week'] === $dow && $row['building_id']
                && ! in_array((int) $row['building_id'], $this->sportBuildings, true)) {
                return (int) $row['building_id'];
            }
        }
        $groupBuildings = $this->groupBuildings[$group->id] ?? [];
        foreach ($groupBuildings as $buildingId) {
            $fits = collect($teacherIds)->every(function ($teacherId) use ($buildingId, $dow) {
                $allowed = TeacherDayRules::allowedBuildings((int) $teacherId, $dow);

                return ! $allowed || in_array($buildingId, $allowed, true);
            });
            if ($fits) {
                return $buildingId;
            }
        }

        return $groupBuildings[0] ?? null;
    }

    /**
     * Куда группа ходит на физкультуру: 'sk' — спорткомплекс (у основного корпуса группы нет
     * своего спортзала), 'gym' — спортзал основного корпуса.
     */
    public function pePlace(Group $group): string
    {
        $this->loadDirectories();
        $primary = $this->groupBuildings[$group->id][0] ?? null;

        return $primary && $this->gyms->where('building_id', $primary)->isNotEmpty() ? 'gym' : 'sk';
    }

    /**
     * Зал для физкультуры: спорткомплекс, если у основного корпуса группы нет спортзала (или
     * выбрано «спорткомплекс» в кисти), иначе спортзал корпуса дня группы; свободный в эту пару.
     */
    private function peRoom(WeekTemplate $template, Group $group, int $dow, int $slot, int $teacherId, string $place = ''): ?Room
    {
        $this->loadDirectories();
        $busy = collect($this->rows)->filter(fn ($r) => (int) $r['day_of_week'] === $dow && (int) $r['lesson_number'] === $slot && $r['room_id']);
        // Чередование «через неделю»: вторая группа преподавателя на этой паре — в тот же зал.
        $same = $busy->first(fn ($r) => (int) $r['teacher_id'] === $teacherId && (int) $r['group_id'] !== $group->id);
        $wantSk = ($place ?: $this->pePlace($group)) === 'sk';
        if ($same && ($room = Room::find((int) $same['room_id'])) && in_array((int) $room->building_id, $this->sportBuildings, true) === $wantSk) {
            return $room;
        }
        if ($wantSk) {
            $rooms = $this->sportComplexRooms;

            return $rooms->first(fn (Room $r) => ! $busy->contains(fn ($b) => (int) $b['room_id'] === $r->id)) ?? $rooms->first();
        }
        $buildingId = $this->dayBuilding($template, $group, $dow, [$teacherId]);
        $inBuilding = $this->gyms->where('building_id', $buildingId);

        return $inBuilding->first(fn (Room $r) => ! $busy->contains(fn ($b) => (int) $b['room_id'] === $r->id)) ?? $inBuilding->first() ?? $this->gyms->first();
    }

    /** Справочники для подбора корпуса и залов — один раз за запрос. */
    private function loadDirectories(): void
    {
        if ($this->directoriesLoaded) {
            return;
        }
        $this->directoriesLoaded = true;
        $this->sportBuildings = Room::whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true))->pluck('building_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        foreach (GroupBuilding::orderByDesc('is_primary')->get() as $gb) {
            $this->groupBuildings[(int) $gb->group_id][] = (int) $gb->building_id;
        }
        foreach (TeacherBuilding::all() as $tb) {
            $this->teacherBuildings[(int) $tb->teacher_id][] = (int) $tb->building_id;
        }
        $this->sportComplexRooms = Room::where('is_active', true)->whereHas('roomType', fn ($q) => $q->where('is_sport_complex', true))->orderBy('sort_order')->get();
        $this->gyms = Room::where('is_active', true)
            ->whereHas('roomType', fn ($q) => $q->where('is_sport_complex', false)->where('name', 'like', '%Спорт%'))
            ->orderBy('sort_order')->get();
    }
}
