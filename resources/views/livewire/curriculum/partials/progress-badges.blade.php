{{-- Выполнение плана: проведено / план, отстающие и «не успеет». Ожидает $row (plan, done, expected, behind, risk) и $pct. --}}
<div class="flex items-center gap-2 shrink-0 text-xs">
    @if ($row['risk'])
        <span class="px-2 py-0.5 rounded-full bg-red-600 text-white" title="Дисциплины, которые не успеть к концу семестра">не успеет: {{ $row['risk'] }}</span>
    @endif
    @if ($row['behind'])
        <span class="px-2 py-0.5 rounded-full bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300" title="Дисциплины с отставанием от графика">отстают: {{ $row['behind'] }}</span>
    @endif
    <span class="px-2 py-0.5 rounded-full bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300" title="Проведено / по графику / план">{{ $row['done'] }} / {{ $row['expected'] }} / {{ $row['plan'] }} ч</span>
    <span class="hidden sm:block w-20 h-1.5 rounded-full overflow-hidden" style="background: rgba(148,163,184,.25)" title="{{ $pct }}% плана проведено">
        <span class="block h-full rounded-full" style="width: {{ $pct }}%; background: {{ $row['done'] + 4 < $row['expected'] ? '#ef4444' : '#10b981' }}"></span>
    </span>
    <span class="hidden sm:inline w-9 text-right text-gray-400">{{ $pct }}%</span>
</div>
