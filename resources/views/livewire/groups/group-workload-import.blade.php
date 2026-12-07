<div>
    @if (session('message'))
        <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-lg text-sm text-emerald-700">
            {{ session('message') }}
        </div>
    @endif
    @if (session('error'))
        <div class="p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
            {{ session('error') }}
        </div>
    @endif

    <form wire:submit="preview" class="space-y-4">
        <div>
            <label class="block text-sm font-medium mb-1">Файл нагрузки (Excel) <span class="text-red-500">*</span></label>
            <input type="file" wire:model="file" accept=".xlsx,.xls" class="w-full rounded-lg border border-slate-200 bg-elevated px-3 py-2 text-sm">
            <p class="text-xs text-slate-400 mt-1">Выберите файл как в примере А-1-24.xlsx</p>
            @error('file') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
        </div>
        <div class="flex gap-2">
            <button type="submit" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="preview">Загрузить и предпросмотр</span>
                <span wire:loading wire:target="preview">Загрузка...</span>
            </button>
            @if($showPreview)
                <a href="{{ route('groups.workload.preview', $group) }}" target="_blank" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm">
                    Открыть предпросмотр в новой вкладке
                </a>
            @endif
        </div>
    </form>

    @if($showPreview && !empty($previewData['rows']))
        <div class="mt-6 border border-slate-200 dark:border-gray-700 rounded-xl overflow-hidden">
            <div class="p-3 bg-slate-50 dark:bg-gray-700/50 border-b border-slate-200 dark:border-gray-700">
                <h4 class="text-sm font-semibold text-gray-900 dark:text-white">Предпросмотр — {{ $previewData['group']['name'] ?? $group->name }} ({{ $previewData['group']['course'] ?? '' }} курс)</h4>
                <p class="text-xs text-slate-500 dark:text-gray-400">План: {{ $previewData['plan']['name'] ?? '—' }}</p>
            </div>
            <div class="p-3 bg-white dark:bg-gray-800">
                <p class="text-xs text-slate-500 dark:text-gray-400 mb-2">Отметьте строки для импорта. Система проверит дисциплину в плане группы, часы и преподавателя (поиск по ФИО). Если в нагрузке другой преподаватель — будет предложена замена.</p>
                <div class="space-y-2 max-h-[60vh] overflow-y-auto">
                    @foreach($previewData['rows'] as $idx => $row)
                        <label class="flex items-start gap-3 p-2 rounded-lg border {{ $row['discipline_found'] && $row['teacher_found'] && !$row['needs_replacement'] ? 'border-emerald-200 dark:border-emerald-800 bg-emerald-50/50 dark:bg-emerald-900/10' : 'border-amber-200 dark:border-amber-800 bg-amber-50/50 dark:bg-amber-900/10' }} cursor-pointer">
                            <input type="checkbox" wire:model.live="selectedRows" value="{{ $idx }}" class="mt-1 rounded border-slate-300">
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="text-sm font-medium text-ink">{{ $row['subject'] }}</span>
                                    @if($row['discipline_found'])
                                        <span class="text-[10px] px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-700">найдена → {{ $row['discipline']['name'] }}</span>
                                    @else
                                        <span class="text-[10px] px-1.5 py-0.5 rounded bg-amber-100 text-amber-700">не найдена — будет предложено создать</span>
                                    @endif
                                    @if(!$row['hours_match'] && $row['discipline_found'])
                                        <span class="text-[10px] px-1.5 py-0.5 rounded bg-red-100 text-red-700">часы не совпадают ({{ implode('/', $row['hours']) }} vs {{ $row['hours_in_plan'] }})</span>
                                    @endif
                                </div>
                                @if($row['discipline_found'] && $row['discipline']['name'] !== $row['subject'])
                                    <div class="text-[10px] text-slate-500">в плане: <b>{{ $row['discipline']['name'] }}</b> (из Excel: {{ $row['subject'] }}) — при сохранении возьмётся из плана</div>
                                @endif
                                @if(!empty($row['status_comment']))
                                    <div class="text-[10px] {{ ($row['discipline_found'] && $row['teacher_found'] && $row['hours_match'] && !($row['needs_replacement'] ?? false)) ? 'text-emerald-600' : 'text-amber-600' }} mt-1">{{ $row['status_comment'] }}</div>
                                @endif
                                <div class="text-xs text-slate-500 dark:text-gray-400">
                                    Преподаватель: {{ $row['teacher_label'] }}
                                    @if($row['teacher_found'])
                                        <span class="text-emerald-600">✓ найден</span>
                                    @else
                                        <a href="{{ route('teachers.index') }}?create=1&name={{ urlencode($row['teacher_raw']) }}" target="_blank" class="ml-1 inline-flex items-center gap-1 text-[10px] px-1.5 py-0.5 rounded bg-emerald-500 text-white hover:bg-emerald-600" title="Добавить преподавателя">+ Добавить</a>
                                    @endif
                                    @if($row['needs_replacement'] ?? false)
                                        <div class="text-[10px] px-1 py-0.5 rounded bg-amber-100 text-amber-700 inline-block mt-1">сейчас {{ $row['current_teacher_label'] ?? '—' }} → замена</div>
                                    @endif
                                </div>
                                <div class="text-xs text-slate-400 dark:text-gray-500">Часы: {{ implode(' / ', $row['hours']) }} (в плане {{ $row['hours_in_plan'] }})</div>
                            </div>
                        </label>
                    @endforeach
                </div>
                <div class="mt-4 flex justify-end gap-2">
                    <button wire:click="importSelected" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm">Импортировать выбранные ({{ count($selectedRows) }})</button>
                </div>
            </div>
        </div>
    @endif
</div>
