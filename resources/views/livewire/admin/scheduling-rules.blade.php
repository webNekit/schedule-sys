<div class="space-y-6">
    <div>
        <h2 class="text-2xl font-bold">Правила генерации расписания</h2>
        <p class="text-sm text-gray-500">Параметры и ограничения генератора. Можно задать глобально, по отделению, по курсу или для конкретной группы — более специфичный уровень побеждает (группа → курс → отделение → глобально).</p>
    </div>

    @if (session('message'))
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300">
            {{ session('message') }}
        </div>
    @endif

    {{-- Краткая инструкция --}}
    <div class="bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-xl p-5 text-sm text-blue-900 dark:text-blue-200 space-y-2">
        <p class="font-semibold">Как пользоваться</p>
        <ol class="list-decimal list-inside space-y-1 text-blue-800 dark:text-blue-300">
            <li>Выберите <b>уровень</b>: «Глобально» — для всего колледжа; «По курсу» или «По группе» — чтобы переопределить правило только для них.</li>
            <li><b>Ограничения</b> — это запреты/требования. Галочка «Включено» включает проверку. «Ошибка» делает нарушение критичным (красным), «Предупреждение» — некритичным (жёлтым).</li>
            <li><b>Параметры генерации</b> — числа и списки, по которым строится расписание (сколько пар в день, как выбираются дисциплины и т.д.).</li>
            <li>После изменения строки нажмите <b>«Сохранить»</b>. На уровне курса/группы появится кнопка «Сбросить» — она вернёт значение к глобальному.</li>
        </ol>
    </div>

    {{-- Подробная инструкция по всем полям --}}
    <div x-data="{ open: false }" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700">
        <button type="button" @click="open = !open"
            class="w-full flex items-center justify-between px-6 py-4 text-left">
            <span class="font-semibold text-lg">📖 Подробная инструкция по всем полям</span>
            <svg class="w-5 h-5 opacity-60 transition-transform" :class="{ 'rotate-180': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
        </button>

        <div x-show="open" x-cloak x-transition.opacity class="px-6 pb-6 space-y-6 border-t border-gray-100 dark:border-gray-700 pt-5">
            <div>
                <h4 class="font-semibold text-sm uppercase tracking-wide text-gray-500 mb-3">Ограничения</h4>
                <div class="space-y-4">
                    @foreach ($guide['constraints'] as $item)
                        <div class="border-l-2 border-emerald-400 pl-4">
                            <p class="font-medium text-sm">{{ $item['title'] }}</p>
                            @if ($item['what'])
                                <p class="text-sm text-gray-600 dark:text-gray-300 mt-0.5">{{ $item['what'] }}</p>
                            @endif
                            @if ($item['how'])
                                <p class="text-sm text-gray-500 mt-1"><span class="font-medium text-gray-600 dark:text-gray-400">Как заполнять:</span> {{ $item['how'] }}</p>
                            @endif
                            @if (! empty($item['fields']))
                                <ul class="mt-1.5 space-y-0.5 text-sm text-gray-500">
                                    @foreach ($item['fields'] as $fName => $fText)
                                        <li>• <span class="font-medium text-gray-600 dark:text-gray-400">{{ $paramLabels[$fName] ?? $fName }}:</span> {{ $fText }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            <div>
                <h4 class="font-semibold text-sm uppercase tracking-wide text-gray-500 mb-3">Параметры генерации</h4>
                <div class="space-y-4">
                    @foreach ($guide['params'] as $item)
                        <div class="border-l-2 border-indigo-400 pl-4">
                            <p class="font-medium text-sm">{{ $item['title'] }}</p>
                            @if ($item['what'])
                                <p class="text-sm text-gray-600 dark:text-gray-300 mt-0.5">{{ $item['what'] }}</p>
                            @endif
                            @if ($item['how'])
                                <p class="text-sm text-gray-500 mt-1"><span class="font-medium text-gray-600 dark:text-gray-400">Как заполнять:</span> {{ $item['how'] }}</p>
                            @endif
                            @if (! empty($item['fields']))
                                <ul class="mt-1.5 space-y-0.5 text-sm text-gray-500">
                                    @foreach ($item['fields'] as $fName => $fText)
                                        <li>• <span class="font-medium text-gray-600 dark:text-gray-400">{{ $paramLabels[$fName] ?? $fName }}:</span> {{ $fText }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    {{-- Scope selector --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-6">
        <div class="flex flex-wrap items-end gap-4">
            <div>
                <label class="block text-sm font-medium mb-1">Уровень</label>
                <select wire:model.live="scope" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                    <option value="global">Глобально (весь колледж)</option>
                    <option value="department">По отделению</option>
                    <option value="course">По курсу</option>
                    <option value="group">По группе</option>
                </select>
            </div>

            @if ($scope === 'course')
                <div>
                    <label class="block text-sm font-medium mb-1">Курс</label>
                    <select wire:model.live="scopeId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                        @foreach ([1, 2, 3, 4] as $c)
                            <option value="{{ $c }}">{{ $c }} курс</option>
                        @endforeach
                    </select>
                </div>
            @elseif ($scope === 'department')
                <div>
                    <label class="block text-sm font-medium mb-1">Отделение</label>
                    <select wire:model.live="scopeId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                        @foreach ($departments as $d)
                            <option value="{{ $d->id }}">{{ $d->name }}</option>
                        @endforeach
                    </select>
                </div>
            @elseif ($scope === 'group')
                <div>
                    <label class="block text-sm font-medium mb-1">Группа</label>
                    <select wire:model.live="scopeId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                        @foreach ($groups as $g)
                            <option value="{{ $g->id }}">{{ $g->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if ($scope !== 'global')
                <p class="text-xs text-gray-400 max-w-sm">Здесь задаются только переопределения. Незаданные правила наследуются с глобального уровня.</p>
            @endif
            <div style="flex:1 1 220px">
                <label class="block text-sm font-medium mb-1">Поиск правила</label>
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="например: физкультура, окна, корпус" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
            </div>
            <span class="text-xs text-gray-500">Отличаются от умолчания на этом уровне: <b>{{ $changedCount }}</b></span>
        </div>
    </div>

    {{-- Профили правил --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-6" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="w-full text-left" style="display:flex; justify-content:space-between; align-items:center">
            <span><span class="font-semibold text-lg">Профили правил</span> <span class="text-sm text-gray-500">— {{ $profiles->count() }}</span><br>
                <span class="text-sm text-gray-500">Сохраните текущие правила под названием («Обычная неделя», «Сессия», «Мало аудиторий») и выбирайте профиль в окне генерации.</span></span>
            <span class="text-gray-400" x-text="open ? '▲' : '▼'"></span>
        </button>
        <div x-show="open" x-cloak class="mt-4 space-y-3">
            <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:flex-end">
                <label class="text-sm" style="flex:1 1 200px">Название
                    <input type="text" wire:model="profileName" class="block w-full mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm" placeholder="Сессия">
                </label>
                <label class="text-sm" style="flex:2 1 260px">Описание
                    <input type="text" wire:model="profileDescription" class="block w-full mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm" placeholder="Для чего этот профиль">
                </label>
                <button type="button" wire:click="saveProfile" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm">Сохранить текущие правила как профиль</button>
            </div>
            @error('profileName') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            <p class="text-xs text-gray-400">Профиль с тем же названием перезаписывается. Профиль — снимок всех уровней (глобально, отделения, курсы, группы).</p>
            @foreach ($profiles as $profile)
                <div wire:key="rp-{{ $profile->id }}" class="border border-gray-100 dark:border-gray-700 rounded-lg p-3" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center">
                    <div style="flex:1 1 240px; min-width:0">
                        <div class="font-medium text-sm">{{ $profile->name }}</div>
                        <div class="text-xs text-gray-500">{{ $profile->description ?: 'без описания' }} · правил: {{ count($profile->rules ?? []) }} · {{ $profile->updated_at?->format('d.m.Y H:i') }}</div>
                    </div>
                    <button type="button" wire:click="applyProfile({{ $profile->id }})" wire:confirm="Сделать правила профиля «{{ $profile->name }}» основными? Текущие правила будут заменены (откат — в «Журнале настроек»)." class="px-3 py-1.5 text-sm rounded-lg border border-gray-300 dark:border-gray-600 hover:border-emerald-500">Сделать основными</button>
                    <button type="button" wire:click="deleteProfile({{ $profile->id }})" wire:confirm="Удалить профиль «{{ $profile->name }}»?" class="text-sm text-gray-400 hover:text-red-600">Удалить</button>
                </div>
            @endforeach
        </div>
    </div>

    @php
        $defaults = \App\Services\Schedule\SchedulingRuleResolver::DEFAULTS;
        $paramMeta = function ($key, $pName) use ($defaults) {
            $pDefault = $defaults[$key]['params'][$pName] ?? null;
            return ['isArray' => is_array($pDefault), 'isBool' => is_bool($pDefault), 'isInt' => is_int($pDefault)];
        };
    @endphp

    {{-- Constraints --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-6">
        <h3 class="font-semibold text-lg mb-1">Ограничения</h3>
        <p class="text-sm text-gray-500 mb-4">Запреты и требования. С пометкой <b>«только проверка»</b> — генератор и так всегда старается их соблюдать, а галочка «Включено» и «Ошибка/Предупреждение» влияют только на проверку и подсветку. Остальные учитываются при расстановке.</p>
        <div class="space-y-3">
            @foreach ($constraintKeys as $key)
                @php $row = $rows[$key]; @endphp
                <div class="flex flex-wrap items-center gap-3 border border-gray-100 dark:border-gray-700 rounded-lg p-3">
                    <div class="flex-1 min-w-[240px]">
                        <span class="text-sm font-medium">{{ $labels[$key] ?? $key }}</span>
                        @if ($scope !== 'global' && $row['overridden'])
                            <span class="ml-2 text-xs px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">переопределено</span>
                        @endif
                        @if (in_array($key, $checkOnly, true))
                            <span class="ml-2 text-xs px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300" title="Генератор всегда старается так ставить; галочка «Включено» и строгость влияют только на проверку и подсветку ошибок">только проверка</span>
                        @endif
                        @if ($row['changed'])
                            <span class="ml-2 text-xs px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300" title="Значение отличается от заводского">≠ умолчания</span>
                        @endif
                        @if (! empty($descriptions[$key]))
                            <p class="text-xs text-gray-500 mt-0.5">{{ $descriptions[$key] }}</p>
                        @endif
                    </div>

                    <label class="flex items-center gap-1.5 text-sm">
                        <input type="checkbox" wire:model="rows.{{ $key }}.is_enabled" class="rounded border-gray-300 text-emerald-600">
                        Включено
                    </label>

                    <select wire:model="rows.{{ $key }}.severity" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-2 py-1.5 text-sm">
                        <option value="hard">Ошибка (критично)</option>
                        <option value="soft">Предупреждение</option>
                    </select>

                    {{-- Числовые параметры ограничения (мин. пары / макс. часы) --}}
                    @foreach ($row['params'] as $pName => $pValue)
                        @include('livewire.admin.partials.rule-param')
                    @endforeach

                    <button wire:click="saveRule('{{ $key }}')" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm transition">Сохранить</button>
                    @if ($scope !== 'global' && $row['overridden'])
                        <button wire:click="resetRule('{{ $key }}')" class="px-3 py-1.5 text-sm text-gray-500 hover:text-red-500 transition">Сбросить</button>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    {{-- Parameters --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-6">
        <h3 class="font-semibold text-lg mb-1">Параметры генерации</h3>
        <p class="text-sm text-gray-500 mb-4">Значения, по которым строится расписание.</p>
        <div class="space-y-3">
            @foreach ($paramKeys as $key)
                @php $row = $rows[$key]; @endphp
                <div class="flex flex-wrap items-center gap-3 border border-gray-100 dark:border-gray-700 rounded-lg p-3">
                    <div class="flex-1 min-w-[240px]">
                        <span class="text-sm font-medium">{{ $labels[$key] ?? $key }}</span>
                        @if ($scope !== 'global' && $row['overridden'])
                            <span class="ml-2 text-xs px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">переопределено</span>
                        @endif
                        @if (in_array($key, $checkOnly, true))
                            <span class="ml-2 text-xs px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300" title="Генератор всегда старается так ставить; галочка «Включено» и строгость влияют только на проверку и подсветку ошибок">только проверка</span>
                        @endif
                        @if ($row['changed'])
                            <span class="ml-2 text-xs px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300" title="Значение отличается от заводского">≠ умолчания</span>
                        @endif
                        @if (! empty($descriptions[$key]))
                            <p class="text-xs text-gray-500 mt-0.5">{{ $descriptions[$key] }}</p>
                        @endif
                    </div>

                    @if ($key === 'min_lessons_check_weekdays')
                        {{-- Дни недели чекбоксами: галочка = в этот день минимум пар проверяется. Под днём — с какой по какую пару положено по курсам (из «Настроек системы»). --}}
                        <div class="w-full">
                            <p class="text-xs text-gray-400 mb-2">Галочка = в этот день минимум пар проверяется. Под днём — с какой по какую пару по курсам (1/2/3/4).</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($dayLabels as $dayNum => $dayLabel)
                                    @php $isChecked = in_array($dayNum, (array) $row['params']['days'], true); @endphp
                                    <label class="flex flex-col items-center gap-1 px-3 py-2 rounded-lg border text-xs cursor-pointer transition
                                        {{ $isChecked ? 'bg-emerald-50 border-emerald-300 dark:bg-emerald-900/30 dark:border-emerald-700' : 'bg-gray-50 border-gray-200 dark:bg-gray-900 dark:border-gray-700' }}">
                                        <span class="flex items-center gap-1.5 font-medium">
                                            <input type="checkbox" value="{{ $dayNum }}" wire:model="rows.{{ $key }}.params.days" class="rounded border-gray-300 text-emerald-600">
                                            {{ $dayLabel }}
                                        </span>
                                        <span class="text-[10px] text-gray-400 leading-tight text-center space-y-0.5">
                                            @foreach ([1, 2, 3, 4] as $course)
                                                @php $r = $dayPairs[$dayNum][$course] ?? ['from' => 0, 'to' => 0, 'count' => 0]; @endphp
                                                <span class="block">{{ $course }}к: {{ $r['count'] > 0 ? $r['from'].'–'.$r['to'].' пара' : '—' }}</span>
                                            @endforeach
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <div style="display:flex; flex-wrap:wrap; align-items:center; gap:12px">
                            @foreach ($row['params'] as $pName => $pValue)
                                @include('livewire.admin.partials.rule-param')
                            @endforeach
                        </div>
                    @endif

                    <button wire:click="saveRule('{{ $key }}')" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm transition">Сохранить</button>
                    @if ($scope !== 'global' && $row['overridden'])
                        <button wire:click="resetRule('{{ $key }}')" class="px-3 py-1.5 text-sm text-gray-500 hover:text-red-500 transition">Сбросить</button>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

</div>
