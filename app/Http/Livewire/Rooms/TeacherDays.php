<?php

declare(strict_types=1);

namespace App\Http\Livewire\Rooms;

use App\Models\Building;
use App\Models\Department;
use App\Models\Room;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDayRule;
use App\Models\TeacherRoom;
use App\Services\Teachers\TeacherBuildingService;
use App\Services\Teachers\TeacherDayService;
use App\Services\Teachers\WorkScheduleService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Управление аудиториями» → вкладка «Корпус по дням»: преподаватели × Пн–Сб. В ячейке — работает ли
 * преподаватель в этот день, в каком корпусе (или корпусах), на каких парах и сколько пар максимум.
 * Генератор, шаблон недели и проверки соблюдают это строго.
 */
class TeacherDays extends Component
{
    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'dept')]
    public string $departmentId = '';

    /** Корпус: преподаватели, которые работают в нём обычно или в какой-то день. */
    #[Url(as: 'b')]
    public string $buildingId = '';

    /** Только преподаватели, у которых день задан особо (корпус или предел пар). */
    public bool $onlySpecial = false;

    /** Редактируемая ячейка: "teacherId-day". */
    public ?string $editing = null;

    /** @var array{works: bool, pairs: array<int, int>, buildings: array<int, int>, max: ?int} */
    public array $form = ['works' => true, 'pairs' => [], 'buildings' => [], 'max' => null, 'template' => false];

    public ?string $notice = null;

    /** Окно аудиторий преподавателя. */
    public ?int $roomsTeacherId = null;

    /** @var array<int|string, int> аудитория → 1 (основная) | 2 (дополнительная) */
    public array $roomForm = [];

    public function edit(int $teacherId, int $day, TeacherDayService $service): void
    {
        $teacher = Teacher::findOrFail($teacherId);
        $this->roomsTeacherId = null;
        $this->editing = $teacherId.'-'.$day;
        $day = $service->week($teacher)[$day];
        // Без особого корпуса — в окне сразу отмечены обычные корпуса преподавателя.
        $day['buildings'] = $day['buildings'] ?: $day['general'];
        $this->form = $day;
    }

    public function toggle(string $field, int $value): void
    {
        $list = array_map('intval', $this->form[$field] ?? []);
        $this->form[$field] = in_array($value, $list, true) ? array_values(array_diff($list, [$value])) : array_values(array_merge($list, [$value]));
        sort($this->form[$field]);
    }

    public function save(TeacherDayService $service): void
    {
        if (! $this->editing) {
            return;
        }
        [$teacherId, $day] = array_map('intval', explode('-', $this->editing));
        $teacher = Teacher::findOrFail($teacherId);
        $form = $this->form;
        // Отмечены ровно обычные корпуса — день «как обычно», особого правила не нужно.
        $chosen = array_map('intval', $form['buildings'] ?? []);
        $general = TeacherBuilding::where('teacher_id', $teacherId)->pluck('building_id')->map(fn ($id) => (int) $id)->all();
        sort($chosen);
        sort($general);
        if ($chosen === $general) {
            $form['buildings'] = [];
        }
        $service->saveDay($teacher, $day, $form);
        $this->notice = ($teacher->short_name ?: $teacher->last_name).', '.TeacherDayService::DAYS[$day].': '
            .$service->label($service->week($teacher->fresh())[$day], $service->buildingNames());
        $this->editing = null;
    }

    /** Обычный корпус преподавателя (как в карточке преподавателя): добавить или снять. */
    public function toggleGeneral(int $teacherId, int $buildingId, TeacherBuildingService $buildings): void
    {
        $teacher = Teacher::findOrFail($teacherId);
        $has = TeacherBuilding::where('teacher_id', $teacherId)->where('building_id', $buildingId)->exists();
        $has ? $buildings->remove([$teacherId], $buildingId) : $buildings->add([$teacherId], $buildingId);
        $name = Building::whereKey($buildingId)->value('short_name') ?: Building::whereKey($buildingId)->value('name');
        $this->notice = ($teacher->short_name ?: $teacher->last_name).': '.($has ? 'снят корпус ' : 'добавлен корпус ').$name;
    }

    /** Открыть аудитории преподавателя (основные и дополнительные). */
    public function editRooms(int $teacherId): void
    {
        $this->editing = null;
        $this->roomsTeacherId = $teacherId;
        $this->roomForm = TeacherRoom::where('teacher_id', $teacherId)->get()
            ->mapWithKeys(fn (TeacherRoom $r) => [(int) $r->room_id => (int) $r->priority <= 1 ? 1 : 2])->all();
    }

    /** Щелчок по аудитории: не его → основная → дополнительная → не его. */
    public function cycleRoom(int $roomId): void
    {
        $next = match ((int) ($this->roomForm[$roomId] ?? 0)) {
            0 => 1,
            1 => 2,
            default => 0,
        };
        if ($next === 0) {
            unset($this->roomForm[$roomId]);
        } else {
            $this->roomForm[$roomId] = $next;
        }
    }

    public function saveRooms(TeacherBuildingService $service): void
    {
        if (! $this->roomsTeacherId) {
            return;
        }
        $teacher = Teacher::findOrFail($this->roomsTeacherId);
        $chosen = collect($this->roomForm)->mapWithKeys(fn ($priority, $roomId) => [(int) $roomId => (int) $priority]);
        $before = TeacherRoom::where('teacher_id', $teacher->id)->pluck('room_id')->map(fn ($id) => (int) $id);
        $rooms = Room::whereIn('id', $chosen->keys()->merge($before)->unique())->get(['id', 'building_id']);
        $pref = 0;
        $poss = 0;
        foreach ($rooms->groupBy('building_id') as $buildingId => $list) {
            $ids = $list->pluck('id')->map(fn ($id) => (int) $id);
            $result = $service->setRooms($teacher->id, (int) $buildingId,
                $ids->filter(fn ($id) => ($chosen[$id] ?? 0) === 1)->values()->all(),
                $ids->filter(fn ($id) => ($chosen[$id] ?? 0) === 2)->values()->all());
            $pref += $result['preferred'];
            $poss += $result['possible'];
        }
        $this->notice = ($teacher->short_name ?: $teacher->last_name).": аудитории сохранены — основных {$pref}, дополнительных {$poss}";
        $this->roomsTeacherId = null;
    }

    /** Быстро: день — выходной. */
    public function dayOff(int $teacherId, int $day, TeacherDayService $service): void
    {
        $teacher = Teacher::findOrFail($teacherId);
        $service->saveDay($teacher, $day, ['works' => false]);
        $this->notice = ($teacher->short_name ?: $teacher->last_name).', '.TeacherDayService::DAYS[$day].': не работает';
        if ($this->editing === $teacherId.'-'.$day) {
            $this->editing = null;
        }
    }

    public function render(TeacherDayService $service, WorkScheduleService $schedules)
    {
        $special = TeacherDayRule::distinct()->pluck('teacher_id')->map(fn ($id) => (int) $id)->all();
        $needle = mb_strtolower(trim($this->search));
        $teachers = Teacher::with('department:id,name,short_name')->where('is_active', true)
            ->when($this->departmentId !== '', fn ($q) => $q->where('department_id', (int) $this->departmentId))
            ->when($this->onlySpecial, fn ($q) => $q->whereIn('id', $special))
            ->when($this->buildingId !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('id', TeacherBuilding::where('building_id', (int) $this->buildingId)->select('teacher_id'))
                ->orWhereIn('id', TeacherDayRule::whereJsonContains('building_ids', (int) $this->buildingId)->select('teacher_id'))))
            ->orderBy('last_name')->orderBy('first_name')->get()
            ->filter(fn (Teacher $t) => $needle === '' || str_contains(mb_strtolower($t->last_name.' '.$t->first_name.' '.$t->short_name), $needle))
            ->take(150)->values();

        $roomNumbers = Room::pluck('number', 'id');
        $teacherRooms = TeacherRoom::whereIn('teacher_id', $teachers->pluck('id'))->orderBy('priority')->get()->groupBy('teacher_id');

        return view('livewire.rooms.teacher-days', [
            'rows' => $teachers->map(fn (Teacher $t) => ['teacher' => $t, 'week' => $service->week($t),
                'rooms' => ($teacherRooms[$t->id] ?? collect())->map(fn (TeacherRoom $r) => ['number' => (string) ($roomNumbers[$r->room_id] ?? '?'), 'main' => (int) $r->priority <= 1])->sortBy('number', SORT_NATURAL)->values()->all()])->all(),
            'roomBuildings' => $this->roomsTeacherId ? Room::with('roomType:id,name')->where('is_active', true)->orderBy('sort_order')->orderBy('number')->get()
                ->groupBy('building_id')->all() : [],
            'buildings' => $service->buildingNames(),
            'days' => TeacherDayService::DAYS,
            'maxPair' => $schedules->maxPair(),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'specialCount' => count($special),
        ]);
    }
}
