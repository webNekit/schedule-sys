<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\Group;
use App\Models\Holiday;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\Vacation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Livewire\Component;

class PublicView extends Component
{
    public string $viewMode = 'group';

    public int $viewId = 0;

    public string $weekStart = '';

    /*
     * Данные расписания считаются на сервере при каждой отрисовке и не входят
     * в состояние Livewire (иначе мегабайты пар гоняются через браузер при каждом клике).
     */
    protected array $scheduleData = [];

    protected bool $dataLoaded = false;

    /**
     * Каникулы/праздники текущей недели, keyed by date (Y-m-d).
     *
     * @var array<string, array{label: string, type: string}>
     */
    protected array $vacationData = [];

    public ?int $versionId = null;

    public function mount(Request $request): void
    {
        $verId = $request->query('version');
        if ($verId) {
            $this->versionId = (int) $verId;
            $ver = ScheduleVersion::find($this->versionId);
            if ($ver) {
                $this->weekStart = $ver->date_from instanceof Carbon
                    ? Carbon::parse($ver->date_from)->startOfWeek(Carbon::MONDAY)->format('Y-m-d')
                    : Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
            }
        }

        $qMode = $request->query('viewMode');
        if ($qMode && in_array($qMode, ['group', 'teacher', 'room'], true)) {
            $this->viewMode = $qMode;
        }

        $qId = $request->query('viewId');
        if ($qId) {
            $this->viewId = (int) $qId;
        }

        if ($this->weekStart === '') {
            $this->weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        }

        $this->loadWeek();
    }

    public function loadWeek(): void
    {
        $this->dataLoaded = true;
        $weekStart = Carbon::parse($this->weekStart);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);

        $this->loadVacations($weekStart, $weekEnd);

        $lessons = ScheduleLesson::with(['group', 'discipline', 'teacher', 'room.building', 'lessonType'])
            ->whereDate('date', '>=', $weekStart->format('Y-m-d'))
            ->whereDate('date', '<=', $weekEnd->format('Y-m-d'))
            ->when($this->versionId, fn ($q) => $q->where('version_id', $this->versionId))
            ->when(
                $this->viewMode === 'group' && $this->viewId > 0,
                fn ($q) => $q->where('group_id', $this->viewId),
            )
            ->when(
                $this->viewMode === 'teacher' && $this->viewId > 0,
                fn ($q) => $q->where('teacher_id', $this->viewId),
            )
            ->when(
                $this->viewMode === 'room' && $this->viewId > 0,
                fn ($q) => $q->where('room_id', $this->viewId),
            )
            ->orderBy('group_id')
            ->orderBy('date')
            ->orderBy('lesson_number')
            ->get();

        $this->scheduleData = $lessons->map(function ($lesson) {
            $data = $lesson->toArray();
            $data['date'] = $lesson->date instanceof Carbon
                ? $lesson->date->format('Y-m-d')
                : $lesson->date;

            return $data;
        })->values()->toArray();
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
            $this->vacationData[$date] ??= [
                'label' => $holiday->name,
                'type' => 'holiday',
            ];
        }
    }

    public function render()
    {
        if (! $this->dataLoaded) {
            $this->loadWeek();
        }

        $gk = $this->viewMode === 'group' ? 'group_id' : ($this->viewMode === 'teacher' ? 'teacher_id' : 'room_id');
        $grouped = collect($this->scheduleData)->groupBy($gk);

        return view('livewire.schedule.public-view', [
            'grouped' => $grouped,
            'vacationData' => $this->vacationData,
            'groups' => Group::active()->orderBy('name')->get(),
            'teachers' => Teacher::active()->orderBy('last_name')->get(),
            'rooms' => Room::with('building')->active()->orderBy('number')->get(),
            'version' => $this->versionId ? ScheduleVersion::find($this->versionId) : ScheduleVersion::where('status', 'published')->latest()->first(),
        ])->layout('components.layouts.public');
    }
}
