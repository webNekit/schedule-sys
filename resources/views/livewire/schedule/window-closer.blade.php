<div class="space-y-6">
    @php
        $dayFullNames = ['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота'];
    @endphp

    @if (session('message'))
        <div class="px-4 py-2.5 bg-emerald-900/20 border border-emerald-700/40 rounded-lg text-sm text-emerald-400">
            {{ session('message') }}
        </div>
    @endif
    @if (session('error'))
        <div class="px-4 py-2.5 bg-red-900/20 border border-red-700/40 rounded-lg text-sm text-red-400">
            {{ session('error') }}
        </div>
    @endif

    {{-- ===== SELECTOR ===== --}}
    <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
        <h2 class="text-lg font-bold text-zinc-100 mb-4">Анализ и закрытие окон в расписании</h2>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            {{-- Group selector --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Группа</label>
                <select wire:model.live="groupId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
                    <option value="">Выберите группу</option>
                    @foreach ($this->groups as $group)
                        <option value="{{ $group->id }}">{{ $group->name }} ({{ $group->students_count }} студ.)</option>
                    @endforeach
                </select>
            </div>

            {{-- Date from --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Период с</label>
                <input type="date" wire:model.live="dateFrom"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
            </div>

            {{-- Date to --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">по</label>
                <input type="date" wire:model.live="dateTo"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
            </div>
        </div>

        {{-- Action buttons --}}
        <div class="flex flex-wrap gap-3 mt-6">
            <button wire:click="analyze($wire.analysisService)"
                class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-lg transition-colors">
                🔍 Анализировать группу
            </button>
            <button wire:click="findWindows($wire.windowCloserService)"
                class="px-5 py-2.5 bg-purple-600 hover:bg-purple-700 text-white text-sm font-medium rounded-lg transition-colors">
                🕐 Найти окна
            </button>
        </div>
    </div>

    {{-- ===== ANALYSIS RESULTS ===== --}}
    @if ($showAnalysis && !empty($analysis))
        <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            <h3 class="text-lg font-bold text-zinc-100 mb-4">📊 Результаты анализа</h3>

            {{-- Summary cards --}}
            @if (isset($analysis['summary']))
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
                    <div class="bg-zinc-800 rounded-lg p-4">
                        <p class="text-xs text-zinc-500 uppercase">Всего окон</p>
                        <p class="text-2xl font-bold text-zinc-100">{{ $analysis['summary']['total_windows'] }}</p>
                    </div>
                    <div class="bg-zinc-800 rounded-lg p-4">
                        <p class="text-xs text-zinc-500 uppercase">Заполняемых</p>
                        <p class="text-2xl font-bold text-emerald-400">{{ $analysis['summary']['fillable_windows'] }}</p>
                    </div>
                    <div class="bg-zinc-800 rounded-lg p-4">
                        <p class="text-xs text-zinc-500 uppercase">Нехватка часов</p>
                        <p class="text-2xl font-bold text-amber-400">{{ $analysis['summary']['total_missing_hours'] }}</p>
                    </div>
                    <div class="bg-zinc-800 rounded-lg p-4">
                        <p class="text-xs text-zinc-500 uppercase">Статус</p>
                        <p class="text-2xl font-bold {{ $analysis['summary']['severity'] === 'critical' ? 'text-red-400' : ($analysis['summary']['severity'] === 'warning' ? 'text-amber-400' : 'text-emerald-400') }}">
                            {{ $analysis['summary']['severity'] === 'critical' ? 'КРИТИЧНО' : ($analysis['summary']['severity'] === 'warning' ? 'ВНИМАНИЕ' : 'ХОРОШО') }}
                        </p>
                    </div>
                </div>

                {{-- Recommendations --}}
                @if (!empty($analysis['summary']['recommendations']))
                    <div class="bg-blue-900/20 border border-blue-700/40 rounded-lg p-4 mb-6">
                        <p class="text-sm font-bold text-blue-400 mb-2">💡 Рекомендации:</p>
                        <ul class="space-y-1">
                            @foreach ($analysis['summary']['recommendations'] as $rec)
                                <li class="text-sm text-blue-300">• {{ $rec }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endif

            {{-- Missing hours --}}
            @if (!empty($analysis['missing_hours']))
                <div class="mb-6">
                    <h4 class="text-sm font-bold text-zinc-300 uppercase tracking-widest mb-3">⏰ Нехватка часов по дисциплинам</h4>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-zinc-700">
                                    <th class="text-left py-2 px-3 text-zinc-400 font-medium">Дисциплина</th>
                                    <th class="text-right py-2 px-3 text-zinc-400 font-medium">Планировалось</th>
                                    <th class="text-right py-2 px-3 text-zinc-400 font-medium">Поставлено</th>
                                    <th class="text-right py-2 px-3 text-zinc-400 font-medium">Не хватает</th>
                                    <th class="text-right py-2 px-3 text-zinc-400 font-medium">Выполнение</th>
                                    <th class="text-center py-2 px-3 text-zinc-400 font-medium">Преподаватели</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($analysis['missing_hours'] as $disc)
                                    <tr class="border-b border-zinc-800 {{ $disc['missing'] > 20 ? 'bg-red-900/10' : '' }}">
                                        <td class="py-2 px-3 text-zinc-200">{{ $disc['discipline_name'] }}</td>
                                        <td class="py-2 px-3 text-right text-zinc-300">{{ $disc['total_planned'] }}</td>
                                        <td class="py-2 px-3 text-right text-zinc-300">{{ $disc['placed'] }}</td>
                                        <td class="py-2 px-3 text-right font-bold {{ $disc['missing'] > 20 ? 'text-red-400' : 'text-amber-400' }}">
                                            {{ $disc['missing'] }}
                                        </td>
                                        <td class="py-2 px-3 text-right">
                                            <div class="flex items-center justify-end gap-2">
                                                <div class="w-16 bg-zinc-700 rounded-full h-2">
                                                    <div class="bg-blue-500 h-2 rounded-full" style="width: {{ $disc['completion_percent'] }}%"></div>
                                                </div>
                                                <span class="text-xs text-zinc-400">{{ $disc['completion_percent'] }}%</span>
                                            </div>
                                        </td>
                                        <td class="py-2 px-3 text-center">
                                            @if ($disc['has_teachers'])
                                                <span class="text-emerald-400 text-xs">✓ Есть</span>
                                            @else
                                                <span class="text-red-400 text-xs">✗ Нет</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- ===== WINDOWS WITH CANDIDATES ===== --}}
    @if ($showWindows && !empty($windows))
        <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            <div class="flex items-center justify-between mb-6">
                <h3 class="text-lg font-bold text-zinc-100">🕐 Окна в расписании</h3>
                <div class="text-sm text-zinc-400">
                    Найдено окон: <span class="font-bold text-zinc-200">{{ count($windows) }}</span>
                </div>
            </div>

            @if (empty($windows))
                <div class="bg-emerald-900/20 border border-emerald-700/40 rounded-lg p-6 text-center">
                    <p class="text-emerald-400 font-medium">✅ Окна не найдены! Расписание оптимизировано.</p>
                </div>
            @else
                <div class="space-y-4">
                    @foreach ($windows as $windowIndex => $window)
                        <div class="bg-zinc-800 rounded-lg p-4 border-l-4 {{ $window['total_candidates'] > 0 ? 'border-l-purple-500' : 'border-l-red-500' }}">
                            <div class="flex items-start justify-between mb-3">
                                <div>
                                    <p class="text-sm font-bold text-zinc-200">
                                        {{ $dayFullNames[(int) Carbon\Carbon::parse($window['date'])->format('N') - 1] }}, {{ Carbon\Carbon::parse($window['date'])->format('d.m.Y') }}
                                    </p>
                                    <p class="text-xs text-zinc-400 mt-1">
                                        Окно между {{ $window['from_pair'] }}-й и {{ $window['to_pair'] }}-й парой
                                        (пропуск {{ $window['gap_size'] }} {{ $window['gap_size'] == 1 ? 'пара' : ($window['gap_size'] < 5 ? 'пары' : 'пар') }})
                                    </p>
                                </div>
                                <div class="text-right">
                                    <p class="text-xs text-zinc-500">Кандидатов</p>
                                    <p class="text-lg font-bold {{ $window['total_candidates'] > 0 ? 'text-purple-400' : 'text-red-400' }}">
                                        {{ $window['total_candidates'] }}
                                    </p>
                                </div>
                            </div>

                            {{-- Fillable slots --}}
                            @if (!empty($window['fillable_slots']))
                                <div class="space-y-3">
                                    @foreach ($window['fillable_slots'] as $slotIndex => $slot)
                                        <div class="bg-zinc-900 rounded-lg p-3">
                                            <p class="text-xs font-bold text-zinc-400 mb-2">
                                                Слот: {{ $slot['slot'] }}-я пара
                                            </p>

                                            {{-- Candidates table --}}
                                            <div class="overflow-x-auto">
                                                <table class="w-full text-xs">
                                                    <thead>
                                                        <tr class="border-b border-zinc-700">
                                                            <th class="text-left py-1.5 px-2 text-zinc-500 font-medium">Преподаватель</th>
                                                            <th class="text-left py-1.5 px-2 text-zinc-500 font-medium">Дисциплина</th>
                                                            <th class="text-center py-1.5 px-2 text-zinc-500 font-medium">Основной</th>
                                                            <th class="text-right py-1.5 px-2 text-zinc-500 font-medium">Осталось часов</th>
                                                            <th class="text-right py-1.5 px-2 text-zinc-500 font-medium">Score</th>
                                                            <th class="text-center py-1.5 px-2 text-zinc-500 font-medium">Действие</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach ($slot['candidates'] as $candidate)
                                                            <tr class="border-b border-zinc-800 {{ $candidate['score'] >= 80 ? 'bg-emerald-900/10' : '' }}">
                                                                <td class="py-1.5 px-2">
                                                                    <div class="text-zinc-200">{{ $candidate['teacher_name'] }}</div>
                                                                    <div class="text-zinc-500 text-[10px]">
                                                                        Загрузка: {{ $candidate['availability']['weekly_load'] }}/{{ $candidate['availability']['max_weekly_load'] }} ч
                                                                    </div>
                                                                </td>
                                                                <td class="py-1.5 px-2 text-zinc-300">{{ $candidate['discipline_name'] }}</td>
                                                                <td class="py-1.5 px-2 text-center">
                                                                    @if ($candidate['is_primary'])
                                                                        <span class="text-emerald-400 text-xs">✓</span>
                                                                    @else
                                                                        <span class="text-zinc-600 text-xs">—</span>
                                                                    @endif
                                                                </td>
                                                                <td class="py-1.5 px-2 text-right text-zinc-300">{{ $candidate['remaining_hours'] }}</td>
                                                                <td class="py-1.5 px-2 text-right">
                                                                    <span class="px-2 py-0.5 rounded-full {{ $candidate['score'] >= 80 ? 'bg-emerald-900/30 text-emerald-400' : ($candidate['score'] >= 60 ? 'bg-blue-900/30 text-blue-400' : 'bg-amber-900/30 text-amber-400') }}">
                                                                        {{ $candidate['score'] }}
                                                                    </span>
                                                                </td>
                                                                <td class="py-1.5 px-2 text-center">
                                                                    <button wire:click="closeWindow({{ $windowIndex }}, {{ $slotIndex }}, {{ $candidate['teacher_id'] }})"
                                                                        class="px-3 py-1 bg-purple-600 hover:bg-purple-700 text-white text-xs font-medium rounded transition-colors">
                                                                        Закрыть
                                                                    </button>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- ===== NO WINDOWS MESSAGE ===== --}}
    @if ($showWindows && empty($windows))
        <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            <div class="bg-emerald-900/20 border border-emerald-700/40 rounded-lg p-6 text-center">
                <p class="text-emerald-400 font-medium text-lg">✅ Окна не найдены!</p>
                <p class="text-zinc-400 text-sm mt-2">Расписание оптимизировано, пропусков между парами нет.</p>
            </div>
        </div>
    @endif
</div>
