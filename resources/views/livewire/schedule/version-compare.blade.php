<div class="space-y-6">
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
        <h2 class="text-lg font-bold text-zinc-100 mb-4">📊 Сравнение версий расписания</h2>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            {{-- Version A --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Версия A</label>
                <select wire:model="versionAId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
                    <option value="">Выберите версию</option>
                    @foreach ($this->versions as $version)
                        <option value="{{ $version->id }}">
                            {{ $version->name }} ({{ $version->date_from }} → {{ $version->date_to }})
                            @if($version->is_published)
                                [Опубликовано]
                            @endif
                        </option>
                    @endforeach
                </select>
            </div>

            {{-- Version B --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Версия B</label>
                <select wire:model="versionBId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
                    <option value="">Выберите версию</option>
                    @foreach ($this->versions as $version)
                        <option value="{{ $version->id }}">
                            {{ $version->name }} ({{ $version->date_from }} → {{ $version->date_to }})
                            @if($version->is_published)
                                [Опубликовано]
                            @endif
                        </option>
                    @endforeach
                </select>
            </div>
        </div>

        {{-- Action button --}}
        <div class="mt-6">
            <button wire:click="compare"
                class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-lg transition-colors">
                🔍 Сравнить версии
            </button>
        </div>
    </div>

    {{-- ===== КАЧЕСТВО (песочница) ===== --}}
    <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
        <h2 class="text-lg font-bold text-zinc-100">🧪 Качество версий — какая лучше</h2>
        <p class="text-sm text-zinc-400 mt-1">Сгенерируйте несколько вариантов (разные профили правил, шаблоны) — черновики не мешают опубликованному расписанию — и сравните их цифрами. Проблемы считаются той же проверкой, что подсветка «Показать проблемы» в сетке (по нескольким неделям версии). Отметьте до 4 версий.</p>
        <div class="mt-4" style="display:flex; flex-wrap:wrap; gap:6px; max-height:220px; overflow:auto">
            @foreach ($this->versions as $version)
                <label class="text-xs text-zinc-200 border border-zinc-700 rounded-lg px-2.5 py-1.5" style="display:inline-flex; gap:6px; align-items:center; cursor:pointer">
                    <input type="checkbox" value="{{ $version->id }}" wire:model="qualityIds" class="rounded">
                    {{ $version->name }} <span class="text-zinc-500">#{{ $version->id }} · {{ $version->status }}</span>
                </label>
            @endforeach
        </div>
        <button wire:click="measure" wire:loading.attr="disabled" class="mt-4 px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-lg">
            <span wire:loading.remove wire:target="measure">Посчитать метрики</span>
            <span wire:loading wire:target="measure">Считаю… (до минуты)</span>
        </button>

        @if ($quality)
            @php
                $rowsDef = [
                    'score' => ['Оценка (0–100, больше — лучше)', 'max'],
                    'bad' => ['Ошибок (красные)', 'min'],
                    'warn' => ['Предупреждений (жёлтые)', 'min'],
                ];
                foreach (\App\Services\Schedule\VersionQualityService::CATEGORIES as $cat => $def) {
                    $rowsDef['cat.'.$cat] = ['— '.$def['label'], 'min'];
                }
                $rowsDef += [
                    'lessons' => ['Пар всего', null], 'hours' => ['Часов занятий', 'max'], 'distance' => ['Пар «д/о»', 'min'],
                    'pinned' => ['Закреплённых (шаблон)', null], 'manual' => ['Поставлено вручную', null],
                    'groups' => ['Групп', null], 'teachers' => ['Преподавателей', null],
                ];
                $val = fn ($m, $k) => str_starts_with($k, 'cat.') ? $m['categories'][substr($k, 4)] : $m[$k];
            @endphp
            <div class="mt-5" style="overflow-x:auto">
                <table class="text-sm" style="width:100%; border-collapse:collapse">
                    <thead>
                        <tr>
                            <th class="text-left text-zinc-400" style="padding:6px 8px !important"></th>
                            @foreach ($quality as $m)
                                <th class="text-left text-zinc-100" style="padding:6px 8px !important; min-width:150px">
                                    {{ $m['name'] }} <span class="text-zinc-500">#{{ $m['id'] }}</span>
                                    <div class="text-xs text-zinc-500 font-normal">{{ $m['period'] }} · недель проверено {{ $m['weeks_checked'] }} из {{ $m['weeks_total'] }}</div>
                                    @if ($m['notes'])<div class="text-xs text-zinc-500 font-normal">{{ \Illuminate\Support\Str::limit($m['notes'], 60) }}</div>@endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rowsDef as $k => [$label, $better])
                            @php
                                $values = array_map(fn ($m) => $val($m, $k), $quality);
                                $best = $better && count($quality) > 1 && count(array_unique($values)) > 1 ? ($better === 'max' ? max($values) : min($values)) : null;
                            @endphp
                            <tr style="border-top:1px solid rgba(113,113,122,.3)">
                                <td class="text-zinc-400" style="padding:6px 8px !important">{{ $label }}</td>
                                @foreach ($values as $v)
                                    <td style="padding:6px 8px !important; {{ $best !== null && $v === $best ? 'color:#34d399; font-weight:700' : 'color:#e4e4e7' }}">{{ $v }}{{ $best !== null && $v === $best ? ' ✓' : '' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- ===== COMPARISON RESULTS ===== --}}
    @if ($showDiff && !empty($diff))
        {{-- Summary --}}
        <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
                <div class="bg-zinc-800 rounded-lg p-4">
                    <p class="text-xs text-zinc-500 uppercase">Версия A</p>
                    <p class="text-lg font-bold text-zinc-100">{{ $diff['version_a']['name'] }}</p>
                    <p class="text-xs text-zinc-400 mt-1">{{ $diff['version_a']['total_lessons'] }} уроков</p>
                </div>
                <div class="bg-zinc-800 rounded-lg p-4">
                    <p class="text-xs text-zinc-500 uppercase">Версия B</p>
                    <p class="text-lg font-bold text-zinc-100">{{ $diff['version_b']['name'] }}</p>
                    <p class="text-xs text-zinc-400 mt-1">{{ $diff['version_b']['total_lessons'] }} уроков</p>
                </div>
                <div class="bg-zinc-800 rounded-lg p-4">
                    <p class="text-xs text-zinc-500 uppercase">Всего изменений</p>
                    <p class="text-2xl font-bold text-blue-400">{{ $diff['summary']['total_changes'] }}</p>
                </div>
                <div class="bg-zinc-800 rounded-lg p-4">
                    <p class="text-xs text-zinc-500 uppercase">Статус</p>
                    <p class="text-lg font-bold {{ $diff['summary']['total_changes'] === 0 ? 'text-emerald-400' : 'text-amber-400' }}">
                        {{ $diff['summary']['total_changes'] === 0 ? 'Нет изменений' : 'Есть изменения' }}
                    </p>
                </div>
            </div>

            {{-- Change breakdown --}}
            @if ($diff['summary']['total_changes'] > 0)
                <div class="grid grid-cols-3 gap-4 mb-6">
                    <div class="bg-emerald-900/20 border border-emerald-700/40 rounded-lg p-4">
                        <p class="text-xs text-emerald-500 uppercase">Добавлено</p>
                        <p class="text-2xl font-bold text-emerald-400">{{ $diff['summary']['added'] }}</p>
                    </div>
                    <div class="bg-red-900/20 border border-red-700/40 rounded-lg p-4">
                        <p class="text-xs text-red-500 uppercase">Удалено</p>
                        <p class="text-2xl font-bold text-red-400">{{ $diff['summary']['removed'] }}</p>
                    </div>
                    <div class="bg-amber-900/20 border border-amber-700/40 rounded-lg p-4">
                        <p class="text-xs text-amber-500 uppercase">Изменено</p>
                        <p class="text-2xl font-bold text-amber-400">{{ $diff['summary']['modified'] }}</p>
                    </div>
                </div>
            @endif
        </div>

        {{-- Added lessons --}}
        @if (!empty($diff['added']))
            <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
                <h3 class="text-lg font-bold text-emerald-400 mb-4">✅ Добавленные уроки ({{ count($diff['added']) }})</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-zinc-700">
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Группа</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Дата</th>
                                <th class="text-center py-2 px-3 text-zinc-400 font-medium">Пара</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Преподаватель</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Дисциплина</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Аудитория</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($diff['added'] as $lesson)
                                <tr class="border-b border-zinc-800 bg-emerald-900/5">
                                    <td class="py-2 px-3 text-zinc-200">{{ $lesson['group_name'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ \Carbon\Carbon::parse($lesson['date'])->format('d.m.Y') }}</td>
                                    <td class="py-2 px-3 text-center text-zinc-300">{{ $lesson['lesson_number'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ $lesson['teacher_name'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ $lesson['discipline_name'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ $lesson['room_number'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Removed lessons --}}
        @if (!empty($diff['removed']))
            <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
                <h3 class="text-lg font-bold text-red-400 mb-4">❌ Удалённые уроки ({{ count($diff['removed']) }})</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-zinc-700">
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Группа</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Дата</th>
                                <th class="text-center py-2 px-3 text-zinc-400 font-medium">Пара</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Преподаватель</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Дисциплина</th>
                                <th class="text-left py-2 px-3 text-zinc-400 font-medium">Аудитория</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($diff['removed'] as $lesson)
                                <tr class="border-b border-zinc-800 bg-red-900/5">
                                    <td class="py-2 px-3 text-zinc-200">{{ $lesson['group_name'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ \Carbon\Carbon::parse($lesson['date'])->format('d.m.Y') }}</td>
                                    <td class="py-2 px-3 text-center text-zinc-300">{{ $lesson['lesson_number'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ $lesson['teacher_name'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ $lesson['discipline_name'] }}</td>
                                    <td class="py-2 px-3 text-zinc-300">{{ $lesson['room_number'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Modified lessons --}}
        @if (!empty($diff['modified']))
            <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
                <h3 class="text-lg font-bold text-amber-400 mb-4">⚡ Изменённые уроки ({{ count($diff['modified']) }})</h3>
                <div class="space-y-4">
                    @foreach ($diff['modified'] as $modification)
                        <div class="bg-zinc-800 rounded-lg p-4">
                            <div class="flex items-center justify-between mb-3">
                                <p class="text-sm font-bold text-zinc-200">
                                    {{ $modification['after']['group_name'] }} — {{ \Carbon\Carbon::parse($modification['after']['date'])->format('d.m.Y') }}, {{ $modification['after']['lesson_number'] }}-я пара
                                </p>
                            </div>
                            <div class="space-y-2">
                                @foreach ($modification['changes'] as $field => $change)
                                    <div class="flex items-center justify-between text-sm">
                                        <span class="text-zinc-400">{{ $field }}:</span>
                                        <div class="flex items-center gap-2">
                                            <span class="text-red-400 line-through">{{ $change['from'] }}</span>
                                            <svg class="w-4 h-4 text-zinc-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"></path>
                                            </svg>
                                            <span class="text-emerald-400 font-medium">{{ $change['to'] }}</span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Changes by group --}}
        @if (!empty($groupStats))
            <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
                <h3 class="text-lg font-bold text-zinc-100 mb-4">📋 Изменения по группам</h3>
                <div class="space-y-4">
                    @foreach ($groupStats as $stats)
                        <div class="bg-zinc-800 rounded-lg p-4">
                            <div class="flex items-center justify-between mb-3">
                                <p class="text-sm font-bold text-zinc-200">{{ $stats['group_name'] }}</p>
                                <div class="flex gap-3 text-xs">
                                    @if ($stats['added'] > 0)
                                        <span class="text-emerald-400">+{{ $stats['added'] }}</span>
                                    @endif
                                    @if ($stats['removed'] > 0)
                                        <span class="text-red-400">-{{ $stats['removed'] }}</span>
                                    @endif
                                    @if ($stats['modified'] > 0)
                                        <span class="text-amber-400">~{{ $stats['modified'] }}</span>
                                    @endif
                                </div>
                            </div>
                            @if (!empty($stats['changes']))
                                <div class="space-y-2">
                                    @foreach ($stats['changes'] as $change)
                                        <div class="text-xs text-zinc-400 flex items-start gap-2">
                                            <span class="px-2 py-0.5 rounded {{ $change['type'] === 'added' ? 'bg-emerald-900/30 text-emerald-400' : ($change['type'] === 'removed' ? 'bg-red-900/30 text-red-400' : 'bg-amber-900/30 text-amber-400') }}">
                                                {{ $change['type'] === 'added' ? '+' : ($change['type'] === 'removed' ? '-' : '~') }}
                                            </span>
                                            <span>
                                                {{ \Carbon\Carbon::parse($change['date'])->format('d.m.Y') }}, {{ $change['lesson_number'] }}-я пара
                                                @foreach ($change['details'] as $field => $detail)
                                                    @if ($detail['from'] !== $detail['to'])
                                                        <span class="text-zinc-500">({{ $field }}: {{ $detail['from'] }} → {{ $detail['to'] }})</span>
                                                    @endif
                                                @endforeach
                                            </span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    @endif
</div>
