<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\BellProfile;
use App\Models\BellSchedule;
use App\Models\CalendarDay;
use App\Models\CurriculumPractice;
use App\Models\Group;
use App\Models\Holiday;
use App\Models\Vacation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Управление → «Календарь»: месяц с праздниками, каникулами, переносами рабочих дней, особыми
 * звонками и практиками групп; щелчок по дню — что в этот день. Вкладка «Звонки» — несколько
 * расписаний звонков (основное, сокращённое…). Генератор пропускает праздники и каникулы, в
 * перенесённый день работает «как» указанный день недели.
 */
#[Layout('components.layouts.app')]
class CalendarManager extends Component
{
    private const WEEKDAYS = [1 => 'понедельник', 2 => 'вторник', 3 => 'среда', 4 => 'четверг', 5 => 'пятница', 6 => 'суббота'];

    #[Url(as: 'tab')]
    public string $tab = 'calendar';

    #[Url(as: 'm')]
    public string $month = '';

    public ?string $selected = null;

    /** @var array{kind: string, name: string, as_weekday: ?int, bell_profile_id: ?int, note: string} */
    public array $day = ['kind' => 'normal', 'name' => '', 'as_weekday' => 1, 'bell_profile_id' => null, 'note' => ''];

    public string $vacationName = '';

    public string $vacationStart = '';

    public string $vacationEnd = '';

    public ?int $profileId = null;

    public string $newProfileName = '';

    /** @var array<int, array{time_start: string, time_end: string, is_active: bool}> */
    public array $bells = [];

    public ?string $notice = null;

    public function mount(): void
    {
        $this->month = preg_match('/^\d{4}-\d{2}$/', $this->month) ? $this->month : now()->format('Y-m');
        $this->profileId = BellProfile::defaultId();
        $this->loadBells();
    }

    public function shiftMonth(int $delta): void
    {
        $this->month = Carbon::parse($this->month.'-01')->addMonths($delta)->format('Y-m');
        $this->selected = null;
    }

    public function selectDay(string $date): void
    {
        $this->selected = Carbon::parse($date)->toDateString();
        $holiday = Holiday::whereDate('date', $this->selected)->first();
        $special = CalendarDay::whereDate('date', $this->selected)->first();
        $this->day = [
            'kind' => $holiday ? 'holiday' : ($special?->type === 'workday' ? 'workday' : ($special?->type === 'short' ? 'short' : 'normal')),
            'name' => (string) ($holiday?->name ?? ''),
            'as_weekday' => $special?->as_weekday ?? 1,
            'bell_profile_id' => $special?->bell_profile_id,
            'note' => (string) ($special?->note ?? ''),
        ];
    }

    public function saveDay(): void
    {
        if (! $this->selected) {
            return;
        }
        $date = $this->selected;
        $kind = $this->day['kind'];
        if ($kind === 'holiday' && trim($this->day['name']) === '') {
            $this->addError('day.name', 'Укажите название праздника');

            return;
        }
        DB::transaction(function () use ($date, $kind): void {
            $holiday = Holiday::whereDate('date', $date)->first();
            if ($kind === 'holiday') {
                $holiday ? $holiday->update(['name' => trim($this->day['name'])])
                    : Holiday::create(['date' => $date, 'name' => trim($this->day['name']), 'year' => (int) Carbon::parse($date)->year]);
            } else {
                $holiday?->delete();
            }
            $special = CalendarDay::whereDate('date', $date)->first();
            if (in_array($kind, ['workday', 'short'], true)) {
                $data = [
                    'type' => $kind,
                    'as_weekday' => $kind === 'workday' ? max(1, min(6, (int) $this->day['as_weekday'])) : null,
                    'bell_profile_id' => $this->day['bell_profile_id'] ?: null,
                    'note' => trim($this->day['note']) ?: null,
                ];
                $special ? $special->update($data) : CalendarDay::create(['date' => $date] + $data);
            } else {
                $special?->delete();
            }
        });
        $this->notice = Carbon::parse($date)->format('d.m.Y').': сохранено';
    }

