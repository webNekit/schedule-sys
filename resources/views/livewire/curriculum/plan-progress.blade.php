@php
    $pctOf = fn ($done, $plan) => $plan > 0 ? min(100, (int) round($done * 100 / $plan)) : 0;
    $statusPill = [
        'behind' => ['отстаёт', 'bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300'],
        'ahead' => ['опережает', 'bg-sky-50 dark:bg-sky-900/30 text-sky-700 dark:text-sky-300'],
        'ok' => ['по графику', 'bg-emerald-50 dark:bg-emerald-900/30 text-emerald-700 dark:text-emerald-300'],
    ];
@endphp
<div class="space-y-4">
    {{-- Фильтры --}}
    <div class="flex flex-wrap items-center gap-3">
        <select wire:model.live="departmentId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            <option value="">Все кафедры</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}">{{ $department->name }}</option>
            @endforeach
        </select>
        <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
            На дату
            <input type="date" wire:model.live="date" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-1.5 text-sm text-gray-900 dark:text-gray-200">
        </label>
        <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
            Учёт с
            <input type="date" wire:model.live="from" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-1.5 text-sm text-gray-900 dark:text-gray-200">
        </label>
        <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300 cursor-pointer select-none">
            <input type="checkbox" wire:model.live="onlyProblems" class="rounded border-gray-300 dark:border-gray-600">
            Только отстающие и «не успеет»
        </label>
        <span class="text-sm text-gray-400" wire:loading>Считаю…</span>
    </div>

    @if ($period['start'])
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-700/50 px-4 py-3 text-sm text-gray-600 dark:text-gray-300">
            {{ $period['label'] }} · прошло <b>{{ (int) round($period['progress'] * 100) }}%</b> · осталось недель: <b>{{ $period['weeksLeft'] }}</b> из {{ $period['weeksTotal'] }}
            · учёт с <b>{{ $period['from']->format('d.m.Y') }}</b>
        </div>
    @endif
    <p class="text-xs text-gray-400 dark:text-gray-500">
        @if ($period['start'] && $period['from']->gt($period['start']))
            Часы до {{ $period['from']->format('d.m.Y') }} в этот отчёт не включены.
        @endif
        План — аудиторные часы дисциплины в текущем семестре. «Проведено» — учтённые часы до выбранной даты, включая исторический импорт; отменённые записи не считаются.
        «По графику» — сколько должно быть при равномерном темпе, «поставлено» — все учтённые часы семестра, включая будущие опубликованные занятия.
        «Не успеет» — на оставшиеся недели нужно больше {{ \App\Services\Curriculum\CurriculumProgressService::MAX_PAIRS_PER_WEEK }} пар в неделю.
    </p>

    <div class="space-y-2">
        @forelse ($specialties as $specialty)
            @continue($onlyProblems && $specialty['behind'] + $specialty['risk'] === 0)
            @php $open = $openSpecialties[$specialty['id']] ?? false; @endphp
            <div class="rounded-lg border border-gray-200 dark:border-gray-700" wire:key="ps-{{ $specialty['id'] }}">
                <button type="button" wire:click="toggleSpecialty({{ $specialty['id'] }})"
                    class="w-full flex items-center gap-3 px-4 py-3 bg-gray-50 dark:bg-gray-700/50 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors text-left {{ $open ? 'rounded-t-lg' : 'rounded-lg' }}">
                    <svg class="w-4 h-4 text-gray-400 transition-transform shrink-0 {{ $open ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    <div class="flex-1 min-w-0">
                        <p class="font-medium text-gray-900 dark:text-white truncate"><span class="text-xs font-bold text-gray-500 dark:text-gray-400 mr-1">{{ $specialty['code'] }}</span>{{ $specialty['name'] }}</p>
                        <p class="text-xs text-gray-400 dark:text-gray-500 truncate">{{ $specialty['department'] }} · групп: {{ count($specialty['groups']) }}</p>
                    </div>
                    @include('livewire.curriculum.partials.progress-badges', ['row' => $specialty, 'pct' => $pctOf($specialty['done'], $specialty['plan'])])
                </button>

                @if ($open)
                    <div class="border-t border-gray-200 dark:border-gray-700 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($specialty['groups'] as $group)
                            @continue($onlyProblems && $group['behind'] + $group['risk'] === 0)
                            @php $gOpen = $openGroups[$group['id']] ?? false; @endphp
                            <div wire:key="pg-{{ $group['id'] }}">
                                <div role="button" tabindex="0" wire:click="toggleGroup({{ $group['id'] }})"
                                    class="w-full flex items-center gap-3 px-4 py-2.5 pl-10 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700/30 transition-colors text-left cursor-pointer">
                                    <svg class="w-3.5 h-3.5 text-gray-400 transition-transform shrink-0 {{ $gOpen ? 'rotate-90' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-900 dark:text-white">
                                            <a href="{{ route('groups.show', $group['id']) }}" @click.stop class="hover:text-emerald-600 hover:underline" title="Страница группы">{{ $group['name'] }}</a>
                                            <span class="text-xs text-gray-400 font-normal">· {{ $group['course'] }} курс · {{ $group['semester'] }} семестр</span>
                                            <a href="{{ \App\Services\Schedule\ScheduleLink::url('group', $group['id'], $date) }}" @click.stop class="ml-2 text-xs font-normal text-emerald-600 dark:text-emerald-400 hover:underline whitespace-nowrap">расписание недели →</a>
                                        </p>
                                        @if (! $group['hasPlan'])
                                            <p class="text-xs text-amber-600">Учебный план не привязан к группе</p>
                                        @endif
                                    </div>
                                    @include('livewire.curriculum.partials.progress-badges', ['row' => $group, 'pct' => $pctOf($group['done'], $group['plan'])])
                                </div>

                                @if ($gOpen)
                                    <div class="bg-gray-50/60 dark:bg-gray-900/20 px-4 py-3 pl-10 overflow-x-auto">
                                        <table class="w-full text-sm">
                                            <thead>
                                                <tr class="text-xs text-gray-400 dark:text-gray-500 text-left">
                                                    <th class="font-medium py-1.5 pr-3" style="min-width:280px">Дисциплина</th>
                                                    <th class="font-medium py-1.5 px-2 text-right">План</th>
                                                    <th class="font-medium py-1.5 px-2 text-right">Проведено</th>
                                                    <th class="font-medium py-1.5 px-2 text-right">По графику</th>
                                                    <th class="font-medium py-1.5 px-2 text-right">Разница</th>
                                                    <th class="font-medium py-1.5 px-2 text-right">Поставлено</th>
                                                    <th class="font-medium py-1.5 px-2 text-right">Нужно в нед.</th>
                                                    <th class="font-medium py-1.5 pl-2"></th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                                @foreach ($group['disciplines'] as $d)
                                                    @continue($onlyProblems && $d['status'] !== 'behind' && ! $d['risk'])
                                                    <tr wire:key="pd-{{ $group['id'] }}-{{ $d['id'] }}">
                                                        <td class="py-2 pr-3 text-gray-900 dark:text-gray-100">
                                                            <a href="{{ route('curriculum.show', $d['plan_id']) }}" class="hover:text-emerald-600 hover:underline" title="Учебный план группы">{{ $d['name'] }}</a>
                                                            @if ($d['teachers'])
                                                                <span class="text-xs text-gray-400">·
                                                                    @foreach ($d['teachers'] as $t)
                                                                        <a href="{{ route('teachers.show', $t['id']) }}" class="hover:text-emerald-600 hover:underline">{{ $t['name'] }}</a>@if (! $loop->last), @endif
                                                                    @endforeach
                                                                </span>
                                                            @endif
                                                            <span class="block mt-1 h-1 rounded-full overflow-hidden" style="background: rgba(148,163,184,.25); max-width: 260px">
                                                                <span class="block h-full rounded-full" style="width: {{ $pctOf($d['done'], $d['plan']) }}%; background: {{ $d['status'] === 'behind' ? '#ef4444' : ($d['status'] === 'ahead' ? '#0ea5e9' : '#10b981') }}"></span>
                                                            </span>
                                                        </td>
                                                        <td class="py-2 px-2 text-right text-gray-600 dark:text-gray-300 whitespace-nowrap">{{ $d['plan'] }} ч</td>
                                                        <td class="py-2 px-2 text-right font-medium text-gray-900 dark:text-white whitespace-nowrap">{{ $d['done'] }} ч</td>
                                                        <td class="py-2 px-2 text-right text-gray-500 whitespace-nowrap">{{ $d['expected'] }} ч</td>
                                                        <td class="py-2 px-2 text-right whitespace-nowrap {{ $d['diff'] < 0 ? 'text-red-600 dark:text-red-400' : ($d['diff'] > 0 ? 'text-sky-600 dark:text-sky-400' : 'text-gray-400') }}">{{ $d['diff'] > 0 ? '+' : '' }}{{ $d['diff'] }} ч</td>
                                                        <td class="py-2 px-2 text-right text-gray-500 whitespace-nowrap">{{ $d['scheduled'] }} ч</td>
                                                        <td class="py-2 px-2 text-right whitespace-nowrap {{ $d['risk'] ? 'text-red-600 dark:text-red-400 font-semibold' : 'text-gray-500' }}">
                                                            {{ $d['left'] === 0 ? '—' : ($d['needPerWeek'] === null ? 'семестр кончился' : str_replace('.', ',', (string) $d['needPerWeek']).' пар') }}
                                                        </td>
                                                        <td class="py-2 pl-2 text-right">
                                                            @if ($d['risk'])
                                                                <span class="text-xs px-2 py-0.5 rounded-full bg-red-600 text-white whitespace-nowrap">не успеет</span>
                                                            @else
                                                                <span class="text-xs px-2 py-0.5 rounded-full whitespace-nowrap {{ $statusPill[$d['status']][1] }}">{{ $statusPill[$d['status']][0] }}</span>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                        @if (empty($group['disciplines']))
                                            <p class="text-sm text-gray-400 py-2">Нет дисциплин в текущем семестре</p>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @empty
            <div class="text-center py-12 text-gray-400 italic">Групп нет</div>
        @endforelse
    </div>
</div>
