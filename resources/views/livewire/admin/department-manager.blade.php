<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Кафедры</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Управление кафедрами и отделениями</p>
        </div>
        <div class="mt-4 sm:mt-0 flex items-center gap-2">
            <button wire:click="create" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium transition-colors">
                + Создать кафедру
            </button>
        </div>
    </div>

    <div class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-100 dark:border-gray-700 bg-gray-50/50 dark:bg-gray-800/50">
                        <th class="text-left px-6 py-3 font-medium text-gray-500 dark:text-gray-400">Название</th>
                        <th class="text-left px-6 py-3 font-medium text-gray-500 dark:text-gray-400">Коротко</th>
                        <th class="text-left px-6 py-3 font-medium text-gray-500 dark:text-gray-400">Заведующий</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500 dark:text-gray-400">Специальностей</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500 dark:text-gray-400">Преподавателей</th>
                        <th class="text-center px-6 py-3 font-medium text-gray-500 dark:text-gray-400">Действия</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse($departments as $department)
                        <tr class="hover:bg-gray-50/50 dark:hover:bg-gray-700/30 transition-colors">
                            <td class="px-6 py-4">
                                <p class="font-medium text-gray-900 dark:text-white">{{ $department->name }}</p>
                            </td>
                            <td class="px-6 py-4 text-gray-700 dark:text-gray-300">{{ $department->short_name ?? '—' }}</td>
                            <td class="px-6 py-4 text-gray-700 dark:text-gray-300">{{ $department->head_name ?? '—' }}</td>
                            <td class="px-6 py-4 text-center text-gray-700 dark:text-gray-300">{{ $department->specialties_count }}</td>
                            <td class="px-6 py-4 text-center text-gray-700 dark:text-gray-300">{{ $department->teachers_count }}</td>
                            <td class="px-6 py-4 text-center">
                                <div class="flex items-center justify-center gap-1.5">
                                    <button wire:click="showDetail({{ $department->id }})" class="px-2 py-1 rounded-lg text-xs font-medium bg-slate-100 dark:bg-slate-700 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-600 border border-slate-200 dark:border-slate-600">Подробнее</button>
                                    <button wire:click="edit({{ $department->id }})" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors" title="Редактировать">Ред.</button>
                                    <button wire:click="delete({{ $department->id }})" wire:confirm="Удалить кафедру?" class="p-1.5 rounded-lg text-red-400 hover:text-red-600 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors text-xs" title="Удалить">Удл.</button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-12 text-center">
                                <p class="text-gray-400 dark:text-gray-500">Кафедры не найдены</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($departments->hasPages())
            <div class="px-6 py-3 border-t border-gray-100 dark:border-gray-700">
                {{ $departments->links() }}
            </div>
        @endif
    </div>

    @if($viewingDepartmentId && $detail)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4 space-y-4">
        <div class="flex items-center justify-between">
            <h3 class="font-semibold">{{ $detail->name }}</h3>
            <button wire:click="closeDetail" class="drawer__close">✕</button>
        </div>
        <div class="rounded-lg border border-slate-200 bg-elevated p-3 space-y-2">
            <p class="text-sm"><span class="text-gray-500">Коротко:</span> {{ $detail->short_name ?? '—' }}</p>
            <p class="text-sm"><span class="text-gray-500">Заведующий:</span> {{ $detail->head_name ?? '—' }}</p>
            <p class="text-sm"><span class="text-gray-500">Статус:</span> {{ $detail->is_active ? 'Активна' : 'Неактивна' }}</p>
            <div class="flex gap-2 text-xs">
                <span class="px-2 py-0.5 rounded-full bg-slate-100 dark:bg-slate-700 border">{{ $detail->specialties_count }} спец.</span>
                <span class="px-2 py-0.5 rounded-full bg-slate-100 dark:bg-slate-700 border">{{ $detail->groups_count }} групп</span>
                <span class="px-2 py-0.5 rounded-full bg-slate-100 dark:bg-slate-700 border">{{ $detail->teachers_count }} преп.</span>
            </div>
        </div>
        <div>
            <h4 class="text-sm font-semibold mb-2">Специальности ({{ $detail->specialties->count() }})</h4>
            @forelse($detail->specialties as $spec)
                <div class="flex items-center justify-between py-1.5 border-b border-slate-100 dark:border-slate-700 text-sm">
                    <span>{{ $spec->code }} — {{ $spec->name }}</span>
                    <span class="text-xs text-gray-500">{{ $spec->groups_count }} гр.</span>
                </div>
            @empty
                <p class="text-xs text-gray-400">Нет специальностей</p>
            @endforelse
        </div>
        <div>
            <h4 class="text-sm font-semibold mb-2">Группы ({{ $detail->groups->count() }})</h4>
            <div class="max-h-40 overflow-y-auto space-y-1">
                @forelse($detail->groups as $g)
                    <div class="flex items-center justify-between text-sm px-2 py-1 rounded bg-slate-50 dark:bg-slate-800">
                        <span>{{ $g->name }} — {{ $g->specialty?->short_name ?? '' }} ({{ $g->current_course }}к)</span>
                        <span class="text-xs text-gray-500">{{ $g->students_count }} чел.</span>
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Нет групп</p>
                @endforelse
            </div>
        </div>
        <div>
            <h4 class="text-sm font-semibold mb-2">Преподаватели ({{ $detail->teachers->count() }})</h4>
            <div class="max-h-40 overflow-y-auto space-y-1">
                @forelse($detail->teachers as $t)
                    <div class="flex items-center justify-between text-sm px-2 py-1 rounded bg-slate-50 dark:bg-slate-800">
                        <span>{{ $t->last_name }} {{ $t->first_name }} {{ $t->middle_name }}</span>
                        <span class="text-xs text-gray-500">{{ $t->position?->name ?? '' }}</span>
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Нет преподавателей</p>
                @endforelse
            </div>
        </div>
        <div class="flex justify-end">
            <button wire:click="closeDetail" class="px-4 py-2 bg-slate-100 rounded-lg text-sm">Закрыть</button>
        </div>
    </div>
    @endteleport
    @endif

    @if ($showForm)
    @teleport('#detail-body')
    <div class="rounded-xl border border-slate-200 bg-surface p-4">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold">{{ $editingId ? 'Редактировать кафедру' : 'Новая кафедра' }}</h3>
            <button wire:click="cancel" class="drawer__close">✕</button>
        </div>