    public function addVacation(): void
    {
        $this->validate([
            'vacationName' => 'required|string|max:255',
            'vacationStart' => 'required|date',
            'vacationEnd' => 'required|date|after_or_equal:vacationStart',
        ], [], ['vacationName' => 'название', 'vacationStart' => 'начало', 'vacationEnd' => 'конец']);
        Vacation::create([
            'name' => $this->vacationName, 'start_date' => $this->vacationStart, 'end_date' => $this->vacationEnd,
            'academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
        ]);
        $this->notice = "Каникулы «{$this->vacationName}» добавлены";
        $this->vacationName = $this->vacationStart = $this->vacationEnd = '';
    }

    public function deleteVacation(int $id): void
    {
        Vacation::whereKey($id)->delete();
        $this->notice = 'Каникулы удалены';
    }

    // ── Звонки ───────────────────────────────────────────────

    public function updatedProfileId(): void
    {
        $this->loadBells();
    }

    private function loadBells(): void
    {
        $this->bells = [];
        if (! $this->profileId) {
            return;
        }
        $isDefault = (int) $this->profileId === (int) BellProfile::defaultId();
        $rows = BellSchedule::withoutGlobalScope('bell_profile')
            ->where(fn ($q) => $isDefault ? $q->where('bell_profile_id', $this->profileId)->orWhereNull('bell_profile_id') : $q->where('bell_profile_id', $this->profileId))
            ->where('shift_number', 1)->get()->keyBy('lesson_number');
        foreach (range(1, 7) as $n) {
            $b = $rows[$n] ?? null;
            $this->bells[$n] = [
                'time_start' => $b?->time_start?->format('H:i') ?? '',
                'time_end' => $b?->time_end?->format('H:i') ?? '',
                'is_active' => $b ? (bool) $b->is_active : false,
            ];
        }
    }

    public function saveBells(): void
    {
        if (! $this->profileId) {
            return;
        }
        foreach ($this->bells as $n => $row) {
            if (($row['time_start'] && ! preg_match('/^\d{1,2}:\d{2}$/', $row['time_start'])) || ($row['time_end'] && ! preg_match('/^\d{1,2}:\d{2}$/', $row['time_end']))) {
                $this->addError('bells', "Пара {$n}: время в формате 08:30");

                return;
            }
        }
        $isDefault = (int) $this->profileId === (int) BellProfile::defaultId();
        foreach ($this->bells as $n => $row) {
            $bell = BellSchedule::withoutGlobalScope('bell_profile')->where('shift_number', 1)->where('lesson_number', $n)
                ->where(fn ($q) => $isDefault ? $q->where('bell_profile_id', $this->profileId)->orWhereNull('bell_profile_id') : $q->where('bell_profile_id', $this->profileId))->first();
            if (! $row['time_start'] || ! $row['time_end']) {
                $bell?->update(['is_active' => false]);

                continue;
            }
            $data = ['time_start' => $row['time_start'], 'time_end' => $row['time_end'], 'is_active' => (bool) $row['is_active'], 'bell_profile_id' => $this->profileId];
            $bell ? $bell->update($data) : BellSchedule::create($data + ['name' => $n.' пара (1 смена)', 'shift_number' => 1, 'lesson_number' => $n, 'sort_order' => $n]);
        }
        $this->notice = 'Звонки «'.BellProfile::find($this->profileId)?->name.'» сохранены';
        $this->loadBells();
    }

    public function createProfile(): void
    {
        $this->validate(['newProfileName' => 'required|string|max:80'], [], ['newProfileName' => 'название']);
        $copyFrom = $this->bells;
        $profile = BellProfile::create(['name' => trim($this->newProfileName), 'is_default' => false]);
        $this->profileId = $profile->id;
        $this->bells = $copyFrom;
        $this->saveBells();
        $this->newProfileName = '';
        $this->notice = "Расписание звонков «{$profile->name}» создано (скопировано с выбранного) — поправьте время и сохраните";
    }

