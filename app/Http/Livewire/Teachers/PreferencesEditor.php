<?php

declare(strict_types=1);

namespace App\Http\Livewire\Teachers;

use App\Models\Teacher;
use Livewire\Component;

/**
 * Карточка преподавателя → «Пожелания»: нежелательные пары по дням, желательный свободный день
 * и важность (1–3). Это не запрет — генератор старается соблюдать (правило «Пожелания преподавателей»).
 */
class PreferencesEditor extends Component
{
    public Teacher $teacher;

    /** @var array<int, array<int, int>> день → нежелательные пары */
    public array $avoid = [];

    public ?int $freeDay = null;

    public int $weight = 2;

    public ?string $notice = null;

    public function mount(Teacher $teacher): void
    {
        $this->teacher = $teacher;
        $prefs = $teacher->preferences ?? [];
        foreach (range(1, 6) as $day) {
            $this->avoid[$day] = array_values(array_map('intval', (array) ($prefs['avoid'][$day] ?? $prefs['avoid'][(string) $day] ?? [])));
        }
        $this->freeDay = isset($prefs['free_day']) ? (int) $prefs['free_day'] : null;
        $this->weight = (int) ($prefs['weight'] ?? 2);
    }

    public function toggle(int $day, int $pair): void
    {
        $list = $this->avoid[$day] ?? [];
        $this->avoid[$day] = in_array($pair, $list, true) ? array_values(array_diff($list, [$pair])) : array_values(array_merge($list, [$pair]));
        sort($this->avoid[$day]);
        $this->save();
    }

    public function updatedFreeDay(): void
    {
        $this->freeDay = $this->freeDay ? (int) $this->freeDay : null;
        $this->save();
    }

    public function updatedWeight(): void
    {
        $this->weight = max(1, min(3, (int) $this->weight));
        $this->save();
    }

    public function clearAll(): void
    {
        $this->avoid = array_fill_keys(range(1, 6), []);
        $this->freeDay = null;
        $this->save();
    }

    private function save(): void
    {
        $avoid = array_filter($this->avoid, fn ($pairs) => $pairs !== []);
        $prefs = ($avoid || $this->freeDay) ? array_filter([
            'avoid' => $avoid ?: null, 'free_day' => $this->freeDay, 'weight' => $this->weight,
        ], fn ($v) => $v !== null) : null;
        $this->teacher->update(['preferences' => $prefs]);
        $this->notice = $prefs ? 'Пожелания сохранены' : 'Пожеланий нет';
    }

    public function render()
    {
        return view('livewire.teachers.preferences-editor', [
            'days' => [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'],
        ]);
    }
}
