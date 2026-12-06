<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\BellSchedule;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPractice;
use App\Models\Department;
use App\Models\Group;
use App\Models\Holiday;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Vacation;
use App\Services\Schedule\LessonExplainer;
use App\Services\Schedule\MovePlanner;
use App\Services\Schedule\PracticeDayPlanner;
use App\Services\Schedule\ScheduleMutationService;
use App\Services\Schedule\WeekTemplateService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Все группы»: полотно как в шаблоне недели (группа × пары, Пн–Сб) — только просмотр, с фильтрами и поиском.
 * ?print=1 — прежний бумажный вид для печати (все группы таблицами по кафедрам).
 */
class AllGroupsSchedule extends Component
{
    use AuthorizesRequests;

    public ?int $versionId = null;

    #[Url(as: 'week')]
    public string $weekStart = '';

    /** Бумажный вид для печати. */
    #[Url(as: 'print')]
    public bool $printMode = false;

    /*
     * Данные расписания считаются на сервере при каждой отрисовке и не входят
     * в состояние Livewire (иначе мегабайты пар гоняются через браузер при каждом клике).
     */
    protected array $scheduleData = [];

    protected array $vacationData = [];

    protected array $practiceData = [];

    protected bool $dataLoaded = false;

    public function mount(?string $version = null): void
    {
        $this->authorize('viewAny', ScheduleVersion::class);
        if ($version !== null) {
            $this->versionId = (int) $version;
        }
        if ($this->versionId === null) {
            $latest = ScheduleVersion::latest()->first();
            $this->versionId = $latest?->id;
        }
        if ($this->weekStart === '') {
            if ($this->versionId !== null) {
                $ver = ScheduleVersion::find($this->versionId);
                if ($ver !== null && $ver->date_from !== null) {
                    $this->weekStart = Carbon::parse($ver->date_from)->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
                } else {
                    $this->weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
                }
            } else {
                $this->weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
            }
        }
        $this->loadData();
    }

    public function loadData(): void
    {
        $this->dataLoaded = true;
        $ver = $this->version;
        $isSemester = $ver && $ver->period_type === 'semester' && $ver->date_from && $ver->date_to;

        if ($isSemester && $this->printMode) {
            $rangeStart = Carbon::parse($ver->date_from)->startOfDay();
            $rangeEnd = Carbon::parse($ver->date_to)->endOfDay();
            $this->loadRange($rangeStart, $rangeEnd);
            $this->weekStart = $rangeStart->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        } else {
            if ($isSemester && ($this->weekStart === '' || $this->weekStart < Carbon::parse($ver->date_from)->startOfWeek(Carbon::MONDAY)->format('Y-m-d')
                || $this->weekStart > Carbon::parse($ver->date_to)->format('Y-m-d'))) {
                $this->weekStart = Carbon::parse($ver->date_from)->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
            }
            $weekStart = Carbon::parse($this->weekStart)->startOfWeek(Carbon::MONDAY);
            $this->weekStart = $weekStart->format('Y-m-d');
            $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
            $this->loadRange($weekStart, $weekEnd);
        }
    }

    public function loadWeek(): void
    {
        $this->loadData();
    }

