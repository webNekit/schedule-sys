<?php

declare(strict_types=1);

namespace App\Http\Livewire\Teachers;

use App\Models\Department;
use App\Models\WorkSchedule;
use App\Services\Teachers\WorkScheduleService;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Справочники → «Рабочий график»: преподаватели, сгруппированные по одинаковой сетке
 * «дни × пары». Сетку можно менять сразу у всего графика, преподавателей — переводить
 * между графиками (перетаскиванием, меню или массово).
 */
class WorkSchedules extends Component
{
    #[Url(as: 'dept')]
    public string $departmentId = '';

    public ?string $notice = null;

    public ?string $error = null;

    /** Только что изменённый график — подсвечивается. */
    public ?int $highlightId = null;

    public function mount(WorkScheduleService $service): void
    {
        $created = $service->createMissing();
        if ($created) {
            $this->notice = "Найдено новых сочетаний дней и пар: {$created} — для них созданы графики.";
        }
    }

    /**
     * Создать график (или найти такой же).
     *
     * @param  array<int|string, array<int, int>>  $pattern
     */
    public function createSchedule(array $pattern, string $name = '', array $teacherIds = []): void
    {
        $service = app(WorkScheduleService::class);
        try {
            $exists = WorkSchedule::where('pattern_key', $service->key($service->normalize($pattern)))->first();
            $schedule = $service->create($pattern, $name);
        } catch (InvalidArgumentException $e) {
            $this->flash(error: $e->getMessage());

            return;
        }
        $moved = $teacherIds ? $service->assign($teacherIds, $schedule) : 0;
        $this->highlightId = $schedule->id;
        $this->flash($exists
            ? "Такой график уже есть — «{$schedule->name}»".($moved ? ", добавлено преподавателей: {$moved}" : '')
            : "Создан график «{$schedule->name}»".($moved ? ", преподавателей: {$moved}" : ''));
    }

    /**
     * Новая сетка графика — у всех его преподавателей.
     *
     * @param  array<int|string, array<int, int>>  $pattern
     */
    public function savePattern(int $scheduleId, array $pattern, ?string $name = null): void
    {
        $service = app(WorkScheduleService::class);
        $schedule = WorkSchedule::findOrFail($scheduleId);
        if ($name !== null && trim($name) !== $schedule->name) {
            $service->rename($schedule, $name);
        }
        try {
            $result = $service->updatePattern($schedule->refresh(), $pattern);
        } catch (InvalidArgumentException $e) {
            $this->flash(error: $e->getMessage());

            return;
        }
        $this->highlightId = $result['schedule']->id;
        $this->flash($result['merged']
            ? "Сетка совпала с графиком «{$result['schedule']->name}» — графики объединены, преподавателей перенесено: {$result['teachers']}"
            : "График «{$result['schedule']->name}» сохранён".($result['teachers'] ? " — обновлено у преподавателей: {$result['teachers']}" : ''));
    }

    public function rename(int $scheduleId, string $name): void
    {
        $schedule = WorkSchedule::findOrFail($scheduleId);
        app(WorkScheduleService::class)->rename($schedule, $name);
        $this->highlightId = $schedule->id;
    }

    /**
     * Перевести преподавателей в график (0 — без ограничений).
     *
     * @param  array<int, int>  $teacherIds
     */
    public function moveTeachers(array $teacherIds, int $scheduleId): void
    {
        $schedule = $scheduleId ? WorkSchedule::findOrFail($scheduleId) : null;
        $count = app(WorkScheduleService::class)->assign($teacherIds, $schedule);
        $this->highlightId = $schedule?->id;
        $target = $schedule ? "«{$schedule->name}»" : '«Без ограничений»';
        $this->flash($count === 1 ? "Преподаватель переведён в {$target}" : "Переведено в {$target}: {$count}");
    }

    public function deleteSchedule(int $scheduleId, int $moveToId = 0): void
    {
        $schedule = WorkSchedule::findOrFail($scheduleId);
        $target = $moveToId ? WorkSchedule::findOrFail($moveToId) : null;
        $name = $schedule->name;
        $moved = app(WorkScheduleService::class)->delete($schedule, $target);
        $this->highlightId = $target?->id;
        $this->flash("График «{$name}» удалён".($moved ? ', преподаватели переведены в '.($target ? "«{$target->name}»" : '«Без ограничений»').": {$moved}" : ''));
    }

    public function moveUp(int $scheduleId, int $direction): void
    {
        $list = WorkSchedule::orderBy('sort_order')->orderBy('id')->get()->values();
        $index = $list->search(fn ($s) => $s->id === $scheduleId);
        $swap = $index === false ? null : $list->get($index + ($direction < 0 ? -1 : 1));
        if (! $swap) {
            return;
        }
        foreach ($list as $i => $s) {
            $s->sort_order = $i;
        }
        [$list[$index]->sort_order, $swap->sort_order] = [$swap->sort_order, $list[$index]->sort_order];
        $list->each->save();
    }

    private function flash(?string $notice = null, ?string $error = null): void
    {
        $this->notice = $notice;
        $this->error = $error;
    }

    #[Layout('components.layouts.app')]
    public function render(WorkScheduleService $service)
    {
        $overview = $service->overview();

        return view('livewire.teachers.work-schedules', [
            'schedules' => $overview['schedules'],
            'free' => $overview['free'],
            'days' => WorkScheduleService::DAYS,
            'maxPair' => $service->maxPair(),
            'departments' => Department::orderBy('name')->get(['id', 'name', 'short_name']),
        ]);
    }
}
