{{-- Загружено / не хватает (часы) + полоска процента. Ожидает $row (assigned, missing, total) и $pct. --}}
<div class="flex items-center gap-2 shrink-0 text-xs">
    <span class="px-2 py-0.5 rounded-full bg-emerald-50 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300" title="Часы с назначенным преподавателем">загружено {{ $row['assigned'] }} ч</span>
    <span class="px-2 py-0.5 rounded-full {{ $row['missing'] ? 'bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300' : 'bg-gray-100 dark:bg-gray-700 text-gray-400' }}" title="Часы без преподавателя">не хватает {{ $row['missing'] }} ч</span>
    <span class="hidden sm:block w-20 h-1.5 rounded-full overflow-hidden" style="background: rgba(148,163,184,.25)" title="{{ $pct }}% загружено">
        <span class="block h-full rounded-full" style="width: {{ $pct }}%; background: {{ $pct >= 100 ? '#10b981' : ($pct >= 80 ? '#f59e0b' : '#ef4444') }}"></span>
    </span>
    <span class="hidden sm:inline w-9 text-right text-gray-400">{{ $pct }}%</span>
</div>
