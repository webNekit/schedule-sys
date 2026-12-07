<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Models\HoursTracking;
use App\Models\Room;
use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\ReplacementCandidateRanker;
use App\Services\Schedule\ScheduleMutationService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

class ReplacementFinder extends Component
{
    use AuthorizesRequests;

    /** Вкладка: замена одной пары или отсутствие преподавателя на период. */
    #[Url]
    public string $mode = 'lesson';

    public string $date;

    public ?int $lessonNumber = null;

    public ?int $groupId = null;

    public ?int $disciplineId = null;

    public ?int $buildingId = null;

    public string $groupSearch = '';

    public string $disciplineSearch = '';

    public string $buildingSearch = '';

    public int $wizardStep = 1;

    public ?int $selectedLessonId = null;

    public ?string $reason = null;

    public ?int $selectedCandidateId = null;

    public ?int $activeVersionId = null;

    public ?int $lastChangeId = null;

    public ?int $lastReplacementLessonId = null;

    public array $reasonOptions = ['illness' => 'Болезнь', 'business_trip' => 'Командировка', 'vacation' => 'Отпуск', 'other' => 'Другая причина'];

    public function mount(): void
    {
        $this->date = Carbon::now()->toDateString();
        $this->activeVersionId = ScheduleVersion::where('status', 'published')->latest()->value('id') ?? ScheduleVersion::where('status', 'draft')->latest()->value('id');
    }

    public function updatedDate(): void
    {
        $this->lessonNumber = null;
        $this->selectedLessonId = null;
        $this->wizardStep = 1;
        $this->selectedCandidateId = null;
    }

    public function updatedActiveVersionId(): void
    {
        $this->selectedCandidateId = null;
    }

    public function selectGroup(int $id, string $name): void
    {
        $this->groupId = $id > 0 ? $id : null;
        $this->groupSearch = $id > 0 ? $name : '';
        $this->buildingId = null;
        $this->buildingSearch = '';
        $this->lessonNumber = null;
        $this->disciplineId = null;
        $this->disciplineSearch = '';
        $this->selectedLessonId = null;
        $this->selectedCandidateId = null;
        if ($id > 0) {
            $this->wizardStep = max($this->wizardStep, 1);
        }
    }

    public function selectBuilding(int $id, string $name): void
    {
        $this->buildingId = $id > 0 ? $id : null;
        $this->buildingSearch = $name ?: 'Все корпуса';
    }

    public function selectLesson(int $number): void
    {
        $this->lessonNumber = (int) $number;
        $this->selectedLessonId = null;
        $this->selectedCandidateId = null;
    }

    public function selectDiscipline(int $id, string $name): void
    {
        $this->disciplineId = $id > 0 ? $id : null;
        $this->disciplineSearch = $id > 0 ? $name : '';
        $this->selectedCandidateId = null;
    }

    public function selectLessonFromGrid(int $lessonId): void
    {
        $lesson = ScheduleLesson::find($lessonId);
        if (! $lesson) {
            return;
        } $this->selectedLessonId = $lesson->id;
        $this->groupId = $lesson->group_id;
        $this->groupSearch = $lesson->group?->name ?? '';
        $this->disciplineId = $lesson->discipline_id;
        $this->disciplineSearch = $lesson->discipline?->name ?? '';
        $this->lessonNumber = $lesson->lesson_number;
        $this->buildingId = $lesson->building_id;
        $this->buildingSearch = $lesson->building?->name ?? '';
        $this->date = $lesson->date instanceof Carbon ? $lesson->date->format('Y-m-d') : (string) $lesson->date;
        $this->activeVersionId = $lesson->version_id;
        $this->wizardStep = 2;
        $this->selectedCandidateId = null;
    }

