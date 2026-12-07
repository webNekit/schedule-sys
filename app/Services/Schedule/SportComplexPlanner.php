<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\Room;
use App\Models\SportComplexSlot;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Автоматически назначает группам день выезда в спорткомплекс.
 *
 * Пары выезда зависят от смены (правило sport_complex_day: shift1_pairs / shift2_pairs).
 * День недели выбирается так, чтобы у каждого преподавателя физкультуры на один и тот же
 * день и пары приходилось не больше max_groups_per_teacher_slot групп (они чередуются по
 * неделям — физкультура идёт по графику семестра), а спорткомплекс был загружен равномерно.
 * Результат пишется в «Расписание спорткомплекса» (sport_complex_schedule), где его можно
 * поправить вручную.
 */
final class SportComplexPlanner
{
    public function __construct(private SchedulingRuleResolver $rules) {}

    /**
     * @return array{groups: int, slots: int, overloaded: array<int, string>, skipped: array<int, string>}
     */
    public function assign(?Carbon $date = null): array
    {
        $date ??= now();
        $this->rules->load();

        $maxPerTeacherSlot = max(1, $this->rules->intParam('sport_complex_day', 'max_groups_per_teacher_slot', 2));

        /** @var array<int, array<string, int>> $teacherLoad [teacherId][weekday-block] => groups */
        $teacherLoad = [];
        /** @var array<string, int> $dayLoad [weekday-block] => groups */
        $dayLoad = [];
        $plan = [];
        $overloaded = [];
        $skipped = [];

        $groups = Group::where('is_active', true)->orderBy('name')->get();

        foreach ($groups as $group) {
            $pe = $this->findPEDiscipline($group, $date);
            if (! $pe) {
                continue;
            }

            // У основного корпуса группы есть свой спортзал (например, Титова для 1 курса) —
            // физкультура там, в спорткомплекс группа не едет.
            if ($this->primaryBuildingHasGym($group)) {
                continue;
            }

            $pairs = array_values(array_map('intval', $group->shift === 1
                ? $this->rules->arrayParam('sport_complex_day', 'shift1_pairs', [1, 2], $group)
                : $this->rules->arrayParam('sport_complex_day', 'shift2_pairs', [3, 4], $group)));
            if (empty($pairs)) {
                continue;
            }

            // Учебные дни и пары — как у генератора: из «Настроек системы» по курсу,
            // а если для курса не заданы — рабочие дни курса и пары по смене.
            $hasCourseSettings = ! empty($group->getAllowedLessonNumbers());
            $workingDays = $group->getWorkingDays();
            $shiftSlots = $group->shift === 1
                ? $this->rules->arrayParam('default_slots', 'shift1', [1, 2, 3, 4, 5], $group)
                : $this->rules->arrayParam('default_slots', 'shift2', [3, 4, 5, 6, 7], $group);

            $weekdays = [];
            foreach ($this->rules->sportWeekdays($group) as $weekday) {
                $allowed = $hasCourseSettings
                    ? $group->getAllowedLessonNumbersForDay($weekday)
                    : (in_array($weekday, array_map('intval', $workingDays), true) ? array_map('intval', $shiftSlots) : []);
                if (! empty($allowed) && empty(array_diff($pairs, $allowed))) {
                    $weekdays[] = $weekday;
                }
            }
            if (empty($weekdays)) {
                $skipped[] = "{$group->name}: нет учебного дня с парами ".implode(', ', $pairs);

                continue;
            }

            $teacherId = TeacherDiscipline::where('discipline_id', $pe->id)
                ->where(fn ($q) => $q->where('group_id', $group->id)->orWhereNull('group_id'))
                ->orderByDesc('is_primary')
                ->value('teacher_id');

            // Только дни, когда преподаватель физкультуры работает на этих парах
            // (рабочие дни и смена из карточки преподавателя).
            $teacher = $teacherId ? Teacher::find($teacherId) : null;
            if ($teacher) {
                $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY);
                $teacherWeekdays = array_values(array_filter($weekdays, function (int $weekday) use ($teacher, $pairs, $weekStart) {
                    $day = $weekStart->copy()->addDays($weekday - 1);

                    return collect($pairs)->every(fn (int $pair) => $teacher->isAvailableOn($day, $pair));
                }));
                if (empty($teacherWeekdays)) {
                    $skipped[] = "{$group->name}: преподаватель физкультуры {$teacher->last_name} не работает в дни/пары выезда группы (".implode(', ', $pairs).' пары)';

                    continue;
                }
                $weekdays = $teacherWeekdays;
            }
            $block = implode('-', $pairs);

            $best = null;
            $bestKey = null;
            foreach ($weekdays as $weekday) {
                $slotKey = $weekday.'-'.$block;
                $candidateKey = [
                    $teacherId ? ($teacherLoad[$teacherId][$slotKey] ?? 0) : 0,
                    $dayLoad[$slotKey] ?? 0,
                    $weekday,
                ];
                if ($bestKey === null || $candidateKey < $bestKey) {
                    $bestKey = $candidateKey;
                    $best = $weekday;
                }
            }

            $slotKey = $best.'-'.$block;
            if ($teacherId) {
                $teacherLoad[$teacherId][$slotKey] = ($teacherLoad[$teacherId][$slotKey] ?? 0) + 1;
                if ($teacherLoad[$teacherId][$slotKey] > $maxPerTeacherSlot) {
                    $overloaded[] = "{$group->name}: у преподавателя физкультуры уже {$maxPerTeacherSlot} группы на этот день и пары";
                }
            }
            $dayLoad[$slotKey] = ($dayLoad[$slotKey] ?? 0) + 1;

            foreach ($pairs as $pair) {
                $plan[] = ['weekday' => $best, 'lesson_number' => $pair, 'group_id' => $group->id];
            }
        }

        DB::transaction(function () use ($plan) {
            SportComplexSlot::query()->delete();
            $now = now();
            foreach ($plan as $row) {
                SportComplexSlot::insert($row + ['created_at' => $now, 'updated_at' => $now]);
            }
        });

        return [
            'groups' => count(array_unique(array_column($plan, 'group_id'))),
            'slots' => count($plan),
            'overloaded' => $overloaded,
            'skipped' => $skipped,
        ];
    }

    private function primaryBuildingHasGym(Group $group): bool
    {
        $buildingId = GroupBuilding::where('group_id', $group->id)->orderByDesc('is_primary')->value('building_id');
        if (! $buildingId) {
            return false;
        }

        return Room::where('building_id', $buildingId)
            ->where('is_active', true)
            ->whereHas('roomType', fn ($q) => $q->where('name', 'like', '%Спорт%')->where('is_sport_complex', false))
            ->exists();
    }

    private function findPEDiscipline(Group $group, Carbon $date): ?CurriculumDiscipline
    {
        $semester = $group->getCurrentSemester($date);

        return CurriculumDiscipline::whereHas('curriculumPlan.groupAssignments', fn ($q) => $q->where('group_id', $group->id))
            ->whereHas('semesters', fn ($q) => $q->where('semester_number', $semester))
            ->where('category', 'pe')
            ->where('is_schedulable', true)
            ->first();
    }
}