    private function loadRange(Carbon $start, Carbon $end): void
    {
        $lessonsQuery = ScheduleLesson::with(['group.department', 'group.specialty', 'discipline', 'teacher', 'room.building', 'lessonType'])
            ->whereDate('date', '>=', $start->format('Y-m-d'))
            ->whereDate('date', '<=', $end->format('Y-m-d'))
            ->when($this->versionId !== null, fn ($q) => $q->where('version_id', $this->versionId))
            ->where('is_service_marker', false)
            ->where('status', '!=', 'cancelled');

        $lessons = $lessonsQuery->orderBy('date')->orderBy('lesson_number')->get();

        $this->scheduleData = $lessons->map(function ($lesson) {
            $data = $lesson->toArray();
            $data['date'] = $lesson->date instanceof Carbon ? $lesson->date->format('Y-m-d') : (string) $lesson->date;

            return $data;
        })->values()->toArray();

        $this->vacationData = [];
        $vacations = Vacation::where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get();
        foreach ($vacations as $vacation) {
            $cursor = Carbon::parse($vacation->start_date)->max($start);
            $last = Carbon::parse($vacation->end_date)->min($end);
            while ($cursor->lessThanOrEqualTo($last)) {
                $this->vacationData[$cursor->toDateString()] = ['label' => $vacation->name, 'type' => 'vacation'];
                $cursor->addDay();
            }
        }
        $holidays = Holiday::whereBetween('date', [$start->toDateString(), $end->toDateString()])->get();
        foreach ($holidays as $holiday) {
            $date = Carbon::parse($holiday->date)->toDateString();
            $this->vacationData[$date] ??= ['label' => $holiday->name, 'type' => 'holiday'];
        }

        $this->practiceData = [];
        $groups = Group::where('is_active', true)->get();
        foreach ($groups as $group) {
            $assignment = $group->getCurriculumAssignmentForDate($start);
            if (! $assignment) {
                continue;
            }
            $allPractices = CurriculumPractice::where('curriculum_plan_id', $assignment->curriculum_plan_id)->where('course_number', $group->current_course)->get();
            foreach ($allPractices as $p) {
                $pStart = Carbon::parse($p->start_date);
                $pEnd = Carbon::parse($p->end_date);
                $pYearOffset = $pStart->month < 9 ? $pStart->year - 1 : $pStart->year;
                $dYearOffset = $start->month < 9 ? $start->year - 1 : $start->year;
                $yearDiff = $dYearOffset - $pYearOffset;
                $normalizedStart = $pStart->copy()->addYears($yearDiff);
                $normalizedEnd = $pEnd->copy()->addYears($yearDiff);
                if ($normalizedStart->format('Y-m-d') <= $end->format('Y-m-d') && $normalizedEnd->format('Y-m-d') >= $start->format('Y-m-d')) {
                    $workingDays = $group->getWorkingDays();
                    $pStartClamped = $normalizedStart->copy()->max($start);
                    $pEndClamped = $normalizedEnd->copy()->min($end);
                    $curr = $pStartClamped->copy();
                    while ($curr->lessThanOrEqualTo($pEndClamped)) {
                        if (in_array((int) $curr->format('N'), $workingDays, true) && ! $this->isNonWorkingDay($curr)) {
                            $this->practiceData[$group->id][] = ['date' => $curr->format('Y-m-d'), 'symbol' => $p->symbol, 'type' => $p->type];
                        }
                        $curr->addDay();
                    }
                }
            }
        }
    }

    public function previousWeek(): void
    {
        $this->weekStart = Carbon::parse($this->weekStart)->subWeek()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        $this->loadData();
    }

    public function nextWeek(): void
    {
        $this->weekStart = Carbon::parse($this->weekStart)->addWeek()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        $this->loadData();
    }

    private function isNonWorkingDay(Carbon $date): bool
    {
        if (Holiday::whereDate('date', $date->toDateString())->exists()) {
            return true;
        }

        return Vacation::where('start_date', '<=', $date->toDateString())->where('end_date', '>=', $date->toDateString())->exists();
    }

    #[Computed]
    public function version(): ?ScheduleVersion
    {
        if ($this->versionId === null) {
            return null;
        }

        return ScheduleVersion::find($this->versionId);
    }

    #[Computed]
    public function groups(): mixed
    {
        return Group::with(['department', 'specialty'])->where('is_active', true)->orderBy('department_id')->orderBy('name')->get();
    }

    #[Computed]
    public function isSemester(): bool
    {
        $ver = $this->version;

        return $ver && $ver->period_type === 'semester' && $ver->date_from && $ver->date_to;
    }

    #[Computed]
    public function weeks(): array
    {
        $ver = $this->version;
        if ($this->isSemester && $ver->date_from && $ver->date_to) {
            $start = Carbon::parse($ver->date_from)->startOfWeek(Carbon::MONDAY);
            $end = Carbon::parse($ver->date_to)->endOfWeek(Carbon::SUNDAY);
            $weeks = [];
            $cur = $start->copy();
            while ($cur->lessThanOrEqualTo($end)) {
                $weeks[] = $cur->copy();
                $cur->addWeek();
            }

            return $weeks;
        }

        return [Carbon::parse($this->weekStart)];
    }

    public function render(): mixed
    {
        if (! $this->dataLoaded) {
            $this->loadData();
        }

        if ($this->printMode) {
            return view('livewire.schedule.all-groups-schedule', [
                'scheduleData' => $this->scheduleData,
                'vacationData' => $this->vacationData,
                'practiceData' => $this->practiceData,
            ])->layout('components.layouts.print');
        }

        return view('livewire.schedule.all-groups-canvas', ['payload' => $this->canvasPayload()])
            ->layout('components.layouts.canvas')
            ->title('Все группы'.($this->version ? ' — '.$this->version->name : ''));
    }

