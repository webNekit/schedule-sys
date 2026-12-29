<div class="space-y-4">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Импорт нагрузки</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Выберите таблицу Excel. Предпросмотр откроется в отдельной вкладке, без меню.</p>
        </div>
        <button type="button" wire:click="openModal" class="inline-flex items-center justify-center rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">
            Выбрать файл
        </button>
    </div>

    @if ($previewUrl)
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-4 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-100">
            Таблица открыта в отдельной вкладке.
            <a href="{{ $previewUrl }}" target="_blank" class="ml-2 font-medium underline">Открыть таблицу ещё раз</a>
        </div>
    @else
        <div class="rounded-xl border border-dashed border-gray-300 px-4 py-10 text-center text-sm text-gray-500 dark:border-gray-600">
            Файл ещё не выбран. Нажмите «Выбрать файл».
        </div>
    @endif

    @if ($showModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" wire:click.self="closeModal">
            <div class="w-full max-w-lg rounded-xl bg-white p-5 shadow-xl dark:bg-gray-800">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Таблица нагрузки</h2>
                <p class="mt-1 text-sm text-gray-500">Подойдёт сводная нагрузка колледжа или другая таблица Excel, где есть предмет, группа и преподаватель.</p>
                <input type="file" wire:model="file" accept=".xlsx,.xls" class="mt-4 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-900">
                <div wire:loading wire:target="file" class="mt-2 text-sm text-gray-500">Файл загружается…</div>
                <div wire:loading wire:target="preview" class="mt-2 text-sm text-gray-500">Таблица разбирается…</div>
                @error('file') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                @if ($error) <p class="mt-2 text-sm text-red-600">{{ $error }}</p> @endif
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" wire:click="closeModal" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600">Закрыть</button>
                    @if ($uploadReady)
                        <form method="POST" action="{{ route('curriculum.workload.preview.store') }}" target="_blank">
                            @csrf
                            <button type="submit" class="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-medium text-white hover:bg-emerald-700">Показать таблицу</button>
                        </form>
                    @else
                        <button type="button" disabled class="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-medium text-white opacity-50">Показать таблицу</button>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
