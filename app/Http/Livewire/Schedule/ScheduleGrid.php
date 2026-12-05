<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPractice;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Models\Holiday;
use App\Models\HoursTracking;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherRoom;
use App\Models\Vacation;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\LessonExplainer;
use App\Services\Schedule\MovePlanner;
use App\Services\Schedule\ScheduleMutationService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Rule;
use Livewire\Component;

#[Layout('components.layouts.app')]
class ScheduleGrid extends Component
{
    use AuthorizesRequests;

    public string $viewMode = 'group';

    public int $viewId = 0;

    public string $weekStart = '';

    public ?int $versionId = null;

    /**
     * Пары недели, практика и каникулы считаются на сервере при каждой отрисовке и
     * НЕ входят в состояние компонента: иначе Livewire гонял бы их через браузер
     * при каждом клике (неделя всех групп — несколько мегабайт, PayloadTooLargeException).
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $scheduleData = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    protected array $practiceData = [];

    /**
     * Каникулы/праздники текущей недели, keyed by date (Y-m-d).
     *
     * @var array<string, array{label: string, type: string}>
     */
    protected array $vacationData = [];

    /** Неделя уже загружена в этом запросе (loadWeek вызывают и действия, и render). */
    protected bool $weekLoaded = false;

    public bool $editing = false;

    public ?int $editingLessonId = null;

    #[Rule('integer|min:0')]
    public int $editTeacherId = 0;

    #[Rule('integer|min:0')]
    public int $editRoomId = 0;

    #[Rule('required|integer|min:1|max:8')]
    public int $editLessonNumber = 0;

    #[Rule('required|date')]
    public string $editDate = '';

    public string $editNotes = '';

    #[Rule('required|integer|min:1', message: 'Выберите дисциплину')]
    public int $editDisciplineId = 0;

    public ?int $editGroupId = 0;

    public bool $editIsPublished = false;

    public string $editReason = '';

    public string $disciplineSearch = '';

    public string $teacherSearchInput = '';

    public string $roomSearch = '';

    public array $conflicts = [];

    public bool $showConflictModal = false;

    public ?int $resolvingConflictId = null;

    public string $resolutionNote = '';

    public ?string $shareLink = null;

    public bool $showShareModal = false;

    public string $shareViewMode = 'group';

    public int $shareViewId = 0;

    public ?array $movePreview = null;

    // ── Умная замена (панель по клику на пару) ──
    public ?int $smartLessonId = null;

    /** 'lesson' — варианты для пары; 'add' — что поставить в пустую ячейку. */
    public string $smartMode = 'lesson';

    /** @var array{date: string, slot: int, group_id: int, title: string, group: string}|null */
    public ?array $smartAdd = null;

    public string $smartTab = 'time';

    /** @var array<string, mixed>|null краткое описание выбранной пары */
    public ?array $smartLesson = null;

    /** @var array<int, array<string, mixed>> */
    public array $smartOptions = [];

    public ?int $smartSelected = null;

    public bool $smartConfirmPending = false;

    public string $smartConfirmMessage = '';

    /** Ячейка «group|date|slot», подсвеченная в сетке как предпросмотр переноса. */
    public ?string $smartPreviewKey = null;

    /** «Почему так?» для открытой пары. @var array<int, array{title: string, items: array<int, array{level: string, text: string}>}> */
    public array $smartWhy = [];

    public bool $showMovePreview = false;

    public ?int $pendingMoveLessonId = null;

    public ?string $pendingMoveDate = null;

    public ?int $pendingMoveNumber = null;

    public string $moveReason = '';

