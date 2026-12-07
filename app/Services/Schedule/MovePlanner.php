<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherRoom;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Support\Arr;

/**
 * Предпросмотр ручных изменений: что будет, если перенести пару, поменять её местами
 * с другой, сменить преподавателя или кабинет. Ничего не сохраняет — неделя версии
 * загружается в память, изменение применяется к копии и проверяется теми же правилами,
 * что и генератор. Сообщаются только НОВЫЕ нарушения (то, что было до изменения,
 * не окрашивает вариант в красный), и то, что изменение исправляет.
 *
 * Статус варианта: 'ok' (зелёный), 'warn' (жёлтый — можно, но есть предупреждения),
 * 'bad' (красный — нарушает жёсткое правило).
 */
final class MovePlanner
{
    private const DAY_NAMES = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];

    /**
     * Включается на время автодоработки генерации (ScheduleRepairPipeline): варианты, которые
     * переносят, меняют или удаляют пары шаблона недели (is_pinned), считаются невозможными.
     */
    public static bool $protectPinned = false;

    /** @var array<int, array<string, mixed>> id => пара недели */
    private array $lessons = [];

    /** @var array<string, true> "t|teacher|date|slot" и "r|room|date|slot" — занятость в опубликованных версиях */
    private array $publishedBusy = [];

    private int $versionId = 0;

    private string $weekStart = '';

    /** @var array<int, Room> */
    private array $rooms = [];

    /** @var array<int, Group> */
    private array $groups = [];

    /** @var array<int, Teacher> */
    private array $teachers = [];

    /** @var array<int, array<int, int>> */
    private array $groupBuildings = [];

    /** @var array<int, array<int, int>> */
    private array $teacherBuildings = [];

    /** @var array<int, array<int, int>> teacher_id => [room_id => priority] */
    private array $teacherRooms = [];

    /** @var array<int, int> */
    private array $homeGroups = [];

    /** @var array<string, bool> */
    private array $practiceCache = [];

    public function __construct(
        private SchedulingRuleResolver $rules,
        private TeacherBuildingTransfer $transfer,
        private GroupHomeRoomAssigner $homeRooms,
    ) {}

    // ── Публичное API ────────────────────────────────────────────────────

    /**
     * Цвет каждой ячейки недели группы при перетаскивании пары.
     *
     * @return array<string, array{status: string, action: string, title: string, messages: array<int, array{level: string, text: string}>}>
     *                                                                                                                                       ключ "group_id|Y-m-d|пара"
     */
    public function heatmap(int $lessonId): array
    {
        $lesson = $this->load($lessonId);
        $result = [];
        $start = Carbon::parse($this->weekStart);
        for ($d = 0; $d < 6; $d++) {
            $date = $start->copy()->addDays($d)->format('Y-m-d');
            for ($slot = 1; $slot <= 7; $slot++) {
                $plan = $this->planMove($lesson, $date, $slot);
                $result[$lesson['group_id'].'|'.$date.'|'.$slot] = array_intersect_key($plan, array_flip(['status', 'action', 'title', 'messages']));
            }
        }

        return $result;
    }

    /**
     * Полный план изменения (с операциями для сохранения).
     *
     * @param  array{type: string, date?: string, slot?: int, teacher_id?: int, room_id?: int}  $change
     * @return array{status: string, action: string, title: string, messages: array<int, array{level: string, text: string}>, operations: array<int, array<string, mixed>>}
     */
    public function plan(int $lessonId, array $change): array
    {
        $lesson = $this->load($lessonId);

        return match ($change['type']) {
            'move' => $this->planMove($lesson, (string) $change['date'], (int) $change['slot']),
            'teacher' => $this->planTeacher($lesson, (int) $change['teacher_id']),
            'room' => $this->planRoom($lesson, (int) $change['room_id']),
            default => $this->result('bad', 'none', 'Неизвестное изменение', [['level' => 'bad', 'text' => 'Неизвестное изменение']], []),
        };
    }

    /**
     * Кто может вести эту пару вместо текущего преподавателя.
     *
     * @return array<int, array<string, mixed>>
     */
    public function teacherOptions(int $lessonId): array
    {
        $lesson = $this->load($lessonId);
        $teacherIds = TeacherDiscipline::where('discipline_id', $lesson['discipline_id'])
            ->where(fn ($q) => $q->where('group_id', $lesson['group_id'])->orWhereNull('group_id'))
            ->pluck('teacher_id')->filter()->map(fn ($id) => (int) $id)->unique()
            ->reject(fn ($id) => $id === (int) $lesson['teacher_id'])->values();

        $options = [];
        foreach ($teacherIds as $teacherId) {
            $teacher = $this->teacher($teacherId);
            if (! $teacher || ! $teacher->is_active) {
                continue;
            }
            $plan = $this->planTeacher($lesson, $teacherId);
            $dayPairs = count(array_filter($this->lessons, fn ($l) => (int) $l['teacher_id'] === $teacherId && $l['date'] === $lesson['date']));
            $options[] = $plan + [
                'teacher_id' => $teacherId,
                'label' => $teacher->short_name ?: $teacher->last_name,
                'hint' => $dayPairs ? "в этот день уже {$dayPairs} пар" : 'в этот день не занят',
            ];
        }

        return $this->sortOptions($options);
    }

    /**
     * Свободные кабинеты корпуса пары (кабинеты преподавателя — первыми).
     *
     * @return array<int, array<string, mixed>>
     */
    public function roomOptions(int $lessonId): array
    {
        $lesson = $this->load($lessonId);
        if ($lesson['is_distance'] || ! $lesson['room_id'] || $this->isSportRoom((int) $lesson['room_id'])) {
            return [];
        }
        $buildingId = (int) ($this->rooms[(int) $lesson['room_id']]->building_id ?? $lesson['building_id']);
        $options = [];
        foreach ($this->rooms as $room) {
            if ((int) $room->building_id !== $buildingId || ! $room->is_active || $this->isSportRoom((int) $room->id) || (int) $room->id === (int) $lesson['room_id']) {
                continue;
            }
            $plan = $this->planRoom($lesson, (int) $room->id);
            $priority = $this->teacherRooms[(int) $lesson['teacher_id']][(int) $room->id] ?? null;
            $options[] = $plan + [
                'room_id' => (int) $room->id,
                'label' => $this->roomLabel((int) $room->id),
                'hint' => $priority ? "кабинет преподавателя (приоритет {$priority})" : '',
                'priority' => $priority ?? 9,
            ];
        }
        $options = $this->sortOptions($options);
        usort($options, fn ($a, $b) => [$this->statusRank($a['status']), $a['priority']] <=> [$this->statusRank($b['status']), $b['priority']]);

        return $options;
    }

    /**
     * Лучшие места на неделе для переноса (зелёные, затем жёлтые).
     *
     * @return array<int, array<string, mixed>>
     */
    public function timeOptions(int $lessonId, int $limit = 15): array
    {
        $lesson = $this->load($lessonId);
        $options = [];
        foreach ($this->heatmap($lessonId) as $key => $cell) {
            [, $date, $slot] = explode('|', $key);
            if ($cell['status'] === 'bad' || $cell['action'] === 'same') {
                continue;
            }
            $options[] = $cell + ['date' => $date, 'slot' => (int) $slot, 'key' => $key];
        }
        $options = $this->sortOptions($options);

        return array_slice($options, 0, $limit);
    }

    /**
     * Проблемы текущего расписания недели (без изменений): для подсветки «Показать проблемы».
     *
     * @param  array<int, int>|null  $groupIds  группы на экране (null — все группы версии)
     * @return array{cells: array<string, array{status: string, messages: array<int, array{level: string, text: string}>}>, counts: array{bad: int, warn: int}, list: array<int, array{level: string, text: string, key: string}>}
     *                                                                                                                                                                                                                             ключ ячейки "group_id|Y-m-d|пара"
     */
    public function problemMap(int $versionId, string $weekStart, ?array $groupIds = null): array
    {
        $weekStart = Carbon::parse($weekStart)->startOfWeek()->format('Y-m-d');
        $this->loadWeek($versionId, $weekStart);

        $groups = array_values(array_unique(array_column($this->lessons, 'group_id')));
        $teachers = array_values(array_unique(array_filter(array_column($this->lessons, 'teacher_id'))));
        $dates = array_values(array_unique(array_column($this->lessons, 'date')));
        $issues = $this->issues($this->lessons, $groups, $teachers, $dates);
        $visible = $groupIds === null ? null : array_map('intval', $groupIds);

        $cells = [];
        $list = [];
        $counts = ['bad' => 0, 'warn' => 0];
        foreach ($issues as $issueKey => $issue) {
            $keys = $issue['cells'] ?? [];
            foreach ($issue['lessons'] ?? [] as $id) {
                $l = $this->lessons[$id] ?? null;
                if ($l) {
                    $keys[] = $l['group_id'].'|'.$l['date'].'|'.$l['lesson_number'];
                }
            }
            $shown = false;
            $firstKey = null;
            foreach (array_unique($keys) as $key) {
                if ($visible !== null && ! in_array((int) explode('|', $key)[0], $visible, true)) {
                    continue;
                }
                $shown = true;
                if ($firstKey === null || $this->cellOrder($key) < $this->cellOrder($firstKey)) {
                    $firstKey = $key;
                }
                $cell = $cells[$key] ?? ['status' => 'warn', 'messages' => []];
                if ($issue['level'] === 'bad') {
                    $cell['status'] = 'bad';
                }
                if (! in_array($issue['text'], array_column($cell['messages'], 'text'), true)) {
                    $cell['messages'][] = ['level' => $issue['level'], 'text' => $issue['text']];
                }
                $cells[$key] = $cell;
            }
            if ($shown) {
                $counts[$issue['level'] === 'bad' ? 'bad' : 'warn']++;
                $list[] = ['level' => $issue['level'], 'text' => $issue['text'], 'key' => $firstKey, 'entity' => $this->issueEntity((string) $issueKey), 'issue' => (string) $issueKey];
            }
        }
        // Список — по порядку в сетке: день, пара; ошибки раньше предупреждений в одной ячейке.
        usort($list, fn ($a, $b) => [$this->cellOrder($a['key']), $a['level'] === 'bad' ? 0 : 1] <=> [$this->cellOrder($b['key']), $b['level'] === 'bad' ? 0 : 1]);

        return compact('cells', 'counts', 'list');
    }

    /**
     * Что можно поставить в пустую ячейку группы: дисциплины семестра с их преподавателями,
     * каждая проверена на эту ячейку (день, смена, корпус, кабинет, окна, лимиты).
     *
     * @return array<int, array<string, mixed>>
     */
    public function addOptions(int $versionId, int $groupId, string $date, int $slot): array
    {
        $this->loadWeek($versionId, Carbon::parse($date)->startOfWeek()->format('Y-m-d'));

        return $this->placementOptions($groupId, $date, $slot, null);
    }

    /**
     * Чем заменить дисциплину пары: другие дисциплины группы на ту же ячейку (текущая пара
     * считается снятой), проверка — как при добавлении. Пары по подгруппам, физкультура и
     * практика не заменяются.
     *
     * @return array<int, array<string, mixed>>
     */
    public function replaceOptions(int $lessonId): array
    {
        $lesson = $this->load($lessonId);
        if ($this->isPE($lesson) || $this->isMarker($lesson) || count($this->unitOf($lesson)) > 1 || $lesson['is_parallel_secondary']) {
            return [];
        }

        return $this->placementOptions((int) $lesson['group_id'], $lesson['date'], (int) $lesson['lesson_number'], $lesson);
    }

    /**
     * План замены дисциплины (с операцией обновления пары) — для сохранения.
     *
     * @return array<string, mixed>
     */
    public function planReplaceLesson(int $lessonId, int $disciplineId, int $teacherId): array
    {
        $lesson = $this->load($lessonId);

        return $this->planAdd((int) $lesson['group_id'], $lesson['date'], (int) $lesson['lesson_number'], $disciplineId, $teacherId,
            CurriculumDiscipline::find($disciplineId)?->category, $lesson);
    }

    /**
     * Варианты дисциплин для ячейки группы: для пустой ячейки ($replacing = null) или вместо пары.
     *
     * @param  array<string, mixed>|null  $replacing
     * @return array<int, array<string, mixed>>
     */
    private function placementOptions(int $groupId, string $date, int $slot, ?array $replacing): array
    {
        return $this->group($groupId) ? $this->buildPlacementOptions([$groupId], $date, $slot, $replacing, null) : [];
    }

    /**
     * К кому относится проблема (по ключу issues): группа, преподаватель или кабинет.
     *
     * @return array{type: string, id: int}|null
     */
    private function issueEntity(string $issueKey): ?array
    {
        $parts = explode('|', $issueKey);
        $type = match ($parts[0][0] ?? '') {
            'g' => 'group',
            't' => 'teacher',
            'r' => 'room',
            default => null,
        };

        return $type && isset($parts[1]) && is_numeric($parts[1]) ? ['type' => $type, 'id' => (int) $parts[1]] : null;
    }

    /**
     * Недельный календарь группы / преподавателя / кабинета для окна «Подробнее»: дни × пары,
     * занятия в ячейках, окна и проблемные ячейки подсвечены, список проблем этой недели.
     *
     * @return array<string, mixed>
     */
    public function entityCalendar(int $versionId, string $weekStart, string $type, int $id): array
    {
        $weekStart = Carbon::parse($weekStart)->startOfWeek()->format('Y-m-d');
        $this->loadWeek($versionId, $weekStart);
        $field = ['group' => 'group_id', 'teacher' => 'teacher_id', 'room' => 'room_id'][$type] ?? 'group_id';
        $mine = array_filter($this->lessons, fn ($l) => (int) ($l[$field] ?? 0) === $id);

        $groupIds = array_values(array_unique(array_column($mine, 'group_id')));
        $teacherIds = array_values(array_unique(array_filter(array_column($mine, 'teacher_id'))));
        $dates = [];
        for ($i = 0; $i < 6; $i++) {
            $dates[] = Carbon::parse($weekStart)->addDays($i)->format('Y-m-d');
        }
        if ($type === 'group') {
            $groupIds = [$id];
        } elseif ($type === 'teacher') {
            $teacherIds = [$id];
        }
        $issues = array_filter($this->issues($this->lessons, $groupIds, $teacherIds, $dates),
            fn ($issueKey) => $this->issueEntity((string) $issueKey) === ['type' => $type, 'id' => $id], ARRAY_FILTER_USE_KEY);

        $names = [];
        $discipline = function (?int $did) use (&$names): string {
            return $did ? ($names[$did] ??= $this->disciplineName($did)) : '—';
        };

        $cells = [];
        foreach ($mine as $l) {
            $key = $l['date'].'|'.$l['lesson_number'];
            $cells[$key]['items'][] = [
                'discipline' => $discipline($l['discipline_id']),
                'who' => match ($type) {
                    'group' => $l['teacher_id'] ? $this->teacherName((int) $l['teacher_id']) : '—',
                    'teacher' => $this->group((int) $l['group_id'])?->name ?? '',
                    default => ($this->group((int) $l['group_id'])?->name ?? '').($l['teacher_id'] ? ' · '.$this->teacherName((int) $l['teacher_id']) : ''),
                },
                'room' => $l['is_distance'] ? 'д/о' : ($l['room_id'] ? $this->roomLabel((int) $l['room_id']) : '—'),
                'distance' => (bool) $l['is_distance'],
            ];
        }
        // Окна: пустые пары между первой и последней парой дня.
        foreach ($dates as $date) {
            $slots = array_map(fn ($l) => (int) $l['lesson_number'], array_filter($mine, fn ($l) => $l['date'] === $date));
            if (count($slots) > 1) {
                for ($n = min($slots) + 1; $n < max($slots); $n++) {
                    if (! in_array($n, $slots, true)) {
                        $cells["{$date}|{$n}"]['gap'] = true;
                    }
                }
            }
        }
        foreach ($issues as $issue) {
            foreach ($issue['lessons'] ?? [] as $lessonId) {
                $l = $this->lessons[$lessonId] ?? null;
                if ($l && (int) ($l[$field] ?? 0) === $id) {
                    $key = $l['date'].'|'.$l['lesson_number'];
                    $cells[$key]['status'] = ($cells[$key]['status'] ?? null) === 'bad' || $issue['level'] === 'bad' ? 'bad' : 'warn';
                }
            }
        }

        $title = match ($type) {
            'group' => $this->group($id)?->name ?? 'Группа',
            'teacher' => $this->teacherName($id),
            default => 'Кабинет '.$this->roomLabel($id),
        };
        $workDays = $type === 'group' ? array_map('intval', $this->group($id)?->getWorkingDays() ?? []) : [];
        $days = array_map(fn ($d) => [
            'date' => $d,
            'workday' => in_array(SchoolCalendar::weekday($d), $workDays, true),
            'label' => self::DAY_NAMES[Carbon::parse($d)->dayOfWeekIso].' '.Carbon::parse($d)->format('d.m'),
            'pairs' => count(array_unique(array_map(fn ($l) => $l['lesson_number'], array_filter($mine, fn ($l) => $l['date'] === $d)))),
        ], $dates);

        return [
            'type' => $type,
            'id' => $id,
            'title' => $title,
            'subtitle' => Carbon::parse($dates[0])->format('d.m').' – '.Carbon::parse($dates[5])->format('d.m').' · '
                .$this->pairsCount(count(array_unique(array_map(fn ($l) => $l['date'].'|'.$l['lesson_number'], $mine)))).' за неделю',
            'days' => $days,
            'slots' => range(1, 7),
            'cells' => (object) $cells,
            'issues' => array_values(array_map(fn ($i) => ['level' => $i['level'], 'text' => $i['text']], $issues)),
            'weekStart' => $weekStart,
        ];
    }

    /**
     * Что может провести преподаватель в эту пару: его дисциплины текущего семестра у групп,
     * у которых ячейка свободна, — с той же проверкой правил, что и при добавлении в группу.
     *
     * @return array<int, array<string, mixed>>
     */
    public function teacherAddOptions(int $versionId, int $teacherId, string $date, int $slot): array
    {
        $this->loadWeek($versionId, Carbon::parse($date)->startOfWeek()->format('Y-m-d'));
        $groupIds = TeacherDiscipline::where('teacher_id', $teacherId)->whereNotNull('group_id')
            ->pluck('group_id')->map(fn ($id) => (int) $id)->unique()
            ->reject(fn (int $gid) => collect($this->lessons)->contains(fn ($l) => (int) $l['group_id'] === $gid && $l['date'] === $date && (int) $l['lesson_number'] === $slot))
            ->filter(fn (int $gid) => $this->group($gid)?->is_active)
            ->values()->all();

        return $groupIds ? $this->buildPlacementOptions($groupIds, $date, $slot, null, $teacherId) : [];
    }

    /**
     * @param  array<int, int>  $groupIds
     * @param  array<string, mixed>|null  $replacing
     * @return array<int, array<string, mixed>>
     */
    private function buildPlacementOptions(array $groupIds, string $date, int $slot, ?array $replacing, ?int $onlyTeacherId): array
    {
        $semesters = [];
        foreach ($groupIds as $gid) {
            $semesters[$gid] = $this->group($gid)->getCurrentSemester(Carbon::parse($date));
        }
        $rows = TeacherDisciplineSemester::with('teacherDiscipline.discipline', 'curriculumSemester')
            ->whereHas('teacherDiscipline', fn ($q) => $q->whereIn('group_id', $groupIds)
                ->when($onlyTeacherId, fn ($t) => $t->where('teacher_id', $onlyTeacherId)))
            ->whereHas('curriculumSemester', fn ($q) => $q->whereIn('semester_number', array_unique(array_values($semesters))))
            ->where('is_active', true)
            ->get();

        $hours = app(HoursTrackingService::class);
        $options = [];
        $seen = [];
        foreach ($rows as $row) {
            $discipline = $row->teacherDiscipline?->discipline;
            $teacherId = (int) $row->teacherDiscipline?->teacher_id;
            $groupId = (int) $row->teacherDiscipline?->group_id;
            $group = $this->group($groupId);
            if (! $group || (int) $row->curriculumSemester?->semester_number !== ($semesters[$groupId] ?? null)) {
                continue;
            }
            if (! $discipline || ! $teacherId || ! $discipline->is_schedulable || isset($seen[$groupId.'|'.$discipline->id.'|'.$teacherId])
                || in_array($discipline->category, ['pe', 'practice', 'exam'], true) || $discipline->isExamCategory()
                || ($replacing && (int) $discipline->id === (int) $replacing['discipline_id'])) {
                continue;
            }
            $seen[$groupId.'|'.$discipline->id.'|'.$teacherId] = true;
            $teacher = $this->teacher($teacherId);
            if (! $teacher || ! $teacher->is_active) {
                continue;
            }
            $plan = $this->planAdd($groupId, $date, $slot, (int) $discipline->id, $teacherId, $discipline->category, $replacing);
            $weekPairs = count(array_filter($this->lessons, fn ($l) => (int) $l['group_id'] === $groupId && (int) $l['discipline_id'] === (int) $discipline->id));
            $dayPairs = count(array_filter($this->lessons, fn ($l) => (int) $l['teacher_id'] === $teacherId && $l['date'] === $date
                && (! $replacing || (int) $l['id'] !== (int) $replacing['id'])));
            $budget = app(ScheduleBudgetService::class);
            $remaining = min(
                $budget->remainingGroup($this->versionId, $group, $discipline->id, Carbon::parse($date)),
                $budget->remainingTeacher($this->versionId, $group, $discipline->id, $teacher, Carbon::parse($date))
            );
            $attrs = $plan['operations'][0]['attributes'] ?? [];
            // Преподаватель уже в колледже в этот день в том же корпусе — отдельная поездка не нужна.
            $newDistance = $replacing ? (bool) $replacing['is_distance'] : ($attrs['is_distance'] ?? true);
            $newBuilding = (int) ($attrs['building_id'] ?? ($replacing['building_id'] ?? 0));
            $present = ! $newDistance && collect($this->lessons)->contains(fn ($l) => (int) $l['teacher_id'] === $teacherId
                && $l['date'] === $date && ! $l['is_distance'] && (int) $l['building_id'] === $newBuilding
                && (! $replacing || (int) $l['id'] !== (int) $replacing['id']));
            $ownRoom = isset($attrs['room_id'], $this->teacherRooms[$teacherId][(int) $attrs['room_id']]);
            $options[] = $plan + [
                'discipline_id' => (int) $discipline->id,
                'teacher_id' => $teacherId,
                'group_id' => $groupId,
                'label' => $onlyTeacherId
                    ? $group->name.' — '.$discipline->display_short_name
                    : $discipline->display_short_name.' — '.($teacher->short_name ?: $teacher->last_name),
                'hint' => "осталось {$remaining} ч · на неделе ".$this->pairsCount($weekPairs).' · у преподавателя в этот день '.$this->pairsCount($dayPairs),
                'remaining' => $remaining,
                'weekPairs' => $weekPairs,
                'present' => $present,
                'ownRoom' => $ownRoom,
            ];
        }

        $options = $this->sortOptions($options);
        usort($options, fn ($a, $b) => [$this->statusRank($a['status']), $a['remaining'] > 0 ? 0 : 1, -$a['remaining']]
            <=> [$this->statusRank($b['status']), $b['remaining'] > 0 ? 0 : 1, -$b['remaining']]);

        return $this->markRecommended($options);
    }

    /**
     * До 3 лучших вариантов добавления — «Рекомендовано» с объяснением, почему.
     * Кандидаты: без нарушений (если таких нет — с предупреждениями), с оставшимися часами.
     * Оценка: преподаватель уже в колледже в этот день (+3), дисциплины ещё не было на неделе (+2),
     * больше оставшихся часов (до +2), кабинет преподавателя (+1), каждое предупреждение (−1).
     *
     * @param  array<int, array<string, mixed>>  $options
     * @return array<int, array<string, mixed>>
     */
    private function markRecommended(array $options): array
    {
        $pool = array_filter($options, fn ($o) => $o['status'] === 'ok' && $o['remaining'] > 0);
        if (empty($pool)) {
            $pool = array_filter($options, fn ($o) => $o['status'] === 'warn' && $o['remaining'] > 0);
        }
        $maxRemaining = max(1, ...array_map(fn ($o) => $o['remaining'], $pool ?: [['remaining' => 1]]));

        $scored = [];
        foreach ($pool as $i => $o) {
            $warns = count(array_filter($o['messages'], fn ($m) => $m['level'] === 'warn'));
            $score = ($o['present'] ? 3 : 0) + ($o['weekPairs'] === 0 ? 2 : 0) + 2 * $o['remaining'] / $maxRemaining + ($o['ownRoom'] ? 1 : 0) - $warns;
            $why = [];
            if ($o['present']) {
                $why[] = 'преподаватель уже в колледже в этот день — отдельная поездка не нужна';
            }
            if ($o['weekPairs'] === 0) {
                $why[] = 'на этой неделе этой дисциплины ещё не было';
            }
            if ($o['remaining'] >= $maxRemaining * 0.75) {
                $why[] = 'по дисциплине осталось много часов ('.$o['remaining'].' ч)';
            }
            if ($o['ownRoom']) {
                $why[] = 'кабинет преподавателя';
            }
            if ($o['status'] === 'ok') {
                $why[] = 'нарушений нет';
            }
            // Без единой причины (только предупреждения) — не рекомендуем.
            if ($score > 0 && ($o['status'] === 'ok' || count($why) > 0)) {
                $scored[$i] = [$score, $why];
            }
        }
        uasort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        $recommended = [];
        foreach (array_slice($scored, 0, 3, true) as $i => [$score, $why]) {
            $recommended[] = $options[$i] + ['recommended' => true, 'why' => $why, 'score' => round($score, 2)];
            unset($options[$i]);
        }

        return array_merge($recommended, array_values($options));
    }

    /**
     * Новая пара в ячейке: корпус дня группы (или основной корпус), кабинет — кабинет группы
     * 1 курса / кабинет преподавателя / свободный; если кабинетов нет, но перед этим «д/о» — «д/о».
     *
     * @return array<string, mixed>
     */
    private function planAdd(int $groupId, string $date, int $slot, int $disciplineId, int $teacherId, ?string $category, ?array $replacing = null): array
    {
        if ($replacing) {
            return $this->planReplace($replacing, $disciplineId, $teacherId, $category);
        }
        $group = $this->group($groupId);
        if ($group?->isOnPractice(Carbon::parse($date))) {
            return $this->result('bad', 'add', 'Практика', [['level' => 'bad', 'text' => 'В день практики нельзя добавлять теоретические занятия']], []);
        }
        $title = self::DAY_NAMES[Carbon::parse($date)->dayOfWeekIso].' '.Carbon::parse($date)->format('d.m').", {$slot} пара";
        $occupied = array_filter($this->lessons, fn ($l) => (int) $l['group_id'] === $groupId && $l['date'] === $date && (int) $l['lesson_number'] === $slot);
        if ($occupied) {
            return $this->result('bad', 'add', $title, [['level' => 'bad', 'text' => 'Ячейка уже занята']], []);
        }

        $buildingId = null;
        $dayDistance = false;
        foreach ($this->lessons as $l) {
            if ((int) $l['group_id'] === $groupId && $l['date'] === $date) {
                if (! $l['is_distance'] && $l['room_id'] && ! $this->isSportRoom((int) $l['room_id'])) {
                    $buildingId ??= (int) $l['building_id'];
                }
                if ($l['is_distance'] && (int) $l['lesson_number'] < $slot) {
                    $dayDistance = true;
                }
            }
        }
        $buildingId ??= (int) (GroupBuilding::where('group_id', $groupId)->orderByDesc('is_primary')->value('building_id') ?? 0);

        $new = [
            'id' => -1, 'group_id' => $groupId, 'teacher_id' => $teacherId, 'room_id' => null, 'building_id' => $buildingId ?: null,
            'date' => $date, 'lesson_number' => $slot, 'discipline_id' => $disciplineId, 'category' => $category,
            'is_distance' => false, 'is_parallel_secondary' => false, 'status' => 'draft',
        ];
        $messages = [];
        if ($dayDistance) {
            $new['is_distance'] = true; // после «д/о» в колледж не возвращаются
            $new['building_id'] = null;
            $messages[] = ['level' => 'info', 'text' => 'Пара «д/о» (до неё в этот день уже «д/о»)'];
        } else {
            $state = $this->lessons;
            $room = $buildingId ? $this->pickRoom(array_merge($new, ['room_id' => 0]), $buildingId, $date, $slot, $state, [], []) : null;
            if ($room) {
                $new['room_id'] = $room;
                $messages[] = ['level' => 'info', 'text' => 'Кабинет: '.$this->roomLabel($room).(isset($this->teacherRooms[$teacherId][$room]) ? ' (кабинет преподавателя)' : '')];
            } elseif ($this->rules->isEnabled('distance_fallback', $group)) {
                $new['is_distance'] = true;
                $messages[] = ['level' => 'warn', 'text' => 'Свободных кабинетов нет — пара «д/о»'];
            } else {
                return $this->result('bad', 'add', $title, [['level' => 'bad', 'text' => 'В корпусе нет свободного кабинета']], []);
            }
        }

        $state = $this->lessons;
        $state[-1] = $new;
        $attributes = Arr::except($new, ['id', 'category', 'is_parallel_secondary', 'status']) + ['version_id' => $this->versionId];

        return $this->evaluate($state, 'add', $title, $messages, [['id' => -1, 'create' => true, 'attributes' => $attributes]]);
    }

    /**
     * Та же ячейка, другая дисциплина и преподаватель. «д/о» остаётся «д/о»; для очной пары —
     * кабинет в том же корпусе (текущий, если подходит новому преподавателю, — иначе его кабинет
     * или свободный).
     *
     * @param  array<string, mixed>  $lesson
     * @return array<string, mixed>
     */
    private function planReplace(array $lesson, int $disciplineId, int $teacherId, ?string $category): array
    {
        $title = $this->disciplineName($disciplineId).' — '.$this->teacherName($teacherId);
        $new = array_merge($lesson, ['discipline_id' => $disciplineId, 'teacher_id' => $teacherId, 'category' => $category]);
        $attributes = ['discipline_id' => $disciplineId, 'teacher_id' => $teacherId];
        $messages = [];
        if (! $lesson['is_distance'] && $lesson['room_id'] && ! $this->isSportRoom((int) $lesson['room_id'])) {
            $buildingId = (int) ($this->rooms[(int) $lesson['room_id']]->building_id ?? $lesson['building_id']);
            $room = $this->pickRoom($new, $buildingId, $lesson['date'], (int) $lesson['lesson_number'], $this->lessons, [(int) $lesson['id']], []);
            if (! $room) {
                return $this->result('bad', 'replace', $title, [['level' => 'bad', 'text' => 'В корпусе нет свободного кабинета']], []);
            }
            $new['room_id'] = $room;
            $new['building_id'] = (int) $this->rooms[$room]->building_id;
            $attributes += ['room_id' => $room, 'building_id' => $new['building_id']];
            $messages[] = ['level' => 'info', 'text' => 'Кабинет: '.($room === (int) $lesson['room_id'] ? 'тот же — ' : $this->roomLabel((int) $lesson['room_id']).' → ').$this->roomLabel($room)
                .(isset($this->teacherRooms[$teacherId][$room]) ? ' (кабинет преподавателя)' : '')];
        } elseif ($lesson['is_distance']) {
            $new['building_id'] = null;
            $attributes['building_id'] = null;
            $messages[] = ['level' => 'info', 'text' => 'Пара остаётся «д/о»'];
        }

        $state = $this->lessons;
        $state[$lesson['id']] = $new;

        return $this->evaluate($state, 'replace', $title, $messages, [['id' => (int) $lesson['id'], 'attributes' => $attributes]]);
    }

    /**
     * План добавления (с операцией создания) — для сохранения.
     *
     * @return array<string, mixed>
     */
    public function planAddLesson(int $versionId, int $groupId, string $date, int $slot, int $disciplineId, int $teacherId): array
    {
        $this->loadWeek($versionId, Carbon::parse($date)->startOfWeek()->format('Y-m-d'));

        return $this->planAdd($groupId, $date, $slot, $disciplineId, $teacherId, CurriculumDiscipline::find($disciplineId)?->category);
    }

    // ── Планирование ─────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $lesson
     * @return array<string, mixed>
     */
    private function planMove(array $lesson, string $date, int $slot): array
    {
        $unit = $this->unitOf($lesson);
        if ($date === $lesson['date'] && $slot === (int) $lesson['lesson_number']) {
            return $this->result('ok', 'same', 'Текущее место пары', [], []);
        }
        if ($this->isPE($lesson)) {
            return $this->result('bad', 'move', 'Физкультура переносится только целым блоком', [['level' => 'bad', 'text' => 'Физкультуру (сдвоенную пару, выезд) переносите вручную целиком']], []);
        }

        $target = array_values(array_filter($this->lessons, fn ($l) => (int) $l['group_id'] === (int) $lesson['group_id'] && $l['date'] === $date && (int) $l['lesson_number'] === $slot));
        $state = $this->lessons;
        $operations = [];
        $messages = [];
        $title = self::DAY_NAMES[Carbon::parse($date)->dayOfWeekIso].' '.Carbon::parse($date)->format('d.m').", {$slot} пара";

        if (! empty($target)) {
            // Та же дисциплина у того же преподавателя — обмен ничего не меняет.
            $sameTeachers = array_column($unit, 'teacher_id');
            sort($sameTeachers);
            $targetTeachers = array_column($target, 'teacher_id');
            sort($targetTeachers);
            if ((int) $target[0]['discipline_id'] === (int) $lesson['discipline_id'] && $sameTeachers === $targetTeachers) {
                return $this->result('ok', 'same', $title.' — та же пара', [], []);
            }
            if (collect($target)->contains(fn ($l) => $this->isPE($l) || $this->isMarker($l))) {
                return $this->result('bad', 'swap', $title, [['level' => 'bad', 'text' => 'В этой ячейке физкультура или практика — обмен невозможен']], []);
            }
            // Обмен местами: пары ячейки уходят на старое место переносимой пары.
            $back = $this->relocate($target, $lesson['date'], (int) $lesson['lesson_number'], $state, array_column($unit, 'id'));
            if ($back === null) {
                return $this->result('bad', 'swap', $title, [['level' => 'bad', 'text' => 'Для обмена нет свободного кабинета']], []);
            }
            [$state, $backOps, $backMsgs] = $back;
            $operations = array_merge($operations, $backOps);
            $first = $target[0];
            $messages[] = ['level' => 'info', 'text' => 'Обмен местами с «'.$this->disciplineName((int) $first['discipline_id']).'» ('.$this->teacherName((int) $first['teacher_id']).')'];
            $messages = array_merge($messages, $backMsgs);
            $action = 'swap';
        } else {
            $action = 'move';
        }

        $moved = $this->relocate($unit, $date, $slot, $state, array_column($target, 'id'));
        if ($moved === null) {
            return $this->result('bad', $action, $title, [['level' => 'bad', 'text' => 'В корпусе этого дня нет свободного кабинета']], []);
        }
        [$state, $ops, $msgs] = $moved;
        $operations = array_merge($ops, $operations);
        $messages = array_merge($msgs, $messages);

        return $this->evaluate($state, $action, $title, $messages, $operations);
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return array<string, mixed>
     */
    private function planTeacher(array $lesson, int $teacherId): array
    {
        $state = $this->lessons;
        $state[$lesson['id']]['teacher_id'] = $teacherId;
        $title = 'Преподаватель: '.$this->teacherName($teacherId);

        return $this->evaluate($state, 'teacher', $title, [], [['id' => $lesson['id'], 'attributes' => ['teacher_id' => $teacherId]]]);
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return array<string, mixed>
     */
    private function planRoom(array $lesson, int $roomId): array
    {
        $state = $this->lessons;
        $buildingId = (int) ($this->rooms[$roomId]->building_id ?? $lesson['building_id']);
        $state[$lesson['id']]['room_id'] = $roomId;
        $state[$lesson['id']]['building_id'] = $buildingId;
        $messages = [];
        if (isset($this->teacherRooms[(int) $lesson['teacher_id']][$roomId])) {
            $messages[] = ['level' => 'good', 'text' => 'Кабинет закреплён за преподавателем'];
        }

        return $this->evaluate($state, 'room', 'Кабинет: '.$this->roomLabel($roomId), $messages, [['id' => $lesson['id'], 'attributes' => ['room_id' => $roomId, 'building_id' => $buildingId]]]);
    }

    /**
     * Переносит пары (одну пару с подгруппами) в слот и подбирает кабинет в корпусе дня группы.
     *
     * @param  array<int, array<string, mixed>>  $unit
     * @param  array<int, array<string, mixed>>  $state
     * @param  array<int, int>  $ignoreIds  пары, которые тоже уходят из целевого слота (обмен)
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, array{level: string, text: string}>}|null
     */
    private function relocate(array $unit, string $date, int $slot, array $state, array $ignoreIds): ?array
    {
        $unitIds = array_column($unit, 'id');
        $groupId = (int) $unit[0]['group_id'];

        // Корпус дня группы в целевой день (по очным парам, кроме переносимых).
        $dayBuilding = null;
        foreach ($state as $l) {
            if ((int) $l['group_id'] === $groupId && $l['date'] === $date && ! in_array($l['id'], $unitIds, true) && ! in_array($l['id'], $ignoreIds, true)
                && ! $l['is_distance'] && $l['room_id'] && ! $this->isSportRoom((int) $l['room_id'])) {
                $dayBuilding = (int) $l['building_id'];
                break;
            }
        }

        $operations = [];
        $messages = [];
        $taken = [];
        foreach ($unit as $l) {
            $attrs = ['date' => $date, 'lesson_number' => $slot];
            $roomId = $l['room_id'] ? (int) $l['room_id'] : null;
            if (! $l['is_distance'] && $roomId) {
                $building = $dayBuilding ?? (int) ($this->rooms[$roomId]->building_id ?? $l['building_id']);
                $newRoom = $this->pickRoom($l, $building, $date, $slot, $state, array_merge($unitIds, $ignoreIds), $taken);
                if ($newRoom === null) {
                    return null;
                }
                $taken[] = $newRoom;
                if ($newRoom !== $roomId) {
                    $messages[] = ['level' => 'info', 'text' => 'Кабинет: '.$this->roomLabel($roomId).' → '.$this->roomLabel($newRoom)];
                }
                $attrs['room_id'] = $newRoom;
                $attrs['building_id'] = (int) $this->rooms[$newRoom]->building_id;
            }
            $state[$l['id']] = array_merge($state[$l['id']], $attrs);
            $operations[] = ['id' => $l['id'], 'attributes' => $attrs];
        }

        return [$state, $operations, $messages];
    }

    /**
     * Кабинет для пары в слоте: текущий, если свободен и в нужном корпусе; иначе кабинет группы
     * 1 курса на этот день; иначе кабинет преподавателя; иначе любой свободный в корпусе.
     *
     * @param  array<string, mixed>  $lesson
     * @param  array<int, array<string, mixed>>  $state
     * @param  array<int, int>  $ignoreIds
     * @param  array<int, int>  $taken
     */
    private function pickRoom(array $lesson, int $buildingId, string $date, int $slot, array $state, array $ignoreIds, array $taken): ?int
    {
        $busy = $taken;
        foreach ($state as $l) {
            if ($l['date'] === $date && (int) $l['lesson_number'] === $slot && $l['room_id'] && ! in_array($l['id'], $ignoreIds, true)) {
                $busy[] = (int) $l['room_id'];
            }
        }
        $free = fn (int $roomId): bool => isset($this->rooms[$roomId]) && (int) $this->rooms[$roomId]->building_id === $buildingId
            && $this->rooms[$roomId]->is_active && ! in_array($roomId, $busy, true) && ! isset($this->publishedBusy["r|{$roomId}|{$date}|{$slot}"])
            && ! $this->isSportRoom($roomId);

        $candidates = [(int) $lesson['room_id']];
        if (in_array((int) $lesson['group_id'], $this->homeGroups, true) && ! $lesson['is_parallel_secondary']) {
            foreach ($state as $l) {
                if ((int) $l['group_id'] === (int) $lesson['group_id'] && $l['date'] === $date && $l['room_id'] && ! $l['is_parallel_secondary']
                    && ! in_array($l['id'], $ignoreIds, true) && ! $this->isSportRoom((int) $l['room_id'])) {
                    array_unshift($candidates, (int) $l['room_id']);
                    break;
                }
            }
        }
        // Кабинеты преподавателя (по приоритету) — раньше текущего; кабинет 1 курса — раньше всех.
        $own = $this->teacherRooms[(int) $lesson['teacher_id']] ?? [];
        asort($own);
        $home = count($candidates) > 1 ? [array_shift($candidates)] : [];
        $candidates = array_merge($home, array_keys($own), $candidates, array_keys($this->rooms));

        foreach (array_unique($candidates) as $roomId) {
            if ($free((int) $roomId)) {
                return (int) $roomId;
            }
        }

        return null;
    }

    // ── Проверка правил ─────────────────────────────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $state
     * @param  array<int, array{level: string, text: string}>  $messages
     * @param  array<int, array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
    private function evaluate(array $state, string $action, string $title, array $messages, array $operations): array
    {
        $version = ScheduleVersion::find($this->versionId);
        foreach ($operations as $operation) {
            $targetDate = $operation['attributes']['date'] ?? null;
            if ($targetDate && $version && (($version->date_from && Carbon::parse($targetDate)->lt($version->date_from))
                || ($version->date_to && Carbon::parse($targetDate)->gt($version->date_to)))) {
                return $this->result('bad', $action, $title, [['level' => 'bad', 'text' => 'Дата вне периода версии расписания']], []);
            }
        }

        // Автодоработка генерации не двигает пары шаблона недели (можно только сменить кабинет).
        if (self::$protectPinned) {
            foreach ($operations as $op) {
                if (! empty($this->lessons[$op['id']]['is_pinned']) && array_diff(array_keys($op['attributes'] ?? ['delete' => true]), ['room_id', 'building_id'])) {
                    return $this->result('bad', $action, $title, [['level' => 'bad', 'text' => 'Пара из шаблона недели — её место задал диспетчер']], []);
                }
            }
        }

        // Затронутые группы/преподаватели/даты — до и после изменения.
        $groups = [];
        $teachers = [];
        $dates = [];
        foreach ($operations as $op) {
            foreach (array_filter([$this->lessons[$op['id']] ?? null, $state[$op['id']] ?? null]) as $l) {
                $groups[(int) $l['group_id']] = true;
                if ($l['teacher_id']) {
                    $teachers[(int) $l['teacher_id']] = true;
                }
                $dates[$l['date']] = true;
            }
        }

        $before = $this->issues($this->lessons, array_keys($groups), array_keys($teachers), array_keys($dates));
        $after = $this->issues($state, array_keys($groups), array_keys($teachers), array_keys($dates));

        $status = 'ok';
        foreach ($after as $key => $issue) {
            if (! isset($before[$key])) {
                $messages[] = ['level' => $issue['level'], 'text' => $issue['text'], 'key' => (string) $key];
                if ($issue['level'] === 'bad') {
                    $status = 'bad';
                } elseif ($status === 'ok') {
                    $status = 'warn';
                }
            }
        }
        foreach ($before as $key => $issue) {
            if (! isset($after[$key])) {
                $messages[] = ['level' => 'good', 'text' => 'Исправится: '.$issue['text'], 'key' => (string) $key, 'was' => $issue['level']];
            }
        }

        return $this->result($status, $action, $title, $messages, $operations);
    }

    /**
     * Нарушения правил для групп и преподавателей в указанные даты.
     *
     * @param  array<int, array<string, mixed>>  $state
     * @param  array<int, int>  $groupIds
     * @param  array<int, int>  $teacherIds
     * @param  array<int, string>  $dates
     * @return array<string, array{level: string, text: string}>
     */
    private function issues(array $state, array $groupIds, array $teacherIds, array $dates): array
    {
        $issues = [];
        $byGroupDay = [];
        $byTeacherDay = [];
        $byRoomSlot = [];
        $teacherWeek = [];
        foreach ($state as $l) {
            if ($l['status'] === 'cancelled') {
                continue;
            }
            if (in_array((int) $l['group_id'], $groupIds, true) && in_array($l['date'], $dates, true)) {
                $byGroupDay[$l['group_id'].'|'.$l['date']][] = $l;
            }
            if ($l['teacher_id'] && in_array((int) $l['teacher_id'], $teacherIds, true)) {
                $teacherWeek[(int) $l['teacher_id']] = ($teacherWeek[(int) $l['teacher_id']] ?? 0) + 1;
                if (in_array($l['date'], $dates, true)) {
                    $byTeacherDay[$l['teacher_id'].'|'.$l['date']][] = $l;
                }
            }
            if ($l['room_id'] && in_array($l['date'], $dates, true)) {
                $byRoomSlot[$l['room_id'].'|'.$l['date'].'|'.$l['lesson_number']][] = $l;
            }
        }

        $minPairs = max(1, $this->rules->intParam('group_min_lessons', 'min', 3));
        $maxPairs = $this->rules->intParam('pairs_per_day', 'max', 5) ?: 5;
        $checkDays = array_map('intval', $this->rules->arrayParam('min_lessons_check_weekdays', 'days', [1, 2, 3, 4, 5]));

        foreach ($byGroupDay as $key => $day) {
            [$groupId, $date] = explode('|', $key);
            $group = $this->group((int) $groupId);
            $name = $group?->name ?? '';
            $dow = SchoolCalendar::weekday($date);
            $d = self::DAY_NAMES[$dow].' '.Carbon::parse($date)->format('d.m');
            if ($this->onPractice((int) $groupId, $date)) {
                $theory = array_filter($day, fn ($l) => ! $this->isMarker($l) && $l['category'] !== 'practice');
                if ($theory) {
                    $issues["gpractice|$key"] = ['level' => 'bad', 'text' => "У {$name} теория в день практики ({$d})", 'lessons' => array_column($theory, 'id')];
                }

                continue;
            }
            if (collect($day)->contains(fn ($l) => $this->isMarker($l))) {
                continue;
            }
            $main = array_filter($day, fn ($l) => ! $l['is_parallel_secondary']);
            $slots = array_values(array_unique(array_map(fn ($l) => (int) $l['lesson_number'], $day)));
            sort($slots);
            $ids = fn (?int $slot = null): array => array_values(array_map(fn ($l) => $l['id'], array_filter($day, fn ($l) => $slot === null || (int) $l['lesson_number'] === $slot)));

            $countBySlot = array_count_values(array_map(fn ($l) => (int) $l['lesson_number'], $main));
            foreach ($countBySlot as $slot => $count) {
                if ($count > 1) {
                    $issues["g2|$key|$slot"] = ['level' => 'bad', 'text' => "У {$name} две пары одновременно ({$d}, {$slot} пара)", 'lessons' => $ids($slot)];
                }
            }
            $allowed = $group ? $this->groupAllowedSlots($group, $dow) : [];
            $working = $group ? $this->groupWorkingDays($group) : [];
            foreach ($slots as $slot) {
                if (($working && ! in_array($dow, $working, true)) || ($allowed && ! in_array($slot, $allowed, true))) {
                    $issues["gs|$key|$slot"] = ['level' => 'bad', 'text' => "{$name}: {$slot} пара в {$d} не по графику группы (смена)", 'lessons' => $ids($slot)];
                }
            }
            if (count($slots) > 1 && end($slots) - $slots[0] + 1 > count($slots)) {
                $gaps = array_values(array_diff(range($slots[0], end($slots)), $slots));
                $issues["gw|$key"] = ['level' => 'bad', 'text' => "У {$name} окно на ".$this->pairsLabel($gaps)." ({$d})", 'lessons' => $ids(), 'cells' => array_map(fn ($n) => "{$groupId}|{$date}|{$n}", $gaps)];
            }
            if (count($slots) > 0 && count($slots) < $minPairs && in_array($dow, $checkDays, true) && ! $this->onPractice((int) $groupId, $date)) {
                $issues["gm|$key"] = ['level' => 'bad', 'text' => "У {$name} в {$d} меньше {$minPairs} пар (".count($slots).')', 'lessons' => $ids()];
            }
            if (count($slots) > $maxPairs) {
                $issues["gx|$key"] = ['level' => 'bad', 'text' => "У {$name} в {$d} больше {$maxPairs} пар", 'lessons' => $ids()];
            }
            $firstDistance = null;
            foreach ($day as $l) {
                if ($l['is_distance']) {
                    $firstDistance = min($firstDistance ?? 99, (int) $l['lesson_number']);
                }
            }
            if ($firstDistance !== null && collect($day)->contains(fn ($l) => ! $l['is_distance'] && (int) $l['lesson_number'] > $firstDistance)) {
                $issues["gd|$key"] = ['level' => 'bad', 'text' => "У {$name} очная пара после «д/о» ({$d})", 'lessons' => $ids()];
            }
            $college = array_filter($day, fn ($l) => ! $l['is_distance'] && $l['room_id'] && ! $this->isSportRoom((int) $l['room_id']));
            $buildings = array_unique(array_map(fn ($l) => (int) $l['building_id'], $college));
            if (count($buildings) > 1) {
                $issues["gb|$key"] = ['level' => 'bad', 'text' => "{$name} в {$d} в разных корпусах", 'lessons' => $ids()];
            }
            $allowedBuildings = $this->groupBuildings[(int) $groupId] ?? [];
            foreach ($buildings as $b) {
                if ($allowedBuildings && ! in_array($b, $allowedBuildings, true)) {
                    $issues["gB|$key|$b"] = ['level' => 'bad', 'text' => "{$name}: корпус не разрешён группе ({$d})", 'lessons' => $ids()];
                }
            }
            if (in_array((int) $groupId, $this->homeGroups, true)) {
                $homeRooms = array_unique(array_map(fn ($l) => (int) $l['room_id'], array_filter($college, fn ($l) => ! $l['is_parallel_secondary'] && $l['teacher_id'])));
                if (count($homeRooms) > 1) {
                    $issues["gh|$key"] = ['level' => 'bad', 'text' => "{$name} (1 курс) в {$d} в разных кабинетах", 'lessons' => $ids()];
                }
            }
            $pe = array_unique(array_map(fn ($l) => (int) $l['lesson_number'], array_filter($day, fn ($l) => $this->isPE($l))));
            if (count($pe) > 2) {
                $issues["gp|$key"] = ['level' => 'bad', 'text' => "У {$name} физкультура больше 2 пар ({$d})", 'lessons' => $ids()];
            }
            // Ограничения дисциплин (карточки дисциплин): дни и пары, не больше N в день, только сдвоенной.
            if ($this->rules->isEnabled('discipline_rules', $group)) {
                $level = $this->rules->severity('discipline_rules', $group) === 'soft' ? 'warn' : 'bad';
                $byDiscipline = [];
                foreach ($main as $l) {
                    if ($l['discipline_id']) {
                        $byDiscipline[(int) $l['discipline_id']][] = (int) $l['lesson_number'];
                    }
                }
                foreach ($byDiscipline as $disciplineId => $discSlots) {
                    foreach (DisciplineRuleBook::violations(DisciplineRuleBook::for(['id' => $disciplineId]), $dow, array_values(array_unique($discSlots))) as $i => $text) {
                        $issues["dr|$key|$disciplineId|$i"] = ['level' => $level, 'text' => "{$name}: {$text} ({$d})", 'lessons' => array_values(array_map(fn ($l) => $l['id'], array_filter($day, fn ($l) => (int) $l['discipline_id'] === $disciplineId)))];
                    }
                }
            }
        }

        foreach ($byTeacherDay as $key => $day) {
            [$teacherId, $date] = explode('|', $key);
            $teacher = $this->teacher((int) $teacherId);
            $name = $teacher?->short_name ?: ($teacher?->last_name ?? '');
            $d = self::DAY_NAMES[Carbon::parse($date)->dayOfWeekIso].' '.Carbon::parse($date)->format('d.m');
            $slots = array_map(fn ($l) => (int) $l['lesson_number'], $day);
            $ids = fn (?int $slot = null): array => array_values(array_map(fn ($l) => $l['id'], array_filter($day, fn ($l) => $slot === null || (int) $l['lesson_number'] === $slot)));
            foreach (array_count_values($slots) as $slot => $count) {
                if ($count > 1) {
                    $issues["t2|$key|$slot"] = ['level' => 'bad', 'text' => "{$name} занят: две пары одновременно ({$d}, {$slot} пара)", 'lessons' => $ids($slot)];
                }
                if (isset($this->publishedBusy["t|{$teacherId}|{$date}|{$slot}"])) {
                    $issues["tp|$key|$slot"] = ['level' => 'bad', 'text' => "{$name} занят в опубликованном расписании ({$d}, {$slot} пара)", 'lessons' => $ids($slot)];
                }
                if ($teacher && ! $this->teacherWorks($teacher, $date, (int) $slot)) {
                    $issues["ta|$key|$slot"] = ['level' => 'bad', 'text' => "{$name} не работает в {$d} на {$slot} паре", 'lessons' => $ids($slot)];
                } elseif ($teacher && $this->templateMode && ! $this->teacherAvailable($teacher, $date, (int) $slot)) {
                    $issues["tA|$key"] = ['level' => 'warn', 'text' => "{$name} отсутствует или на практике в {$d} в неделю проверки", 'lessons' => $ids()];
                }
            }
            // Пожелания преподавателя — предупреждение (генератор их обходит, но может нарушить).
            if ($teacher && ! empty($teacher->preferences) && $this->rules->isEnabled('teacher_preferences')) {
                $tDow = SchoolCalendar::weekday($date);
                foreach (array_unique($slots) as $slot) {
                    if ($teacher->preferencePenalty($tDow, (int) $slot) > 0) {
                        $issues["tP|$key|$slot"] = ['level' => 'warn', 'text' => "{$name}: пожелание не ставить в {$d} на {$slot} пару", 'lessons' => $ids((int) $slot)];
                    }
                }
            }
            if ($teacher && count(array_unique($slots)) > $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
                $issues["tx|$key"] = ['level' => 'bad', 'text' => "У {$name} больше ".$teacher->maxLessonsOn(SchoolCalendar::weekday($date))." пар в {$d}", 'lessons' => $ids()];
            }
            $college = array_filter($day, fn ($l) => ! $l['is_distance'] && $l['room_id'] && ! $this->isSportComplexRoom((int) $l['room_id']));
            $slotBuildings = [];
            foreach ($college as $l) {
                $slotBuildings[(int) $l['lesson_number']] = (int) $l['building_id'];
            }
            if (! $this->transfer->dayIsValid($slotBuildings)) {
                $issues["tb|$key"] = ['level' => 'bad', 'text' => "{$name} в {$d} в разных корпусах (переезд — только Титова ↔ Нестерова в обед)", 'lessons' => $ids()];
            }
            $allowed = $this->teacherBuildings[(int) $teacherId] ?? [];
            // «Корпус по дням»: в этот день — только корпуса дня (тогда и спорткомплекс не исключение).
            $dayRule = TeacherDayRules::hasDayBuildings((int) $teacherId, SchoolCalendar::weekday($date));
            if ($dayRule) {
                $allowed = TeacherDayRules::allowedBuildings((int) $teacherId, SchoolCalendar::weekday($date));
            }
            $checkBuildings = $dayRule
                ? array_map(fn ($l) => (int) $l['building_id'], array_filter($day, fn ($l) => ! $l['is_distance'] && $l['building_id']))
                : array_values($slotBuildings);
            foreach (array_unique($checkBuildings) as $b) {
                if ($allowed && ! in_array($b, $allowed, true) && ($dayRule || ! $this->isSportBuilding($b))) {
                    $issues["tB|$key|$b"] = ['level' => 'bad', 'text' => "{$name} ".($dayRule ? 'в этот день работает только в «'.implode('», «', array_map(fn ($id) => $this->buildingShort($id), $allowed)).'»' : 'не работает в этом корпусе')." ({$d})", 'lessons' => $ids()];
                }
            }
            // «д/о» одним блоком в начале или конце дня, не между очными парами.
            $modeBySlot = [];
            foreach ($day as $l) {
                $modeBySlot[(int) $l['lesson_number']] = ($modeBySlot[(int) $l['lesson_number']] ?? false) || ! $l['is_distance'];
            }
            ksort($modeBySlot);
            if (TeacherDistanceBlockFixer::segments(array_values($modeBySlot)) > 2) {
                $issues["tm|$key"] = ['level' => 'bad', 'text' => "У {$name} «д/о» между очными парами ({$d})", 'lessons' => $ids()];
            }
            $pairsToday = count(array_unique($slots));
            if ($pairsToday === 1 && ($teacherWeek[(int) $teacherId] ?? 0) <= 1) {
                // Одна пара за всю неделю — правило «не меньше 2 пар в день» не выполнить.
                $issues["t0|$key"] = ['level' => 'warn', 'text' => "У {$name} одна пара за неделю ({$d})", 'lessons' => $ids()];
            } elseif ($pairsToday === 1) {
                // Даже «д/о»: у преподавателя в рабочий день не меньше 2 пар.
                $issues["t0|$key"] = ['level' => 'bad', 'text' => "У {$name} одна пара за день ({$d})", 'lessons' => $ids()];
            } elseif (count($college) === 1 && $this->rules->isEnabled('teacher_min_college_pairs')) {
                $issues["t1|$key"] = ['level' => 'warn', 'text' => "{$name} едет в колледж ради одной пары ({$d})", 'lessons' => $ids()];
            }
            $sorted = array_values(array_unique($slots));
            sort($sorted);
            if (count($sorted) > 1 && end($sorted) - $sorted[0] + 1 > count($sorted)) {
                $gaps = array_values(array_diff(range($sorted[0], end($sorted)), $sorted));
                // Окон у преподавателя быть не должно (как и у групп).
                $issues["tw|$key"] = ['level' => 'bad', 'text' => "У {$name} окно на ".$this->pairsLabel($gaps)." ({$d})", 'lessons' => $ids()];
            }
        }
        foreach ($groupIds as $groupId) {
            $weekSlots = [];
            foreach ($state as $l) {
                if ((int) $l['group_id'] === (int) $groupId && $l['status'] !== 'cancelled' && ! $l['is_parallel_secondary'] && ! $this->isMarker($l)) {
                    $weekSlots[$l['date'].'|'.$l['lesson_number']] = true;
                }
            }
            $cap = $this->group((int) $groupId)?->getWeeklyPairs() ?? 18;
            if (count($weekSlots) > $cap) {
                $issues["gW|$groupId"] = ['level' => 'warn', 'text' => ($this->group((int) $groupId)?->name ?? '').': больше '.($cap * 2).' ч в неделю ('.(count($weekSlots) * 2).' ч)', 'lessons' => []];
            }
        }
        foreach ($teacherWeek as $teacherId => $pairs) {
            $teacher = $this->teacher($teacherId);
            $max = (int) ($teacher?->max_hours_per_week ?: 0);
            if ($max > 0 && $pairs * 2 > $max) {
                // Для ручной правки — предупреждение: диспетчер может сознательно перегрузить
                // преподавателя (генератор этот лимит не нарушает).
                $issues["tH|$teacherId"] = ['level' => 'warn', 'text' => ($teacher?->short_name ?? '')." больше {$max} ч в неделю (".($pairs * 2).' ч)'];
            }
        }

        foreach ($byRoomSlot as $key => $slotLessons) {
            [$roomId, $date, $slot] = explode('|', $key);
            if (count($slotLessons) > 1 && ! $this->isSportRoom((int) $roomId)) {
                $issues["r2|$key"] = ['level' => 'bad', 'text' => 'Кабинет '.$this->roomLabel((int) $roomId)." занят ({$slot} пара)", 'lessons' => array_column($slotLessons, 'id')];
            }
            if (isset($this->publishedBusy["r|{$roomId}|{$date}|{$slot}"])) {
                $issues["rp|$key"] = ['level' => 'bad', 'text' => 'Кабинет '.$this->roomLabel((int) $roomId).' занят в опубликованном расписании', 'lessons' => array_column($slotLessons, 'id')];
            }
        }

        return $issues;
    }

    // ── Загрузка данных ──────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function load(int $lessonId): array
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        $weekStart = Carbon::parse($lesson->date)->startOfWeek()->format('Y-m-d');
        if ($this->versionId !== (int) $lesson->version_id || $this->weekStart !== $weekStart || ! isset($this->lessons[$lessonId])) {
            $this->loadWeek((int) $lesson->version_id, $weekStart);
        }

        return $this->lessons[$lessonId];
    }

    private function loadWeek(int $versionId, string $weekStart): void
    {
        $this->versionId = $versionId;
        $this->weekStart = $weekStart;
        $weekEnd = Carbon::parse($weekStart)->addDays(6)->format('Y-m-d');

        $this->rooms = Room::with('roomType', 'building')->get()->keyBy('id')->all();
        $this->lessons = ScheduleLesson::with('discipline')->where('version_id', $this->versionId)
            ->whereDate('date', '>=', $weekStart)->whereDate('date', '<=', $weekEnd)
            ->where('is_service_marker', false)
            ->where('status', '!=', 'cancelled')->get()
            ->mapWithKeys(fn (ScheduleLesson $l) => [(int) $l->id => [
                'id' => (int) $l->id, 'group_id' => (int) $l->group_id, 'teacher_id' => $l->teacher_id ? (int) $l->teacher_id : null,
                'room_id' => $l->room_id ? (int) $l->room_id : null, 'building_id' => $l->building_id ? (int) $l->building_id : null,
                'date' => Carbon::parse($l->date)->format('Y-m-d'), 'lesson_number' => (int) $l->lesson_number,
                'discipline_id' => $l->discipline_id ? (int) $l->discipline_id : null, 'category' => $l->discipline?->category,
                'is_distance' => (bool) $l->is_distance, 'is_parallel_secondary' => (bool) $l->is_parallel_secondary, 'status' => (string) $l->status,
                'is_pinned' => (bool) $l->is_pinned,
            ]])->all();

        $groupIds = array_unique(array_column($this->lessons, 'group_id'));
        $this->publishedBusy = [];
        $published = ScheduleLesson::whereIn('version_id', ScheduleVersion::where('status', 'published')->where('id', '!=', $this->versionId)->select('id'))
            ->whereNotIn('group_id', $groupIds)->whereDate('date', '>=', $weekStart)->whereDate('date', '<=', $weekEnd)
            ->where('status', '!=', 'cancelled')->get(['teacher_id', 'room_id', 'date', 'lesson_number']);
        foreach ($published as $p) {
            $date = Carbon::parse($p->date)->format('Y-m-d');
            if ($p->teacher_id) {
                $this->publishedBusy["t|{$p->teacher_id}|{$date}|{$p->lesson_number}"] = true;
            }
            if ($p->room_id) {
                $this->publishedBusy["r|{$p->room_id}|{$date}|{$p->lesson_number}"] = true;
            }
        }

        $this->groupBuildings = [];
        foreach (GroupBuilding::all() as $gb) {
            $this->groupBuildings[(int) $gb->group_id][] = (int) $gb->building_id;
        }
        $this->teacherBuildings = [];
        foreach (TeacherBuilding::all() as $tb) {
            $this->teacherBuildings[(int) $tb->teacher_id][] = (int) $tb->building_id;
        }
        $this->teacherRooms = [];
        foreach (TeacherRoom::all() as $tr) {
            $this->teacherRooms[(int) $tr->teacher_id][(int) $tr->room_id] = (int) ($tr->priority ?: 1);
        }
        $this->homeGroups = $this->homeRooms->groupIds();
        $this->rules->load();
    }

    // ── Кэш проверок (одна загрузка недели — много вариантов) ─────────────

    /** @var array<string, bool> */
    private array $availableCache = [];

    /** @var array<string, array<int, int>> */
    private array $groupSlotsCache = [];

    private function teacherAvailable(Teacher $teacher, string $date, int $slot): bool
    {
        return $this->availableCache[$teacher->id.'|'.$date.'|'.$slot] ??= $teacher->isAvailableOn($date, $slot);
    }

    /** По графику (шаблон недели — без дат) или с учётом дат (неделя версии). */
    private function teacherWorks(Teacher $teacher, string $date, int $slot): bool
    {
        return $this->templateMode
            ? ($this->availableCache['w|'.$teacher->id.'|'.Carbon::parse($date)->dayOfWeekIso.'|'.$slot] ??= $teacher->isScheduledToWork(Carbon::parse($date)->dayOfWeekIso, $slot))
            : $this->teacherAvailable($teacher, $date, $slot);
    }

    /** @return array<int, int> */
    private function groupAllowedSlots(Group $group, int $dow): array
    {
        return $this->groupSlotsCache[$group->id.'|'.$dow] ??= array_map('intval', $group->getAllowedLessonNumbersForDay($dow));
    }

    /** @return array<int, int> */
    private function groupWorkingDays(Group $group): array
    {
        return $this->groupSlotsCache[$group->id.'|days'] ??= array_map('intval', $group->getWorkingDays());
    }

    // ── Шаблон недели: та же проверка правил без версии и дат ──────────────

    private bool $templateMode = false;

    /**
     * Загружает пары шаблона недели как неделю $weekStart (день недели → дата этой недели).
     *
     * @param  array<int, array<string, mixed>>  $rows  id, group_id, day_of_week, lesson_number, subgroup_id, discipline_id, teacher_id, room_id, building_id, category
     */
    public function loadTemplate(array $rows, string $weekStart): void
    {
        $this->templateMode = true;
        $this->versionId = 0;
        $this->weekStart = Carbon::parse($weekStart)->startOfWeek()->format('Y-m-d');
        $this->rooms = Room::with('roomType', 'building')->get()->keyBy('id')->all();
        $this->publishedBusy = [];
        $this->lessons = [];
        $seen = [];
        foreach ($rows as $row) {
            $lesson = $this->templateLesson($row);
            $slotKey = $lesson['group_id'].'|'.$lesson['date'].'|'.$lesson['lesson_number'];
            $lesson['is_parallel_secondary'] = isset($seen[$slotKey]);
            $seen[$slotKey] = true;
            $this->lessons[(int) $row['id']] = $lesson;
        }
        $this->groupBuildings = [];
        foreach (GroupBuilding::all() as $gb) {
            $this->groupBuildings[(int) $gb->group_id][] = (int) $gb->building_id;
        }
        $this->teacherBuildings = [];
        foreach (TeacherBuilding::all() as $tb) {
            $this->teacherBuildings[(int) $tb->teacher_id][] = (int) $tb->building_id;
        }
        $this->teacherRooms = [];
        foreach (TeacherRoom::all() as $tr) {
            $this->teacherRooms[(int) $tr->teacher_id][(int) $tr->room_id] = (int) ($tr->priority ?: 1);
        }
        $this->homeGroups = $this->homeRooms->groupIds();
        $this->rules->load();
        $this->templateIndex = [];
        foreach ($this->lessons as $id => $l) {
            $this->templateIndex['g'.$l['group_id']][] = $id;
            if ($l['teacher_id']) {
                $this->templateIndex['t'.$l['teacher_id']][] = $id;
            }
            if ($l['room_id']) {
                $this->templateIndex['d'.$l['date']][] = $id;
            }
        }
    }

    /** @var array<string, array<int, int>> индекс пар шаблона: 'g'.группа, 't'.преподаватель, 'd'.дата (с кабинетом) → id */
    private array $templateIndex = [];

    /**
     * Пара шаблона в формате недели планировщика.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function templateLesson(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? -1), 'group_id' => (int) $row['group_id'],
            'teacher_id' => ! empty($row['teacher_id']) ? (int) $row['teacher_id'] : null,
            'room_id' => ! empty($row['room_id']) ? (int) $row['room_id'] : null,
            'building_id' => ! empty($row['building_id']) ? (int) $row['building_id'] : null,
            'date' => Carbon::parse($this->weekStart)->addDays((int) $row['day_of_week'] - 1)->format('Y-m-d'),
            'lesson_number' => (int) $row['lesson_number'], 'discipline_id' => (int) $row['discipline_id'],
            'category' => $row['category'] ?? null, 'is_distance' => false,
            'is_parallel_secondary' => (bool) ($row['is_parallel_secondary'] ?? false), 'status' => 'draft', 'is_pinned' => true,
        ];
    }

    /**
     * Что будет, если добавить в шаблон пары $newRows (одна ячейка; у ин. языка — по подгруппам):
     * статус ok / warn / bad и сообщения — новые нарушения и то, что исправится.
     *
     * @param  array<int, array<string, mixed>>  $newRows
     * @return array{status: string, messages: array<int, array<string, mixed>>}
     */
    public function templateEvaluate(array $newRows): array
    {
        $after = $this->lessons;
        $groups = [];
        $teachers = [];
        $dates = [];
        foreach (array_values($newRows) as $i => $row) {
            $lesson = $this->templateLesson(['id' => -1 - $i] + $row);
            $lesson['is_parallel_secondary'] = $i > 0;
            $after[-1 - $i] = $lesson;
            $groups[$lesson['group_id']] = true;
            if ($lesson['teacher_id']) {
                $teachers[$lesson['teacher_id']] = true;
            }
            $dates[$lesson['date']] = true;
        }
        // Только то, что касается этой ячейки: группа, её преподаватели, кабинеты дня.
        $ids = [];
        foreach (array_keys($groups) as $g) {
            $ids = array_merge($ids, $this->templateIndex['g'.$g] ?? []);
        }
        foreach (array_keys($teachers) as $t) {
            $ids = array_merge($ids, $this->templateIndex['t'.$t] ?? []);
        }
        foreach (array_keys($dates) as $d) {
            $ids = array_merge($ids, $this->templateIndex['d'.$d] ?? []);
        }
        $beforeState = array_intersect_key($this->lessons, array_flip($ids));
        $afterState = $beforeState;
        foreach ($after as $id => $l) {
            if ($id < 0) {
                $afterState[$id] = $l;
            }
        }
        $args = [array_keys($groups), array_keys($teachers), array_keys($dates)];
        // «Одна пара за день» у отдельной ячейки не показываем — следующая пара или генератор это исправят.
        $cellOnly = fn (array $issues): array => array_filter($issues, fn ($k) => ! str_starts_with((string) $k, 't0|'), ARRAY_FILTER_USE_KEY);
        $before = $cellOnly($this->templateAdjust($this->issues($beforeState, ...$args), $beforeState));
        $afterIssues = $cellOnly($this->templateAdjust($this->issues($afterState, ...$args), $afterState));

        $status = 'ok';
        $messages = [];
        foreach ($afterIssues as $key => $issue) {
            if (! isset($before[$key])) {
                $messages[] = ['level' => $issue['level'], 'text' => $issue['text'], 'key' => (string) $key];
                $status = $issue['level'] === 'bad' ? 'bad' : ($status === 'ok' ? 'warn' : $status);
            }
        }
        foreach ($before as $key => $issue) {
            if (! isset($afterIssues[$key])) {
                $messages[] = ['level' => 'good', 'text' => 'Исправится: '.$issue['text'], 'key' => (string) $key];
            }
        }

        return ['status' => $status, 'messages' => $messages];
    }

    /**
     * Все нарушения шаблона: ключ → уровень, текст, id пар шаблона.
     *
     * @return array<string, array<string, mixed>>
     */
    public function templateIssues(): array
    {
        $groups = array_values(array_unique(array_map(fn ($l) => (int) $l['group_id'], $this->lessons)));
        $teachers = array_values(array_unique(array_filter(array_map(fn ($l) => (int) $l['teacher_id'], $this->lessons))));
        $dates = array_values(array_unique(array_column($this->lessons, 'date')));

        return $this->templateAdjust($this->issues($this->lessons, $groups, $teachers, $dates), $this->lessons);
    }

    /**
     * Кабинет для пары шаблона в корпусе: кабинет 1 курса на день, кабинеты преподавателя, свободный.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, int>  $taken
     */
    public function templatePickRoom(array $row, int $buildingId, array $taken = []): ?int
    {
        $lesson = $this->templateLesson(['id' => -99, 'room_id' => null] + $row);
        $lesson['room_id'] = 0;

        return $this->pickRoom($lesson, $buildingId, $lesson['date'], (int) $lesson['lesson_number'], $this->lessons, [], $taken);
    }

    /**
     * Шаблон — только часть недели: остальное поставит генератор. «Меньше 3 пар у группы» и
     * «ради одной пары» не считаются; окна и одна пара за день — предупреждения (генератор может
     * дополнить).
     *
     * @param  array<string, array<string, mixed>>  $issues
     * @param  array<int, array<string, mixed>>  $state
     * @return array<string, array<string, mixed>>
     */
    private function templateAdjust(array $issues, array $state): array
    {
        foreach ($issues as $key => $issue) {
            $prefix = explode('|', (string) $key)[0];
            if (in_array($prefix, ['gm', 't1'], true)) {
                unset($issues[$key]);

                continue;
            }
            if (in_array($prefix, ['gw', 'tw', 't0'], true)) {
                $issues[$key]['level'] = 'warn';
                $issues[$key]['text'] .= ' — генератор может дополнить';
            }
            // Физкультура: две группы у преподавателя на одной паре — чередуются «через неделю»
            // (генератор ставит ту, что сильнее отстаёт по часам). Три и больше — не успеет.
            if ($prefix === 't2') {
                $lessons = array_values(array_filter(array_map(fn ($id) => $state[$id] ?? null, $issue['lessons'] ?? [])));
                $groups = array_values(array_unique(array_map(fn ($l) => (int) $l['group_id'], $lessons)));
                $allPe = $lessons && collect($lessons)->every(fn ($l) => ($l['category'] ?? null) === 'pe');
                if ($allPe && count($groups) === 2) {
                    $names = implode(' и ', array_map(fn ($g) => $this->group($g)?->name ?? '', $groups));
                    $issues[$key]['level'] = 'warn';
                    $issues[$key]['text'] = 'Физкультура через неделю: '.$names.' у одного преподавателя на одной паре — будут чередоваться';
                } elseif ($allPe && count($groups) > 2) {
                    $issues[$key]['text'] = 'Физкультура: у преподавателя '.count($groups).' группы на одной паре — не успеет (максимум 2, через неделю)';
                }
            }
        }

        return $issues;
    }

    // ── Вспомогательные ─────────────────────────────────────────────────

    /**
     * Пара вместе с подгруппами того же слота (ин. язык — две пары в одной карточке).
     *
     * @param  array<string, mixed>  $lesson
     * @return array<int, array<string, mixed>>
     */
    private function unitOf(array $lesson): array
    {
        return array_values(array_filter($this->lessons, fn ($l) => (int) $l['group_id'] === (int) $lesson['group_id']
            && $l['date'] === $lesson['date'] && (int) $l['lesson_number'] === (int) $lesson['lesson_number']
            && (int) $l['discipline_id'] === (int) $lesson['discipline_id']));
    }

    /**
     * @param  array<int, array{level: string, text: string}>  $messages
     * @param  array<int, array<string, mixed>>  $operations
     * @return array{status: string, action: string, title: string, messages: array<int, array{level: string, text: string}>, operations: array<int, array<string, mixed>>}
     */
    private function result(string $status, string $action, string $title, array $messages, array $operations): array
    {
        return compact('status', 'action', 'title', 'messages', 'operations');
    }

    /**
     * @param  array<int, array<string, mixed>>  $options
     * @return array<int, array<string, mixed>>
     */
    private function sortOptions(array $options): array
    {
        usort($options, fn ($a, $b) => [$this->statusRank($a['status']), count($a['messages'])] <=> [$this->statusRank($b['status']), count($b['messages'])]);

        return array_map(function (array $o) {
            unset($o['operations']);

            return $o;
        }, $options);
    }

    /**
     * «3 паре», «3–4 паре», «3 и 5 парах».
     *
     * @param  array<int, int>  $slots
     */
    /** «1 пара», «2 пары», «5 пар». */
    private function pairsCount(int $n): string
    {
        $mod10 = $n % 10;
        $mod100 = $n % 100;
        $word = ($mod10 === 1 && $mod100 !== 11) ? 'пара' : (($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) ? 'пары' : 'пар');

        return "{$n} {$word}";
    }

    private function cellOrder(string $key): string
    {
        [$group, $date, $slot] = explode('|', $key);

        return $date.str_pad($slot, 2, '0', STR_PAD_LEFT).str_pad($group, 6, '0', STR_PAD_LEFT);
    }

    private function pairsLabel(array $slots): string
    {
        sort($slots);
        if (count($slots) === 1) {
            return $slots[0].' паре';
        }
        if (end($slots) - $slots[0] + 1 === count($slots)) {
            return $slots[0].'–'.end($slots).' паре';
        }

        return implode(', ', array_slice($slots, 0, -1)).' и '.end($slots).' парах';
    }

    private function statusRank(string $status): int
    {
        return ['ok' => 0, 'warn' => 1, 'bad' => 2][$status] ?? 3;
    }

    /** @param array<string, mixed> $l */
    private function isPE(array $l): bool
    {
        return $l['category'] === 'pe';
    }

    /** @param array<string, mixed> $l */
    private function isMarker(array $l): bool
    {
        return ! $l['teacher_id'] && ! $l['room_id'];
    }

    private function isSportRoom(int $roomId): bool
    {
        $type = ($this->rooms[$roomId] ?? null)?->roomType;

        return (bool) $type?->is_sport_complex || str_contains(mb_strtolower((string) $type?->name), 'спорт');
    }

    private function isSportComplexRoom(int $roomId): bool
    {
        return (bool) (($this->rooms[$roomId] ?? null)?->roomType?->is_sport_complex);
    }

    private function isSportBuilding(int $buildingId): bool
    {
        foreach ($this->rooms as $room) {
            if ((int) $room->building_id === $buildingId && ! $this->isSportComplexRoom((int) $room->id)) {
                return false;
            }
        }

        return true;
    }

    private function onPractice(int $groupId, string $date): bool
    {
        return $this->practiceCache["$groupId|$date"] ??= (bool) $this->group($groupId)?->isOnPractice(Carbon::parse($date));
    }

    /** @var array<int, string> */
    private array $buildingShortCache = [];

    private function buildingShort(int $id): string
    {
        return $this->buildingShortCache[$id] ??= (string) (Building::whereKey($id)->value('short_name') ?: Building::whereKey($id)->value('name'));
    }

    private function group(int $id): ?Group
    {
        return array_key_exists($id, $this->groups) ? $this->groups[$id] : ($this->groups[$id] = Group::find($id));
    }

    private function teacher(int $id): ?Teacher
    {
        return array_key_exists($id, $this->teachers) ? $this->teachers[$id] : ($this->teachers[$id] = Teacher::find($id));
    }

    private function teacherName(int $id): string
    {
        $t = $this->teacher($id);

        return $t ? ($t->short_name ?: $t->last_name) : '—';
    }

    private function disciplineName(int $id): string
    {
        return CurriculumDiscipline::find($id)?->display_short_name ?? '—';
    }

    public function roomLabel(int $roomId): string
    {
        $room = $this->rooms[$roomId] ?? Room::with('building')->find($roomId);
        if (! $room) {
            return '—';
        }
        $building = $room->building?->short_name ?: $room->building?->name;

        return trim('каб.'.$room->number.' '.$building);
    }
}
