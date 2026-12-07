<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\BellSchedule;
use App\Models\Group;
use App\Models\Holiday;
use App\Models\SportComplexSlot;
use App\Models\SystemSetting;
use App\Models\Vacation;
use App\Services\GroupPromotionService;
use App\Services\Schedule\SchedulingRuleResolver;
use App\Services\Schedule\SportComplexPlanner;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class SystemSettings extends Component
{
    public array $settings = [];

    public ?int $currentAcademicYearId = null;

    public string $promotionResult = '';

    protected function queryString(): array
    {
        return [];
    }

    public bool $showYearForm = false;

    public string $newYearName = '';

    public int $newYearStart = 0;

    public int $newYearEnd = 0;

    public string $newYearDateStart = '';

    public string $newYearDateEnd = '';

    public array $bellSchedules = [];

    public function mount(): void
    {
        $year = AcademicYear::where('is_current', true)->first();
        $this->currentAcademicYearId = $year?->id;
        $this->loadSettings();
        $this->loadBellSchedules();
    }

    public function loadBellSchedules(): void
    {
        $records = BellSchedule::where('shift_number', 1)->orderBy('lesson_number')->get();
        if ($records->isEmpty()) {
            $records = collect(range(1, 7))->map(fn ($n) => new BellSchedule([
                'lesson_number' => $n,
                'shift_number' => 1,
                'time_start' => sprintf('%02d:%02d', 8 + intdiv(($n - 1) * 100, 60), (($n - 1) * 100) % 60),
                'time_end' => sprintf('%02d:%02d', 9 + intdiv(($n - 1) * 100, 60), (($n - 1) * 100) % 60),
                'is_active' => true,
            ]));
        }
        $fallback = [1 => ['08:15', '09:45'], 2 => ['09:55', '11:25'], 3 => ['11:35', '13:05'], 4 => ['13:15', '14:45'], 5 => ['14:55', '16:25'], 6 => ['16:35', '18:05'], 7 => ['18:15', '19:45']];
        $this->bellSchedules = $records->map(function ($r) use ($fallback) {
            $n = (int) $r->lesson_number;
            $start = $r->time_start ? $r->time_start->format('H:i') : ($fallback[$n][0] ?? '08:00');
            $end = $r->time_end ? $r->time_end->format('H:i') : ($fallback[$n][1] ?? '09:30');

            return ['id' => $r->id, 'lesson_number' => $n, 'time_start' => $start, 'time_end' => $end, 'is_active' => (bool) $r->is_active];
        })->values()->toArray();
        while (count($this->bellSchedules) < 7) {
            $n = count($this->bellSchedules) + 1;
            $this->bellSchedules[] = ['id' => null, 'lesson_number' => $n, 'time_start' => $fallback[$n][0], 'time_end' => $fallback[$n][1], 'is_active' => true];
        }
    }

    public function saveBellSchedules(): void
    {
        foreach ($this->bellSchedules as $row) {
            $n = (int) ($row['lesson_number'] ?? 0);
            if ($n < 1 || $n > 7) {
                continue;
            }
            $start = trim($row['time_start'] ?? '');
            $end = trim($row['time_end'] ?? '');
            if (! preg_match('/^\d{2}:\d{2}$/', $start) || ! preg_match('/^\d{2}:\d{2}$/', $end)) {
                continue;
            }
            BellSchedule::updateOrCreate(
                ['shift_number' => 1, 'lesson_number' => $n],
                ['name' => $n.' пара (1 смена)', 'time_start' => $start, 'time_end' => $end, 'is_active' => true, 'sort_order' => $n]
            );
        }
        $this->loadBellSchedules();
        session()->flash('message', 'Время звонков сохранено');
    }

    public function openYearForm(): void
    {
        $lastYear = AcademicYear::orderBy('year_start', 'desc')->first();
        $nextStart = $lastYear ? $lastYear->year_start + 1 : (int) date('Y');
        $this->newYearStart = $nextStart;
        $nextEnd = $nextStart + 1;
        $this->newYearEnd = $nextEnd;
        $this->newYearName = $nextStart.'/'.$nextEnd;
        $this->newYearDateStart = $nextStart.'-09-01';
        $this->newYearDateEnd = $nextEnd.'-08-31';
        $this->showYearForm = true;
    }

    public function saveAcademicYear(): void
    {
        $this->validate([
            'newYearName' => 'required|string|max:50',
            'newYearStart' => 'required|integer|min:2000|max:2100',
            'newYearEnd' => 'required|integer|min:2000|max:2100',
            'newYearDateStart' => 'required|date',
            'newYearDateEnd' => 'required|date',
        ]);

        $year = AcademicYear::create([
            'name' => $this->newYearName,
            'year_start' => $this->newYearStart,
            'year_end' => $this->newYearEnd,
            'date_start' => $this->newYearDateStart,
            'date_end' => $this->newYearDateEnd,
            'first_semester_start' => $this->newYearDateStart,
            'first_semester_end' => $this->newYearDateEnd,
            'second_semester_start' => $this->newYearDateStart,
            'second_semester_end' => $this->newYearDateEnd,
            'is_current' => false,
        ]);

        $this->currentAcademicYearId = $year->id;
        $this->showYearForm = false;
        $this->newYearName = '';

        session()->flash('message', 'Учебный год создан');
    }

    public function loadSettings(): void
    {
        $records = SystemSetting::where('is_editable', true)->orderBy('group')->orderBy('key')->get();

        $this->settings = $records->mapWithKeys(function ($setting) {
            $value = $setting->value;
            $type = $setting->type;
            // Списки (рабочие дни, номера пар) могли сохраниться строкой «[1,2,3]» / «{"1":[1,2]}» с типом string.
            if ($type !== 'json' && is_string($value) && (str_starts_with(ltrim($value), '[') || str_starts_with(ltrim($value), '{')) && is_array(json_decode($value, true))) {
                $type = 'json';
            }
            if ($type === 'json') {
                $value = json_decode($setting->value, true);
            } elseif ($setting->type === 'integer') {
                $value = (int) $setting->value;
            } elseif ($setting->type === 'boolean') {
                $value = $value === 'true' || $value === '1' || $value === true;
            }

            return [
                $setting->key => [
                    'id' => $setting->id,
                    'value' => $value,
                    'type' => $type,
                    'group' => $setting->group,
                    'label' => $setting->label,
                    'description' => $setting->description,
                ],
            ];
        })->toArray();
    }

    public function save(): void
    {
        foreach ($this->settings as $key => $data) {
            $value = $data['value'];
            $type = $data['type'] ?? 'json';

            if (is_array($value)) {
                $type = 'json';
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            } elseif ($type === 'boolean') {
                $value = $value ? 'true' : 'false';
            } elseif ($type === 'integer') {
                $value = (string) (int) $value;
            }
            SystemSetting::updateOrCreate(
                ['key' => $key],
                ['value' => (string) $value, 'type' => $type],
            );
        }

        $this->loadSettings();

        session()->flash('message', 'Настройки сохранены');
    }

    public function setCurrentAcademicYear(int $yearId): void
    {
        AcademicYear::where('is_current', true)->update(['is_current' => false]);
        AcademicYear::where('id', $yearId)->update(['is_current' => true]);

        $this->currentAcademicYearId = $yearId;

        session()->flash('message', 'Учебный год изменён');
    }

    public function promoteGroups(): void
    {
        $service = app(GroupPromotionService::class);
        $result = $service->promoteAllGroups();

        $this->promotionResult = "Переведено: {$result['promoted']} групп, выпущено: {$result['graduated']}";

        session()->flash('message', $this->promotionResult);
    }

    private function persistSetting(string $key): void
    {
        $data = $this->settings[$key] ?? null;
        if (! $data) {
            return;
        }

        $value = $data['value'];
        $type = $data['type'] ?? 'json';

        if (is_array($value)) {
            $type = 'json';
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        } elseif ($type === 'boolean') {
            $value = $value ? 'true' : 'false';
        } elseif ($type === 'integer') {
            $value = (string) (int) $value;
        }

        SystemSetting::updateOrCreate(
            ['key' => $key],
            ['value' => (string) $value, 'type' => $type],
        );
    }

    public function toggleLessonNumber(string $key, int $num, bool $checked): void
    {
        $current = $this->settings[$key]['value'] ?? [];
        if (! is_array($current)) {
            $current = [];
        }

        if ($checked) {
            $current[] = $num;
            $current = array_unique($current);
        } else {
            $current = array_values(array_filter($current, fn ($v) => (int) $v !== $num));
        }

        sort($current);
        $this->settings[$key]['value'] = $current;
        $this->persistSetting($key);
    }

    public function toggleLessonNumberForDay(string $key, int $day, int $num, bool $checked): void
    {
        $current = $this->settings[$key]['value'] ?? [];
        if (! is_array($current)) {
            $current = [];
        }

        $daySlots = $current[$day] ?? [];

        if ($checked) {
            $daySlots[] = $num;
            $daySlots = array_unique($daySlots);
        } else {
            $daySlots = array_values(array_filter($daySlots, fn ($v) => (int) $v !== $num));
        }

        sort($daySlots);
        $current[$day] = $daySlots;
        $this->settings[$key]['value'] = $current;
        $this->persistSetting($key);
    }

    public function toggleWorkingDay(string $key, int $day, bool $checked): void
    {
        $current = $this->settings[$key]['value'] ?? [];
        if (! is_array($current)) {
            $current = [];
        }

        if ($checked) {
            $current[] = $day;
            $current = array_unique($current);
        } else {
            $current = array_values(array_filter($current, fn ($v) => (int) $v !== $day));
        }

        sort($current);
        $this->settings[$key]['value'] = $current;
        $this->persistSetting($key);
    }

    public string $newHolidayDate = '';

    public string $newHolidayName = '';

    public string $newVacationName = '';

    public string $newVacationStart = '';

    public string $newVacationEnd = '';

    public function addHoliday(): void
    {
        $this->validate(['newHolidayDate' => 'required|date', 'newHolidayName' => 'required|string|max:255']);
        Holiday::create(['date' => $this->newHolidayDate, 'name' => $this->newHolidayName, 'year' => (int) Carbon::parse($this->newHolidayDate)->year]);
        $this->newHolidayDate = '';
        $this->newHolidayName = '';
        session()->flash('message', 'Праздник добавлен');
    }

    public function deleteHoliday(int $id): void
    {
        Holiday::whereKey($id)->delete();
        session()->flash('message', 'Праздник удалён');
    }

    public function addVacation(): void
    {
        $this->validate(['newVacationName' => 'required|string|max:255', 'newVacationStart' => 'required|date', 'newVacationEnd' => 'required|date|after_or_equal:newVacationStart']);
        $year = AcademicYear::where('is_current', true)->first();
        Vacation::create(['name' => $this->newVacationName, 'start_date' => $this->newVacationStart, 'end_date' => $this->newVacationEnd, 'academic_year_id' => $year?->id]);
        $this->newVacationName = '';
        $this->newVacationStart = '';
        $this->newVacationEnd = '';
        session()->flash('message', 'Каникулы добавлены');
    }

    public function deleteVacation(int $id): void
    {
        Vacation::whereKey($id)->delete();
        session()->flash('message', 'Каникулы удалены');
    }

    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::orderBy('year_start', 'desc')->get();
    }

    /**
     * Добавить группу в ячейку. Группа может занимать несколько пар,
     * но не дважды одну и ту же ячейку.
     */
    public function addSportGroup(int $weekday, int $lessonNumber, int $groupId): void
    {
        if ($groupId <= 0 || ! Group::whereKey($groupId)->exists()) {
            return;
        }

        // Физкультура только в разрешённые дни (правило «Выезд в спорткомплекс», по умолчанию пн–пт).
        if (! in_array($weekday, app(SchedulingRuleResolver::class)->sportWeekdays(), true)) {
            return;
        }

        SportComplexSlot::firstOrCreate([
            'group_id' => $groupId,
            'weekday' => $weekday,
            'lesson_number' => $lessonNumber,
        ]);
    }

    public function removeSportGroup(int $slotId): void
    {
        SportComplexSlot::whereKey($slotId)->delete();
    }

    /**
     * Автоматически распределить дни выезда групп в спорткомплекс
     * (пары по смене, равномерная нагрузка на преподавателей физкультуры).
     */
    public function autoAssignSportDays(SportComplexPlanner $planner): void
    {
        $result = $planner->assign();
        $message = "Дни физкультуры распределены: групп {$result['groups']}";
        if (! empty($result['overloaded'])) {
            $message .= '. Перегрузка преподавателей: '.count($result['overloaded']).' — проверьте вручную';
        }
        session()->flash('message', $message);
    }

    public function saveSportSchedule(): void
    {
        session()->flash('message', 'Расписание спорткомплекса сохранено');
    }

    public function render(): mixed
    {
        $groups = collect($this->settings)
            ->groupBy('group')
            ->forget(['generation', 'schedule', null, ''])
            ->filter(fn ($items, $group) => $group !== null && $group !== '');

        return view('livewire.admin.system-settings', [
            'groups' => $groups,
            'academicYears' => $this->academicYears,
            'groupsCount' => Group::where('is_active', true)->count(),
            'holidays' => Holiday::orderBy('date')->get(),
            'vacations' => Vacation::orderBy('start_date')->get(),
        ]);
    }
}
