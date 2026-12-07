<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Support\SchoolCalendar;
use Carbon\Carbon;

/**
 * Преподаватель не едет в колледж ради одной пары: в день у него минимум N очных пар
 * (правило `teacher_min_college_pairs`, по умолчанию 2). Пары «д/о» не считаются —
 * одна дистанционная пара допустима.
 *
 * Запускается после TeacherDayCompactor (он сначала пытается собрать одиночные пары
 * в другие дни перестановкой). Оставшиеся одиночные очные пары убираются; окна у групп
 * после этого закрывает GroupWindowCompactor.
 */
final class TeacherSingleTripRemover
{
    public function __construct(private SchedulingRuleResolver $rules) {}

    /**
     * @return int Сколько пар убрано
     */
    public function remove(int $versionId): int
    {
        $this->rules->load();
        if (! $this->rules->isEnabled('teacher_min_college_pairs')) {
            return 0;
        }
        $min = max(1, $this->rules->intParam('teacher_min_college_pairs', 'min', 2));

        $removed = 0;
        $converted = 0;
        $extended = 0;

        // Перевод дня группы в «д/о» может оставить другому преподавателю одну очную пару —
        // повторяем, пока что-то меняется.
        for ($pass = 0; $pass < 5; $pass++) {
            $changed = 0;
            $lessons = ScheduleLesson::where('version_id', $versionId)
                ->where('status', '!=', 'cancelled')
                ->whereNotNull('teacher_id')
                ->get();

            foreach ($lessons->groupBy(fn (ScheduleLesson $l) => $l->teacher_id.'|'.Carbon::parse($l->date)->format('Y-m-d')) as $dayLessons) {
                if ($dayLessons->count() >= $min) {
                    continue;
                }

                foreach ($dayLessons as $lesson) {
                    $lesson->refresh();
                    if (! $lesson->is_auto_generated || $lesson->is_distance || $lesson->trashed()) {
                        if (! $lesson->is_auto_generated || $lesson->trashed()) {
                            continue; // ручные пары диспетчера не трогаем
                        }
                        if ($lesson->is_distance && $this->tryAddSecondDistancePair($lesson, $versionId)) {
                            $extended++;
                            $changed++;
                        }

                        continue;
                    }

                    // 1) Лучше всего — дать преподавателю вторую пару рядом (часы не теряются).
                    if ($this->tryAddSecondPair($lesson, $versionId)) {
                        $extended++;
                        $changed++;

                        continue;
                    }

                    // 2) Пара в конце дня группы → «д/о» (очные пары, затем «д/о»).
                    if ($this->convertTailToDistance($lesson, $versionId)) {
                        $converted++;
                        $changed++;

                        continue;
                    }

                    // 3) Перевести весь день группы в «д/о»: одиночная пара «д/о» допустима.
                    if ($this->convertGroupDayToDistance($lesson, $versionId)) {
                        $converted++;
                        $changed++;

                        continue;
                    }

                    // Основная пара параллели: её место занимает подгруппа другого преподавателя.
                    if (! $lesson->is_parallel_secondary) {
                        $secondary = ScheduleLesson::where('version_id', $versionId)
                            ->where('group_id', $lesson->group_id)
                            ->whereDate('date', $lesson->date)
                            ->where('lesson_number', $lesson->lesson_number)
                            ->where('is_parallel_secondary', true)
                            ->where('status', '!=', 'cancelled')
                            ->first();
                        $lesson->delete();
                        $secondary?->update(['is_parallel_secondary' => false]);
                    } else {
                        $lesson->delete();
                    }
                    $removed++;
                    $changed++;
                }
            }

            if ($changed === 0) {
                break;
            }
        }

        $this->lastConverted = $converted;
        $this->lastExtended = $extended;

        return $removed;
    }

    /** Сколько дней групп переведено в «д/о» при последнем запуске. */
    public int $lastConverted = 0;

    /** Сколько вторых пар добавлено при последнем запуске. */
    public int $lastExtended = 0;

