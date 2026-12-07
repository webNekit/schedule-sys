<div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
    <div style="display:flex; flex-wrap:wrap; justify-content:space-between; gap:10px; align-items:center">
        <div>
            <h3 class="font-semibold">Дни и пары группы</h3>
            <p class="text-xs text-gray-500 mt-0.5">
                @if ($custom)
                    <span class="text-indigo-600 dark:text-indigo-400 font-medium">Свои для группы</span> — генератор использует их вместо настроек {{ $group->current_course }} курса.
                @else
                    Как у {{ $group->current_course }} курса (Настройки → номера пар). Можно задать свои — только для этой группы.
                @endif
            </p>
        </div>
        <div style="display:flex; gap:8px">
            @if (! $editing)
                <button type="button" wire:click="$set('editing', true)" class="px-3 py-1.5 text-sm rounded-lg border border-gray-300 dark:border-gray-600 hover:border-emerald-500">{{ $custom ? 'Изменить' : 'Задать свои' }}</button>
            @endif
            @if ($custom)
                <button type="button" wire:click="resetToCourse" wire:confirm="Вернуть дни и пары по курсу?" class="text-sm text-gray-400 hover:text-red-600">Как у курса</button>
            @endif
        </div>
    </div>
    @if ($notice)
        <p class="mt-2 text-sm text-emerald-600" wire:key="go-{{ md5($notice) }}">✓ {{ $notice }}</p>
    @endif
    <div class="mt-3" style="overflow-x:auto">
        <table style="border-collapse:separate; border-spacing:3px">
            <tr>
                <td style="padding:0 !important"></td>
                @foreach (range(1, 7) as $p)
                    <td class="text-xs text-gray-400" style="text-align:center; width:30px; padding:1px !important">{{ $p }}</td>
                @endforeach
            </tr>
            @foreach ($days as $d => $label)
                <tr>
                    <td class="text-xs font-medium" style="padding:1px 6px 1px 0 !important">
                        @if ($editing)
                            <button type="button" wire:click="toggleDay({{ $d }})" class="hover:text-emerald-600" title="Весь день вкл/выкл">{{ $label }}</button>
                        @else
                            {{ $label }}
                        @endif
                    </td>
                    @foreach (range(1, 7) as $p)
                        @php $on = in_array($p, $grid[$d] ?? [], true); @endphp
                        <td style="padding:1px !important">
                            @if ($editing)
                                <button type="button" wire:click="toggle({{ $d }}, {{ $p }})" style="width:30px; height:26px; border-radius:6px; {{ $on ? 'background:#10b981; color:#fff' : 'background:rgba(148,163,184,.15)' }}" class="text-xs">{{ $on ? '✓' : '' }}</button>
                            @else
                                <span style="display:block; width:30px; height:22px; border-radius:5px; {{ $on ? 'background:rgba(16,185,129,.55)' : 'background:rgba(148,163,184,.12)' }}"></span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    </div>
    @if ($editing)
        <div class="mt-3" style="display:flex; gap:8px">
            <button type="button" wire:click="save" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm">Сохранить для группы</button>
            <button type="button" wire:click="$set('editing', false)" class="px-4 py-2 rounded-lg text-sm border border-gray-300 dark:border-gray-600">Отмена</button>
        </div>
    @endif
</div>
