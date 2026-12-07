<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Http\Livewire\Admin\DisciplineRules;
use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherRoom;
use App\Support\SchoolCalendar;
use Illuminate\Support\Carbon;

/**
 * «Почему так?» — объяснение одной пары простым языком: откуда она взялась (шаблон, генератор,
 * вручную), почему эта дисциплина, этот преподаватель, этот кабинет, какие правила и пожелания
 * соблюдены или нарушены, и есть ли варианты лучше.
 */
class LessonExplainer
{
    public function __construct(private MovePlanner $planner, private HoursTrackingService $hours) {}

    /**
     * @return array<int, array{title: string, items: array<int, array{level: string, text: string}>}>
     */
    public function explain(int $lessonId): array
    {
        $lesson = ScheduleLesson::with(['discipline', 'teacher', 'group', 'room.roomType', 'room.building', 'building', 'version', 'createdBy'])->findOrFail($lessonId);
        $date = Carbon::parse($lesson->date);
        $dow = SchoolCalendar::weekday($date);
        $days = ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
        $sections = [];

        // 1. Откуда пара.
        $src = [];
        if ($lesson->is_pinned) {
            $src[] = ['level' => 'info', 'text' => 'Закреплена шаблоном недели — генератор ставит её строго и не двигает при доработке.'];
        } elseif ($lesson->is_auto_generated) {
            $src[] = ['level' => 'info', 'text' => 'Поставлена генератором'.($lesson->version?->generated_at ? ' '.$lesson->version->generated_at->format('d.m.Y H:i') : '').'.'];
        } else {
            $src[] = ['level' => 'info', 'text' => 'Поставлена вручную'.($lesson->createdBy ? ' ('.$lesson->createdBy->name.')' : '').'.'];
        }
        if ($lesson->is_replacement) {
            $src[] = ['level' => 'info', 'text' => 'Это замена другой пары.'];
        }
        if ($lesson->version?->notes) {
            $src[] = ['level' => 'info', 'text' => 'Версия: '.$lesson->version->notes];
        }
        foreach (ScheduleChange::where('schedule_lesson_id', $lesson->id)->whereNull('reverted_at')->latest()->limit(3)->get() as $change) {
            $src[] = ['level' => 'info', 'text' => 'Правка '.$change->created_at?->format('d.m H:i').': '.($change->reason ?: $change->type)];
        }
        $sections[] = ['title' => 'Откуда пара', 'items' => $src];

        // 2. Дисциплина.
        $disc = [];
        if ($lesson->discipline && $lesson->group) {
            $remaining = $this->hours->getRemainingHours($lesson->group, $lesson->discipline);
            $weekStart = $date->copy()->startOfWeek();
            $weekPairs = ScheduleLesson::where('version_id', $lesson->version_id)->where('group_id', $lesson->group_id)
                ->where('discipline_id', $lesson->discipline_id)->whereBetween('date', [$weekStart->toDateString(), $weekStart->copy()->addDays(6)->toDateString()])
                ->distinct()->count('date');
            $disc[] = ['level' => $remaining > 0 ? 'good' : 'warn', 'text' => $remaining > 0
                ? "По плану осталось {$remaining} ч — дисциплину нужно ставить."
                : 'Часы по плану уже выданы — пара сверх плана.'];
            $disc[] = ['level' => 'info', 'text' => 'На этой неделе дисциплина стоит в '.$weekPairs.' '.($weekPairs === 1 ? 'день' : 'дня(ей)').'.'];
            if ($rule = DisciplineRuleBook::for($lesson->discipline)) {
                $sameDay = ScheduleLesson::where('version_id', $lesson->version_id)->where('group_id', $lesson->group_id)
                    ->where('discipline_id', $lesson->discipline_id)->whereDate('date', $date)->pluck('lesson_number')->map(fn ($n) => (int) $n)->all();
                $violations = DisciplineRuleBook::violations($rule, $dow, $sameDay);
                $disc[] = ['level' => $violations ? 'bad' : 'good', 'text' => 'Ограничения дисциплины ('.DisciplineRules::summary($rule).'): '.($violations ? implode('; ', $violations) : 'соблюдены')];
            }
        }
        if ($disc) {
            $sections[] = ['title' => 'Почему эта дисциплина', 'items' => $disc];
        }

        // 3. Преподаватель.
        $t = [];
        if ($teacher = $lesson->teacher) {
            $assigned = TeacherDiscipline::where('teacher_id', $teacher->id)->where('discipline_id', $lesson->discipline_id)
                ->where('group_id', $lesson->group_id)->exists();
            $t[] = ['level' => $assigned ? 'good' : 'warn', 'text' => $assigned ? 'Закреплён за дисциплиной у этой группы (нагрузка).' : 'Не закреплён за этой дисциплиной у группы.'];
            $t[] = ['level' => $teacher->isAvailableOn($date, $lesson->lesson_number) ? 'good' : 'bad', 'text' => $teacher->isAvailableOn($date, $lesson->lesson_number)
                ? "Работает в {$days[$dow]} на {$lesson->lesson_number} паре (рабочий график)."
                : "По рабочему графику не работает в {$days[$dow]} на {$lesson->lesson_number} паре."];
            $buildingId = (int) ($lesson->building_id ?: $lesson->room?->building_id);
            if ($buildingId && ! $lesson->is_distance) {
                $links = TeacherBuilding::where('teacher_id', $teacher->id)->get();
                $link = $links->firstWhere('building_id', $buildingId);
                $t[] = ['level' => $links->isEmpty() || $link ? 'good' : 'bad', 'text' => $links->isEmpty() ? 'Корпуса не ограничены — может работать в любом.'
                    : ($link ? 'Корпус '.($lesson->building?->name ?? $lesson->room?->building?->name).($link->is_primary ? ' — основной для преподавателя.' : ' — один из его корпусов.') : 'Этот корпус не в списке корпусов преподавателя.')];
            }
            $penalty = $teacher->preferencePenalty($dow, (int) $lesson->lesson_number);
            if ($teacher->preferences) {
                $t[] = ['level' => $penalty ? 'warn' : 'good', 'text' => $penalty ? 'Нарушено пожелание преподавателя (нежелательная пара или свободный день).' : 'Пожелания преподавателя соблюдены.'];
            }
            $dayPairs = ScheduleLesson::where('version_id', $lesson->version_id)->where('teacher_id', $teacher->id)->whereDate('date', $date)->count();
            $t[] = ['level' => $dayPairs >= 2 ? 'good' : 'warn', 'text' => "В этот день у преподавателя пар: {$dayPairs}".($dayPairs < 2 ? ' — едет ради одной пары.' : '.')];
        }
        if ($t) {
            $sections[] = ['title' => 'Почему этот преподаватель', 'items' => $t];
        }

        // 4. Кабинет.
        $r = [];
        if ($lesson->is_distance) {
            $r[] = ['level' => 'info', 'text' => '«д/о» — пара дистанционная (не хватило аудиторий в корпусе группы или так поставлено вручную).'];
        } elseif ($room = $lesson->room) {
            $priority = $lesson->teacher_id ? TeacherRoom::where('teacher_id', $lesson->teacher_id)->where('room_id', $room->id)->value('priority') : null;
            if ($priority !== null) {
                $r[] = ['level' => 'good', 'text' => (int) $priority <= 1 ? 'Предпочитаемая аудитория преподавателя.' : 'Возможная аудитория преподавателя.'];
            }
            $required = $lesson->discipline?->required_room_type_id ?: DisciplineRuleBook::for($lesson->discipline)?->room_type_id;
            if ($required) {
                $r[] = ['level' => (int) $room->room_type_id === (int) $required ? 'good' : 'bad', 'text' => (int) $room->room_type_id === (int) $required
                    ? 'Тип аудитории подходит дисциплине ('.($room->roomType?->name ?? '').').' : 'Тип аудитории не тот, что нужен дисциплине.'];
            }
            if ($room->capacity && $lesson->group?->students_count) {
                $ok = $room->capacity >= $lesson->group->students_count;
                $r[] = ['level' => $ok ? 'good' : 'warn', 'text' => "Вместимость {$room->capacity}, студентов {$lesson->group->students_count}".($ok ? '.' : ' — тесно.')];
            }
            if (! $r) {
                $r[] = ['level' => 'info', 'text' => 'Свободный кабинет в корпусе группы (особых требований нет).'];
            }
        }
        if ($r) {
            $sections[] = ['title' => 'Почему этот кабинет', 'items' => $r];
        }

        // 5. Проблемы ячейки и варианты лучше.
        $p = [];
        $map = $this->planner->problemMap((int) $lesson->version_id, $date->toDateString(), [(int) $lesson->group_id]);
        foreach ($map['cells'][$lesson->group_id.'|'.$date->toDateString().'|'.$lesson->lesson_number]['messages'] ?? [] as $m) {
            $p[] = ['level' => $m['level'], 'text' => $m['text']];
        }
        if (! $p) {
            $p[] = ['level' => 'good', 'text' => 'Нарушений в этой ячейке нет.'];
        }
        $better = collect($this->planner->timeOptions($lesson->id, 30))->where('status', 'ok')->count();
        $p[] = ['level' => 'info', 'text' => $better ? "Перенести без нарушений можно в {$better} мест(а) — вкладка «Время»." : 'Мест для переноса без нарушений на этой неделе нет.'];
        $sections[] = ['title' => 'Проверка', 'items' => $p];

        return $sections;
    }
}
