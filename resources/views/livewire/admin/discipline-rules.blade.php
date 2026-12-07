<div class="space-y-5">
    <div style="display:flex; flex-wrap:wrap; justify-content:space-between; gap:12px; align-items:flex-end">
        <div>
            <h2 class="text-2xl font-bold">Ограничения дисциплин</h2>
            <p class="text-sm text-gray-500 mt-1">По названию — сразу для всех учебных планов и групп. Генератор не ставит дисциплину вне разрешённых дней и пар, следит за «не больше N в день» и сдвоенными парами, подбирает нужный тип аудитории.<br>
                Включить или выключить учёт — правило «Ограничения из карточек дисциплин» на странице <a href="{{ route('admin.scheduling-rules') }}" class="text-emerald-600 hover:underline">«Правила»</a>.</p>
        </div>
        <span class="text-sm text-gray-500">С ограничениями: <b>{{ $withRules }}</b> из {{ $total }}</span>
    </div>

    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300" wire:key="n-{{ md5($notice) }}">✓ {{ $notice }}</div>
    @endif

    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700">
        <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; padding:14px 16px; border-bottom:1px solid rgba(148,163,184,.25)">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Название дисциплины…" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm" style="flex:1 1 260px">
            <label class="text-sm text-gray-600 dark:text-gray-300" style="display:inline-flex; gap:6px; align-items:center"><input type="checkbox" wire:model.live="onlyWithRules" class="rounded"> только с ограничениями</label>
        </div>
        <div>
            @forelse ($rows->take(300) as $row)
                <div wire:key="dr-{{ md5($row['key']) }}" style="padding:10px 16px; border-bottom:1px solid rgba(148,163,184,.15)">
                    <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center">
                        <div style="flex:1 1 280px; min-width:0">
                            <div class="font-medium">{{ $row['title'] }}</div>
                            <div class="text-xs text-gray-500">
                                в планах: {{ $row['plans'] }}
                                @if ($row['rule'])
                                    · <span class="text-emerald-600 dark:text-emerald-400">{{ \App\Http\Livewire\Admin\DisciplineRules::summary($row['rule']) }}</span>
                                    @if ($row['rule']->note) · {{ $row['rule']->note }} @endif
                                @endif
                            </div>
                        </div>
                        <button type="button" wire:click="edit(@js($row['key']))" class="px-3 py-1.5 text-sm rounded-lg border border-gray-300 dark:border-gray-600 hover:border-emerald-500">{{ $row['rule'] ? 'Изменить' : '+ Ограничения' }}</button>
                        @if ($row['rule'])
                            <button type="button" wire:click="clear(@js($row['key']))" wire:confirm="Снять ограничения «{{ $row['title'] }}»?" class="text-sm text-gray-400 hover:text-red-600">Снять</button>
                        @endif
                    </div>

                    @if ($editing === $row['key'])
                        <div class="mt-3 p-4 rounded-lg bg-gray-50 dark:bg-gray-900/40" style="display:flex; flex-direction:column; gap:12px">
                            <div>
                                <div class="text-xs text-gray-500 mb-1">Дни недели (ничего не отмечено — любые)</div>
                                <div style="display:flex; gap:6px; flex-wrap:wrap">
                                    @foreach ($days as $d => $label)
                                        <button type="button" wire:click="toggle('allowed_days', {{ $d }})" class="px-3 py-1 rounded-lg text-sm border {{ in_array($d, $form['allowed_days'], true) ? 'bg-emerald-600 border-emerald-600 text-white' : 'border-gray-300 dark:border-gray-600' }}">{{ $label }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <div>
                                <div class="text-xs text-gray-500 mb-1">Пары (ничего не отмечено — любые)</div>
                                <div style="display:flex; gap:6px; flex-wrap:wrap">
                                    @foreach (range(1, 7) as $p)
                                        <button type="button" wire:click="toggle('allowed_pairs', {{ $p }})" class="px-3 py-1 rounded-lg text-sm border {{ in_array($p, $form['allowed_pairs'], true) ? 'bg-emerald-600 border-emerald-600 text-white' : 'border-gray-300 dark:border-gray-600' }}">{{ $p }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <div style="display:flex; flex-wrap:wrap; gap:14px; align-items:flex-end">
                                <label class="text-sm">Не больше в день
                                    <input type="number" min="1" max="7" wire:model="form.max_per_day" class="block mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-2 py-1.5 text-sm" style="width:90px" placeholder="—">
                                </label>
                                <label class="text-sm">Тип аудитории
                                    <select wire:model="form.room_type_id" class="block mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-2 py-1.5 text-sm">
                                        <option value="">— любой (как в плане)</option>
                                        @foreach ($roomTypes as $type)
                                            <option value="{{ $type->id }}">{{ $type->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="text-sm" style="display:inline-flex; gap:6px; align-items:center; padding-bottom:6px"><input type="checkbox" wire:model="form.only_double" class="rounded"> только сдвоенной парой</label>
                                <label class="text-sm" style="flex:1 1 220px">Комментарий
                                    <input type="text" wire:model="form.note" class="block mt-1 w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 px-2 py-1.5 text-sm" placeholder="например: спортзал занят по субботам">
                                </label>
                            </div>
                            @error('form.max_per_day') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            <div style="display:flex; gap:8px">
                                <button type="button" wire:click="save" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Сохранить</button>
                                <button type="button" wire:click="$set('editing', null)" class="px-4 py-2 rounded-lg text-sm border border-gray-300 dark:border-gray-600">Отмена</button>
                            </div>
                        </div>
                    @endif
                </div>
            @empty
                <p class="p-8 text-center text-gray-400">Ничего не найдено</p>
            @endforelse
        </div>
    </div>
</div>
