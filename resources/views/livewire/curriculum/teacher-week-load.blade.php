@php
    // Цвет ячейки: пусто — серый, до лимита — зелёный по насыщенности, выше лимита — красный.
    $cellStyle = function (int $hours, int $max): string {
        if ($hours === 0) {
            return '';
        }
        if ($hours > $max) {
            return 'background:#ef4444;color:#fff;font-weight:600';
        }
        $alpha = 0.18 + 0.72 * min(1, $hours / max(1, $max));

        return 'background:rgba(16,185,129,'.round($alpha, 2).');color:'.($alpha > 0.55 ? '#fff' : 'inherit');
    };
@endphp
<div class="space-y-4">
    <style>
        .twl-wrap { overflow:auto; max-height:70vh; border:1px solid var(--color-gray-200, #d4d4d8); border-radius:12px; }
        .dark .twl-wrap { border-color:var(--color-gray-700, #27272a); }
        .twl { border-collapse:separate; border-spacing:0; font-size:12px; width:max-content; }
        .twl th, .twl td { padding:0; }
        .twl thead th { position:sticky; top:0; z-index:2; background:var(--color-gray-50, #f4f4f5); color:var(--color-gray-500, #52525b); font-weight:500; padding:6px 2px; text-align:center; white-space:nowrap; border-bottom:1px solid var(--color-gray-200, #d4d4d8); }
        .dark .twl thead th { background:var(--color-gray-800, #18181b); color:var(--color-gray-400, #71717a); border-color:var(--color-gray-700, #27272a); }
        .twl .name { position:sticky; left:0; z-index:1; background:#fff; text-align:left; padding:5px 10px; white-space:nowrap; width:240px; min-width:240px; max-width:240px; overflow:hidden; text-overflow:ellipsis; border-right:1px solid var(--color-gray-200, #d4d4d8); }
        .dark .twl .name { background:var(--color-gray-800, #18181b); border-color:var(--color-gray-700, #27272a); }
        .twl thead th.name { z-index:4; background:var(--color-gray-50, #f4f4f5) !important; }
        .dark .twl thead th.name { background:var(--color-gray-800, #18181b) !important; }
        .twl td.cell { min-width:34px; height:28px; text-align:center; border-bottom:1px solid rgba(148,163,184,.15); border-right:1px solid rgba(148,163,184,.15); }
        .twl td.cell a, .twl td.cell span { display:flex; align-items:center; justify-content:center; width:100%; height:100%; }
        .twl td.cell a:hover { outline:2px solid #10b981; outline-offset:-2px; }
        .twl th.current, .twl td.current { box-shadow:inset 2px 0 0 #10b981, inset -2px 0 0 #10b981; }
        .twl td.zero span { color:var(--color-gray-300, #a1a1aa); }
        .twl .sum { padding:5px 10px; text-align:right; white-space:nowrap; color:var(--color-gray-500, #52525b); }
        .twl-legend span.sw { display:inline-block; width:14px; height:14px; border-radius:3px; vertical-align:middle; margin-right:4px; }
    </style>

    <div class="flex flex-wrap items-center gap-3">
        <select wire:model.live="departmentId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            <option value="">Все кафедры</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}">{{ $department->name }}</option>
            @endforeach
        </select>
        <select wire:model.live="sort" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            <option value="name">По фамилии</option>
            <option value="over">Сначала с перегрузом</option>
            <option value="total">По сумме часов</option>
        </select>
        <select wire:model.live="versionId" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm text-gray-900 dark:text-gray-200">
            <option value="">Опубликованные расписания</option>
            @foreach ($versions as $version)
                <option value="{{ $version->id }}">{{ $version->status === 'published' ? 'Опубликовано' : 'Черновик' }} #{{ $version->id }} · {{ $version->date_from?->format('d.m') }}–{{ $version->date_to?->format('d.m') }}</option>
            @endforeach
        </select>
        <span class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</span>
        <a href="{{ route('curriculum.index', ['tab' => 'progress', 'dept' => $departmentId]) }}" class="text-sm text-emerald-600 dark:text-emerald-400 hover:underline">Выполнение плана →</a>
        <span class="text-sm text-gray-400" wire:loading>Считаю…</span>
        <div class="twl-legend ml-auto flex flex-wrap items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
            <span><span class="sw" style="background:rgba(16,185,129,.3)"></span>мало</span>
            <span><span class="sw" style="background:rgba(16,185,129,.9)"></span>около лимита</span>
            <span><span class="sw" style="background:#ef4444"></span>выше лимита</span>
            <span><span class="sw" style="border:1px solid rgba(148,163,184,.5)"></span>нет пар</span>
        </div>
    </div>
    @if ($autoDraft)
        <p class="text-sm text-amber-600 dark:text-amber-400">Опубликованных расписаний нет — показан последний черновик #{{ $autoDraft->id }} ({{ $autoDraft->date_from?->format('d.m') }}–{{ $autoDraft->date_to?->format('d.m') }}). После публикации карта переключится на опубликованные.</p>
    @endif
    <p class="text-xs text-gray-400 dark:text-gray-500">Часы в неделю по опубликованным расписаниям или выбранной версии (пара = 2 ч). Лимит — «часов в неделю» в карточке преподавателя (по умолчанию 36). Нажмите на ячейку — откроется расписание преподавателя на эту неделю.</p>

    @if (empty($rows))
        <div class="text-center py-12 text-gray-400 italic">{{ $versionId !== '' ? 'В этой версии пар этого полугодия нет' : 'В опубликованных расписаниях этого полугодия пар нет — выберите черновик в списке выше' }}</div>
    @else
        <div class="twl-wrap" x-data x-init="$nextTick(() => { const c = $el.querySelector('th.current'); if (c) $el.scrollLeft = Math.max(0, c.offsetLeft - 260); })">
            <table class="twl">
                <thead>
                    <tr>
                        <th class="name">Преподаватель</th>
                        @foreach ($weeks as $week)
                            <th class="{{ $week['current'] ? 'current' : '' }}" title="Неделя с {{ $week['label'] }}">{{ $week['label'] }}</th>
                        @endforeach
                        <th class="sum">Итого</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="twl-{{ $row['id'] }}">
                            <td class="name">
                                <a href="{{ route('teachers.show', $row['id']) }}" class="text-gray-900 dark:text-gray-100 hover:text-emerald-600">{{ $row['name'] }}</a>
                                <span class="text-gray-400 ml-1" title="{{ $row['department'] }}">{{ \Illuminate\Support\Str::limit($row['department'], 14) }}</span>
                                @if ($row['over'])
                                    <span class="ml-1 text-red-500" title="Недель выше лимита">▲{{ $row['over'] }}</span>
                                @endif
                            </td>
                            @foreach ($row['weeks'] as $i => $cell)
                                @php $week = $weeks[$i]; @endphp
                                <td class="cell {{ $week['current'] ? 'current' : '' }} {{ $cell['hours'] === 0 ? 'zero' : '' }}" style="{{ $cellStyle($cell['hours'], $row['max']) }}"
                                    title="{{ $row['name'] }}, неделя с {{ $week['label'] }}: {{ $cell['hours'] }} ч из {{ $row['max'] }}">
                                    @if ($cell['version'])
                                        <a href="{{ route('schedule.view', ['version' => $cell['version'], 'viewMode' => 'teacher', 'viewId' => $row['id'], 'weekStart' => $week['start']]) }}">{{ $cell['hours'] }}</a>
                                    @else
                                        <span>·</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="sum">{{ $row['total'] }} ч</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