    public function goToStep(int $step): void
    {
        if ($step < 1 || $step > 5) {
            return;
        } if ($step === 2 && ! $this->selectedLessonId && ! $this->isSelectionComplete) {
            return;
        } if ($step === 3 && ! $this->reason) {
            return;
        } if ($step === 4 && ! $this->selectedCandidateId) {
            return;
        } $this->wizardStep = $step;
    }

    public function selectReason(string $reason): void
    {
        $this->reason = $reason;
        $this->wizardStep = 3;
    }

    public function selectCandidate(int $teacherId): void
    {
        $this->selectedCandidateId = $teacherId;
        $this->wizardStep = 4;
    }

    public function backToCandidates(): void
    {
        $this->wizardStep = 3;
    }

    #[Computed]
    public function isSelectionComplete(): bool
    {
        return ! empty($this->groupId) && ! empty($this->lessonNumber) && ! empty($this->disciplineId);
    }

    #[Computed]
    public function filteredGroups()
    {
        return Group::where('is_active', true)->when($this->groupSearch, fn ($q) => $q->where('name', 'like', '%'.$this->groupSearch.'%'))->orderBy('name')->get();
    }

    #[Computed]
    public function filteredDisciplines()
    {
        if (! $this->groupId) {
            return collect();
        } $group = Group::find($this->groupId);
        if (! $group) {
            return collect();
        } $currentYear = AcademicYear::where('is_current', true)->first();
        $semesterNum = $group->getCurrentSemester(Carbon::parse($this->date));
        $planQuery = GroupCurriculumAssignment::where('group_id', $group->id)->where('is_active', true);
        $planId = $currentYear ? ($planQuery->clone()->where('academic_year_id', $currentYear->id)->value('curriculum_plan_id') ?? $planQuery->value('curriculum_plan_id')) : $planQuery->value('curriculum_plan_id');
        if (! $planId) {
            return collect();
        }

        return CurriculumDiscipline::where('curriculum_plan_id', $planId)->whereHas('semesters', fn ($q) => $q->where('semester_number', $semesterNum))->with(['semesters' => fn ($q) => $q->where('semester_number', $semesterNum)])->when($this->disciplineSearch, fn ($q) => $q->where('name', 'like', '%'.$this->disciplineSearch.'%'))->get()->groupBy(fn ($d) => trim(($d->code ?? '').' '.$d->name))->map(function ($groupItems) use ($group, $currentYear) {
            $first = $groupItems->first();
            $totalHours = 0;
            $conductedHours = 0;
            foreach ($groupItems as $disc) {
                $semester = $disc->semesters->first();
                if (! $semester) {
                    continue;
                } $totalHours += (int) ($semester->hours_total ?? 0);
                $conductedHours += (int) HoursTracking::where('group_id', $group->id)->where('discipline_id', $disc->id)->where('semester_id', $semester->id)->where('is_cancelled', false)->where('counts_for_group', true)->sum('hours_conducted');
            } $primaryTeacherQuery = TeacherDiscipline::where('discipline_id', $first->id)->where('is_primary', true)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id));
            $primaryTeacher = (clone $primaryTeacherQuery)->where('group_id', $group->id)->first()?->teacher?->full_name ?? $primaryTeacherQuery->whereNull('group_id')->first()?->teacher?->full_name;

            return (object) ['id' => $first->id, 'name' => $first->name, 'code' => $first->code, 'total_hours' => $totalHours, 'remaining_hours' => $totalHours - $conductedHours, 'primary_teacher' => $primaryTeacher];
        })->sortBy('name')->values();
    }

    #[Computed]
    public function filteredBuildings()
    {
        return Building::when($this->buildingSearch, fn ($q) => $q->where('name', 'like', '%'.$this->buildingSearch.'%'))->orderBy('name')->get();
    }

    #[Computed]
    public function availableVersions()
    {
        return ScheduleVersion::orderByDesc('date_from')->limit(20)->get();
    }

    #[Computed]
    public function lessonsForGrid()
    {
        if (! $this->groupId && ! $this->date) {
            return collect();
        } $q = ScheduleLesson::with(['group', 'discipline', 'teacher', 'room.building'])->whereDate('date', $this->date)->where('status', '!=', 'cancelled');
        if ($this->activeVersionId) {
            $q->where('version_id', $this->activeVersionId);
        } if ($this->groupId) {
            $q->where('group_id', $this->groupId);
        }

        return $q->orderBy('lesson_number')->get();
    }

    #[Computed]
    public function selectedLesson()
    {
        if ($this->selectedLessonId) {
            return ScheduleLesson::with(['group', 'discipline', 'teacher', 'room.building', 'building'])->find($this->selectedLessonId);
        } if ($this->isSelectionComplete && $this->activeVersionId) {
            return ScheduleLesson::with(['group', 'discipline', 'teacher', 'room.building', 'building'])->where('version_id', $this->activeVersionId)->where('group_id', $this->groupId)->whereDate('date', $this->date)->where('lesson_number', $this->lessonNumber)->where('status', '!=', 'cancelled')->first();
        }

        return null;
    }

    #[Computed]
    public function rankedCandidates()
    {
        if (! $this->isSelectionComplete) {
            return collect();
        } $ranker = app(ReplacementCandidateRanker::class);
        $lessonNumber = $this->lessonNumber ?: 1;

        return $ranker->rankForContext($this->disciplineId, $this->date, $lessonNumber, $this->buildingId, $this->activeVersionId, $this->groupId);
    }

    #[Computed]
    public function previewData(): ?array
    {
        if (! $this->selectedCandidateId || ! $this->isSelectionComplete) {
            return null;
        } $original = $this->selectedLesson;
        $candidate = Teacher::with(['position'])->find($this->selectedCandidateId);
        if (! $candidate) {
            return null;
        } $prefRoom = $candidate->rooms->first()?->room;
        $before = $original ? ['discipline' => $original->discipline?->display_name ?? $this->disciplineSearch, 'teacher' => $original->teacher?->full_name ?? '—', 'room' => $original->room ? '№'.$original->room->number : '—', 'building' => $original->building?->name ?? $original->room?->building?->name ?? '—', 'group' => $original->group?->name ?? Group::find($this->groupId)?->name ?? '—', 'date' => $this->date, 'lesson_number' => $this->lessonNumber] : ['discipline' => CurriculumDiscipline::find($this->disciplineId)?->name ?? $this->disciplineSearch, 'teacher' => '—', 'room' => '—', 'building' => $this->buildingSearch ?: '—', 'group' => Group::find($this->groupId)?->name ?? '—', 'date' => $this->date, 'lesson_number' => $this->lessonNumber];
        $after = ['discipline' => CurriculumDiscipline::find($this->disciplineId)?->name ?? $this->disciplineSearch, 'teacher' => $candidate->full_name, 'room' => $prefRoom ? '№'.$prefRoom->number : '—', 'building' => $prefRoom?->building?->name ?? Building::find($this->buildingId)?->name ?? '—', 'group' => Group::find($this->groupId)?->name ?? '—', 'date' => $this->date, 'lesson_number' => $this->lessonNumber];
        $affectedGroups = Group::where('id', $this->groupId)->get(['id', 'name']);
        $affectedTeachers = collect();
        if ($original?->teacher) {
            $affectedTeachers->push($original->teacher);
        } $affectedTeachers->push($candidate);
        $affectedTeachers = $affectedTeachers->unique('id')->values();
        $conflicts = [];
        if ($this->activeVersionId) {
            try {
                $checker = app(ConflictCheckerService::class);
                $all = $checker->checkVersionForRange($this->activeVersionId, $this->date, $this->date);
                $conflicts = collect($all)->filter(fn ($c) => ($c['teacher_id'] ?? null) == $candidate->id || ($c['group_id'] ?? null) == $this->groupId)->values()->toArray();
            } catch (\Throwable $e) {
                $conflicts = [];
            }
        }

        return ['before' => $before, 'after' => $after, 'affectedGroups' => $affectedGroups, 'affectedTeachers' => $affectedTeachers, 'conflicts' => $conflicts];
    }

    #[Computed]
    public function availableTeachers()
    {
        $ranked = $this->rankedCandidates;
        if ($ranked->isNotEmpty()) {
            return $ranked->map(function ($r) {
                $t = $r['teacher'];
                $t->is_replacement_available = $r['is_free'];
                $t->availability_reasons = $r['is_free'] ? [] : array_filter([$r['teaches_subject'] ? null : 'Не ведёт предмет', $r['is_free'] ? null : 'Занят в активной версии']);
                $t->workload_info = $r['workload_info'];
                $t->busy_slots = $r['busy_slots'];
                $t->preferred_room = $r['preferred_room'];
                $t->rank_score = $r['score'];
                $t->rank_explanations = $r['explanations'];
                $t->rank_badges = $r['badges'];

                return $t;
            })->sort(function ($a, $b) {
                if (($a->rank_score ?? 0) !== ($b->rank_score ?? 0)) {
                    return ($b->rank_score ?? 0) <=> ($a->rank_score ?? 0);
                }

                return $a->last_name <=> $b->last_name;
            })->values();
        } $currentYear = AcademicYear::where('is_current', true)->first();
        $teachers = Teacher::with(['position', 'rooms.room', 'disciplines'])->where('is_active', true)->when($this->buildingId, fn ($q) => $q->whereHas('rooms.room', fn ($r) => $r->where('building_id', $this->buildingId)))->when($this->disciplineId, function ($q) use ($currentYear) {
            $target = CurriculumDiscipline::find($this->disciplineId);
            if ($target) {
                $q->whereHas('disciplines', function ($d) use ($target, $currentYear) {
                    $d->where(function ($sq) use ($target) {
                        $sq->where('discipline_id', $this->disciplineId)->orWhereHas('discipline', fn ($dq) => $dq->where('name', $target->name));
                    })->where('planned_hours', '>', 0)->when($currentYear, fn ($cy) => $cy->where('academic_year_id', $currentYear->id));
                });
            }
        })->get();

        return $teachers->map(function ($teacher) use ($currentYear) {
            $reasons = [];
            $isAvailable = true;
            $targetLesson = $this->lessonNumber ?: 1;
            if (! $teacher->isAvailableOn($this->date, $targetLesson)) {
                $isAvailable = false;
                $reasons[] = 'Не рабочий день/часы по графику';
            } if ($this->lessonNumber) {
                $q = ScheduleLesson::where('teacher_id', $teacher->id)->whereDate('date', $this->date)->where('lesson_number', (int) $this->lessonNumber)->where('status', '!=', 'cancelled');
                if ($this->activeVersionId) {
                    $q->where('version_id', $this->activeVersionId);
                } $hasConflict = $q->exists();
                if ($hasConflict) {
                    $isAvailable = false;
                    $reasons[] = 'Уже ведет другую пару в это время';
                }
            } $workloadInfo = null;
            if ($this->disciplineId) {
                $assignment = $teacher->disciplines()->where('discipline_id', $this->disciplineId)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->first();
                if (! $assignment) {
                    $target = CurriculumDiscipline::find($this->disciplineId);
                    if ($target) {
                        $assignment = $teacher->disciplines()->whereHas('discipline', fn ($q) => $q->where('name', $target->name))->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->first();
                    }
                } if ($assignment) {
                    $total = (int) ($assignment->planned_hours ?? 0);
                    $actual = (int) HoursTracking::where('teacher_id', $teacher->id)->where('discipline_id', $assignment->discipline_id)->where('is_cancelled', false)->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->sum('hours_conducted');
                    $workloadInfo = ['total' => $total, 'remaining' => $total - $actual];
                }
            } $teacher->is_replacement_available = $isAvailable;
            $teacher->availability_reasons = $reasons;
            $teacher->workload_info = $workloadInfo;
            $q2 = ScheduleLesson::where('teacher_id', $teacher->id)->whereDate('date', $this->date)->where('status', '!=', 'cancelled');
            if ($this->activeVersionId) {
                $q2->where('version_id', $this->activeVersionId);
            } $teacher->busy_slots = $q2->pluck('lesson_number')->unique()->sort()->values()->toArray();
            $prefTeacherRoom = $teacher->rooms->where('priority', 1)->first() ?? $teacher->rooms->first();
            $teacher->preferred_room = $prefTeacherRoom?->room;

            return $teacher;
        })->sort(function ($a, $b) {
            if ($a->is_replacement_available != $b->is_replacement_available) {
                return $b->is_replacement_available <=> $a->is_replacement_available;
            }

            return $a->last_name <=> $b->last_name;
        });
    }

    public function assignReplacement(int $teacherId, ?int $roomId): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        if (! $this->groupId || ! $this->disciplineId || ! $this->lessonNumber) {
            session()->flash('error', 'Сначала выберите группу, пару и предмет.');

            return;
        } $group = Group::find($this->groupId);
        $carbonDate = Carbon::parse($this->date);
        $version = null;
        if ($this->activeVersionId) {
            $version = ScheduleVersion::find($this->activeVersionId);
        } if (! $version) {
            $version = ScheduleVersion::whereDate('date_from', '<=', $this->date)->whereDate('date_to', '>=', $this->date)->whereHas('lessons', fn ($q) => $q->where('group_id', $this->groupId))->latest()->first();
        } if (! $version) {
            $version = ScheduleVersion::where('status', 'draft')->whereDate('date_from', '<=', $this->date)->whereDate('date_to', '>=', $this->date)->latest()->first();
        } if (! $version) {
            $academicYear = AcademicYear::where('is_current', true)->first();
            $version = ScheduleVersion::create(['name' => 'Замена: '.$carbonDate->translatedFormat('d.m.Y'), 'academic_year_id' => $academicYear?->id, 'date_from' => $carbonDate->copy()->startOfWeek(), 'date_to' => $carbonDate->copy()->endOfWeek(), 'status' => 'draft', 'generation_type' => 'manual', 'created_by' => auth()->id()]);
        } $this->activeVersionId = $version->id;
        $original = ScheduleLesson::where('version_id', $version->id)->whereDate('date', $this->date)->where('lesson_number', $this->lessonNumber)->where('group_id', $this->groupId)->where('status', '!=', 'cancelled')->orderBy('id')->get();
        $originalLessonId = $original->first()?->id;
        $lessonTypeId = $original->first()?->lesson_type_id ?? 1;
        $beforeSnapshot = $original->first() ? $original->first()->toArray() : null;
        $this->ensureIndexesAllowCancelled();
        foreach ($original as $lesson) {
            $lesson->update(['status' => 'cancelled']);
        } if ($roomId === null) {
            $cand = Teacher::with('rooms.room')->find($teacherId);
            $roomId = $cand?->rooms->where('priority', 1)->first()?->room?->id ?? $cand?->rooms->first()?->room?->id;
        } $newLesson = ScheduleLesson::create(['version_id' => $version->id, 'date' => $this->date, 'lesson_number' => $this->lessonNumber, 'group_id' => $this->groupId, 'discipline_id' => $this->disciplineId, 'teacher_id' => $teacherId, 'room_id' => $roomId, 'building_id' => $this->buildingId ?: ($roomId ? Room::find($roomId)?->building_id : null), 'shift' => $group->shift, 'is_replacement' => true, 'original_lesson_id' => $originalLessonId, 'lesson_type_id' => $lessonTypeId, 'status' => $version->status === 'published' ? 'published' : 'draft', 'created_by' => auth()->id()]);
        $change = ScheduleChange::create(['version_id' => $version->id, 'schedule_lesson_id' => $newLesson->id, 'original_lesson_id' => $originalLessonId, 'type' => 'replacement', 'before' => $beforeSnapshot, 'after' => $newLesson->fresh()->toArray(), 'reason' => $this->reason ?? 'replacement', 'created_by' => auth()->id()]);
        $this->lastChangeId = $change->id;
        $this->lastReplacementLessonId = $newLesson->id;
        $this->wizardStep = 5;
        session()->flash('message', 'Замена успешно назначена.');
    }

    public function applyWizardReplacement(): void
    {
        if (! $this->selectedCandidateId) {
            session()->flash('error', 'Выберите кандидата.');

            return;
        } $candidate = collect($this->rankedCandidates)->firstWhere(fn ($c) => $c['teacher']->id === $this->selectedCandidateId);
        $roomId = $candidate['preferred_room']->id ?? null;
        $this->assignReplacement($this->selectedCandidateId, $roomId);
    }

    public function revertLastChange(): void
    {
        if (! $this->lastChangeId) {
            $latest = ScheduleChange::where('version_id', $this->activeVersionId)->where('type', 'replacement')->whereNull('reverted_at')->latest()->first();
            if ($latest) {
                $this->lastChangeId = $latest->id;
            }
        } if (! $this->lastChangeId) {
            session()->flash('error', 'Нет изменений для отмены.');

            return;
        } $change = ScheduleChange::find($this->lastChangeId);
        if (! $change) {
            session()->flash('error', 'Запись не найдена.');

            return;
        } app(ScheduleMutationService::class)->revert($change, auth()->user());
        $this->lastChangeId = null;
        $this->lastReplacementLessonId = null;
        $this->wizardStep = 3;
        session()->flash('message', 'Изменение отменено.');
    }

    public function cancelWizard(): void
    {
        $this->wizardStep = 1;
        $this->selectedLessonId = null;
        $this->reason = null;
        $this->selectedCandidateId = null;
    }

    private function ensureIndexesAllowCancelled(): void
    {
        try {
            $driver = DB::getDriverName();
            if (in_array($driver, ['sqlite', 'pgsql'], true)) {
                DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_slot_unique');
                DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_subgroup_unique');
                DB::statement('DROP INDEX IF EXISTS schedule_lessons_teacher_slot_unique');
                DB::statement('DROP INDEX IF EXISTS schedule_lessons_room_slot_unique');
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_group_slot_unique ON schedule_lessons (version_id, group_id, date, lesson_number) WHERE subgroup_id IS NULL AND deleted_at IS NULL AND is_parallel_secondary = 0 AND status != 'cancelled'");
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_group_subgroup_unique ON schedule_lessons (version_id, group_id, date, lesson_number, subgroup_id) WHERE subgroup_id IS NOT NULL AND deleted_at IS NULL AND status != 'cancelled'");
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_teacher_slot_unique ON schedule_lessons (version_id, teacher_id, date, lesson_number) WHERE teacher_id IS NOT NULL AND deleted_at IS NULL AND status != 'cancelled'");
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_room_slot_unique ON schedule_lessons (version_id, room_id, date, lesson_number) WHERE room_id IS NOT NULL AND deleted_at IS NULL AND status != 'cancelled'");
            }
        } catch (\Throwable $e) {
        }
    }

    #[Computed]
    public function groupBusySlots(): array
    {
        if (! $this->groupId) {
            return [];
        } $q = ScheduleLesson::where('group_id', $this->groupId)->whereDate('date', $this->date)->where('status', '!=', 'cancelled');
        if ($this->activeVersionId) {
            $q->where('version_id', $this->activeVersionId);
        }

        return $q->pluck('lesson_number')->unique()->sort()->values()->toArray();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.schedule.replacement-finder');
    }
}
