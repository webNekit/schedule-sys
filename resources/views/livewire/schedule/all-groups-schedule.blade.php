<div class="bg-white text-zinc-900">
    @php
        $ver = $this->version;
        $isSemester = $this->isSemester;
        $weeks = $this->weeks;
        $bellTimes = [1=>'08:15–09:45',2=>'09:55–11:25',3=>'11:35–13:05',4=>'13:15–14:45',5=>'14:55–16:25',6=>'16:35–18:05',7=>'18:15–19:45'];
        $bells = \App\Models\BellSchedule::where('is_active',true)->where('shift_number',1)->orderBy('lesson_number')->get()->keyBy('lesson_number');
        if($bells->isNotEmpty()){ foreach($bells as $n=>$b){ $bellTimes[$n]=$b->time_start?->format('H:i').'–'.$b->time_end?->format('H:i'); } }
        $dayFull = ['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота'];
        $grouped = collect($scheduleData)->groupBy('group_id');
        $groupsByDept = $this->groups->groupBy(fn($g)=> $g->department?->name ?? 'Без кафедры');
    @endphp

    <div class="no-print sticky top-0 z-20 bg-white border-b border-zinc-200">
        <div class="max-w-[1800px] mx-auto px-4 py-2.5 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <a href="{{ $ver ? route('schedule.view', $ver) : route('schedule.index') }}" class="px-3 py-1.5 rounded border border-zinc-300 text-sm hover:bg-zinc-50">← Назад</a>
                <span class="text-sm text-zinc-500">
                    @if($isSemester) Семестр · {{ $ver->date_from->format('d.m.Y') }} — {{ $ver->date_to->format('d.m.Y') }}
                    @else Неделя · {{ \Carbon\Carbon::parse($weekStart)->format('d.m.Y') }} — {{ \Carbon\Carbon::parse($weekStart)->endOfWeek()->format('d.m.Y') }}
                    @endif
                </span>
            </div>
            <div class="flex items-center gap-2">
                @if(!$isSemester)
                    <button wire:click="previousWeek" class="px-3 py-1.5 rounded border border-zinc-300 text-sm hover:bg-zinc-50">‹ Назад</button>
                    <button wire:click="nextWeek" class="px-3 py-1.5 rounded border border-zinc-300 text-sm hover:bg-zinc-50">Вперёд ›</button>
                @endif
                <button onclick="window.print()" class="px-4 py-1.5 rounded bg-zinc-900 text-white text-sm font-medium hover:bg-black">Печать</button>
            </div>
        </div>
    </div>

    @foreach($weeks as $wIdx => $weekStartCarbon)
        @php $ws=$weekStartCarbon->format('Y-m-d'); $we=$weekStartCarbon->copy()->endOfWeek()->format('Y-m-d'); @endphp
        <div class="{{ $wIdx>0 ? 'print:break-before-page border-t border-zinc-200' : '' }}">
            <div class="max-w-[1800px] mx-auto px-4 pt-6 pb-2 text-center">
                <div class="text-xs tracking-widest uppercase text-zinc-500">Волгоградский технологический колледж</div>
                <h1 class="mt-1 text-xl font-bold uppercase tracking-tight">Расписание учебных занятий</h1>
                <div class="mt-1 text-sm text-zinc-600">
                    @if($ver) <span class="font-semibold text-zinc-900">{{ $ver->name }}</span> · @endif
                    {{ $weekStartCarbon->translatedFormat('d F Y') }} — {{ $weekStartCarbon->copy()->endOfWeek()->translatedFormat('d F Y') }}
                    @if($isSemester) <span class="text-zinc-400">· неделя {{ $wIdx+1 }} из {{ count($weeks) }}</span> @endif
                </div>
            </div>

            <div class="max-w-[1800px] mx-auto px-3 pb-8">
                @forelse($groupsByDept as $deptName => $deptGroups)
                    <div class="mt-6">
                        <div class="text-xs font-bold uppercase tracking-widest text-zinc-700 border-b border-zinc-300 pb-1 mb-2">{{ $deptName }} — {{ $deptGroups->count() }} групп</div>
                        @foreach($deptGroups->chunk(3) as $chunk)
                            <div class="grid gap-0 mb-4 border border-zinc-800" style="grid-template-columns: repeat({{ count($chunk) }}, minmax(0,1fr));">
                                @foreach($chunk as $group)
                                    @php
                                        $lessons=$grouped->get($group->id, collect());
                                        if(!$lessons instanceof \Illuminate\Support\Collection) $lessons=collect($lessons);
                                        $lessons=$lessons->filter(fn($l)=> $l['date'] >= $ws && $l['date'] <= $we);
                                    @endphp
                                    <div class="border-r border-zinc-800 last:border-r-0">
                                        <div class="bg-zinc-900 text-white text-center px-2 py-1.5">
                                            <div class="text-xs font-bold uppercase">Группа {{ $group->name }}</div>
                                            <div class="text-[10px] opacity-70 truncate">{{ $group->specialty?->short_name ?? $group->specialty?->name ?? '' }} · {{ $group->current_course }} курс</div>
                                        </div>
                                        <table class="w-full border-collapse text-[11px] leading-tight">
                                            <thead>
                                                <tr class="bg-zinc-100">
                                                    <th class="border border-zinc-400 px-1 py-1 w-7 text-center">№</th>
                                                    <th class="border border-zinc-400 px-1 py-1 w-20 text-center">Время</th>
                                                    <th class="border border-zinc-400 px-1 py-1">Дисциплина</th>
                                                    <th class="border border-zinc-400 px-1 py-1 w-20 text-center">Преподаватель</th>
                                                    <th class="border border-zinc-400 px-1 py-1 w-14 text-center">Каб.</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @for($d=0;$d<6;$d++)
                                                    @php
                                                        $date=$weekStartCarbon->copy()->addDays($d)->format('Y-m-d');
                                                        $dayLessons=collect(\App\Services\Schedule\ParallelLessonMerger::merge($lessons->where('date',$date)->all()))->keyBy('lesson_number');
                                                        $vac=$vacationData[$date] ?? null;
                                                        $prac=isset($practiceData[$group->id]) ? collect($practiceData[$group->id])->firstWhere('date',$date) : null;
                                                        $has=$lessons->contains(fn($l)=> $l['date']===$date);
                                                        $showVac=$vac && !$prac && !$has;
                                                    @endphp
                                                    <tr class="bg-zinc-50">
                                                        <td colspan="5" class="border border-zinc-400 px-2 py-1 font-semibold">
                                                            {{ $dayFull[$d] }} {{ $weekStartCarbon->copy()->addDays($d)->format('d.m') }}
                                                            @if($showVac) <span class="font-normal text-zinc-500">— {{ $vac['label'] }}</span> @endif
                                                            @if($prac) <span class="font-normal text-zinc-500">— {{ $prac['symbol'] }} практика</span> @endif
                                                        </td>
                                                    </tr>
                                                    @if($prac && !$has)
                                                        <tr><td colspan="5" class="border border-zinc-400 px-2 py-2 text-center bg-amber-50 font-medium">Практика</td></tr>
                                                    @elseif($showVac)
                                                        <tr><td colspan="5" class="border border-zinc-400 px-2 py-2 text-center italic bg-zinc-50">{{ $vac['label'] }}</td></tr>
                                                    @else
                                                        @for($ln=1;$ln<=7;$ln++)
                                                            @php
                                                                $les=$dayLessons->get($ln);
                                                                $disc=\App\Models\CurriculumDiscipline::formatScheduleName($les['discipline']['code'] ?? null, $les['discipline']['name'] ?? '');
                                                                if(mb_strlen($disc)>42) $disc=mb_substr($disc,0,40).'…';
                                                                $tLn=$les['teacher']['last_name'] ?? '';
                                                                $tFn=$les['teacher']['first_name'] ?? '';
                                                                $tMn=$les['teacher']['middle_name'] ?? '';
                                                                $tShort=$tLn ? $tLn.' '.($tFn?mb_substr($tFn,0,1).'.':'').($tMn?mb_substr($tMn,0,1).'.':'') : '';
                                                                $room=$les['room']['number'] ?? '';
                                                                $bld=$les['room']['building']['short_name'] ?? '';
                                                                if(!empty($les['is_distance'])){ $room='д/о'; $bld=''; }
                                                                if(!empty($les['merged'])){ $tShort=implode(' / ',$les['merged']['teachers']); $room=implode(' / ',$les['merged']['rooms']); $bld=implode(' / ',$les['merged']['buildings']); }
                                                                $roomCell=$room ? $room.($bld?' ('.$bld.')':'') : '';
                                                            @endphp
                                                            <tr>
                                                                <td class="border border-zinc-300 px-1 py-1 text-center">{{ $ln }}</td>
                                                                <td class="border border-zinc-300 px-1 py-1 text-center text-[10px] text-zinc-600">{{ $bellTimes[$ln] ?? '' }}</td>
                                                                <td class="border border-zinc-300 px-1.5 py-1">{{ $les ? $disc : '—' }}</td>
                                                                <td class="border border-zinc-300 px-1 py-1 text-center truncate max-w-[80px]">{{ $les ? ($tShort ?: '—') : '—' }}</td>
                                                                <td class="border border-zinc-300 px-1 py-1 text-center">{{ $les ? ($roomCell ?: '—') : '—' }}</td>
                                                            </tr>
                                                        @endfor
                                                    @endif
                                                @endfor
                                            </tbody>
                                        </table>
                                    </div>
                                @endforeach
                                @if(count($chunk)<3)
                                    @for($i=count($chunk);$i<3;$i++) <div class="hidden lg:block bg-zinc-50 border-r border-zinc-800 last:border-r-0"></div> @endfor
                                @endif
                            </div>
                        @endforeach
                    </div>
                @empty
                    <div class="mt-8 border border-dashed p-10 text-center text-sm text-zinc-500">Нет активных групп</div>
                @endforelse
                <div class="mt-4 text-[10px] text-zinc-400 flex justify-between border-t pt-2">
                    <span>Печать: {{ now()->format('d.m.Y H:i') }} · {{ $ver?->name ?? '' }}</span>
                    <span>Лист {{ $wIdx+1 }}/{{ count($weeks) }}</span>
                </div>
            </div>
        </div>
    @endforeach
</div>
