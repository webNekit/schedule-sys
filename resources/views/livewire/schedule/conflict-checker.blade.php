<div class="space-y-6">
    @if (session('message'))
        <div class="px-4 py-2.5 bg-emerald-900/20 border border-emerald-700/40 rounded-lg text-sm text-emerald-400">
            {{ session('message') }}
        </div>
    @endif
    @if (session('error'))
        <div class="px-4 py-2.5 bg-red-900/20 border border-red-700/40 rounded-lg text-sm text-red-400">
            {{ session('error') }}
        </div>
    @endif

    {{-- ===== INPUT FORM ===== --}}
    <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
        <h2 class="text-lg font-bold text-zinc-100 mb-4">⚠️ Проверка конфликтов в реальном времени</h2>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            {{-- Lesson ID --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">ID урока</label>
                <input type="number" wire:model.live="lessonId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors"
                    placeholder="Введите ID урока">
            </div>

            {{-- Proposed Date --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Дата</label>
                <input type="date" wire:model.live="proposedDate"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
            </div>

            {{-- Proposed Teacher --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Преподаватель (ID)</label>
                <input type="number" wire:model.live="proposedTeacherId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors"
                    placeholder="ID преподавателя">
            </div>

            {{-- Proposed Lesson Number --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Номер пары</label>
                <input type="number" wire:model.live="proposedLessonNumber" min="1" max="8"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors">
            </div>

            {{-- Proposed Room --}}
            <div>
                <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Аудитория (ID)</label>
                <input type="number" wire:model.live="proposedRoomId"
                    class="w-full rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm text-zinc-100 focus:border-zinc-500 outline-none transition-colors"
                    placeholder="ID аудитории">
            </div>
        </div>

        {{-- Action button --}}
        <div class="mt-6">
            <button wire:click="check"
                class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-lg transition-colors">
                🔍 Проверить конфликты
            </button>
        </div>
    </div>

    {{-- ===== LOADING STATE ===== --}}
    <div wire:loading wire:target="check" class="bg-zinc-900 border border-zinc-800 rounded-xl p-6 text-center">
        <p class="text-zinc-400">⏳ Проверка...</p>
    </div>

    {{-- ===== RESULTS ===== --}}
    @if (!empty($conflicts) || !empty($warnings))
        <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            {{-- Critical Conflicts --}}
            @if (!empty($conflicts))
                <div class="mb-6">
                    <h3 class="text-lg font-bold text-red-400 mb-4 flex items-center gap-2">
                        🚫 Критические конфликты ({{ count($conflicts) }})
                    </h3>
                    <div class="space-y-3">
                        @foreach ($conflicts as $conflict)
                            <div class="bg-red-900/20 border border-red-700/40 rounded-lg p-4">
                                <div class="flex items-start gap-3">
                                    <svg class="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                    <div>
                                        <p class="text-sm font-bold text-red-300">{{ $conflict['message'] }}</p>
                                        <p class="text-xs text-red-400 mt-1 uppercase">Тип: {{ $conflict['type'] }}</p>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Warnings --}}
            @if (!empty($warnings))
                <div>
                    <h3 class="text-lg font-bold text-amber-400 mb-4 flex items-center gap-2">
                        ⚠️ Предупреждения ({{ count($warnings) }})
                    </h3>
                    <div class="space-y-3">
                        @foreach ($warnings as $warning)
                            <div class="bg-amber-900/20 border border-amber-700/40 rounded-lg p-4">
                                <div class="flex items-start gap-3">
                                    <svg class="w-5 h-5 text-amber-400 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                                    </svg>
                                    <div>
                                        <p class="text-sm font-bold text-amber-300">{{ $warning['message'] }}</p>
                                        <p class="text-xs text-amber-400 mt-1 uppercase">Тип: {{ $warning['type'] }}</p>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- No Conflicts Message --}}
            @if (empty($conflicts) && empty($warnings))
                <div class="bg-emerald-900/20 border border-emerald-700/40 rounded-lg p-6 text-center">
                    <svg class="w-12 h-12 text-emerald-400 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                    <p class="text-emerald-400 font-medium text-lg">✅ Конфликтов не обнаружено!</p>
                    <p class="text-zinc-400 text-sm mt-2">Предлагаемые изменения безопасны.</p>
                </div>
            @endif
        </div>
    @endif

    {{-- ===== LIVE PREVIEW (when lessonId is set) ===== --}}
    @if ($lessonId > 0 && empty($conflicts) && empty($warnings))
        <div wire:loading.remove wire:target="check" class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            <h3 class="text-lg font-bold text-emerald-400 mb-4">✅ Готово к применению</h3>
            <p class="text-sm text-zinc-300">
                @if ($proposedDate)
                    Дата: <span class="font-bold text-zinc-100">{{ \Carbon\Carbon::parse($proposedDate)->format('d.m.Y') }}</span><br>
                @endif
                @if ($proposedLessonNumber)
                    Пара: <span class="font-bold text-zinc-100">{{ $proposedLessonNumber }}-я</span><br>
                @endif
                @if ($proposedTeacherId)
                    Преподаватель: <span class="font-bold text-zinc-100">ID {{ $proposedTeacherId }}</span><br>
                @endif
                @if ($proposedRoomId)
                    Аудитория: <span class="font-bold text-zinc-100">ID {{ $proposedRoomId }}</span>
                @endif
            </p>
        </div>
    @endif
</div>