    public function updatedViewMode(): void
    {
        $this->viewId = 0;
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    public function updatedViewId(): void
    {
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    public function mount(?string $version = null, ?Request $request = null): void
    {
        $this->authorize('viewAny', ScheduleVersion::class);
        if ($version !== null) {
            $this->versionId = (int) $version;
        }
        if ($request !== null) {
            $qViewMode = $request->query('viewMode');
            if ($qViewMode !== null && in_array($qViewMode, ['group', 'teacher', 'room', 'department'], true)) {
                $this->viewMode = $qViewMode;
            }
            $qViewId = $request->query('viewId');
            if ($qViewId !== null) {
                $this->viewId = (int) $qViewId;
            }
            $qWeekStart = $request->query('weekStart');
            if ($qWeekStart !== null) {
                $this->weekStart = $qWeekStart;
            }
        }
        if ($this->weekStart === '') {
            if ($this->versionId !== null) {
                $version = ScheduleVersion::find($this->versionId);
                if ($version !== null && $version->date_from !== null) {
                    $this->weekStart = Carbon::parse($version->date_from)
                        ->startOfWeek(Carbon::MONDAY)
                        ->format('Y-m-d');
                } else {
                    $this->weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
                }
            } else {
                $this->weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
            }
        }
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    public function render(): mixed
    {
        if (! $this->weekLoaded) {
            $this->loadWeek();
        }

        $lessonConflictMap = [];
        if (! empty($this->conflicts)) {
            $conflictLessons = collect($this->conflicts);
            foreach ($this->scheduleData as $lesson) {
                $lid = $lesson['id'] ?? 0;
                $match = $conflictLessons->first(function ($c) use ($lesson) {
                    $dateMatch = ($c['date'] ?? '') === ($lesson['date'] ?? '');
                    $numMatch = ! empty($c['lesson_number']) ? ($c['lesson_number'] == ($lesson['lesson_number'] ?? 0)) : true;
                    $teacherMatch = ! empty($c['teacher_id']) ? ($c['teacher_id'] == ($lesson['teacher_id'] ?? 0)) : true;
                    $groupMatch = ! empty($c['group_id']) ? ($c['group_id'] == ($lesson['group_id'] ?? 0)) : true;
                    $roomMatch = ! empty($c['room_id']) ? ($c['room_id'] == ($lesson['room_id'] ?? 0)) : true;

                    return $dateMatch && $numMatch && $teacherMatch && $groupMatch && $roomMatch;
                });
                if ($match) {
                    $lessonConflictMap[$lid] = $match['severity'] ?? 'warning';
                }
            }
        }

        return view('livewire.schedule.schedule-grid', [
            'lessonConflictMap' => $lessonConflictMap,
            'scheduleData' => $this->scheduleData,
            'practiceData' => $this->practiceData,
            'vacationData' => $this->vacationData,
        ]);
    }

    public function loadWeek(): void
    {
        $this->weekLoaded = true;
        $weekStart = Carbon::parse($this->weekStart);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);

        $this->loadVacations($weekStart, $weekEnd);

        $lessonsQuery = ScheduleLesson::with([
            'group',
            'discipline',
            'teacher',
            'room.building',
            'lessonType',
        ])
            ->whereDate('date', '>=', $weekStart->format('Y-m-d'))
            ->whereDate('date', '<=', $weekEnd->format('Y-m-d'))
            ->where('is_service_marker', false)
            ->when($this->versionId !== null, fn ($q) => $q->where('version_id', $this->versionId));

        if ($this->viewMode === 'group' && $this->viewId > 0) {
            $lessonsQuery->where('group_id', $this->viewId);
        } elseif ($this->viewMode === 'teacher' && $this->viewId > 0) {
            $lessonsQuery->where('teacher_id', $this->viewId);
        } elseif ($this->viewMode === 'room' && $this->viewId > 0) {
            $lessonsQuery->where('room_id', $this->viewId);
        } elseif ($this->viewMode === 'department' && $this->viewId > 0) {
            $lessonsQuery->whereIn('group_id', Group::where('department_id', $this->viewId)->pluck('id'));
        }

        $lessons = $lessonsQuery->orderBy('date')->orderBy('lesson_number')->get();

        $this->scheduleData = $lessons->map(function ($lesson) {
            $data = $lesson->toArray();
            $data['date'] = $lesson->date instanceof Carbon
                ? $lesson->date->format('Y-m-d')
                : $lesson->date;

            return $data;
        })->values()->toArray();

        // Load Practice data for groups
        $this->practiceData = [];
        if ($this->viewMode === 'group' || $this->viewMode === 'department') {
            $groupIds = [];
            if ($this->viewMode === 'group') {
                $groupIds = $this->viewId > 0 ? [$this->viewId] : Group::active()->pluck('id')->toArray();
            } else {
                $groupIds = $this->viewId > 0
                    ? Group::where('department_id', $this->viewId)->pluck('id')->toArray()
                    : Group::active()->pluck('id')->toArray();
            }

            $groups = Group::whereIn('id', $groupIds)->get();
            foreach ($groups as $group) {
                $assignment = $group->getCurriculumAssignmentForDate(Carbon::parse($this->weekStart));
                if ($assignment) {
                    $allPractices = CurriculumPractice::where('curriculum_plan_id', $assignment->curriculum_plan_id)
                        ->where('course_number', $group->current_course)
                        ->get();

                    foreach ($allPractices as $p) {
                        $pStart = Carbon::parse($p->start_date);
                        $pEnd = Carbon::parse($p->end_date);

                        $pYearOffset = ($pStart->month < 9) ? $pStart->year - 1 : $pStart->year;
                        $dYearOffset = ($weekStart->month < 9) ? $weekStart->year - 1 : $weekStart->year;
                        $yearDiff = $dYearOffset - $pYearOffset;

                        $normalizedStart = $pStart->copy()->addYears($yearDiff);
                        $normalizedEnd = $pEnd->copy()->addYears($yearDiff);

                        if ($normalizedStart->format('Y-m-d') <= $weekEnd->format('Y-m-d') &&
                            $normalizedEnd->format('Y-m-d') >= $weekStart->format('Y-m-d')) {

                            $workingDays = $group->getWorkingDays();
                            $pStartClamped = $normalizedStart->copy()->max($weekStart);
                            $pEndClamped = $normalizedEnd->copy()->min($weekEnd);

                            $curr = $pStartClamped->copy();
                            while ($curr->lessThanOrEqualTo($pEndClamped)) {
                                if (in_array((int) $curr->format('N'), $workingDays, true) && ! $this->isNonWorkingDay($curr)) {
                                    $this->practiceData[$group->id][] = [
                                        'date' => $curr->format('Y-m-d'),
                                        'symbol' => $p->symbol,
                                        'type' => $p->type,
                                    ];
                                }
                                $curr->addDay();
                            }
                        }
                    }
                }
            }
        }
    }

    public function previousWeek(): void
    {
        $this->weekStart = Carbon::parse($this->weekStart)
            ->subWeek()
            ->startOfWeek(Carbon::MONDAY)
            ->format('Y-m-d');
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    public function nextWeek(): void
    {
        $this->weekStart = Carbon::parse($this->weekStart)
            ->addWeek()
            ->startOfWeek(Carbon::MONDAY)
            ->format('Y-m-d');
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    private function isNonWorkingDay(Carbon $date): bool
    {
        if (Holiday::whereDate('date', $date->toDateString())->exists()) {
            return true;
        }

        return Vacation::where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->exists();
    }

    /**
     * Собрать каникулы и праздники, пересекающие текущую неделю, по дням.
     */
    private function loadVacations(Carbon $weekStart, Carbon $weekEnd): void
    {
        $this->vacationData = [];

        $vacations = Vacation::where('start_date', '<=', $weekEnd->toDateString())
            ->where('end_date', '>=', $weekStart->toDateString())
            ->get();

        foreach ($vacations as $vacation) {
            $cursor = Carbon::parse($vacation->start_date)->max($weekStart);
            $last = Carbon::parse($vacation->end_date)->min($weekEnd);
            while ($cursor->lessThanOrEqualTo($last)) {
                $this->vacationData[$cursor->toDateString()] = [
                    'label' => $vacation->name,
                    'type' => 'vacation',
                ];
                $cursor->addDay();
            }
        }

        $holidays = Holiday::whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])->get();
        foreach ($holidays as $holiday) {
            $date = Carbon::parse($holiday->date)->toDateString();
            // Праздник перекрывает каникулы только если день ещё не занят.
            $this->vacationData[$date] ??= [
                'label' => $holiday->name,
                'type' => 'holiday',
            ];
        }
    }

    public function editLesson(int $lessonId): void
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        $this->authorize('update', $lesson);
        $this->editing = true;
        $this->editingLessonId = $lesson->id;
        $this->editTeacherId = $lesson->teacher_id ?? 0;
        $this->editRoomId = $lesson->room_id ?? 0;
        $this->editLessonNumber = $lesson->lesson_number;
        $this->editDate = $lesson->date instanceof Carbon
            ? $lesson->date->format('Y-m-d')
            : $lesson->date;
        $this->editNotes = $lesson->notes ?? '';
        $this->editDisciplineId = $lesson->discipline_id ?? 0;
        $this->editGroupId = $lesson->group_id;
        $this->editIsPublished = $lesson->version?->status === 'published';

        $this->disciplineSearch = '';
        $this->teacherSearchInput = $lesson->teacher?->full_name ?? '';
        $this->roomSearch = $lesson->room ? "№{$lesson->room->number}" : '';
        $this->editReason = '';
    }

    public function selectRoom(int $id, string $name): void
    {
        if ($id === 0) {
            $this->editRoomId = 0;
            $this->roomSearch = '';

            return;
        }
        $this->editRoomId = $id;
        $this->roomSearch = $name;
    }

    public function selectDiscipline(int $id, string $name): void
    {
        if ($id === 0) {
            $this->editDisciplineId = 0;
            $this->disciplineSearch = '';
            $this->editTeacherId = 0;
            $this->teacherSearchInput = '';

            return;
        }

        $this->editDisciplineId = $id;
        $this->disciplineSearch = $name;

        $this->editTeacherId = 0;
        $this->teacherSearchInput = '';

        $currentYear = AcademicYear::where('is_current', true)->first();
        $assignment = TeacherDiscipline::where('discipline_id', $id)
            ->where('is_primary', true)
            ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))
            ->first();

