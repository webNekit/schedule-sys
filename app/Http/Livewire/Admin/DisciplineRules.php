<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Models\CurriculumDiscipline;
use App\Models\DisciplineRule;
use App\Models\RoomType;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Управление → «Ограничения дисциплин»: правила по названию дисциплины — сразу для всех
 * учебных планов и групп. Учитываются генератором (если включено правило «Ограничения из
 * карточек дисциплин»), ручной правкой и проверками.
 */
#[Layout('components.layouts.app')]
class DisciplineRules extends Component
{
    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'only')]
    public bool $onlyWithRules = false;

    public ?string $editing = null;

    /** @var array{title: string, allowed_days: array<int, int>, allowed_pairs: array<int, int>, max_per_day: ?int, only_double: bool, room_type_id: ?int, note: string} */
    public array $form = [];

    public ?string $notice = null;

    public function edit(string $key): void
    {
        $rule = DisciplineRule::where('name_key', $key)->first();
        $title = $rule?->title ?? $this->names()[$key]['title'] ?? $key;
        $this->editing = $key;
        $this->form = [
            'title' => $title,
            'allowed_days' => array_map('intval', $rule?->allowed_days ?? []),
            'allowed_pairs' => array_map('intval', $rule?->allowed_pairs ?? []),
            'max_per_day' => $rule?->max_per_day,
            'only_double' => (bool) $rule?->only_double,
            'room_type_id' => $rule?->room_type_id,
            'note' => (string) ($rule?->note ?? ''),
        ];
    }

    public function toggle(string $field, int $value): void
    {
        $list = array_map('intval', $this->form[$field] ?? []);
        $this->form[$field] = in_array($value, $list, true) ? array_values(array_diff($list, [$value])) : array_values(array_merge($list, [$value]));
        sort($this->form[$field]);
    }

    public function save(): void
    {
        if (! $this->editing) {
            return;
        }
        $this->validate([
            'form.max_per_day' => 'nullable|integer|min:1|max:7',
            'form.room_type_id' => 'nullable|integer|exists:room_types,id',
            'form.note' => 'nullable|string|max:250',
        ], [], ['form.max_per_day' => 'не больше в день']);
        $empty = ! $this->form['allowed_days'] && ! $this->form['allowed_pairs'] && ! $this->form['max_per_day']
            && ! $this->form['only_double'] && ! $this->form['room_type_id'];
        if ($empty) {
            DisciplineRule::where('name_key', $this->editing)->first()?->delete();
            $this->notice = "«{$this->form['title']}»: ограничений нет";
        } else {
            DisciplineRule::updateOrCreate(['name_key' => $this->editing], [
                'title' => $this->form['title'],
                'allowed_days' => $this->form['allowed_days'] ?: null,
                'allowed_pairs' => $this->form['allowed_pairs'] ?: null,
                'max_per_day' => $this->form['max_per_day'] ?: null,
                'only_double' => (bool) $this->form['only_double'],
                'room_type_id' => $this->form['room_type_id'] ?: null,
                'note' => trim((string) $this->form['note']) ?: null,
            ]);
            $this->notice = "«{$this->form['title']}»: ограничения сохранены";
        }
        $this->editing = null;
    }

    public function clear(string $key): void
    {
        $rule = DisciplineRule::where('name_key', $key)->first();
        $rule?->delete();
        $this->notice = $rule ? "«{$rule->title}»: ограничения сняты" : null;
        if ($this->editing === $key) {
            $this->editing = null;
        }
    }

    /**
     * Названия дисциплин всех учебных планов (без практик и экзаменов): ключ → название, сколько планов.
     *
     * @return array<string, array{title: string, plans: int}>
     */
    private function names(): array
    {
        $names = [];
        foreach (CurriculumDiscipline::where('is_schedulable', true)->whereNotIn('category', ['practice', 'exam'])
            ->get(['name', 'curriculum_plan_id']) as $d) {
            $key = DisciplineRule::keyFor($d->name);
            if ($key === '') {
                continue;
            }
            $names[$key] ??= ['title' => trim((string) $d->name), 'plans' => []];
            $names[$key]['plans'][$d->curriculum_plan_id] = true;
        }

        return array_map(fn ($n) => ['title' => $n['title'], 'plans' => count($n['plans'])], $names);
    }

    public function render()
    {
        $rules = DisciplineRule::with('roomType')->get()->keyBy('name_key');
        $names = $this->names();
        foreach ($rules as $key => $rule) {
            $names[$key] ??= ['title' => $rule->title, 'plans' => 0];
        }
        $q = DisciplineRule::keyFor($this->search);
        $rows = collect($names)->map(fn ($n, $key) => $n + ['key' => (string) $key, 'rule' => $rules[$key] ?? null])
            ->filter(fn ($r) => ($q === '' || str_contains((string) $r['key'], $q)) && (! $this->onlyWithRules || $r['rule']))
            ->sortBy([fn ($a, $b) => ($b['rule'] ? 1 : 0) <=> ($a['rule'] ? 1 : 0), fn ($a, $b) => strcmp($a['key'], $b['key'])])
            ->values();

        return view('livewire.admin.discipline-rules', [
            'rows' => $rows,
            'total' => count($names),
            'withRules' => $rules->count(),
            'roomTypes' => RoomType::orderBy('name')->get(['id', 'name']),
            'days' => [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'],
        ]);
    }

    /** Кратко: «Пн–Пт · пары 1–4 · ≤2 в день · сдвоенной · Компьютерный класс». */
    public static function summary(?DisciplineRule $rule): string
    {
        if (! $rule) {
            return '';
        }
        $days = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];
        $parts = [];
        if ($rule->allowed_days) {
            $parts[] = implode(', ', array_map(fn ($d) => $days[(int) $d] ?? $d, $rule->allowed_days));
        }
        if ($rule->allowed_pairs) {
            $parts[] = 'пары '.implode(', ', $rule->allowed_pairs);
        }
        if ($rule->max_per_day) {
            $parts[] = '≤'.$rule->max_per_day.' в день';
        }
        if ($rule->only_double) {
            $parts[] = 'только сдвоенной';
        }
        if ($rule->roomType) {
            $parts[] = $rule->roomType->name;
        }

        return implode(' · ', $parts);
    }
}
