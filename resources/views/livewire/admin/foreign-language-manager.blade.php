<div class="space-y-6">
    <div class="flex items-center justify-between">
        <div><h1 class="text-2xl font-bold text-ink">Ин.язык — фикс ячейки</h1><p class="text-sm text-slate-400">Жёсткие пары преподавателей ин.языка по корпусам и группам</p></div>
        <button wire:click="create" class="btn-primary">+ Добавить ячейку</button>
    </div>
    <div class="card p-0 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="bg-slate-50">
                    <th class="px-4 py-3 text-left">Преподаватель</th><th class="px-4 py-3 text-left">Дисциплина</th><th class="px-4 py-3 text-left">Корпус</th><th class="px-4 py-3 text-left">Группа</th><th class="px-4 py-3 text-center">День</th><th class="px-4 py-3 text-center">Пара</th><th class="px-4 py-3"></th>
                </tr></thead>
                <tbody class="divide-y divide-slate-200">
                    @foreach($foreignSlots as $s)
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-2">{{ $s->teacher?->short_name ?? $s->teacher_id }}</td>
                        <td class="px-4 py-2">{{ $s->discipline?->display_name ?? $s->discipline_id }}</td>
                        <td class="px-4 py-2">{{ $s->building?->short_name ?? $s->building_id }}</td>
                        <td class="px-4 py-2">{{ $s->group?->name ?? $s->group_id }}</td>
                        <td class="px-4 py-2 text-center">{{ $s->weekday }}</td>
                        <td class="px-4 py-2 text-center">{{ $s->lesson_number }}</td>
                        <td class="px-4 py-2 flex gap-2 justify-end"><button wire:click="edit({{ $s->id }})" class="btn-ghost btn-sm">Изм.</button><button wire:click="delete({{ $s->id }})" wire:confirm="Удалить?" class="text-bad-fg hover:bg-bad-bg px-2 py-1 rounded-lg text-xs">Удалить</button></td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="p-4">{{ $foreignSlots->links() }}</div>
    </div>
    @if($showForm)
    
  @teleport('#detail-body')
    <div class="p-0">
      <div class="flex items-center justify-between mb-4">
        <h3 class="font-semibold">{{ $editingId ? 'Редактировать' : 'Новая ячейка' }}</h3>
        <button wire:click="cancel" class="drawer__close">✕</button>
      </div>
        
            
            <div class="space-y-3">
                <x-teacher-select label="Преподаватель" model="teacher_id" required />
                <label class="text-sm">Корпус<select wire:model="building_id" class="w-full rounded-xl border border-slate-200 bg-elevated px-3 py-2 text-sm"><option value="">—</option>@foreach($buildings as $b)<option value="{{ $b['id'] }}">{{ $b['label'] }}</option>@endforeach</select></label>
                <label class="text-sm">Группа<select wire:model="group_id" class="w-full rounded-xl border border-slate-200 bg-elevated px-3 py-2 text-sm"><option value="">—</option>@foreach($groups as $g)<option value="{{ $g['id'] }}">{{ $g['label'] }}</option>@endforeach</select></label>
                <label class="text-sm">День недели<input type="number" wire:model="weekday" min="1" max="7" class="w-full rounded-xl border border-slate-200 bg-elevated px-3 py-2 text-sm"></label>
                <label class="text-sm">Номер пары<input type="number" wire:model="lesson_number" min="1" max="7" class="w-full rounded-xl border border-slate-200 bg-elevated px-3 py-2 text-sm"></label>
            </div>
            <div class="flex justify-end gap-2"><button wire:click="cancel" class="btn-ghost">Отмена</button><button wire:click="save" class="btn-primary">Сохранить</button></div>
        
    </div>
  @endteleport
@endif
</div>
