{{-- Поле параметра правила: галочки (дни/пары/курсы/корпуса), флажок, число или текст. --}}
@php
    $kind = $this->checkboxKind($key, $pName);
    $pDefault = \App\Services\Schedule\SchedulingRuleResolver::DEFAULTS[$key]['params'][$pName] ?? null;
    $chips = match ($kind) {
        'days' => [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'],
        'pairs' => array_combine(range(1, 7), range(1, 7)),
        'courses' => [1 => '1 к', 2 => '2 к', 3 => '3 к', 4 => '4 к'],
        'buildings' => $buildings->mapWithKeys(fn ($b) => [$b->name => $b->short_name ?: $b->name])->all(),
        default => [],
    };
@endphp
<div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap">
    <span class="text-xs text-gray-500">{{ $paramLabels[$pName] ?? $pName }}</span>
    @if ($kind)
        @foreach ($chips as $value => $label)
            <label class="text-xs px-2 py-1 rounded-md border border-gray-200 dark:border-gray-700 cursor-pointer" style="display:inline-flex; gap:4px; align-items:center">
                <input type="checkbox" value="{{ $value }}" wire:model="rows.{{ $key }}.params.{{ $pName }}" class="rounded border-gray-300 text-emerald-600">{{ $label }}
            </label>
        @endforeach
    @elseif ($key === 'building_rotation' && $pName === 'strategy')
        <select wire:model="rows.{{ $key }}.params.{{ $pName }}" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm">
            <option value="by_weekday">Чередовать по дням недели</option>
            <option value="primary_only">Только основной корпус</option>
        </select>
    @elseif (is_bool($pDefault))
        <input type="checkbox" wire:model="rows.{{ $key }}.params.{{ $pName }}" class="rounded border-gray-300 text-emerald-600">
    @elseif (is_int($pDefault))
        <input type="number" wire:model="rows.{{ $key }}.params.{{ $pName }}" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm" style="width:90px">
    @else
        <input type="text" wire:model="rows.{{ $key }}.params.{{ $pName }}" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm" style="width:180px"
            @if (is_array($pDefault)) placeholder="через запятую" @endif>
    @endif
</div>
