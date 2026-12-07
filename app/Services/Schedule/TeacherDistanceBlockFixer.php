<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\GroupBuilding;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherRoom;
use App\Support\SchoolCalendar;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * У преподавателя за день «д/о» идёт одним блоком — в начале или в конце дня, но не между
 * очными парами (очно → «д/о» → очно и «д/о» → очно → «д/о» нельзя). Как и у групп.
 *
 * Для каждого такого дня по одной паре меняется режим, пока порядок не станет правильным:
 *  - «д/о» → очно: свободный кабинет в корпусе дня группы (кабинет группы 1 курса, кабинеты
 *    преподавателя по приоритету, любой свободный), корпус разрешён преподавателю и не ломает
 *    его переезд в обед;
 *  - очно → «д/о»: не физкультура/практика, у преподавателя не остаётся одной очной пары.
 * В обоих случаях у группы день остаётся «сначала очно, потом д/о».
 * Время, группа, дисциплина и преподаватель не меняются.
 */
final class TeacherDistanceBlockFixer
{
    /** @var array<int, Room> */
    private array $rooms = [];

    /** Дни, которые исправить не удалось (для отчёта). */
    public int $lastUnfixed = 0;

    public function __construct(private TeacherBuildingTransfer $transfer) {}

    /**
     * У «д/о» корпус — корпус очных пар группы в этот день (после переносов и смены режима
     * у «д/о» мог остаться корпус старого дня). Пары без очных в дне не трогаются.
     */
    public function alignDistanceBuildings(int $versionId): int
    {
        $this->rooms = $this->rooms ?: Room::with('roomType')->get()->keyBy('id')->all();
        $changed = 0;
        $lessons = ScheduleLesson::where('version_id', $versionId)->where('status', '!=', 'cancelled')->get();
        foreach ($lessons->groupBy(fn ($l) => $l->group_id.'|'.Carbon::parse($l->date)->format('Y-m-d')) as $day) {
            $building = $day->first(fn ($l) => ! $l->is_distance && $l->room_id && $l->building_id && ! $this->isSportRoom((int) $l->room_id))?->building_id;
            if (! $building) {
                continue;
            }
            foreach ($day as $l) {
                if ($l->is_distance && (int) $l->building_id !== (int) $building) {
                    $l->update(['building_id' => $building]);
                    $changed++;
                }
            }
        }

        return $changed;
    }

    /** Число сегментов «очно/д-о» в дне: 1–2 — правильно, 3 и больше — «д/о» вперемешку. */
    public static function segments(array $modes): int
    {
        $count = 0;
        $prev = null;
        foreach ($modes as $mode) {
            if ($mode !== $prev) {
                $count++;
                $prev = $mode;
            }
        }

        return $count;
    }

