<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h2 class="text-2xl font-bold">Быстрый мониторинг на день</h2>
            <p class="text-sm text-gray-500">Нагрузка кабинетов, преподавателей и групп — быстрый переход к правке</p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('schedule.generate') }}" class="px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm">Генерация</a>
            <a href="{{ route('schedule.index') }}" class="px-4 py-2 bg-gray-200 dark:bg-gray-700 rounded-lg text-sm">Сетка</a>
        </div>
    </div>

    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-4 flex flex-wrap gap-4 items-end">
        <div>
            <label class="block text-xs font-medium mb-1">Дата</label>
            <input type="date" wire:model.live="date" class="rounded-lg border border-gray-300 dark:border-gray-600 px-3 py-2 bg-white dark:bg-gray-900">
            <p class="text-xs text-gray-400 mt-1">{{ $dateCarbon->translatedFormat('l, d F Y') }} · {{ $dateCarbon->format('N') }} день недели</p>
        </div>
        <div>
            <label class="block text-xs font-medium mb-1">Корпус</label>
            <select wire:model.live="buildingId" class="rounded-lg border border-gray-300 dark:border-gray-600 px-3 py-2 bg-white dark:bg-gray-900">
                <option value="">Все корпуса</option>
                @foreach($buildings as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex-1 min-w-[200px]">
            <label class="block text-xs font-medium mb-1">Поиск группы</label>
            <input type="text" wire:model.live.debounce.300ms="search" placeholder="А-1-24, МХ..." class="w-full rounded-lg border border-gray-300 dark:border-gray-600 px-3 py-2 bg-white dark:bg-gray-900">
        </div>
        <div class="flex gap-2 text-xs">
            <span class="px-2 py-1 bg-emerald-100 text-emerald-700 rounded-full">Занятий: {{ $totalLessons }}</span>
            <span class="px-2 py-1 {{ $windowGroups ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600' }} rounded-full">Окон: {{ $windowGroups }}</span>
            <span class="px-2 py-1 {{ $lowGroups ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-600' }} rounded-full">Мало пар (<3): {{ $lowGroups }}</span>
            <span class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded-full">Своб. ауд: {{ $freeRooms }}</span>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-4">
        <div class="xl:col-span-2 bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-4">
            <h3 class="font-semibold mb-3 flex items-center gap-2">Кабинеты <span class="text-xs text-gray-400">загрузка по парам 1-7</span></h3>
            <div class="overflow-auto max-h-[520px]">
                <table class="w-full text-xs">
                    <thead class="sticky top-0 bg-white dark:bg-gray-800">
                        <tr>
                            <th class="text-left p-2">Каб.</th>
                            <th class="p-1">Корп.</th>
                            @foreach($periodSlots as $s)<th class="p-1 w-12 text-center">{{ $s }}</th>@endforeach
                            <th class="p-1">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($buildingStats as $bs)
                            <tr class="bg-gray-50 dark:bg-gray-900/50"><td colspan="{{ 2 + count($periodSlots) + 1 }}" class="p-2 font-semibold">{{ $bs['building']->name }} — {{ $bs['avgLoad'] }}% <span class="text-xs font-normal text-gray-400">{{ $bs['rooms']->count() }} каб.</span></td></tr>
                            @foreach($bs['rooms'] as $rs)
                                <tr class="border-t border-gray-100 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                    <td class="p-2 font-medium">{{ $rs['room']->number }} <span class="text-[10px] text-gray-400">{{ $rs['room']->capacity }} чел</span></td>
                                    <td class="p-2 text-center text-gray-400">{{ $rs['room']->building->name ?? '' }}</td>
                                    @foreach($periodSlots as $s)
                                        @php $ls = $rs['bySlot'][$s] ?? null; @endphp
                                        <td class="p-1 text-center">
                                            @if($ls)
                                                <span class="inline-block w-7 h-7 leading-7 rounded text-[10px] font-bold bg-emerald-500 text-white" title="{{ $ls->group->name }} · {{ $ls->discipline->display_name }} · {{ $ls->teacher->short_name ?? '' }}">{{ $ls->group->name }}</span>
                                            @else
                                                <span class="inline-block w-7 h-7 rounded bg-gray-100 dark:bg-gray-700 border border-dashed border-gray-300 dark:border-gray-600"></span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="p-2 font-bold {{ $rs['load'] > 70 ? 'text-red-600' : ($rs['load'] > 40 ? 'text-amber-600' : 'text-emerald-600') }}">{{ $rs['load'] }}%</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="space-y-4">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-4">
                <h3 class="font-semibold mb-2">Преподаватели <span class="text-xs text-gray-400">нагрузка за день</span></h3>
                <div class="space-y-2 max-h-[240px] overflow-auto">
                    @forelse($teacherStats as $ts)
                        <div class="flex items-center gap-2 p-2 rounded-lg {{ $ts['hasWindow'] ? 'bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800' : 'bg-gray-50 dark:bg-gray-900' }}">
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-medium truncate">{{ $ts['teacher']->short_name }}</p>
                                <p class="text-xs text-gray-400">{{ $ts['slots'] ?: '—' }} · {{ $ts['count'] }} пар</p>
                            </div>
                            @if($ts['hasWindow'])<span class="text-[10px] bg-red-500 text-white px-1.5 py-0.5 rounded-full">окно</span>@endif
                            <a href="{{ route('schedule.index') }}?teacher={{ $ts['teacher']->id }}&date={{ $date }}" class="text-xs text-emerald-600 hover:underline shrink-0">править</a>
                        </div>
                    @empty
                        <p class="text-sm text-gray-400">Нет занятий</p>
                    @endforelse
                </div>
            </div>

            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-4">
                <h3 class="font-semibold mb-2">Группы <span class="text-xs text-gray-400">окна и мало часов</span></h3>
                <div class="space-y-2 max-h-[320px] overflow-auto">
                    @forelse($groupStats as $gs)
                        <div class="flex items-center gap-2 p-2 rounded-lg {{ $gs['hasWindow'] ? 'bg-red-50 dark:bg-red-900/20 border border-red-200' : ($gs['isLow'] ? 'bg-amber-50 dark:bg-amber-900/20 border border-amber-200' : 'bg-gray-50 dark:bg-gray-900') }} {{ $gs['isPractice'] ? 'opacity-60' : '' }}">
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-medium">{{ $gs['group']->name }} <span class="text-xs text-gray-400">{{ $gs['group']->current_course }}к · {{ $gs['group']->shift }} см</span> @if($gs['isPractice'])<span class="text-[10px] bg-indigo-500 text-white px-1 rounded">практика</span>@endif</p>
                                <p class="text-xs {{ $gs['hasWindow'] ? 'text-red-600' : ($gs['isLow'] ? 'text-amber-600' : 'text-gray-400') }}">{{ $gs['slots'] ?: 'пусто' }} · {{ $gs['count'] }} пар @if($gs['hasWindow'])— ОКНО!@elseif($gs['isLow'])— мало!@endif</p>
                            </div>
                            <a href="{{ route('schedule.index') }}?group={{ $gs['group']->id }}&date={{ $date }}" class="text-xs bg-white dark:bg-gray-800 border px-2 py-1 rounded hover:bg-emerald-50 shrink-0">править</a>
                        </div>
                    @empty
                        <p class="text-sm text-gray-400">Нет групп</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