    /**
     * Данные полотна недели: группы (дни и пары), ячейки «группа|день|пара» → пары (подгруппы),
     * каникулы/праздники по дням, практика групп по дням, звонки, недели семестра.
     *
     * @return array<string, mixed>
     */
    private function canvasPayload(): array
    {
        $monday = Carbon::parse($this->weekStart)->startOfWeek(Carbon::MONDAY);
        $groups = app(WeekTemplateService::class)->groups();

        $cells = $this->weekCells($monday);

        $days = [];
        $practice = [];
        $practicePlanner = app(PracticeDayPlanner::class);
        $practiceGroups = Group::whereIn('id', array_map('intval', array_keys($this->practiceData)))->get()->keyBy('id');
        $practiceLabels = [
            'гп' => 'Подготовка к ГИА', 'дп' => 'Сдача ГИА', 'у' => 'Учебная практика',
            'пд' => 'Преддипломная практика', 'п' => 'Производственная практика',
            'пп' => 'Производственная практика', 'э' => 'Экзаменационная сессия',
        ];
        for ($d = 1; $d <= 6; $d++) {
            $date = $monday->copy()->addDays($d - 1)->toDateString();
            $days[$d] = ['date' => Carbon::parse($date)->format('d.m'), 'iso' => $date, 'off' => $this->vacationData[$date]['label'] ?? null];
        }
        foreach ($this->practiceData as $groupId => $list) {
            foreach ($list as $p) {
                $group = $practiceGroups->get((int) $groupId);
                $symbol = mb_strtolower(trim((string) ($p['symbol'] ?? '')));
                $date = Carbon::parse($p['date']);
                $practice[$groupId.'|'.$date->dayOfWeekIso] = [
                    'label' => $practiceLabels[$symbol] ?? trim(($p['symbol'] ?? '').' практика'),
                    'type' => $p['type'],
                    'pairs' => $group ? $practicePlanner->pairsForDay($group->current_course, $p['type'], $date) : 0,
                    'start' => $group?->shift === 2 ? 3 : 1,
                ];
            }
        }

        $bells = [];
        foreach (BellSchedule::where('is_active', true)->orderBy('shift_number')->orderBy('lesson_number')->get() as $b) {
            $bells[(int) $b->shift_number][(int) $b->lesson_number] = $b->time_start?->format('H:i').'–'.$b->time_end?->format('H:i');
        }

        $ver = $this->version;
        $weeks = [];
        if ($this->isSemester) {
            foreach ($this->weeks as $i => $w) {
                $weeks[] = ['value' => $w->format('Y-m-d'), 'label' => 'Неделя '.($i + 1).' · '.$w->format('d.m').'–'.$w->copy()->addDays(5)->format('d.m')];
            }
        }

        return [
            'groups' => $groups,
            'cells' => (object) $cells,
            'days' => $days,
            'practice' => (object) $practice,
            'bells' => (object) $bells,
            'departments' => Department::where('is_active', true)->orderBy('name')->get(['id', 'name', 'short_name'])
                ->map(fn ($d) => ['id' => $d->id, 'name' => $d->short_name ?: $d->name])->values(),
            'week' => $monday->format('Y-m-d'),
            'weekLabel' => $monday->format('d.m.Y').' — '.$monday->copy()->addDays(5)->format('d.m.Y'),
            'weeks' => $weeks,
            'version' => $ver ? ['id' => $ver->id, 'name' => $ver->name, 'status' => $ver->status] : null,
            'canEdit' => $ver !== null && (bool) auth()->user()?->can('create', ScheduleLesson::class),
            'viewUrl' => $ver ? route('schedule.view', $ver->id) : null,
            'total' => count($this->scheduleData),
        ];
    }