    public function deleteProfile(): void
    {
        $profile = BellProfile::find($this->profileId);
        if (! $profile || $profile->is_default) {
            return;
        }
        BellSchedule::withoutGlobalScope('bell_profile')->where('bell_profile_id', $profile->id)->get()->each->delete();
        $profile->delete();
        $this->profileId = BellProfile::defaultId();
        $this->loadBells();
        $this->notice = 'Расписание звонков удалено';
    }

    /**
     * Практики групп в месяце: дата → [группа (тип)].
     *
     * @return array<string, array<int, string>>
     */
    private function practices(Carbon $from, Carbon $to): array
    {
        $result = [];
        $mid = $from->copy()->addDays(14);
        foreach (Group::where('is_active', true)->orderBy('name')->get() as $group) {
            $assignment = $group->getCurriculumAssignmentForDate($mid);
            if (! $assignment) {
                continue;
            }
            foreach (CurriculumPractice::where('curriculum_plan_id', $assignment->curriculum_plan_id)->where('course_number', $group->current_course)->get() as $p) {
                $start = Carbon::parse($p->start_date);
                $end = Carbon::parse($p->end_date);
                $diff = (($mid->month < 9) ? $mid->year - 1 : $mid->year) - (($start->month < 9) ? $start->year - 1 : $start->year);
                $start->addYears($diff);
                $end->addYears($diff);
                $label = $group->name.' ('.($p->type === 'exam_session' ? 'сессия' : ($p->type === 'edu_practice' ? 'уч. практика' : 'практика')).')';
                for ($d = $start->copy()->max($from); $d->lte($end) && $d->lte($to); $d->addDay()) {
                    $result[$d->toDateString()][] = $label;
                }
            }
        }

        return $result;
    }

    public function render()
    {
        $first = Carbon::parse($this->month.'-01');
        $from = $first->copy()->startOfWeek();
        $to = $first->copy()->endOfMonth()->endOfWeek();
        $holidays = Holiday::whereBetween('date', [$from->toDateString(), $to->toDateString().' 23:59:59'])->get()->keyBy(fn ($h) => $h->date->toDateString());
        $vacations = Vacation::where('end_date', '>=', $from->toDateString())->where('start_date', '<=', $to->toDateString())->get();
        $specials = CalendarDay::with('bellProfile')->whereBetween('date', [$from->toDateString(), $to->toDateString().' 23:59:59'])->get()->keyBy(fn ($d) => $d->date->toDateString());
        $practices = $this->tab === 'calendar' ? $this->practices($first->copy(), $first->copy()->endOfMonth()) : [];

        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $key = $d->toDateString();
            $vacation = $vacations->first(fn ($v) => $d->between($v->start_date, $v->end_date));
            $days[] = [
                'date' => $key, 'day' => $d->day, 'inMonth' => $d->month === $first->month, 'weekday' => $d->dayOfWeekIso,
                'today' => $d->isToday(), 'holiday' => $holidays[$key]->name ?? null, 'vacation' => $vacation?->name,
                'special' => $specials[$key] ?? null, 'practices' => $practices[$key] ?? [],
            ];
        }

        return view('livewire.admin.calendar-manager', [
            'days' => $days,
            'monthLabel' => mb_convert_case($first->locale('ru')->isoFormat('MMMM YYYY'), MB_CASE_TITLE),
            'vacations' => Vacation::orderBy('start_date')->get(),
            'profiles' => BellProfile::orderByDesc('is_default')->orderBy('name')->get(),
            'weekdays' => self::WEEKDAYS,
        ]);
    }

    public static function weekdayName(int $day): string
    {
        return self::WEEKDAYS[$day] ?? (string) $day;
    }
}
