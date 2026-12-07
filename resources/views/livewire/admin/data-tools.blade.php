<div class="space-y-5">
    <div>
        <h2 class="text-2xl font-bold">Данные</h2>
        <p class="text-sm text-gray-500 mt-1">Справочники в Excel и резервные копии базы.</p>
    </div>
    <div style="display:flex; gap:4px" class="border-b border-gray-200 dark:border-gray-700">
        @foreach (['excel' => 'Справочники в Excel', 'backups' => 'Резервные копии'] as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" class="px-4 py-2 text-sm font-medium border-b-2 {{ $tab === $key ? 'border-emerald-500 text-emerald-600' : 'border-transparent text-gray-500 hover:text-gray-700' }}">{{ $label }}</button>
        @endforeach
    </div>
    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300">✓ {{ $notice }}</div>
    @endif
    @if ($error)
        <div class="p-3 bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 rounded-lg text-sm text-red-700 dark:text-red-300">{{ $error }}</div>
    @endif

    @if ($tab === 'excel')
        <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5 space-y-4">
            <div>
                <h3 class="font-semibold">1. Выгрузить</h3>
                <p class="text-sm text-gray-500">Один файл: преподаватели (рабочие дни и пары, лимиты, корпуса, аудитории, пожелания), группы (смена, студенты, свои пары), аудитории (тип, вместимость), ограничения дисциплин. Первый лист — как заполнять.</p>
                <a href="{{ route('admin.data.export') }}" class="inline-block mt-2 px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Скачать справочники (.xlsx)</a>
            </div>
            <div>
                <h3 class="font-semibold">2. Загрузить исправленный файл</h3>
                <p class="text-sm text-gray-500">Сначала покажем, что изменится, — применится только после подтверждения.</p>
                <input type="file" wire:model="excelFile" accept=".xlsx" class="mt-2 text-sm">
                <div wire:loading wire:target="excelFile" class="text-sm text-gray-500 mt-1">Читаю файл…</div>
                @error('excelFile') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
            @if ($preview)
                <div class="border-t border-gray-100 dark:border-gray-700 pt-4 space-y-3">
                    <h3 class="font-semibold">Что изменится: {{ $preview['total'] }}</h3>
                    @foreach ($preview['sheets'] as $title => $sheet)
                        @if ($sheet['changes'] || $sheet['errors'])
                            <div>
                                <div class="font-medium text-sm">{{ $title }} — изменений {{ count($sheet['changes']) }}@if ($sheet['errors']), <span class="text-red-600">не понял: {{ count($sheet['errors']) }}</span>@endif</div>
                                @foreach ($sheet['errors'] as $err)
                                    <div class="text-xs text-red-600 pl-3">• {{ $err }}</div>
                                @endforeach
                                <div style="max-height:320px; overflow:auto" class="mt-1">
                                    @foreach ($sheet['changes'] as $change)
                                        <div class="text-xs pl-3 py-1 border-b border-gray-50 dark:border-gray-700/50">
                                            <b>{{ $change['label'] }}</b>
                                            @foreach ($change['fields'] as $field => [$old, $new])
                                                <div class="pl-3">{{ $change['headers'][$field] ?? $field }}: <span style="color:#ef4444">{{ $old === '' ? '—' : $old }}</span> → <span style="color:#10b981">{{ $new === '' ? '—' : $new }}</span></div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @endforeach
                    <div style="display:flex; gap:8px">
                        @if ($preview['total'])
                            <button type="button" wire:click="applyExcel" wire:confirm="Применить {{ $preview['total'] }} изменений?" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Применить изменения</button>
                        @else
                            <span class="text-sm text-gray-500">Изменений нет — файл совпадает с базой.</span>
                        @endif
                        <button type="button" wire:click="cancelExcel" class="px-4 py-2 rounded-lg text-sm border border-gray-300 dark:border-gray-600">Отмена</button>
                    </div>
                    <p class="text-xs text-gray-400">Строки с ошибками («не понял») пропускаются — исправьте их в файле и загрузите снова.</p>
                </div>
            @endif
        </div>
    @else
        <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5 space-y-4">
            @if (! $backupsSupported)
                <p class="text-sm text-gray-500">Резервные копии из интерфейса работают с базой SQLite. Для другой базы используйте её собственные средства.</p>
            @else
                <p class="text-sm text-gray-500">Копия — полный снимок базы (расписание, планы, настройки). Перед восстановлением программа сама делает копию текущего состояния, так что вернуться можно всегда. Копии хранятся в папке проекта storage/app/backups.</p>
                <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:flex-end">
                    <label class="text-sm" style="flex:1 1 260px">Пометка (необязательно)
                        <input type="text" wire:model="backupNote" placeholder="например: перед новым семестром" class="block w-full mt-1 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    </label>
                    <button type="button" wire:click="createBackup" wire:loading.attr="disabled" class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Создать копию сейчас</button>
                </div>
                <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center">
                    <span class="text-sm text-gray-500">Загрузить копию с компьютера:</span>
                    <input type="file" wire:model="backupFile" accept=".sqlite" class="text-sm">
                    <button type="button" wire:click="uploadBackup" class="px-3 py-1.5 text-sm rounded-lg border border-gray-300 dark:border-gray-600" @disabled(! $backupFile)>Загрузить</button>
                    @error('backupFile') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    @forelse ($backups as $b)
                        <div wire:key="bk-{{ md5($b['name']) }}" class="border-t border-gray-100 dark:border-gray-700 py-2" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center">
                            <span class="text-sm font-medium" style="flex:1 1 280px; min-width:0; word-break:break-all">{{ $b['name'] }}</span>
                            <span class="text-xs text-gray-500">{{ date('d.m.Y H:i', $b['time']) }} · {{ number_format($b['size'] / 1048576, 1, ',', ' ') }} МБ</span>
                            <a href="{{ route('admin.backups.download', ['name' => $b['name']]) }}" class="text-xs px-2.5 py-1 rounded-md border border-gray-300 dark:border-gray-600 hover:border-emerald-500">Скачать</a>
                            <button type="button" wire:click="restoreBackup(@js($b['name']))" wire:confirm="Восстановить базу из «{{ $b['name'] }}»? Текущее состояние будет сохранено отдельной копией." class="text-xs px-2.5 py-1 rounded-md border border-amber-400 text-amber-600 hover:bg-amber-50 dark:hover:bg-amber-900/20">Восстановить</button>
                            <button type="button" wire:click="deleteBackup(@js($b['name']))" wire:confirm="Удалить копию «{{ $b['name'] }}»?" class="text-xs text-gray-400 hover:text-red-600">Удалить</button>
                        </div>
                    @empty
                        <p class="text-sm text-gray-400 py-4">Копий пока нет</p>
                    @endforelse
                </div>
            @endif
        </div>
    @endif
</div>
