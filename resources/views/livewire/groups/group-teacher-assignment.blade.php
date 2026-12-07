<div class="space-y-6">
    <div class="flex items-center justify-between">
        <h2 class="text-lg font-bold">Привязка преподавателей — {{ $group->name }}</h2>
        <a href="{{ route('groups.show', $group) }}" class="text-sm text-emerald-600 hover:text-emerald-700">← Назад к группе</a>
    </div>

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

    {{-- Выбор дисциплины --}}
    <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
        <h3 class="text-base font-bold text-zinc-100 mb-4">1. Выберите дисциплину</h3>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @foreach($disciplines as $discipline)
                <button
                    wire:click="selectDiscipline({{ $discipline->id }})"
                    class="text-left p-4 rounded-lg border {{ $selectedDisciplineId === $discipline->id ? 'border-emerald-500 bg-emerald-900/20' : 'border-zinc-700 bg-zinc-800 hover:border-zinc-600' }} transition-colors">
                    <div class="text-sm font-semibold text-zinc-100">{{ $discipline->display_name }}</div>
                    @if($discipline->code)
                        <div class="text-xs text-zinc-400 mt-1">{{ $discipline->code }}</div>
                    @endif
                    <div class="text-xs text-zinc-500 mt-1">
                        Семестры: {{ $discipline->semesters->pluck('semester_number')->join(', ') }}
                    </div>
                </button>
            @endforeach
        </div>

        @if($disciplines->isEmpty())
            <div class="text-sm text-amber-400">
                ⚠️ У группы нет назначенного учебного плана. Сначала назначьте план на странице группы.
            </div>
        @endif
    </div>

    {{-- Привязка преподавателя --}}
    @if($selectedDisciplineId)
        <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
            <h3 class="text-base font-bold text-zinc-100 mb-4">2. Привязать преподавателя</h3>

            @php
                $discipline = $disciplines->firstWhere('id', $selectedDisciplineId);
            @endphp

            @if($discipline)
                <div class="mb-4">
                    <div class="text-sm font-medium text-zinc-300">Дисциплина: <span class="text-zinc-100">{{ $discipline->display_name }}</span></div>
                </div>

                {{-- Поиск преподавателя --}}
                <div class="mb-4">
                    <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Поиск преподавателя</label>
                    <input
                        type="text"
                        wire:model.live="teacherSearch"
                        placeholder="Начните вводить фамилию..."
                        class="w-full rounded-lg border border-zinc-700 bg-zinc-800 px-4 py-2.5 text-sm text-zinc-100 focus:border-emerald-500 outline-none transition-colors"
                    >
                </div>

                {{-- Список доступных преподавателей --}}
                <div class="space-y-2 mb-4 max-h-64 overflow-y-auto">
                    @forelse($availableTeachers as $teacher)
                        @if(str_contains(mb_strtolower($teacher->full_name), mb_strtolower($teacherSearch)) || str_contains(mb_strtolower($teacher->last_name), mb_strtolower($teacherSearch)))
                            <div class="flex items-center justify-between p-3 bg-zinc-800 rounded-lg border border-zinc-700 hover:border-emerald-500/50 transition-colors">
                                <div>
                                    <div class="text-sm font-medium text-zinc-100">{{ $teacher->full_name }}</div>
                                    <div class="text-xs text-zinc-400">
                                        @if($teacher->position)
                                            {{ $teacher->position->name }} ·
                                        @endif
                                        @if($teacher->department)
                                            {{ $teacher->department->name }}
                                        @endif
                                    </div>
                                </div>
                                <button
                                    wire:click="selectTeacher({{ $teacher->id }})"
                                    class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-lg transition-colors">
                                    Привязать
                                </button>
                            </div>
                        @endif
                    @empty
                        <div class="text-sm text-zinc-400 text-center py-4">
                            @if($teacherSearch)
                                Преподаватели не найдены
                            @else
                                Нет доступных преподавателей
                            @endif
                        </div>
                    @endforelse
                </div>

                {{-- Или создать нового --}}
                <div class="border-t border-zinc-700 pt-4">
                    <button
                        wire:click="openCreateTeacher"
                        class="text-sm text-emerald-400 hover:text-emerald-300 font-medium inline-flex items-center gap-2">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                        </svg>
                        Создать нового преподавателя
                    </button>
                </div>
            @endif
        </div>
    @endif

    {{-- Существующие привязки --}}
    <div class="bg-zinc-900 border border-zinc-800 rounded-xl p-6">
        <h3 class="text-base font-bold text-zinc-100 mb-4">3. Существующие привязки преподавателей</h3>

        @if($assignedTeachers->isEmpty())
            <div class="text-sm text-zinc-400 text-center py-8">
                Нет привязанных преподавателей
            </div>
        @else
            <div class="space-y-4">
                @foreach($assignedTeachers as $discId => $assignments)
                    @php
                        $disc = $disciplines->firstWhere('id', $discId);
                    @endphp
                    <div class="bg-zinc-800 rounded-lg p-4">
                        <div class="text-sm font-bold text-zinc-200 mb-3">
                            {{ $disc ? $disc->display_name : 'Дисциплина ID '.$discId }}
                        </div>
                        <div class="space-y-2">
                            @foreach($assignments as $assignment)
                                <div class="flex items-center justify-between p-3 bg-zinc-900 rounded-lg border border-zinc-700">
                                    <div class="flex items-center gap-3">
                                        <div class="w-8 h-8 rounded-full bg-emerald-900/30 grid place-items-center text-emerald-400 text-xs font-bold">
                                            {{ mb_substr($assignment->teacher->last_name, 0, 1) }}
                                        </div>
                                        <div>
                                            <div class="text-sm font-medium text-zinc-100">{{ $assignment->teacher->full_name }}</div>
                                            <div class="text-xs text-zinc-400">
                                                @if($assignment->teacher->position)
                                                    {{ $assignment->teacher->position->name }}
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                    <button
                                        wire:click="removeTeacher({{ $assignment->id }})"
                                        class="px-3 py-1.5 bg-red-900/20 hover:bg-red-900/40 border border-red-700/40 text-red-400 text-xs font-medium rounded-lg transition-colors">
                                        Отвязать
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Модальное окно создания преподавателя --}}
    @if($showCreateTeacher)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50" x-data x-show x-cloak>
            <div class="bg-zinc-900 border border-zinc-700 rounded-xl p-6 w-full max-w-md mx-4">
                <h3 class="text-lg font-bold text-zinc-100 mb-4">Создать нового преподавателя</h3>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Фамилия *</label>
                        <input
                            type="text"
                            wire:model="newTeacherLastName"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-800 px-4 py-2.5 text-sm text-zinc-100 focus:border-emerald-500 outline-none transition-colors"
                        >
                        @error('newTeacherLastName') <span class="text-xs text-red-400 mt-1">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Имя *</label>
                        <input
                            type="text"
                            wire:model="newTeacherFirstName"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-800 px-4 py-2.5 text-sm text-zinc-100 focus:border-emerald-500 outline-none transition-colors"
                        >
                        @error('newTeacherFirstName') <span class="text-xs text-red-400 mt-1">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-zinc-500 uppercase tracking-widest mb-2">Отчество</label>
                        <input
                            type="text"
                            wire:model="newTeacherMiddleName"
                            class="w-full rounded-lg border border-zinc-700 bg-zinc-800 px-4 py-2.5 text-sm text-zinc-100 focus:border-emerald-500 outline-none transition-colors"
                        >
                    </div>
                </div>

                <div class="flex items-center justify-end gap-3 mt-6">
                    <button
                        wire:click="closeCreateTeacher"
                        class="px-4 py-2 bg-zinc-700 hover:bg-zinc-600 text-zinc-200 text-sm font-medium rounded-lg transition-colors">
                        Отмена
                    </button>
                    <button
                        wire:click="saveNewTeacher"
                        class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-lg transition-colors">
                        Создать и привязать
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