    public function fix(int $versionId): int
    {
        $this->lastUnfixed = 0;
        $this->rooms = Room::with('roomType')->get()->keyBy('id')->all();
        $lessons = ScheduleLesson::with('discipline')->where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')->get();
        if ($lessons->isEmpty()) {
            return 0;
        }

        $changed = 0;
        $byTeacherDay = $lessons->filter(fn ($l) => $l->teacher_id)
            ->groupBy(fn ($l) => $l->teacher_id.'|'.Carbon::parse($l->date)->format('Y-m-d'));

        foreach ($byTeacherDay as $key => $dayLessons) {
            if (self::segments($this->modes($dayLessons)) <= 2) {
                continue;
            }
            [$teacherId, $date] = explode('|', (string) $key);
            for ($step = 0; $step < 6; $step++) {
                $teacherDay = $this->teacherDay($lessons, (int) $teacherId, $date);
                $current = self::segments($this->modes($teacherDay));
                if ($current <= 2) {
                    break;
                }
                $best = null;
                foreach ($teacherDay as $lesson) {
                    if ($lesson->is_pinned) {
                        continue; // пара шаблона недели — режим не меняем
                    }
                    foreach ($this->candidateFlips($lesson, $lessons, $teacherDay, $date) as $flip) {
                        $modes = $this->modes($teacherDay, [$lesson->id => $flip['distance']]);
                        $segments = self::segments($modes);
                        // Меньше сегментов; при равенстве — лучше сделать пару очной.
                        $score = [$segments, $flip['distance'] ? 1 : 0];
                        if ($segments < $current && ($best === null || $score < $best['score'])) {
                            $best = ['lesson' => $lesson, 'flip' => $flip, 'score' => $score];
                        }
                    }
                }
                if (! $best) {
                    // Сменой режима не вышло — перенос/обмен пары преподавателя (проверка всеми правилами).
                    if ($this->fixByMove($versionId, (int) $teacherId, $date, $teacherDay)) {
                        $changed++;
                        $lessons = ScheduleLesson::with('discipline')->where('version_id', $versionId)->where('status', '!=', 'cancelled')->get();
                    } else {
                        $this->lastUnfixed++;
                    }
                    break;
                }
                $best['lesson']->update($best['flip']['attributes']);
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Перенос или обмен одной пары преподавателя в пределах недели, который убирает «д/о» между
     * очными и не добавляет ошибок (MovePlanner — те же правила, что и в ручной правке).
     *
     * @param  Collection<int, ScheduleLesson>  $teacherDay
     */
    private function fixByMove(int $versionId, int $teacherId, string $date, Collection $teacherDay): bool
    {
        $teacher = Teacher::find($teacherId);
        $name = $teacher?->short_name ?: (string) $teacher?->last_name;
        $dayLabel = Carbon::parse($date)->format('d.m');
        $weekStart = Carbon::parse($date)->startOfWeek();

        $best = null;
        foreach ($teacherDay as $lesson) {
            if ($lesson->is_pinned || in_array($lesson->discipline?->category, ['pe', 'practice', 'exam'], true) || ($lesson->room_id && $this->isSportRoom((int) $lesson->room_id))) {
                continue;
            }
            $planner = app()->make(MovePlanner::class);
            for ($d = 0; $d < 6; $d++) {
                $target = $weekStart->copy()->addDays($d)->format('Y-m-d');
                for ($slot = 1; $slot <= 7; $slot++) {
                    if ($target === $date && $slot === (int) $lesson->lesson_number) {
                        continue;
                    }
                    $plan = $planner->plan($lesson->id, ['type' => 'move', 'date' => $target, 'slot' => $slot]);
                    if ($plan['status'] === 'bad' || empty($plan['operations'])) {
                        continue;
                    }
                    $fixes = collect($plan['messages'])->contains(fn ($m) => $m['level'] === 'good'
                        && str_contains($m['text'], '«д/о» между очными') && str_contains($m['text'], $name) && str_contains($m['text'], $dayLabel));
                    if (! $fixes) {
                        continue;
                    }
                    $warns = collect($plan['messages'])->where('level', 'warn')->count();
                    $score = [$plan['status'] === 'ok' ? 0 : 1, $warns, $target === $date ? 0 : 1, count($plan['operations'])];
                    if ($best === null || $score < $best['score']) {
                        $best = ['plan' => $plan, 'score' => $score];
                    }
                }
            }
        }
        if (! $best) {
            return false;
        }
        try {
            app(ScheduleMutationService::class)->applyPlan($best['plan']['operations'], null, 'Автоисправление: «д/о» у преподавателя между очными парами — '.$best['plan']['title']);
        } catch (QueryException|ValidationException) {
            return false;
        }

        return true;
    }

    /**
     * Режимы пар дня по порядку пар («д/о» / очно). Подгруппы в одной паре — один слот.
     *
     * @param  Collection<int, ScheduleLesson>  $day
     * @param  array<int, bool>  $override  id пары => новый is_distance
     * @return array<int, string>
     */
    private function modes(Collection $day, array $override = []): array
    {
        $college = [];
        foreach ($day as $l) {
            $distance = $override[$l->id] ?? (bool) $l->is_distance;
            $college[(int) $l->lesson_number] = ($college[(int) $l->lesson_number] ?? false) || ! $distance;
        }
        ksort($college);

        return array_values(array_map(fn (bool $c) => $c ? 'college' : 'distance', $college));
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return Collection<int, ScheduleLesson>
     */
    private function teacherDay(Collection $lessons, int $teacherId, string $date): Collection
    {
        return $lessons->filter(fn ($l) => (int) $l->teacher_id === $teacherId && Carbon::parse($l->date)->format('Y-m-d') === $date)->values();
    }

    /**
     * Возможные смены режима пары с атрибутами для сохранения.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @param  Collection<int, ScheduleLesson>  $teacherDay
     * @return array<int, array{distance: bool, attributes: array<string, mixed>}>
     */
    private function candidateFlips(ScheduleLesson $lesson, Collection $lessons, Collection $teacherDay, string $date): array
    {
        $slot = (int) $lesson->lesson_number;
        $category = $lesson->discipline?->category;
        if (in_array($category, ['pe', 'practice', 'exam'], true) || ($lesson->room_id && $this->isSportRoom((int) $lesson->room_id))) {
            return [];
        }
        $groupDay = $lessons->filter(fn ($l) => (int) $l->group_id === (int) $lesson->group_id && Carbon::parse($l->date)->format('Y-m-d') === $date);
        // Подгруппы (две пары в слоте у группы) не трогаем — режим у них общий.
        if ($groupDay->where('lesson_number', $slot)->count() > 1) {
            return [];
        }

        // У группы после смены режима не должно быть очной пары после «д/о».
        if (! $this->groupOrderValid($groupDay, $lesson->id, ! $lesson->is_distance)) {
            return [];
        }

        if (! $lesson->is_distance) {
            $collegeLeft = $teacherDay->filter(fn ($l) => $l->id !== $lesson->id && ! $l->is_distance)->pluck('lesson_number')->unique()->count();
            if ($collegeLeft === 1) {
                return []; // осталась бы поездка ради одной пары
            }

            return [['distance' => true, 'attributes' => ['is_distance' => true, 'room_id' => null, 'building_id' => null]]];
        }

        // Корпус: корпус дня группы; если очных пар у группы нет — разрешённый группе корпус
        // (сначала тот, где преподаватель уже очно в этот день).
        $groupBuildings = GroupBuilding::where('group_id', $lesson->group_id)->orderByDesc('is_primary')->pluck('building_id')->map(fn ($id) => (int) $id)->all();
        $teacherBuilding = $teacherDay->first(fn ($l) => ! $l->is_distance && $l->building_id && ! ($l->room_id && $this->isSportRoom((int) $l->room_id)))?->building_id;
        $buildingId = $groupDay->first(fn ($l) => ! $l->is_distance && $l->room_id && ! $this->isSportRoom((int) $l->room_id))?->building_id
            ?? ($teacherBuilding && (! $groupBuildings || in_array((int) $teacherBuilding, $groupBuildings, true)) ? $teacherBuilding : null)
            ?? ($groupBuildings[0] ?? null);
        if (! $buildingId) {
            return [];
        }
        $buildingId = (int) $buildingId;
        if ($groupBuildings && ! in_array($buildingId, $groupBuildings, true)) {
            return [];
        }
        $allowed = TeacherDayRules::allowedBuildings((int) $lesson->teacher_id, SchoolCalendar::weekday($lesson->date));
        if ($allowed && ! in_array($buildingId, $allowed, true)) {
            return [];
        }
        $slotBuildings = [];
        foreach ($teacherDay as $l) {
            if (! $l->is_distance && $l->building_id && ! ($l->room_id && $this->isSportRoom((int) $l->room_id))) {
                $slotBuildings[(int) $l->lesson_number] = (int) $l->building_id;
            }
        }
        if (! $this->transfer->fits($slotBuildings, $slot, $buildingId)) {
            return [];
        }
        $room = $this->freeRoom($lesson, $groupDay, $buildingId, $date, $slot);

        return $room ? [['distance' => false, 'attributes' => ['is_distance' => false, 'room_id' => $room, 'building_id' => $buildingId]]] : [];
    }

    /**
     * День группы после смены режима пары: сначала очные, потом «д/о» (не наоборот).
     *
     * @param  Collection<int, ScheduleLesson>  $groupDay
     */
    private function groupOrderValid(Collection $groupDay, int $lessonId, bool $newDistance): bool
    {
        $seenDistance = false;
        foreach ($this->modes($groupDay, [$lessonId => $newDistance]) as $mode) {
            if ($mode === 'distance') {
                $seenDistance = true;
            } elseif ($seenDistance) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Collection<int, ScheduleLesson>  $groupDay
     */
    private function freeRoom(ScheduleLesson $lesson, Collection $groupDay, int $buildingId, string $date, int $slot): ?int
    {
        // Кабинеты, занятые в этот слот (в т.ч. удалёнными парами — они держат уникальный индекс)
        // и в опубликованных расписаниях.
        $busy = ScheduleLesson::withTrashed()->where('version_id', $lesson->version_id)->whereDate('date', $date)
            ->where('lesson_number', $slot)->whereNotNull('room_id')->pluck('room_id')
            ->merge(ScheduleLesson::whereIn('version_id', ScheduleVersion::where('status', 'published')->where('id', '!=', $lesson->version_id)->select('id'))
                ->whereDate('date', $date)->where('lesson_number', $slot)->whereNotNull('room_id')->pluck('room_id'))
            ->map(fn ($id) => (int) $id)->unique()->all();

        $candidates = $groupDay->filter(fn ($l) => ! $l->is_distance && $l->room_id && ! $this->isSportRoom((int) $l->room_id))
            ->pluck('room_id')->map(fn ($id) => (int) $id)->all();
        $candidates = array_merge($candidates, TeacherRoom::where('teacher_id', $lesson->teacher_id)->orderBy('priority')->pluck('room_id')->map(fn ($id) => (int) $id)->all());
        $candidates = array_merge($candidates, array_keys($this->rooms));

        foreach (array_unique($candidates) as $roomId) {
            $room = $this->rooms[$roomId] ?? null;
            if ($room && (int) $room->building_id === $buildingId && $room->is_active && ! in_array($roomId, $busy, true) && ! $this->isSportRoom($roomId)) {
                return (int) $roomId;
            }
        }

        return null;
    }

    private function isSportRoom(int $roomId): bool
    {
        $type = ($this->rooms[$roomId] ?? null)?->roomType;

        return (bool) $type?->is_sport_complex || str_contains(mb_strtolower((string) $type?->name), 'спорт');
    }
}