    /**
     * Ячейки полотна недели: "группа|день недели|пара" → пары (подгруппы и параллельные — списком).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function weekCells(Carbon $monday): array
    {
        $cells = [];
        foreach ($this->scheduleData as $l) {
            $date = Carbon::parse($l['date']);
            if ($date->lt($monday) || $date->gt($monday->copy()->addDays(5))) {
                continue;
            }
            $teacher = $l['teacher'] ?? null;
            $tShort = $teacher ? trim(($teacher['last_name'] ?? '').' '.(! empty($teacher['first_name']) ? mb_substr($teacher['first_name'], 0, 1).'.' : '').(! empty($teacher['middle_name']) ? mb_substr($teacher['middle_name'], 0, 1).'.' : '')) : '';
            $discipline = $l['discipline'] ?? [];
            $cells[$l['group_id'].'|'.$date->dayOfWeekIso.'|'.$l['lesson_number']][] = [
                'id' => (int) $l['id'],
                'd' => CurriculumDiscipline::formatScheduleName($discipline['code'] ?? null, (string) (($discipline['short_name'] ?? '') ?: ($discipline['name'] ?? ''))),
                'dn' => CurriculumDiscipline::formatDisplayName($discipline['code'] ?? null, $discipline['name'] ?? ''),
                'did' => (int) ($l['discipline_id'] ?? 0),
                't' => $tShort,
                'r' => ! empty($l['is_distance']) ? 'д/о' : trim(($l['room']['number'] ?? '').' '.($l['room']['building']['short_name'] ?? '')),
                'dist' => ! empty($l['is_distance']),
                'sg' => ! empty($l['subgroup_id']) ? 'п/г' : '',
                'lt' => (string) ($l['lesson_type']['name'] ?? ''),
                'st' => (string) ($l['status'] ?? ''),
            ];
        }

        return $cells;
    }

    // ── Редактирование (как на странице расписания: MovePlanner + ScheduleMutationService) ──

    /** Ячейки недели заново — после изменения. @return array<string, mixed> */
    private function refreshed(array $extra = []): array
    {
        $this->loadData();

        return $extra + ['cells' => (object) $this->weekCells(Carbon::parse($this->weekStart)->startOfWeek(Carbon::MONDAY)), 'total' => count($this->scheduleData)];
    }

    /** Цвет ячеек группы при перетаскивании пары. @return array<string, mixed> */
    #[Renderless]
    public function moveHeatmap(int $lessonId, MovePlanner $planner): array
    {
        $this->authorize('update', ScheduleLesson::findOrFail($lessonId));

        return $planner->heatmap($lessonId);
    }

    /** Перенос / обмен перетаскиванием: жёлтые и красные ходы требуют подтверждения диспетчера. @return array<string, mixed> */
    #[Renderless]
    public function applyPlannedMove(int $lessonId, string $date, int $slot, bool $confirmed, MovePlanner $planner, ScheduleMutationService $mutator): array
    {
        $this->authorize('update', ScheduleLesson::findOrFail($lessonId));

        return $this->applyPlan($planner->plan($lessonId, ['type' => 'move', 'date' => $date, 'slot' => $slot]), $confirmed, $mutator);
    }

    /** Панель пары: сведения и варианты вкладки (время, преподаватель, кабинет, замена, почему). @return array<string, mixed> */
    #[Renderless]
    public function lessonPanel(int $lessonId, string $tab, MovePlanner $planner): array
    {
        $lesson = ScheduleLesson::with(['discipline', 'teacher', 'group', 'room.building', 'version'])->findOrFail($lessonId);
        $this->authorize('update', $lesson);
        $tab = in_array($tab, ['time', 'teacher', 'room', 'replace', 'why'], true) ? $tab : 'time';
        $date = Carbon::parse($lesson->date);

        return [
            'lesson' => [
                'id' => $lesson->id,
                'discipline' => $lesson->discipline?->display_short_name ?? '—',
                'teacher' => $lesson->teacher?->short_name ?? '—',
                'group' => $lesson->group?->name ?? '',
                'group_id' => (int) $lesson->group_id,
                'room' => $lesson->is_distance ? 'д/о' : ($lesson->room_id ? $planner->roomLabel((int) $lesson->room_id) : '—'),
                'when' => ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'][$date->dayOfWeekIso].' '.$date->format('d.m').', '.$lesson->lesson_number.' пара',
                'published' => $lesson->version?->status === 'published',
            ],
            'tab' => $tab,
            'why' => $tab === 'why' ? app(LessonExplainer::class)->explain($lesson->id) : [],
            'options' => match ($tab) {
                'why' => [],
                'teacher' => $planner->teacherOptions($lesson->id),
                'room' => $planner->roomOptions($lesson->id),
                'replace' => $planner->replaceOptions($lesson->id),
                default => $planner->timeOptions($lesson->id),
            },
        ];
    }

