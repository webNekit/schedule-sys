<div class="space-y-5">
    <div>
        <h2 class="text-2xl font-bold">Журнал настроек</h2>
        <p class="text-sm text-gray-500 mt-1">Кто и когда менял правила, ограничения, графики, корпуса, календарь и звонки. «Откатить» возвращает как было (сам откат тоже попадает в журнал). Для крупных изменений есть <a href="{{ route('admin.data') }}?tab=backups" class="text-emerald-600 hover:underline">резервные копии базы</a>.</p>
    </div>
    @if ($notice)
        <div class="p-3 bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 rounded-lg text-sm text-emerald-700 dark:text-emerald-300">✓ {{ $notice }}</div>
    @endif
    @if ($error)
        <div class="p-3 bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 rounded-lg text-sm text-red-700 dark:text-red-300">{{ $error }}</div>
    @endif
    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700">
        <div style="display:flex; flex-wrap:wrap; gap:10px; padding:14px 16px; border-bottom:1px solid rgba(148,163,184,.25)">
            <select wire:model.live="type" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                <option value="">Все настройки</option>
                @foreach ($types as $class => $label)
                    <option value="{{ $class }}">{{ $label }}</option>
                @endforeach
            </select>
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Поиск: имя преподавателя, правило…" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 px-3 py-2 text-sm" style="flex:1 1 240px">
        </div>
        @forelse ($changes as $change)
            @php
                $before = (array) $change->before;
                $after = (array) $change->after;
                $fields = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
                $actionLabel = ['created' => 'добавлено', 'updated' => 'изменено', 'deleted' => 'удалено', 'reverted' => 'откат'][$change->action] ?? $change->action;
                $actionColor = ['created' => '#10b981', 'updated' => '#6366f1', 'deleted' => '#ef4444', 'reverted' => '#a1a1aa'][$change->action] ?? '#a1a1aa';
            @endphp
            <div wire:key="sc-{{ $change->id }}" style="padding:10px 16px; border-bottom:1px solid rgba(148,163,184,.15); {{ $change->reverted_at ? 'opacity:.55' : '' }}">
                <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center">
                    <span class="text-xs font-semibold" style="color:{{ $actionColor }}; min-width:72px">{{ $actionLabel }}</span>
                    <span class="font-medium text-sm" style="flex:1 1 240px; min-width:0">{{ $change->label }}
                        <span class="text-xs text-gray-400 font-normal">· {{ $types[$change->model] ?? class_basename($change->model) }}</span></span>
                    <span class="text-xs text-gray-500">{{ $change->created_at?->format('d.m.Y H:i') }} · {{ $change->user?->name ?? 'система' }}</span>
                    @if ($change->reverted_at)
                        <span class="text-xs text-gray-400">откачено {{ $change->reverted_at->format('d.m H:i') }}</span>
                    @elseif ($change->action !== 'reverted')
                        <button type="button" wire:click="revert({{ $change->id }})" wire:confirm="Откатить: {{ $change->label }}?" class="text-xs px-2.5 py-1 rounded-md border border-gray-300 dark:border-gray-600 hover:border-amber-500">Откатить</button>
                    @endif
                </div>
                @if ($fields)
                    <details class="mt-1 text-xs text-gray-500">
                        <summary class="cursor-pointer">поля: {{ implode(', ', array_slice(array_diff($fields, ['id']), 0, 6)) }}</summary>
                        <table class="mt-1" style="border-collapse:collapse">
                            @foreach ($fields as $f)
                                @continue($f === 'id')
                                <tr>
                                    <td style="padding:2px 8px 2px 0 !important" class="text-gray-400">{{ $f }}</td>
                                    <td style="padding:2px 8px !important; color:#ef4444">{{ \App\Http\Livewire\Admin\SettingsJournal::show($before[$f] ?? null) }}</td>
                                    <td style="padding:2px 4px !important">→</td>
                                    <td style="padding:2px 8px !important; color:#10b981">{{ \App\Http\Livewire\Admin\SettingsJournal::show($after[$f] ?? null) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </details>
                @endif
            </div>
        @empty
            <p class="p-8 text-center text-gray-400">Изменений пока нет</p>
        @endforelse
        <div class="p-3">{{ $changes->links() }}</div>
    </div>
</div>