        if ($assignment) {
            $this->editTeacherId = $assignment->teacher_id;
            $this->teacherSearchInput = $assignment->teacher->full_name;
        }
    }

    public function selectTeacher(int $id, string $name): void
    {
        if ($id === 0) {
            $this->editTeacherId = 0;
            $this->teacherSearchInput = '';

            return;
        }
        $this->editTeacherId = $id;
        $this->teacherSearchInput = $name;
    }

    #[Computed]
    public function getFilteredDisciplinesProperty(): Collection
    {
        $currentYear = AcademicYear::where('is_current', true)->first();
        if (! $this->editGroupId || $this->editGroupId <= 0) {
            return collect();
        }

        $group = Group::find($this->editGroupId);
        if (! $group) {
            return collect();
        }

        $referenceDate = $this->editDate ? Carbon::parse($this->editDate) : Carbon::parse($this->weekStart);
        $semesterNum = $group->getCurrentSemester($referenceDate);

        $planQuery = GroupCurriculumAssignment::where('group_id', $group->id)
            ->where('is_active', true);

        if ($currentYear) {
            $planId = (clone $planQuery)->where('academic_year_id', $currentYear->id)->value('curriculum_plan_id');
            if (! $planId) {
                $planId = $planQuery->value('curriculum_plan_id');
            }
        } else {
            $planId = $planQuery->value('curriculum_plan_id');
        }

        if (! $planId) {
            return collect();
        }

        $disciplines = CurriculumDiscipline::where('curriculum_plan_id', $planId)
            ->whereHas('semesters', fn ($q) => $q->where('semester_number', $semesterNum))
            ->with(['semesters' => fn ($q) => $q->where('semester_number', $semesterNum)])
            ->when($this->disciplineSearch, fn ($q) => $q->where('name', 'like', '%'.$this->disciplineSearch.'%'))
            ->orderBy('name')
            ->get();

        return $disciplines->map(function ($disc) use ($group) {
            $semester = $disc->semesters->first();
            $totalHours = $semester?->hours_total ?? 0;
            $conductedHours = HoursTracking::where('group_id', $group->id)
                ->where('discipline_id', $disc->id)
                ->where('semester_id', $semester?->id)
                ->where('is_cancelled', false)
                ->where('counts_for_group', true)
                ->sum('hours_conducted');

            $disc->total_hours = (int) $totalHours;
            $disc->remaining_hours = (int) ($totalHours - $conductedHours);

            return $disc;
        });
    }

    #[Computed]
    public function getFilteredTeachersProperty(): Collection
    {
        $query = Teacher::where('is_active', true);
        $currentYear = AcademicYear::where('is_current', true)->first();

        if ($this->editDisciplineId > 0) {
            $assignedQuery = TeacherDiscipline::where('discipline_id', $this->editDisciplineId);

            if ($currentYear) {
                $assignedIds = (clone $assignedQuery)->where('academic_year_id', $currentYear->id)->pluck('teacher_id')->toArray();
                if (empty($assignedIds)) {
                    $assignedIds = $assignedQuery->pluck('teacher_id')->toArray();
                }
            } else {
                $assignedIds = $assignedQuery->pluck('teacher_id')->toArray();
            }

            if (! empty($assignedIds)) {
                $query->whereIn('id', $assignedIds);
            } else {
                return collect();
            }
        }

        if ($this->teacherSearchInput) {
            $query->where(function ($q) {
                $q->where('last_name', 'like', '%'.$this->teacherSearchInput.'%')
                    ->orWhere('first_name', 'like', '%'.$this->teacherSearchInput.'%');
            });
        }

        return $query->orderBy('last_name')->get();
    }

    public function saveLesson(ScheduleMutationService $mutator): void
    {
        $this->validate();
        $lesson = ScheduleLesson::findOrFail($this->editingLessonId);
        $this->authorize('update', $lesson);
        $version = $lesson->version;
        $isPublished = $version && $version->status === 'published';

        if ($isPublished && blank($this->editReason)) {
            $this->addError('editReason', 'Укажите причину замены.');

            return;
        }

        $duplicate = ScheduleLesson::where('version_id', $lesson->version_id)
            ->where('group_id', $lesson->group_id)
            ->whereDate('date', $this->editDate)
            ->where('lesson_number', $this->editLessonNumber)
            ->where('id', '!=', $lesson->id)
            ->where('status', '!=', 'cancelled')
            ->exists();

        if ($duplicate) {
            session()->flash('error', 'В этой ячейке уже есть занятие.');

            return;
        }

        $teacherChanged = $isPublished && $this->editTeacherId > 0 && $this->editTeacherId !== $lesson->teacher_id;

        if ($isPublished) {
            try {
                $mutator->update($lesson, [
                    'date' => $this->editDate,
                    'lesson_number' => $this->editLessonNumber,
                    'discipline_id' => $this->editDisciplineId,
                    'lesson_type_id' => $lesson->lesson_type_id ?? 1,
                    'teacher_id' => $this->editTeacherId > 0 ? $this->editTeacherId : null,
                    'room_id' => $this->editRoomId > 0 ? $this->editRoomId : null,
                    'notes' => $this->editNotes,
                ], auth()->user(), $this->editReason);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    foreach ((array) $messages as $msg) {
                        $this->addError($field, $msg);
                    }
                }

                return;
            }
        } else {
            $lesson->update([
                'discipline_id' => $this->editDisciplineId,
                'lesson_type_id' => $lesson->lesson_type_id ?? 1,
                'teacher_id' => $this->editTeacherId > 0 ? $this->editTeacherId : null,
                'room_id' => $this->editRoomId > 0 ? $this->editRoomId : null,
                'lesson_number' => $this->editLessonNumber,
                'date' => $this->editDate,
                'notes' => $this->editNotes,
            ]);
        }

        $this->editing = false;
        $this->editingLessonId = null;
        $this->editReason = '';
        $this->loadWeek();
        $this->dispatch('schedule-changed');
        session()->flash('message', $teacherChanged ? 'Замена сохранена. Часы пересчитаны.' : 'Занятие обновлено.');
    }

    public function deleteLesson(int $lessonId, ScheduleMutationService $mutator): void
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        $this->authorize('delete', $lesson);
        if ($this->smartLessonId === $lessonId) {
            $this->closeSmart();
        }
        $version = $lesson->version;
        if ($version && $version->status === 'published') {
            $mutator->cancel($lesson, auth()->user(), 'Удаление из сетки');
        } else {
            $lesson->delete();
        }
        $this->loadWeek();
        $this->dispatch('schedule-changed');
        session()->flash('message', 'Занятие удалено.');
    }

    public function publish(int $versionId): void
    {
        $version = ScheduleVersion::findOrFail($versionId);
        $this->authorize('publish', $version);
        try {
            $version->publish(auth()->id());
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['publish'][0]);

            return;
        }
        $this->loadWeek();
        $this->dispatch('schedule-changed');
        $missing = $version->untrackedLessonCount();
        session()->flash('message', 'Расписание опубликовано. Часы учтены.'.($missing ? " Без учёта часов: {$missing} занятий; проверьте преподавателя, дисциплину и семестр." : ''));
    }

    public function revertToDraft(int $versionId): void
    {
        $version = ScheduleVersion::findOrFail($versionId);
        $this->authorize('publish', $version);
        $version->revertToDraft();
        $this->versionId = $version->id;
        $this->loadWeek();
        $this->dispatch('schedule-changed');
        session()->flash('message', 'Расписание переведено в черновик. Часы аннулированы.');
    }

    public function addLesson(string $date = '', int $lessonNumber = 1, int $groupId = 0): void
    {
        $this->authorize('create', ScheduleLesson::class);
        $version = null;
        if ($this->versionId) {
            $version = ScheduleVersion::find($this->versionId);
            if ($version && $version->status === 'published') {
                session()->flash('error', 'Это расписание опубликовано. Сначала переведите его в черновик.');

                return;
            }
        }

        if (! $version) {
            $version = ScheduleVersion::whereIn('status', ['draft', 'generating'])->latest()->first();
        }

        if ($version === null) {
            $academicYear = AcademicYear::where('is_current', true)->first();
            $version = ScheduleVersion::create([
                'name' => 'Новое расписание',
                'academic_year_id' => $academicYear?->id,
                'date_from' => $date ?: $this->weekStart,
                'date_to' => $date ?: $this->weekStart,
                'period_type' => 'week',
                'status' => 'draft',
                'generation_type' => 'manual',
                'created_by' => auth()->id(),
            ]);
            $this->versionId = $version->id;
        }

        // В режимах «По преподавателям» / «По аудиториям» третий аргумент — id преподавателя / аудитории,
        // а не группы: подбираем группу, у которой эта ячейка свободна.
        $teacherId = null;
        $roomId = null;
        if ($this->viewMode === 'teacher') {
            $teacherId = $groupId ?: null;
            $groupId = 0;
        } elseif ($this->viewMode === 'room') {
            $roomId = $groupId ?: null;
            $groupId = 0;
        }
        $day = $date ?: $this->weekStart;
        $busyGroupIds = ScheduleLesson::where('version_id', $version->id)->whereDate('date', $day)->where('lesson_number', $lessonNumber)->pluck('group_id')->all();
        $slotQuery = fn () => ScheduleLesson::where('version_id', $version->id)->whereDate('date', $day)->where('lesson_number', $lessonNumber);
        if ($teacherId && $slotQuery()->where('teacher_id', $teacherId)->exists()) {
            session()->flash('error', 'У преподавателя в эту пару уже есть занятие.');

            return;
        }
        if ($roomId && $slotQuery()->where('room_id', $roomId)->exists()) {
            session()->flash('error', 'Аудитория в эту пару уже занята.');

            return;
        }
        if ($groupId > 0 && in_array($groupId, $busyGroupIds)) {
            session()->flash('error', 'У группы в эту пару уже есть занятие — выберите другую ячейку.');

            return;
        }
        if ($groupId <= 0) {
            $candidates = $teacherId
                ? TeacherDiscipline::where('teacher_id', $teacherId)->whereNotNull('group_id')->pluck('group_id')->all()
                : [];
            $groupId = Group::active()->whereNotIn('id', $busyGroupIds)
                ->when($candidates, fn ($q) => $q->whereIn('id', $candidates))
                ->when($this->viewMode === 'group' && $this->viewId > 0, fn ($q) => $q->where('id', $this->viewId))
                ->orderBy('name')->value('id')
                ?? Group::active()->whereNotIn('id', $busyGroupIds)->orderBy('name')->value('id');
        }
        if (! $groupId) {
            session()->flash('error', 'В эту пару у всех групп уже есть занятия.');

            return;
        }

        $group = Group::find($groupId);

        $lesson = ScheduleLesson::create([
            'version_id' => $version->id,
            'date' => $date ?: $this->weekStart,
            'lesson_number' => $lessonNumber,
            'group_id' => $groupId,
            'teacher_id' => $teacherId,
            'room_id' => $roomId,
            'shift' => $group?->shift ?? 1,
            'status' => 'draft',
        ]);

        $this->editLesson($lesson->id);
    }

    public function cancelEdit(): void
    {
        if ($this->editingLessonId) {
            $lesson = ScheduleLesson::find($this->editingLessonId);
            // Если это новое занятие (дисциплина не выбрана) - удаляем при отмене
            if ($lesson && $lesson->discipline_id === null) {
                $lesson->delete();
            }
        }
        $this->editing = false;
        $this->editingLessonId = null;
        $this->editReason = '';
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    #[Computed]
    public function getGroupsProperty(): mixed
    {
        return Group::where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function getTeachersProperty(): mixed
    {
        return Teacher::where('is_active', true)->orderBy('last_name')->get();
    }

    #[Computed]
    public function getRoomsProperty(): mixed
    {
        return Room::with('building')->where('is_active', true)->orderBy('name')->get();
    }

    public bool $showExportModal = false;

    public function openExportModal(): void
    {
        if (! $this->versionId) {
            session()->flash('error', 'Выберите версию расписания.');

            return;
        }

        $this->showExportModal = true;
    }

    public function closeExportModal(): void
    {
        $this->showExportModal = false;
    }

    #[Computed]
    public function availableExportDates(): array
    {
        if (! $this->versionId) {
            return [];
        }

        $version = ScheduleVersion::find($this->versionId);
        if (! $version || ! $version->date_from || ! $version->date_to) {
            return [];
        }

        $dayNames = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
        $dates = [];
        $current = Carbon::parse($version->date_from)->startOfDay();
        $end = Carbon::parse($version->date_to)->endOfDay();

        while ($current->lessThanOrEqualTo($end)) {
            $isHoliday = Holiday::whereDate('date', $current->format('Y-m-d'))->exists()
                || Vacation::where('start_date', '<=', $current->format('Y-m-d'))
                    ->where('end_date', '>=', $current->format('Y-m-d'))
                    ->exists();

            if (! $current->isSunday() && ! $isHoliday) {
                $hasLessons = ScheduleLesson::where('version_id', $this->versionId)
                    ->whereDate('date', $current->format('Y-m-d'))
                    ->where('status', '!=', 'cancelled')
                    ->exists();

                $dates[] = [
                    'value' => $current->format('Y-m-d'),
                    'dayLabel' => $dayNames[$current->dayOfWeekIso] ?? '',
                    'dateLabel' => $current->format('d.m'),
                    'hasLessons' => $hasLessons,
                ];
            }

            $current->addDay();
        }

        return $dates;
    }

    /** @deprecated kept for backwards compatibility */
    public function exportExcel(): void
    {
        $this->openExportModal();
    }

    public array $highlightedLessonIds = [];

    public function highlightConflict(string $date, ?int $teacherId, ?int $groupId, ?int $roomId, ?int $lessonNumber): void
    {
        if (! $this->versionId) {
            $ver = ScheduleVersion::latest()->first();
            $this->versionId = $ver?->id;
        }
        $this->highlightedLessonIds = ScheduleLesson::where('version_id', $this->versionId)
            ->whereDate('date', $date)
            ->when($teacherId, fn ($q) => $q->where('teacher_id', $teacherId))
            ->when($groupId, fn ($q) => $q->where('group_id', $groupId))
            ->when($roomId, fn ($q) => $q->where('room_id', $roomId))
            ->when($lessonNumber, fn ($q) => $q->where('lesson_number', $lessonNumber))
            ->pluck('id')
            ->toArray();
        $this->showConflictModal = false;
        $this->loadWeek();
        $this->dispatch('schedule-changed');
        $this->dispatch('scroll-to-highlight');
    }

    public function clearHighlights(): void
    {
        $this->highlightedLessonIds = [];
        $this->dispatch('clear-highlights');
    }

    public function autoFixConflicts(ConflictCheckerService $conflictChecker): void
    {
        $version = ScheduleVersion::whereIn('status', ['draft', 'published'])->latest()->first();
        if ($version === null) {
            return;
        }
        $conflictChecker->autoFix($version->id);
        $this->conflicts = $conflictChecker->checkVersion($version->id);
        $this->loadWeek();
        $this->dispatch('schedule-changed');
    }

    public function checkConflicts(ConflictCheckerService $conflictChecker): void
    {
        $version = ScheduleVersion::whereIn('status', ['draft', 'published'])->latest()->first();
        if ($version === null) {
            return;
        }
        $this->conflicts = $conflictChecker->checkVersion($version->id);
        $this->showConflictModal = true;
    }

    public function checkConflictsForWeek(ConflictCheckerService $conflictChecker): void
    {
        $version = ScheduleVersion::whereIn('status', ['draft', 'published'])->latest()->first();
        if ($version === null) {
            return;
        }
        $weekStart = Carbon::parse($this->weekStart);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
        $this->conflicts = $conflictChecker->checkVersionForRange($version->id, $weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d'));
        $this->showConflictModal = true;
    }

    public function startResolve(int $conflictId): void
    {
        $this->resolvingConflictId = $conflictId;
        $this->resolutionNote = '';
    }

    public function resolveConflict(ConflictCheckerService $conflictChecker): void
    {
        if ($this->resolvingConflictId === null) {
            return;
        }
        $conflictChecker->resolveConflict($this->resolvingConflictId, auth()->id(), $this->resolutionNote);
        $this->resolvingConflictId = null;
        $version = ScheduleVersion::whereIn('status', ['draft', 'published'])->latest()->first();
        if ($version) {
            $this->conflicts = $conflictChecker->checkVersion($version->id);
        }
    }

    public function openShareModal(): void
    {
        $this->shareViewMode = $this->viewMode;
        $this->shareViewId = $this->viewId > 0 ? $this->viewId : (Department::first()?->id ?? 1);
        $this->shareLink = null;
        $this->showShareModal = true;
    }

    public string $shareDate = '';

    public string $shareType = 'week';

    public function generateShareLink(): void
    {
        $versionId = $this->versionId ?? ScheduleVersion::latest()->value('id');
        if ($this->shareType === 'day') {
            $this->shareLink = route('schedule.day', ['department' => $this->shareViewId, 'date' => $this->shareDate ?: now()->format('Y-m-d'), 'version' => $versionId]);
        } else {
            $this->shareLink = route('schedule.shared', ['version' => $versionId, 'viewMode' => $this->shareViewMode, 'viewId' => $this->shareViewId]);
        }
        $this->showShareModal = false;
    }

    #[Computed]
    public function getFilteredRoomsProperty(): Collection
    {
        $query = Room::with('building')->where('is_active', true);

        if ($this->roomSearch && ! Room::where('id', $this->editRoomId)->where('number', str_replace('№', '', $this->roomSearch))->exists()) {
            $search = str_replace(['№', ' '], '', $this->roomSearch);
            $query->where('number', 'like', '%'.$search.'%');
        }

        $rooms = $query->orderBy('number')->get();

        $teacherPreferences = collect();
        if ($this->editTeacherId > 0) {
            $teacherPreferences = TeacherRoom::where('teacher_id', $this->editTeacherId)
                ->get()
                ->keyBy('room_id');
        }

        return $rooms->map(function ($room) use ($teacherPreferences) {
            $pref = $teacherPreferences->get($room->id);
            if ($pref) {
                if ($pref->priority === 1) {
                    $room->suitability = 'perfect';
                    $room->suitability_label = 'Закреплена (главная)';
                } else {
                    $room->suitability = 'preferred';
                    $room->suitability_label = 'Предпочтительно';
                }
            } else {
                $room->suitability = 'neutral';
                $room->suitability_label = 'Доступна';
            }
            $room->display_name = "№{$room->number}".($room->building ? ' · '.($room->building->short_name ?? $room->building->name) : '');

            return $room;
        })->sortByDesc(fn ($r) => $r->suitability === 'perfect' ? 2 : ($r->suitability === 'preferred' ? 1 : 0));
    }

    #[Computed]
    public function getDepartmentsProperty(): mixed
    {
        return Department::active()->orderBy('name')->get();
    }

    public function previewMove(int $lessonId, string $targetDate, int $targetNumber, ConflictCheckerService $checker): void
    {
        $lesson = ScheduleLesson::with(['group', 'teacher', 'room.building', 'discipline'])->findOrFail($lessonId);
        $this->authorize('update', $lesson);

        $targetDate = Carbon::parse($targetDate)->format('Y-m-d');
        $fromDate = $lesson->date instanceof Carbon ? $lesson->date->format('Y-m-d') : (string) $lesson->date;
        $fromNumber = (int) $lesson->lesson_number;

        $isLocked = ($lesson->status === 'locked') || (bool) ($lesson->getAttribute('is_locked') ?? false);
        if (! $lesson->is_auto_generated && $lesson->status === 'published' && $lesson->is_replacement) {
            $isLocked = true;
        }

        $conflicts = [];
        $warnings = [];

        if ($isLocked) {
            $conflicts[] = ['severity' => 'error', 'type' => 'locked', 'message' => 'Пара закреплена (locked) — перетаскивание запрещено.'];
        }

        if ($fromDate === $targetDate && $fromNumber === $targetNumber) {
            $warnings[] = ['severity' => 'warning', 'type' => 'same_slot', 'message' => 'Выбран тот же слот — перемещение не требуется.'];
        }

        if ($targetNumber < 1 || $targetNumber > 8) {
            $conflicts[] = ['severity' => 'error', 'type' => 'invalid_slot', 'message' => 'Номер пары должен быть 1–8.'];
        }

        try {
            Carbon::parse($targetDate);
        } catch (\Throwable $e) {
            $conflicts[] = ['severity' => 'error', 'type' => 'invalid_date', 'message' => 'Некорректная дата.'];
        }

        if ($lesson->teacher_id && $checker->checkTeacherConflict((int) $lesson->teacher_id, $targetDate, $targetNumber, $lesson->id)) {
            $conflicts[] = ['severity' => 'error', 'type' => 'teacher_parallel', 'message' => "Преподаватель {$lesson->teacher?->short_name} уже занят на {$targetNumber}-й паре {$targetDate}."];
        }

        if ($lesson->room_id && $checker->checkRoomConflict((int) $lesson->room_id, $targetDate, $targetNumber, $lesson->id)) {
            $roomNum = $lesson->room?->number ?? $lesson->room_id;
            $conflicts[] = ['severity' => 'error', 'type' => 'room_multi_group', 'message' => "Аудитория {$roomNum} уже занята на {$targetNumber}-й паре {$targetDate}."];
        }

        if ($checker->checkGroupConflict((int) $lesson->group_id, $targetDate, $targetNumber, $lesson->id)) {
            $conflicts[] = ['severity' => 'error', 'type' => 'group_parallel', 'message' => "У группы {$lesson->group?->name} уже есть занятие на {$targetNumber}-й паре {$targetDate}."];
        }

        if ($lesson->group && ! $lesson->group->isAvailableOn($targetDate, $targetNumber)) {
            $warnings[] = ['severity' => 'warning', 'type' => 'group_shift_mismatch', 'message' => "Группа {$lesson->group->name} по графику не занимается на {$targetNumber}-й паре."];
        }

        if ($lesson->teacher && ! $lesson->teacher->isAvailableOn($targetDate, $targetNumber)) {
            $warnings[] = ['severity' => 'warning', 'type' => 'teacher_unavailability', 'message' => "Преподаватель {$lesson->teacher->short_name} недоступен на {$targetNumber}-й паре {$targetDate}."];
        }

        if (empty($lesson->discipline_id) || empty($lesson->teacher_id) || empty($lesson->room_id)) {
            $warnings[] = ['severity' => 'warning', 'type' => 'incomplete', 'message' => 'Неполные данные: не указаны дисциплина/преподаватель/аудитория.'];
        }

        $isPracticeDay = false;
        if ($lesson->group) {
            $isPracticeDay = $lesson->group->isOnPractice(Carbon::parse($targetDate));
            if ($isPracticeDay) {
                $warnings[] = ['severity' => 'warning', 'type' => 'practice_overlap', 'message' => "Группа {$lesson->group->name} в этот день на практике по учебному плану."];
            }
        }

        $canApply = collect($conflicts)->where('severity', 'error')->isEmpty() && ! $isLocked && ! ($fromDate === $targetDate && $fromNumber === $targetNumber);

        $this->pendingMoveLessonId = $lesson->id;
        $this->pendingMoveDate = $targetDate;
        $this->pendingMoveNumber = $targetNumber;
        $this->moveReason = '';
        $this->movePreview = [
            'lessonId' => $lesson->id,
            'from' => ['date' => $fromDate, 'number' => $fromNumber],
            'to' => ['date' => $targetDate, 'number' => $targetNumber],
            'lesson' => [
                'id' => $lesson->id,
                'group' => $lesson->group?->name,
                'teacher' => $lesson->teacher?->short_name,
                'room' => $lesson->room?->number,
                'discipline' => $lesson->discipline?->display_name,
            ],
            'affected' => [
                'group' => $lesson->group?->name,
                'teacher' => $lesson->teacher?->short_name,
                'room' => $lesson->room?->number ? ('№'.$lesson->room->number) : null,
            ],
            'conflicts' => $conflicts,
            'warnings' => $warnings,
            'canApply' => $canApply,
            'isLocked' => $isLocked,
            'isSameSlot' => $fromDate === $targetDate && $fromNumber === $targetNumber,
        ];
        $this->showMovePreview = true;
    }

    // ── Перетаскивание и умная замена (MovePlanner) ─────────────────────

    /**
     * Цвет ячеек недели при перетаскивании пары: ok / warn / bad + что случится.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Renderless] // только данные для подсветки — сетку не перерисовываем
    public function moveHeatmap(int $lessonId, MovePlanner $planner): array
    {
        $this->authorize('update', ScheduleLesson::findOrFail($lessonId));

        return $planner->heatmap($lessonId);
    }

    /**
     * Перенос (или обмен) пары перетаскиванием. Жёлтые и красные ходы требуют
     * отдельного подтверждения диспетчера.
     *
     * @return array{ok: bool, needConfirm?: bool, status?: string, title?: string, messages?: array<int, array{level: string, text: string}>}
     */
    public function applyPlannedMove(int $lessonId, string $date, int $slot, bool $confirmed, MovePlanner $planner, ScheduleMutationService $mutator): array
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        $this->authorize('update', $lesson);

        return $this->applyPlan($planner->plan($lessonId, ['type' => 'move', 'date' => $date, 'slot' => $slot]), $confirmed, $mutator);
    }

    /**
     * Проблемы текущей недели для кнопки «Показать проблемы» (режимы по группам / кафедре).
     *
     * @return array{cells: array<string, array<string, mixed>>, counts: array{bad: int, warn: int}, list: array<int, array<string, string>>}
     */
    #[Renderless] // только данные для подсветки — сетку не перерисовываем
    public function problemMap(MovePlanner $planner): array
    {
        if (! $this->versionId || ! in_array($this->viewMode, ['group', 'department'], true)) {
            return ['cells' => [], 'counts' => ['bad' => 0, 'warn' => 0], 'list' => []];
        }
        $groupIds = match (true) {
            $this->viewMode === 'group' && $this->viewId > 0 => [$this->viewId],
            $this->viewMode === 'department' && $this->viewId > 0 => Group::where('department_id', $this->viewId)->pluck('id')->all(),
            default => null,
        };

        return $planner->problemMap((int) $this->versionId, $this->weekStart, $groupIds);
    }

    /**
     * Окно «Подробнее» у проблемы: недельный календарь группы / преподавателя / кабинета.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function problemCalendar(string $type, int $id, MovePlanner $planner): array
    {
        if (! $this->versionId || ! in_array($type, ['group', 'teacher', 'room'], true)) {
            return [];
        }

        return $planner->entityCalendar((int) $this->versionId, $this->weekStart, $type, $id);
    }

    /**
     * «+ Добавить» в пустой ячейке группы: варианты «дисциплина — преподаватель», проверенные
     * на эту ячейку (день, смена, корпус, кабинет, окна, лимиты).
     */
    public function openAddSmart(string $date, int $lessonNumber, int $groupId, MovePlanner $planner): void
    {
        $this->authorize('create', ScheduleLesson::class);
        $version = $this->versionId ? ScheduleVersion::find($this->versionId) : null;
        if (! $version) {
            $this->addLesson($date, $lessonNumber, $groupId);

            return;
        }
        if ($version->status === 'published') {
            session()->flash('error', 'Это расписание опубликовано. Сначала переведите его в черновик.');

            return;
        }
        $this->closeSmart();
        $group = Group::find($groupId);
        $this->smartMode = 'add';
        $this->smartAdd = [
            'date' => Carbon::parse($date)->format('Y-m-d'), 'slot' => $lessonNumber, 'group_id' => $groupId,
            'group' => $group?->name ?? '',
            'title' => ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'][Carbon::parse($date)->dayOfWeekIso].' '.Carbon::parse($date)->format('d.m').', '.$lessonNumber.' пара',
        ];
        $this->smartPreviewKey = $groupId.'|'.$this->smartAdd['date'].'|'.$lessonNumber;
        $this->smartOptions = $planner->addOptions((int) $version->id, $groupId, $this->smartAdd['date'], $lessonNumber);
    }

    /** «+ Добавить» в режиме «По преподавателям»: что этот преподаватель может провести в эту пару. */
    public function openAddSmartForTeacher(string $date, int $lessonNumber, int $teacherId, MovePlanner $planner): void
    {
        $this->authorize('create', ScheduleLesson::class);
        $version = $this->versionId ? ScheduleVersion::find($this->versionId) : null;
        if (! $version) {
            $this->addLesson($date, $lessonNumber, $teacherId);

            return;
        }
        if ($version->status === 'published') {
            session()->flash('error', 'Это расписание опубликовано. Сначала переведите его в черновик.');

            return;
        }
        $this->closeSmart();
        $teacher = Teacher::find($teacherId);
        $this->smartMode = 'add';
        $this->smartAdd = [
            'date' => Carbon::parse($date)->format('Y-m-d'), 'slot' => $lessonNumber, 'group_id' => null, 'teacher_id' => $teacherId,
            'group' => $teacher?->short_name ?? '',
            'title' => ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'][Carbon::parse($date)->dayOfWeekIso].' '.Carbon::parse($date)->format('d.m').', '.$lessonNumber.' пара',
        ];
        $this->smartOptions = $planner->teacherAddOptions((int) $version->id, $teacherId, $this->smartAdd['date'], $lessonNumber);
    }

    public function openManualAdd(): void
    {
        $add = $this->smartAdd;
        $this->closeSmart();
        if ($add) {
            $this->addLesson($add['date'], (int) $add['slot'], (int) ($add['group_id'] ?? $add['teacher_id'] ?? 0));
        }
    }

    public function openSmart(int $lessonId, MovePlanner $planner): void
    {
        $this->smartMode = 'lesson';
        $this->smartAdd = null;
        $lesson = ScheduleLesson::with(['discipline', 'teacher', 'group', 'room.building'])->findOrFail($lessonId);
        $this->authorize('update', $lesson);

        $this->smartLessonId = $lesson->id;
        $this->smartLesson = [
            'discipline' => $lesson->discipline?->display_short_name ?? '—',
            'teacher' => $lesson->teacher?->short_name ?? '—',
            'group' => $lesson->group?->name ?? '',
            'room' => $lesson->is_distance ? 'д/о' : ($lesson->room_id ? $planner->roomLabel((int) $lesson->room_id) : '—'),
            'when' => ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'][Carbon::parse($lesson->date)->dayOfWeekIso].' '.Carbon::parse($lesson->date)->format('d.m').', '.$lesson->lesson_number.' пара',
        ];
        $this->setSmartTab($this->smartTab, $planner);
    }

    public function setSmartTab(string $tab, MovePlanner $planner): void
    {
        if (! $this->smartLessonId) {
            return;
        }
        $this->smartTab = in_array($tab, ['time', 'teacher', 'room', 'replace', 'why'], true) ? $tab : 'time';
        $this->smartSelected = null;
        $this->smartPreviewKey = null;
        $this->smartWhy = $this->smartTab === 'why' ? app(LessonExplainer::class)->explain($this->smartLessonId) : [];
        $this->smartOptions = match ($this->smartTab) {
            'why' => [],
            'teacher' => $planner->teacherOptions($this->smartLessonId),
            'room' => $planner->roomOptions($this->smartLessonId),
            'replace' => $planner->replaceOptions($this->smartLessonId),
            default => $planner->timeOptions($this->smartLessonId),
        };
    }

    public function selectSmartOption(int $index): void
    {
        if (! isset($this->smartOptions[$index])) {
            return;
        }
        $this->smartSelected = $index;
        if ($this->smartMode !== 'add') {
            $this->smartPreviewKey = $this->smartOptions[$index]['key'] ?? null;
        }
    }

    /** Двойной клик по варианту — выбрать и сразу применить. */
    public function applySmartOption(int $index, MovePlanner $planner, ScheduleMutationService $mutator): void
    {
        if (! isset($this->smartOptions[$index])) {
            $this->selectSmartOption($index);

            return;
        }
        $this->selectSmartOption($index);
        $this->applySmart($planner, $mutator);
    }

    public function applySmart(MovePlanner $planner, ScheduleMutationService $mutator): void
    {
        $option = $this->smartOptions[$this->smartSelected ?? -1] ?? null;
        if ($this->smartMode === 'add' && $this->smartAdd && $option) {
            $this->authorize('create', ScheduleLesson::class);
            $groupId = (int) ($option['group_id'] ?? $this->smartAdd['group_id']);
            $plan = $planner->planAddLesson((int) $this->versionId, $groupId, $this->smartAdd['date'], (int) $this->smartAdd['slot'], (int) $option['discipline_id'], (int) $option['teacher_id']);
            $plan['title'] = 'добавлена пара '.$this->smartAdd['title'].(empty($this->smartAdd['group_id']) ? ' · '.(Group::find($groupId)?->name ?? '') : '');
            $result = $this->applySmartPlan($plan, $mutator);
            if ($result['ok']) {
                $this->closeSmart();
            } else {
                session()->flash('error', collect($result['messages'] ?? [])->pluck('text')->implode(' '));
            }

            return;
        }
        if (! $this->smartLessonId || ! $option) {
            return;
        }
        $this->authorize('update', ScheduleLesson::findOrFail($this->smartLessonId));

        if ($this->smartTab === 'replace') {
            $plan = $planner->planReplaceLesson($this->smartLessonId, (int) $option['discipline_id'], (int) $option['teacher_id']);
            $plan['title'] = 'замена: '.$plan['title'];
            $result = $this->applySmartPlan($plan, $mutator);
            if ($result['ok']) {
                $this->closeSmart();
            } else {
                session()->flash('error', collect($result['messages'] ?? [])->pluck('text')->implode(' '));
            }

            return;
        }

        $change = match ($this->smartTab) {
            'teacher' => ['type' => 'teacher', 'teacher_id' => (int) $option['teacher_id']],
            'room' => ['type' => 'room', 'room_id' => (int) $option['room_id']],
            default => ['type' => 'move', 'date' => $option['date'], 'slot' => (int) $option['slot']],
        };
        $result = $this->applySmartPlan($planner->plan($this->smartLessonId, $change), $mutator);
        if ($result['ok']) {
            $this->closeSmart();
        } else {
            session()->flash('error', collect($result['messages'] ?? [])->pluck('text')->implode(' '));
        }
    }

    public function closeSmart(): void
    {
        $this->dispatch('smart-closed');
        $this->smartLessonId = null;
        $this->smartLesson = null;
        $this->smartMode = 'lesson';
        $this->smartAdd = null;
        $this->smartOptions = [];
        $this->smartWhy = [];
        $this->smartSelected = null;
        $this->smartPreviewKey = null;
        $this->smartConfirmPending = false;
        $this->smartConfirmMessage = '';
    }

    /**
     * Manual changes with warnings or errors require an explicit dispatcher confirmation.
     * The plan is recalculated on confirmation so stale options cannot be applied silently.
     *
     * @param  array<string, mixed>  $plan
     */
    private function applySmartPlan(array $plan, ScheduleMutationService $mutator): array
    {
        if (in_array($plan['status'] ?? 'bad', ['warn', 'bad'], true) && ! $this->smartConfirmPending) {
            $this->smartConfirmPending = true;
            $this->smartConfirmMessage = collect($plan['messages'] ?? [])
                ->pluck('text')
                ->filter()
                ->implode(' ');

            return ['ok' => false, 'needConfirm' => true, 'messages' => $plan['messages'] ?? []];
        }

        $this->smartConfirmPending = false;
        $this->smartConfirmMessage = '';

        return $this->applyPlan($plan, true, $mutator);
    }

    public function openManualEdit(): void
    {
        $id = $this->smartLessonId;
        $this->closeSmart();
        if ($id) {
            $this->editLesson($id);
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{ok: bool, needConfirm?: bool, status?: string, title?: string, messages?: array<int, array{level: string, text: string}>}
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

        $this->loadWeek();
        $this->dispatch('schedule-changed');
        session()->flash('message', 'Готово: '.$plan['title']);

        return ['ok' => true] + $answer;
    }

    public function cancelMovePreview(): void
    {
        $this->showMovePreview = false;
        $this->movePreview = null;
        $this->pendingMoveLessonId = null;
        $this->pendingMoveDate = null;
        $this->pendingMoveNumber = null;
        $this->moveReason = '';
    }

    public function applyMove(ScheduleMutationService $mutator): void
    {
        if (! $this->movePreview || ! $this->pendingMoveLessonId || ! $this->pendingMoveDate || ! $this->pendingMoveNumber) {
            return;
        }

        if (! $this->movePreview['canApply']) {
            session()->flash('error', 'Перемещение заблокировано из-за конфликтов.');

            return;
        }

        $lesson = ScheduleLesson::findOrFail($this->pendingMoveLessonId);
        $this->authorize('update', $lesson);

        $isPublished = $lesson->version?->status === 'published';
        if ($isPublished && blank($this->moveReason)) {
            $this->addError('moveReason', 'Укажите причину изменения опубликованного расписания.');

            return;
        }

        try {
            $mutator->update($lesson, [
                'date' => $this->pendingMoveDate,
                'lesson_number' => $this->pendingMoveNumber,
            ], user: auth()->user(), reason: $this->moveReason ?: 'Drag-and-drop перенос');
        } catch (ValidationException $e) {
            $this->movePreview['conflicts'][] = ['severity' => 'error', 'type' => 'validation', 'message' => collect($e->errors())->flatten()->implode(' ')];
            $this->movePreview['canApply'] = false;

            return;
        }

        $this->showMovePreview = false;
        $this->movePreview = null;
        $this->pendingMoveLessonId = null;
        $this->pendingMoveDate = null;
        $this->pendingMoveNumber = null;
        $this->moveReason = '';
        $this->loadWeek();
        $this->dispatch('schedule-changed');
        session()->flash('message', 'Занятие перемещено.');
    }
}
