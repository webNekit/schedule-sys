<?php

declare(strict_types=1);

namespace App\Http\Livewire\Groups;

use App\Models\Group;
use Livewire\Component;

/**
 * Карточка группы → «Свои дни и пары»: сетка Пн–Сб × пары 1–7. Если задано — генератор и
 * проверки берут её вместо настроек курса («Настройки → номера пар по курсам»).
 */
class ScheduleOverrides extends Component
{
    public Group $group;

    /** @var array<int, array<int, int>> день → пары */
    public array $grid = [];

    public bool $custom = false;

    public bool $editing = false;

    public ?string $notice = null;

    public function mount(Group $group): void
    {
        $this->group = $group;
        $this->load();
    }

    private function load(): void
    {
        $this->group->refresh();
        $this->custom = is_array($this->group->lesson_numbers) && $this->group->lesson_numbers !== [];
        $days = $this->group->getWorkingDays();
        $pairs = $this->group->getAllowedLessonNumbers();
        $this->grid = [];
        foreach (range(1, 6) as $day) {
            $this->grid[$day] = in_array($day, array_map('intval', $days), true)
                ? array_values(array_map('intval', (array) ($pairs[$day] ?? $pairs[(string) $day] ?? [])))
                : [];
        }
    }

    public function toggle(int $day, int $pair): void
    {
        $list = $this->grid[$day] ?? [];
        $this->grid[$day] = in_array($pair, $list, true) ? array_values(array_diff($list, [$pair])) : array_values(array_merge($list, [$pair]));
        sort($this->grid[$day]);
    }

    /** Весь день: включить пары 1–4 или выключить день. */
    public function toggleDay(int $day): void
    {
        $this->grid[$day] = ($this->grid[$day] ?? []) ? [] : [1, 2, 3, 4];
    }

    public function save(): void
    {
        $map = [];
        foreach ($this->grid as $day => $pairs) {
            if ($pairs) {
                $map[(int) $day] = array_values(array_map('intval', $pairs));
            }
        }
        $this->group->update(['working_days' => array_keys($map) ?: null, 'lesson_numbers' => $map ?: null]);
        $this->editing = false;
        $this->notice = 'Свои дни и пары сохранены — генератор будет использовать их для этой группы';
        $this->load();
    }

    public function resetToCourse(): void
    {
        $this->group->update(['working_days' => null, 'lesson_numbers' => null]);
        $this->editing = false;
        $this->notice = 'Вернули дни и пары по курсу';
        $this->load();
    }

    public function render()
    {
        return view('livewire.groups.schedule-overrides', [
            'days' => [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'],
        ]);
    }
}