    /**
     * Добавляет преподавателю одиночной очной пары ещё одну пару в тот же день и в том же
     * корпусе — своей или другой своей группе, вплотную к её парам (без окон), если
     * у группы есть место (не больше max пар в день и 36 ч в неделю), преподаватель
     * свободен и работает в эту пару, а в корпусе есть свободная аудитория.
     */
    private function tryAddSecondPair(ScheduleLesson $single, int $versionId): bool
    {
        $teacher = Teacher::find($single->teacher_id);
        if (! $teacher || ! $single->building_id) {
            return false;
        }
        $date = Carbon::parse($single->date);
        $dateStr = $date->format('Y-m-d');
        $buildingId = (int) $single->building_id;

        $teacherDay = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)
            ->whereDate('date', $dateStr)->where('status', '!=', 'cancelled')->get();
        if ($teacherDay->count() >= $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
            return false;
        }
        $maxWeek = (int) ($teacher->max_hours_per_week ?: 0);
        if ($maxWeek > 0) {
            $weekPairs = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)
                ->whereDate('date', '>=', $date->copy()->startOfWeek()->toDateString())
                ->whereDate('date', '<=', $date->copy()->endOfWeek()->toDateString())
                ->where('status', '!=', 'cancelled')->count();
            if (($weekPairs + 1) * 2 > $maxWeek) {
                return false;
            }
        }

        // Группы преподавателя: сначала группа одиночной пары, затем остальные.
        $groupIds = TeacherDiscipline::where('teacher_id', $teacher->id)->whereNotNull('group_id')
            ->pluck('group_id')->unique()->sortBy(fn ($id) => (int) $id === (int) $single->group_id ? 0 : 1)->values();

        foreach ($groupIds as $groupId) {
            $group = Group::find($groupId);
            if (! $group || ! $group->is_active) {
                continue;
            }

            $groupDay = ScheduleLesson::with('discipline')->where('version_id', $versionId)->where('group_id', $groupId)
                ->whereDate('date', $dateStr)->where('status', '!=', 'cancelled')->get();
            // Только очный день этой группы в том же корпусе, без практики/экзаменов.
            $dayBuilding = (int) ($groupDay->reject(fn ($l) => $l->discipline?->category === 'pe')->first()?->building_id
                ?? $groupDay->first()?->building_id);
            $groupBuildings = GroupBuilding::where('group_id', $groupId)->pluck('building_id')->map(fn ($id) => (int) $id)->all();
            if ($groupDay->isEmpty()
                || $groupDay->contains(fn ($l) => $l->is_distance || (! $l->teacher_id && ! $l->room_id))
                || $dayBuilding !== $buildingId
                || ($groupBuildings && ! in_array($buildingId, $groupBuildings, true))) {
                continue;
            }

            $slots = $groupDay->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
            $maxPerDay = $this->rules->intParam('pairs_per_day', 'max', 5, $group) ?: 5;
            if ($slots->count() >= $maxPerDay) {
                continue;
            }
            $weekGroupPairs = ScheduleLesson::where('version_id', $versionId)->where('group_id', $groupId)
                ->whereDate('date', '>=', $date->copy()->startOfWeek()->toDateString())
                ->whereDate('date', '<=', $date->copy()->endOfWeek()->toDateString())
                ->where('status', '!=', 'cancelled')->where('is_parallel_secondary', false)
                ->get()->unique(fn ($l) => Carbon::parse($l->date)->format('Y-m-d').'-'.$l->lesson_number)->count();
            if ($weekGroupPairs >= (int) ceil($group->getWeeklyHours() / 2)) {
                continue;
            }

            $allowed = array_map('intval', $group->getAllowedLessonNumbersForDay(SchoolCalendar::weekday($date)));
            if (empty($allowed)) {
                $allowed = $group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7];
            }

            $discipline = $this->pickDiscipline($teacher->id, $group, $date, $versionId);
            if (! $discipline
                || ! app(ScheduleBudgetService::class)->canAdd($versionId, $group, $discipline->id, $teacher, $date)
                || ! app(ScheduleBudgetService::class)->lessonTypeId($versionId, $group, $discipline->id, $date)) {
                continue;
            }

            foreach ([$slots->max() + 1, $slots->min() - 1] as $slot) {
                if ($slot < 1 || ! in_array($slot, $allowed, true) || ! $teacher->isAvailableOn($date, $slot)
                    || ! DisciplineRuleBook::fitsInDay($group, $discipline, $versionId, $dateStr, [$slot], $this->rules)) {
                    continue;
                }
                if ($teacherDay->contains(fn ($l) => (int) $l->lesson_number === $slot)
                    || PublishedScheduleBusy::teacherBusy($teacher->id, $dateStr, $slot, $versionId)) {
                    continue;
                }
                $roomId = $this->freeRoom($buildingId, $dateStr, $slot, $versionId);
                if (! $roomId) {
                    continue;
                }

                ScheduleLesson::create([
                    'version_id' => $versionId,
                    'date' => $dateStr,
                    'lesson_number' => $slot,
                    'shift' => $group->shift,
                    'group_id' => $groupId,
                    'discipline_id' => $discipline->id,
                    'lesson_type_id' => app(ScheduleBudgetService::class)->lessonTypeId($versionId, $group, $discipline->id, $date),
                    'teacher_id' => $teacher->id,
                    'room_id' => $roomId,
                    'building_id' => $buildingId,
                    'is_distance' => false,
                    'is_auto_generated' => true,
                    'status' => 'draft',
                ]);

                return true;
            }
        }

        return false;
    }

    /**
     * Добавляет вторую дистанционную пару в тот же день и в ту же группу.
     * Дистанционный день не требует кабинета и корпуса, поэтому такой добор
     * не создаёт новую поездку преподавателя в колледж.
     */
    private function tryAddSecondDistancePair(ScheduleLesson $single, int $versionId): bool
    {
        $teacher = Teacher::find($single->teacher_id);
        $group = Group::find($single->group_id);
        if (! $teacher || ! $group || ! $group->is_active) {
            return false;
        }

        $date = Carbon::parse($single->date);
        $dateStr = $date->format('Y-m-d');
        $teacherDay = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)
            ->whereDate('date', $dateStr)->where('status', '!=', 'cancelled')->get();
        if ($teacherDay->count() >= $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
            return false;
        }
        $maxWeek = (int) ($teacher->max_hours_per_week ?: 0);
        if ($maxWeek > 0) {
            $weekPairs = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)
                ->whereDate('date', '>=', $date->copy()->startOfWeek()->toDateString())
                ->whereDate('date', '<=', $date->copy()->endOfWeek()->toDateString())
                ->where('status', '!=', 'cancelled')->count();
            if (($weekPairs + 1) * 2 > $maxWeek) {
                return false;
            }
        }

        $groupDay = ScheduleLesson::with('discipline', 'lessonType')
            ->where('version_id', $versionId)->where('group_id', $group->id)
            ->whereDate('date', $dateStr)->where('status', '!=', 'cancelled')->get();
        if ($groupDay->isEmpty() || $groupDay->contains(fn ($l) => ! $l->teacher_id && ! $l->room_id)
            || $group->isOnPractice($date)) {
            return false;
        }

        $slots = $groupDay->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
        $maxPerDay = $this->rules->intParam('pairs_per_day', 'max', 5, $group) ?: 5;
        if ($slots->count() >= $maxPerDay) {
            return false;
        }
        $allowed = array_map('intval', $group->getAllowedLessonNumbersForDay(SchoolCalendar::weekday($date)));
        if (empty($allowed)) {
            $allowed = $group->shift === 1 ? [1, 2, 3, 4, 5] : [3, 4, 5, 6, 7];
        }

        $distanceSlots = $groupDay->filter(fn ($l) => $l->is_distance)->pluck('lesson_number')->map(fn ($n) => (int) $n)->sort()->values();
        $collegeSlots = $groupDay->reject(fn ($l) => $l->is_distance)->pluck('lesson_number')->map(fn ($n) => (int) $n)->sort()->values();
        $candidates = [(int) $single->lesson_number + 1, (int) $single->lesson_number - 1];
        foreach ($allowed as $slot) {
            if (! in_array($slot, $candidates, true)) {
                $candidates[] = $slot;
            }
        }

        $budget = app(ScheduleBudgetService::class);
        $enforcer = app(GroupMinPairsEnforcer::class);
        $needsTrim = ! $enforcer->groupHasWeekCapacity($group, $dateStr, $versionId);
        if ($needsTrim && ! $enforcer->trimWeek($group, $dateStr, $versionId, dryRun: true)) {
            return false;
        }

        foreach (array_unique($candidates) as $slot) {
            if ($slot < 1 || ! in_array($slot, $allowed, true)
                || $slots->contains($slot)
                || ! $teacher->isAvailableOn($date, $slot)
                || PublishedScheduleBusy::teacherBusy($teacher->id, $dateStr, $slot, $versionId)) {
                continue;
            }
            if ($teacherDay->contains(fn ($l) => (int) $l->lesson_number === $slot)) {
                continue;
            }
            $after = $distanceSlots->isNotEmpty() ? $distanceSlots->max() : null;
            $before = $distanceSlots->isNotEmpty() ? $distanceSlots->min() : null;
            if ($collegeSlots->isNotEmpty() && $distanceSlots->isNotEmpty()
                && ! ($collegeSlots->max() < $before || $after < $collegeSlots->min())) {
                continue;
            }
            $newDistanceSlots = $distanceSlots->push($slot)->sort()->values();
            if ($collegeSlots->isNotEmpty()
                && ! ($collegeSlots->max() < $newDistanceSlots->min() || $newDistanceSlots->max() < $collegeSlots->min())) {
                continue;
            }

            $discipline = $this->pickDiscipline($teacher->id, $group, $date, $versionId);
            $lessonTypeId = $discipline ? $budget->lessonTypeId($versionId, $group, $discipline->id, $date) : null;
            if (! $discipline || ! $lessonTypeId) {
                continue;
            }
            if (! $needsTrim && ! $budget->canAdd($versionId, $group, $discipline->id, $teacher, $date)) {
                continue;
            }

            ScheduleLesson::create([
                'version_id' => $versionId,
                'date' => $dateStr,
                'lesson_number' => $slot,
                'shift' => $group->shift,
                'group_id' => $group->id,
                'discipline_id' => $discipline->id,
                'lesson_type_id' => $lessonTypeId,
                'teacher_id' => $teacher->id,
                'room_id' => null,
                'building_id' => null,
                'is_distance' => true,
                'is_auto_generated' => true,
                'status' => 'draft',
            ]);
            if ($needsTrim) {
                $enforcer->trimWeek($group, $dateStr, $versionId);
            }

            return true;
        }

        return false;
    }

    /**
     * Дисциплина преподавателя у группы в текущем семестре (обычная, не физкультура/практика/экзамен)
     * с наибольшим числом запланированных часов.
     */
    private function pickDiscipline(int $teacherId, Group $group, Carbon $date, int $versionId): ?CurriculumDiscipline
    {
        $semester = $group->getCurrentSemester($date);

        $tds = TeacherDisciplineSemester::with('teacherDiscipline.discipline')
            ->whereHas('teacherDiscipline', fn ($q) => $q->where('teacher_id', $teacherId)->where('group_id', $group->id))
            ->whereHas('curriculumSemester', fn ($q) => $q->where('semester_number', $semester))
            ->where('is_active', true)
            ->orderByDesc('planned_hours')
            ->get();

        foreach ($tds as $row) {
            $discipline = $row->teacherDiscipline?->discipline;
            if ($discipline && $discipline->is_schedulable && ! in_array($discipline->category, ['pe', 'practice', 'exam'], true) && ! $discipline->isExamCategory()
                && app(ScheduleBudgetService::class)->remainingGroup($versionId, $group, $discipline->id, $date) >= 2
                && app(ScheduleBudgetService::class)->remainingTeacher($versionId, $group, $discipline->id, Teacher::findOrFail($teacherId), $date) >= 2) {
                return $discipline;
            }
        }

        return null;
    }

    private function freeRoom(int $buildingId, string $date, int $slot, int $versionId): ?int
    {
        $busy = ScheduleLesson::where('version_id', $versionId)->whereDate('date', $date)
            ->where('lesson_number', $slot)->where('status', '!=', 'cancelled')->whereNotNull('room_id')->pluck('room_id')->all();
        $busy = array_merge($busy, PublishedScheduleBusy::roomIds($date, $slot, $versionId));

        return Room::where('building_id', $buildingId)->where('is_active', true)
            ->whereNotIn('id', $busy)
            ->whereHas('roomType', fn ($q) => $q->where('name', 'not like', '%Спорт%'))
            ->orderBy('sort_order')
            ->value('id');
    }

    /**
     * Пара — последняя очная в дне группы (после неё только «д/о» или ничего): весь слот
     * группы (с подгруппами) переводится в «д/о». Не для физкультуры/практики/экзаменов.
     */
    private function convertTailToDistance(ScheduleLesson $lesson, int $versionId): bool
    {
        if (! $this->rules->isEnabled('distance_fallback')) {
            return false;
        }
        $groupDay = ScheduleLesson::with('discipline', 'lessonType')
            ->where('version_id', $versionId)
            ->where('group_id', $lesson->group_id)
            ->whereDate('date', $lesson->date)
            ->where('status', '!=', 'cancelled')
            ->get();
        $slot = (int) $lesson->lesson_number;
        if ($groupDay->contains(fn ($l) => (int) $l->lesson_number > $slot && ! $l->is_distance)) {
            return false;
        }
        $unit = $groupDay->filter(fn ($l) => (int) $l->lesson_number === $slot);
        foreach ($unit as $l) {
            if ($l->is_pinned || (! $l->teacher_id && ! $l->room_id)
                || in_array($l->discipline?->category, ['pe', 'practice', 'exam'], true)
                || in_array($l->lessonType?->code, ['exam', 'test', 'diff_test', 'edu_practice', 'prod_practice'], true)) {
                return false;
            }
        }
        foreach ($unit as $l) {
            $l->update(['is_distance' => true, 'room_id' => null, 'building_id' => null]);
        }

        return true;
    }

    /**
     * Весь день группы → «д/о», если в нём нет физкультуры/практики/экзаменов и у каждого
     * преподавателя этого дня нет других очных пар в этот день (иначе он смешал бы режимы).
     */
    private function convertGroupDayToDistance(ScheduleLesson $lesson, int $versionId): bool
    {
        if (! $this->rules->isEnabled('distance_fallback')) {
            return false;
        }

        $groupDay = ScheduleLesson::with('discipline', 'lessonType')
            ->where('version_id', $versionId)
            ->where('group_id', $lesson->group_id)
            ->whereDate('date', $lesson->date)
            ->where('status', '!=', 'cancelled')
            ->get();

        foreach ($groupDay as $l) {
            if ($l->is_pinned || (! $l->teacher_id && ! $l->room_id)) {
                return false; // пара шаблона недели или служебная отметка практики/экзамена
            }
            if (in_array($l->discipline?->category, ['pe', 'practice', 'exam'], true)
                || in_array($l->lessonType?->code, ['exam', 'test', 'diff_test', 'edu_practice', 'prod_practice'], true)) {
                return false;
            }
        }

        $ids = $groupDay->pluck('id')->all();
        foreach ($groupDay->pluck('teacher_id')->filter()->unique() as $teacherId) {
            $otherCollege = ScheduleLesson::where('version_id', $versionId)
                ->where('teacher_id', $teacherId)
                ->whereDate('date', $lesson->date)
                ->where('status', '!=', 'cancelled')
                ->where('is_distance', false)
                ->whereNotIn('id', $ids)
                ->exists();
            if ($otherCollege) {
                return false;
            }
        }

        foreach ($groupDay as $l) {
            $l->update(['is_distance' => true, 'room_id' => null, 'building_id' => null]);
        }

        return true;
    }
}