<form wire:submit="save" class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium mb-1">Название <span class="text-red-500">*</span></label>
                        <input type="text" wire:model="name" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                        <p class="text-xs text-gray-400 mt-1">Обязательное поле</p>
                        @error('name') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-3">
                        <div>
                            <label class="block text-sm font-medium mb-1">Короткое название</label>
                            <input type="text" wire:model="shortName" class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2">
                            <p class="text-xs text-gray-400 mt-1">Необязательное поле</p>
                        </div>
                        <div>
                            <x-searchable-select
                                label="Заведующий"
                                model="headTeacherId"
                                :options="$teachers"
                                none-label="Не выбран"
                                none-value=""
                                placeholder="Поиск преподавателя..."
                                hint="Выберите из списка"
                            />
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="isActive" id="isActive" class="rounded border-gray-300">
                        <label for="isActive" class="text-sm">Активна</label>
                    </div>
                    <div class="flex justify-end gap-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                        <button type="button" wire:click="cancel" class="px-4 py-2 text-sm text-gray-600 dark:text-gray-400 hover:text-gray-800 transition">Отмена</button>
                        <button type="submit" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm transition">{{ $editingId ? 'Сохранить' : 'Создать' }}</button>
                    </div>
                </form>
    </div>
    @endteleport
@endif
</div>
