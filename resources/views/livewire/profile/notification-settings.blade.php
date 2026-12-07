<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Уведомления</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Настройте каналы, по которым вы хотите получать оповещения об изменениях расписания и практиках.
        </p>
    </div>

    @if (session()->has('message'))
        <div class="rounded-lg border border-emerald-300 bg-emerald-50 dark:bg-emerald-900/20 dark:border-emerald-800 px-4 py-3 text-sm text-emerald-700 dark:text-emerald-300">
            {{ session('message') }}
        </div>
    @endif
    @if (session()->has('error'))
        <div class="rounded-lg border border-red-300 bg-red-50 dark:bg-red-900/20 dark:border-red-800 px-4 py-3 text-sm text-red-700 dark:text-red-300">
            {{ session('error') }}
        </div>
    @endif

    <form wire:submit="save" class="rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 p-6 space-y-6">
        <div class="space-y-4">
            <label class="flex items-start gap-3 cursor-pointer">
                <input type="checkbox" wire:model="notifyEmail"
                    class="mt-1 rounded border-gray-300 dark:border-gray-600 text-emerald-600 focus:ring-emerald-500">
                <span>
                    <span class="block font-medium text-gray-900 dark:text-white">Email</span>
                    <span class="block text-sm text-gray-500 dark:text-gray-400">
                        Письма на адрес {{ auth()->user()->email }}
                    </span>
                </span>
            </label>

            <label class="flex items-start gap-3 cursor-pointer">
                <input type="checkbox" wire:model.live="notifyTelegram"
                    class="mt-1 rounded border-gray-300 dark:border-gray-600 text-emerald-600 focus:ring-emerald-500">
                <span>
                    <span class="block font-medium text-gray-900 dark:text-white">Telegram</span>
                    <span class="block text-sm text-gray-500 dark:text-gray-400">
                        Сообщения в чат с ботом системы
                    </span>
                </span>
            </label>
        </div>

        @if ($notifyTelegram)
            <div>
                <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">
                    Telegram chat_id
                </label>
                <input type="text" wire:model="telegramChatId" placeholder="например, 123456789"
                    class="w-full rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                @error('telegramChatId')
                    <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    Узнать свой chat_id можно, написав боту <code>@userinfobot</code>.
                </p>
            </div>
        @endif

        @if (! $telegramConfigured)
            <div class="rounded-lg border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-800 px-4 py-3 text-xs text-amber-700 dark:text-amber-300">
                Telegram-бот не настроен на сервере: задайте <code>TELEGRAM_BOT_TOKEN</code> в <code>.env</code>.
            </div>
        @endif

        <div class="flex items-center gap-3 pt-2 border-t border-gray-200 dark:border-gray-700">
            <button type="submit"
                class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium transition-colors">
                Сохранить
            </button>
            <button type="button" wire:click="sendTest"
                class="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 transition-colors">
                Отправить тест
            </button>
        </div>
    </form>
</div>
