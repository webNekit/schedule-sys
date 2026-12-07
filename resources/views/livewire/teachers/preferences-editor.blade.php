<div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
    <div style="display:flex; flex-wrap:wrap; justify-content:space-between; gap:10px; align-items:flex-start">
        <div>
            <h3 class="font-semibold">Пожелания</h3>
            <p class="text-xs text-gray-500 mt-0.5">Не запрет: генератор старается не ставить пары в отмеченные клетки и оставить свободный день. Нажмите на клетку — она станет нежелательной.</p>
        </div>
        @if ($notice)
            <span class="text-xs text-emerald-600" wire:key="pn-{{ md5($notice.microtime()) }}">✓ {{ $notice }}</span>
        @endif
    </div>
    <div class="mt-3" style="display:flex; flex-wrap:wrap; gap:20px; align-items:flex-start">
        <table style="border-collapse:separate; border-spacing:3px">
            <tr>
                <td style="padding:0 !important"></td>
                @foreach (range(1, 7) as $p)
                    <td class="text-xs text-gray-400" style="text-align:center; width:30px; padding:1px !important">{{ $p }}</td>
                @endforeach
            </tr>
            @foreach ($days as $d => $label)
                <tr>
                    <td class="text-xs font-medium" style="padding:1px 6px 1px 0 !important; {{ $freeDay === $d ? 'color:#6366f1' : '' }}">{{ $label }}</td>
                    @foreach (range(1, 7) as $p)
                        @php $bad = in_array($p, $avoid[$d] ?? [], true); @endphp
                        <td style="padding:1px !important">
                            <button type="button" wire:click="toggle({{ $d }}, {{ $p }})" title="{{ $label }}, {{ $p }} пара: {{ $bad ? 'нежелательно' : 'можно' }}"
                                style="width:30px; height:26px; border-radius:6px; {{ $bad ? 'background:#f59e0b; color:#fff' : ($freeDay === $d ? 'background:rgba(99,102,241,.18)' : 'background:rgba(148,163,184,.15)') }}" class="text-xs">{{ $bad ? '✕' : '' }}</button>
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </table>
        <div style="display:flex; flex-direction:column; gap:10px; min-width:200px">
            <label class="text-sm">Желательный свободный день
                <select wire:model.live="freeDay" class="block mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm">
                    <option value="">— нет</option>
                    @foreach ($days as $d => $label)
                        <option value="{{ $d }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm">Важность
                <select wire:model.live="weight" class="block mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm">
                    <option value="1">1 — по возможности</option>
                    <option value="2">2 — желательно</option>
                    <option value="3">3 — очень важно</option>
                </select>
            </label>
            <button type="button" wire:click="clearAll" class="text-xs text-gray-400 hover:text-red-600" style="text-align:left">Очистить пожелания</button>
        </div>
    </div>
</div>