    /** Применить вариант из панели пары. @param array<string, mixed> $option @return array<string, mixed> */
    #[Renderless]
    public function applyLessonOption(int $lessonId, string $tab, array $option, bool $confirmed, MovePlanner $planner, ScheduleMutationService $mutator): array
    {
        $this->authorize('update', ScheduleLesson::findOrFail($lessonId));
        if ($tab === 'replace') {
            $plan = $planner->planReplaceLesson($lessonId, (int) ($option['discipline_id'] ?? 0), (int) ($option['teacher_id'] ?? 0));
            $plan['title'] = 'замена: '.$plan['title'];

            return $this->applyPlan($plan, $confirmed, $mutator);
        }
        $change = match ($tab) {
            'teacher' => ['type' => 'teacher', 'teacher_id' => (int) ($option['teacher_id'] ?? 0)],
            'room' => ['type' => 'room', 'room_id' => (int) ($option['room_id'] ?? 0)],
            default => ['type' => 'move', 'date' => (string) ($option['date'] ?? ''), 'slot' => (int) ($option['slot'] ?? 0)],
        };

        return $this->applyPlan($planner->plan($lessonId, $change), $confirmed, $mutator);
    }

    /** «Добавить пару» в пустую ячейку группы: проверенные варианты. @return array<string, mixed> */
    #[Renderless]
    public function addPanel(int $groupId, string $date, int $slot, MovePlanner $planner): array
    {
        $this->authorize('create', ScheduleLesson::class);
        $version = $this->version;
        if (! $version) {
            return ['error' => 'Нет версии расписания'];
        }
        if ($version->status === 'published') {
            return ['error' => 'Это расписание опубликовано. Сначала переведите его в черновик.'];
        }
        $d = Carbon::parse($date);

        return [
            'add' => ['group_id' => $groupId, 'group' => Group::find($groupId)?->name ?? '', 'date' => $d->format('Y-m-d'), 'slot' => $slot,
                'title' => ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'][$d->dayOfWeekIso].' '.$d->format('d.m').', '.$slot.' пара'],
            'options' => $planner->addOptions((int) $version->id, $groupId, $d->format('Y-m-d'), $slot),
        ];
    }

    /** Добавить выбранный вариант. @param array<string, mixed> $option @return array<string, mixed> */
    #[Renderless]
    public function applyAdd(int $groupId, string $date, int $slot, array $option, bool $confirmed, MovePlanner $planner, ScheduleMutationService $mutator): array
    {
        $this->authorize('create', ScheduleLesson::class);
        $version = $this->version;
        if (! $version || $version->status === 'published') {
            return ['ok' => false, 'status' => 'bad', 'title' => 'Добавление', 'messages' => [['level' => 'bad', 'text' => 'Добавлять можно только в черновик']]];
        }
        $plan = $planner->planAddLesson((int) $version->id, (int) ($option['group_id'] ?? $groupId), $date, $slot, (int) ($option['discipline_id'] ?? 0), (int) ($option['teacher_id'] ?? 0));
        $plan['title'] = 'добавлена пара: '.$plan['title'];

        return $this->applyPlan($plan, $confirmed, $mutator);
    }

    /** Удалить пару (в опубликованном — отмена с записью замены). @return array<string, mixed> */
    #[Renderless]
    public function removeLesson(int $lessonId, ScheduleMutationService $mutator): array
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        $this->authorize('delete', $lesson);
        if ($lesson->version?->status === 'published') {
            $mutator->cancel($lesson, auth()->user(), 'Удаление на полотне «Все группы»');
        } else {
            $lesson->delete();
        }

        return $this->refreshed(['ok' => true, 'title' => 'пара удалена']);
    }

    /** Проблемы недели (все группы): подсветка ячеек и список. @return array<string, mixed> */
    #[Renderless]
    public function problems(MovePlanner $planner): array
    {
        if (! $this->versionId) {
            return ['cells' => [], 'counts' => ['bad' => 0, 'warn' => 0], 'list' => []];
        }

        return $planner->problemMap((int) $this->versionId, $this->weekStart, null);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function applyPlan(array $plan, bool $confirmed, ScheduleMutationService $mutator): array
    {
        $answer = ['status' => $plan['status'], 'title' => $plan['title'], 'messages' => $plan['messages']];
        if (empty($plan['operations'])) {
            return ['ok' => false] + $answer;
        }
        if (in_array($plan['status'], ['warn', 'bad'], true) && ! $confirmed) {
            return ['ok' => false, 'needConfirm' => true] + $answer;
        }
        try {
            $mutator->applyPlan($plan['operations'], auth()->user(), 'Ручное изменение: '.$plan['title']);
        } catch (ValidationException $e) {
            return ['ok' => false, 'status' => 'bad', 'title' => $plan['title'], 'messages' => [['level' => 'bad', 'text' => collect($e->errors())->flatten()->implode(' ')]]];
        }

        return $this->refreshed(['ok' => true] + $answer);
    }
}
