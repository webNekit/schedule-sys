<div class="space-y-6">
    <h2 class="text-2xl font-bold">Генерация расписания</h2>

    @if (session('message'))
        <div class="p-4 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-emerald-700 dark:text-emerald-300">
            {{ session('message') }}
        </div>
    @endif

    @if (session('error'))
        <div class="p-4 bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 rounded-lg text-red-700 dark:text-red-300">
            {{ session('error') }}
        </div>
    @endif

    <form wire:submit="generate" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-6 space-y-4">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
                <label class="block text-sm font-medium mb-1">Тип периода <span class="text-red-500">*</span></label>
                <select wire:model.live="periodType" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                    <option value="day">День</option>
                    <option value="week">Неделя</option>
                    <option value="month">Месяц</option>
                    <option value="semester">Семестр (весь)</option>
                </select>
                <p class="text-xs text-gray-400 mt-1">Выберите из списка</p>
            </div>

            @if ($periodType === 'semester')
                <div>
                    <label class="block text-sm font-medium mb-1">Номер семестра <span class="text-red-500">*</span></label>
                    <div class="flex gap-3 mt-1">
                        <label class="flex items-center gap-2 cursor-pointer px-4 py-2 rounded-lg border transition
                            {{ $semester == 1 ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300' : 'border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:border-gray-400' }}">
                            <input type="radio" wire:model.live="semester" value="1" class="accent-emerald-600">
                            <span class="text-sm font-medium">1 семестр</span>
                            <span class="text-xs opacity-60">(осень)</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer px-4 py-2 rounded-lg border transition
                            {{ $semester == 2 ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300' : 'border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:border-gray-400' }}">
                            <input type="radio" wire:model.live="semester" value="2" class="accent-emerald-600">
                            <span class="text-sm font-medium">2 семестр</span>
                            <span class="text-xs opacity-60">(весна)</span>
                        </label>
                    </div>
                    <p class="text-xs text-gray-400 mt-1">Даты берутся из текущего учебного года</p>
                    @error('semester') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            @elseif ($periodType === 'day')
                <div>
                    <label class="block text-sm font-medium mb-1">Дата <span class="text-red-500">*</span></label>
                    <input type="date" wire:model="date" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                    <p class="text-xs text-gray-400 mt-1">Выберите дату</p>
                    @error('date') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            @elseif ($periodType === 'week')
                <div>
                    <label class="block text-sm font-medium mb-1">Начало недели <span class="text-red-500">*</span></label>
                    <input type="date" wire:model="weekStart" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                    <p class="text-xs text-gray-400 mt-1">Выберите дату</p>
                    @error('weekStart') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            @elseif ($periodType === 'month')
                <div>
                    <label class="block text-sm font-medium mb-1">Месяц <span class="text-red-500">*</span></label>
                    <select wire:model="month" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                        @foreach(range(1, 12) as $m)
                            <option value="{{ $m }}">{{ Carbon\Carbon::create()->month($m)->translatedFormat('F') }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-400 mt-1">Выберите из списка</p>
                    @error('month') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">Год <span class="text-red-500">*</span></label>
                    <input type="number" wire:model="year" min="2000" max="2100" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                    <p class="text-xs text-gray-400 mt-1">Введите число</p>
                    @error('year') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            @endif

            <div>
                <label class="block text-sm font-medium mb-1">Кафедра (фильтр)</label>
                <select wire:model.live="departmentId" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                    <option value="">Все кафедры</option>
                    @foreach ($departments as $dept)
                        <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-gray-400 mt-1">Выберите из списка</p>
            </div>
        </div>

        <div class="border border-gray-200 dark:border-gray-700 rounded-lg p-4 bg-gray-50/50 dark:bg-gray-900/30 space-y-3">
            <div class="flex items-center justify-between">
                <label class="text-sm font-semibold">Курсы</label>
                <span class="text-xs text-gray-500">пусто = все курсы · занятость преподавателей из других курсов учитывается</span>
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach ($availableCourses as $c)
                    <label class="flex items-center gap-1.5 cursor-pointer px-3 py-1.5 rounded-full border text-sm transition
                        {{ in_array($c->current_course, $selectedCourses) ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300' : 'border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 hover:border-gray-400' }}">
                        <input type="checkbox" wire:model.live="selectedCourses" value="{{ $c->current_course }}" class="rounded border-gray-300 accent-emerald-600">
                        {{ $c->current_course }} курс
                        <span class="text-xs opacity-60">({{ $c->cnt }})</span>
                    </label>
                @endforeach
                @if (!empty($selectedCourses))
                    <button type="button" wire:click="$set('selectedCourses', [])" class="text-xs text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 underline ml-2">сбросить</button>
                @endif
            </div>
            @error('selectedCourses') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <p class="text-xs text-gray-500">Выберите 1 или несколько курсов — расписание сгенерируется только для них, но преподаватель не будет поставлен на одно время в два курса (проверка занятости глобальная).</p>
        </div>

        {{-- Профиль правил --}}
        <div class="border border-gray-200 dark:border-gray-700 rounded-lg p-4 bg-gray-50/50 dark:bg-gray-900/30" style="display:flex; flex-wrap:wrap; align-items:center; gap:10px 12px">
            <label class="text-sm font-semibold">Профиль правил</label>
            <select wire:model="ruleProfileId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-1.5 text-sm" style="min-width:220px">
                <option value="">Текущие правила</option>
                @foreach ($ruleProfiles as $rp)
                    <option value="{{ $rp->id }}">{{ $rp->name }}{{ $rp->description ? ' — '.\Illuminate\Support\Str::limit($rp->description, 40) : '' }}</option>
                @endforeach
            </select>
            <a href="{{ route('admin.scheduling-rules') }}" target="_blank" class="text-xs text-indigo-500 hover:underline">Правила и профили →</a>
            <p class="text-xs text-gray-500" style="flex-basis:100%">Профиль — сохранённый набор правил («Обычная неделя», «Сессия»…). Генерация пойдёт по нему, а основные правила не изменятся. Название профиля запишется в примечание к версии.</p>
        </div>

        {{-- Шаблон недели: пары, которые вы расставили сами; генератор ставит их строго --}}
        <div class="border border-gray-200 dark:border-gray-700 rounded-lg p-4 bg-gray-50/50 dark:bg-gray-900/30 space-y-3"
            x-data x-on:focus.window="$wire.$refresh()">
            <div style="display:flex; flex-wrap:wrap; align-items:center; gap:10px 12px">
                <label class="text-sm font-semibold">Шаблон недели</label>
                <select wire:model="templateId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-1.5 text-sm" style="min-width:220px">
                    <option value="">Без шаблона</option>
                    @foreach ($templates as $template)
                        <option value="{{ $template->id }}">{{ $template->name }} ({{ $template->groups_count }} гр., {{ $template->lessons_count }} пар)</option>
                    @endforeach
                </select>
                <a href="{{ route('schedule.templates.create', ['week' => $templateWeek]) }}" target="_blank"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                    Новый шаблон
                </a>
            </div>
            @error('templateId') <p class="text-sm text-red-600 dark:text-red-400">Выбранный шаблон недоступен. Выберите существующий шаблон или генерацию без шаблона.</p> @enderror
            <p class="text-xs text-gray-500">Шаблон — пары, которые вы расставили сами на полотне всех групп (откроется в новой вкладке). Генератор ставит их строго в каждую неделю периода и заполняет только пустые места. <b>Физкультура в спорткомплексе и иностранный язык</b> расставляются в шаблоне (вкладки «Физ-ра» и «Кисти»): без шаблона выезды в спорткомплекс не ставятся, если не заполнено прежнее расписание спорткомплекса. Если пару поставить нельзя (праздник, практика, преподаватель отсутствует, часы закончились), она пропускается — об этом будет предупреждение.</p>
            @if ($templateNotice)
                <p class="text-sm text-emerald-700 dark:text-emerald-400">✓ {{ $templateNotice }}</p>
            @endif
            @if ($templates->isNotEmpty())
                <div style="display:flex; flex-wrap:wrap; gap:8px">
                    @foreach ($templates as $template)
                        <span wire:key="tpl-{{ $template->id }}" class="inline-flex items-center gap-2 px-3 py-1 rounded-full border text-xs {{ $templateId === (string) $template->id ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-900/20' : 'border-gray-200 dark:border-gray-700' }}">
                            <a href="{{ route('schedule.templates.edit', $template) }}" target="_blank" class="font-medium hover:text-emerald-600 hover:underline" title="Открыть полотно">{{ $template->name }}</a>
                            <span class="text-gray-400">{{ $template->groups_count }} гр. · {{ $template->lessons_count }} пар · {{ $template->updated_at?->format('d.m H:i') }}</span>
                            <button type="button" wire:click="duplicateTemplate({{ $template->id }})" class="text-gray-400 hover:text-emerald-600" title="Копия">⧉</button>
                            <button type="button" wire:click="deleteTemplate({{ $template->id }})" wire:confirm="Удалить шаблон «{{ $template->name }}»?" class="text-gray-400 hover:text-red-600" title="Удалить">✕</button>
                        </span>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="flex items-center gap-2">
            <input type="checkbox" wire:model.live="allGroups" id="allGroups" class="rounded border-gray-300">
            <label for="allGroups" class="text-sm">Все группы @if(!empty($selectedCourses)) <span class="text-xs text-gray-500">(выбранных курсов)</span> @endif</label>
            @if(!empty($selectedCourses))
                <span class="text-xs text-emerald-600 dark:text-emerald-400">· {{ $groups->count() }} групп</span>
            @endif
        </div>

        @if (!$allGroups)
            <div>
                <label class="block text-sm font-medium mb-1">Группы <span class="text-red-500">*</span></label>
                <div class="grid grid-cols-2 md:grid-cols-4 gap-2 max-h-48 overflow-y-auto">
                    @foreach ($groups as $group)
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" wire:model="selectedGroups" value="{{ $group->id }}" class="rounded border-gray-300">
                            {{ $group->name }} <span class="text-xs text-gray-400">{{ $group->current_course }}к</span>
                        </label>
                    @endforeach
                </div>
                @error('selectedGroups') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        @endif

        <div class="flex gap-3">
            <button type="submit" wire:loading.attr="disabled" wire:target="generate" class="px-6 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-medium rounded-lg transition disabled:opacity-50">
                <span wire:loading.remove wire:target="generate">Сгенерировать</span>
                <span wire:loading wire:target="generate">Генерация...</span>
            </button>
            <button type="button" wire:click="resetForm" class="px-4 py-2 bg-gray-200 dark:bg-gray-700 hover:bg-gray-300 dark:hover:bg-gray-600 rounded-lg transition">
                Сбросить
            </button>
        </div>
    </form>

    <template x-teleport="body">
        {{-- Только на время генерации (не на переключение курсов, «Опубликовать» и т.п.). --}}
        <div wire:loading.flex wire:target="generate" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
            <div class="w-full max-w-lg bg-white dark:bg-gray-800 rounded-2xl shadow-2xl border border-gray-200 dark:border-gray-700 p-6 space-y-5">
                <div class="flex items-center gap-3">
                    <div class="shrink-0 w-10 h-10 rounded-full bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center">
                        <svg class="animate-spin h-5 w-5 text-emerald-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                    </div>
                    <div>
                        <p class="font-semibold text-gray-900 dark:text-white">Генерация расписания...</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Весь экран заблокирован — не закрывайте вкладку</p>
                    </div>
                    <span class="ml-auto text-sm font-bold text-emerald-600">...</span>
                </div>
                <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-3 overflow-hidden">
                    <div class="bg-emerald-500 h-3 rounded-full animate-pulse" style="width: 45%"></div>
                </div>
                <p class="text-xs text-center text-gray-500 dark:text-gray-400">Подбираем преподавателей, аудитории и корпуса с учётом всех курсов...</p>
            </div>
        </div>
    </template>

    {{-- После генерации — окно с переходом к созданной версии. --}}
    @if ($showDoneModal && $result && $result['success'] && ! empty($result['versionId']))
        @teleport('body')
            <div wire:key="generation-done-{{ $result['versionId'] }}"
                 class="fixed inset-0 z-[9998] flex items-center justify-center bg-black/50 p-4"
                 x-data @keydown.escape.window="$wire.set('showDoneModal', false)">
                <div class="w-full max-w-md bg-white dark:bg-gray-800 rounded-2xl shadow-2xl border border-gray-200 dark:border-gray-700 p-6 space-y-4 text-center">
                    <div class="mx-auto w-12 h-12 rounded-full bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center text-emerald-600 text-2xl">✓</div>
                    <p class="text-lg font-semibold text-gray-900 dark:text-white">Расписание создано</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Версия №{{ $result['versionId'] }} · занятий: {{ $result['totalLessons'] }} · конфликтов: {{ $result['conflicts'] }}
                    </p>
                    <div class="flex flex-col gap-2">
                        <a href="{{ route('schedule.view', ['version' => $result['versionId']]) }}"
                           class="px-4 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-lg transition">
                            Перейти к расписанию
                        </a>
                        <button type="button" wire:click="$set('showDoneModal', false)" class="px-4 py-2 text-sm text-gray-600 dark:text-gray-300 hover:underline">
                            Остаться здесь
                        </button>
                    </div>
                </div>
            </div>
        @endteleport
    @endif



    @if ($result)
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-6">
            @if ($result['success'])
                <div class="space-y-3">
                    <div class="flex items-center gap-2 text-emerald-600">
                        <span>✓</span>
                        <span class="font-semibold">{{ $result['message'] }}</span>
                    </div>
                    <div class="grid grid-cols-2 gap-4 text-sm">
                        <div class="p-3 bg-gray-50 dark:bg-gray-900 rounded-lg">
                            <span class="text-gray-500">Всего занятий:</span>
                            <span class="font-bold ml-2">{{ $result['totalLessons'] }}</span>
                        </div>
                        <div class="p-3 bg-gray-50 dark:bg-gray-900 rounded-lg">
                            <span class="text-gray-500">Конфликтов:</span>
                            <span class="font-bold ml-2 {{ $result['conflicts'] > 0 ? 'text-red-600' : 'text-emerald-600' }}">{{ $result['conflicts'] }}</span>
                        </div>
                    </div>
                    @if (! empty($result['warnings']))
                        <div class="p-3 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg text-sm text-amber-700 dark:text-amber-300 space-y-1">
                            <p class="font-semibold">Предупреждения ({{ count($result['warnings']) }}):</p>
                            <ul class="list-disc list-inside space-y-0.5 max-h-40 overflow-y-auto">
                                @foreach ($result['warnings'] as $warning)
                                    <li>{{ $warning }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <div class="flex gap-3">
                        <button wire:click="publish" wire:loading.attr="disabled" wire:target="publish" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg transition">
                            Опубликовать
                        </button>
                        <a href="{{ route('schedule.view', ['version' => $result['versionId'] ?? '']) }}" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-medium rounded-lg transition text-center">
                            Перейти к расписанию
                        </a>
                    </div>
                </div>
            @else
                <div class="flex items-center gap-2 text-red-600">
                    <span>✗</span>
                    <span class="font-semibold">{{ $result['message'] }}</span>
                </div>
            @endif
        </div>
    @endif
</div>
