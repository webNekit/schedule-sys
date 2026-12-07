<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Models\HoursTracking;
use App\Models\TeacherDiscipline;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Выполнение учебного плана по ходу семестра (только опубликованные расписания):
 * по каждой дисциплине группы — план на семестр (аудиторные часы), проведено к дате,
 * сколько должно быть по равномерному графику, отставание / опережение, поставлено
 * в опубликованных расписаниях всего и сколько пар в неделю нужно на оставшиеся недели.
 */
class CurriculumProgressService
{
    /** Отставание / опережение заметно от 2 пар (4 ч). */
    public const TOLERANCE_HOURS = 4;

    /** Больше 4 пар в неделю по одной дисциплине — не успеть. */
    public const MAX_PAIRS_PER_WEEK = 4;

    public function __construct(private TeacherCoverageService $coverage) {}

    /**
     * @return array{period: array<string, mixed>, specialties: array<int, array<string, mixed>>}
     */
    public function overview(?int $departmentId = null, ?Carbon $date = null, ?Carbon $from = null): array
    {
        $date ??= Carbon::today();
        $groups = Group::with('specialty.department')->where('is_active', true)
            ->when($departmentId, fn ($q) => $q->whereHas('specialty', fn ($s) => $s->where('department_id', $departmentId)))
            ->orderBy('name')->get();

        $period = $this->period($date);
        // По умолчанию учитываем записи с начала полугодия без расчётных допущений.
        $period['from'] = $period['start'] ? ($from?->copy()->startOfDay()->max($period['start'])->min($period['end']) ?? $period['start']->copy()) : null;
        $period['assumedShare'] = 0.0;
        $plans = $this->plansByGroup($groups, $date);
        $disciplines = CurriculumDiscipline::with('semesters')->whereIn('curriculum_plan_id', collect($plans)->flatten()->unique())
            ->orderBy('sort_order')->get()->groupBy('curriculum_plan_id');

        // Единый учёт: проведённые к дате и все учтённые часы семестра.
        $counts = [];
        if ($period['start']) {
            $yearId = AcademicYear::whereDate('date_start', '<=', $date->toDateString())
                ->whereDate('date_end', '>=', $date->toDateString())->value('id')
                ?? AcademicYear::where('is_current', true)->value('id');
            $entries = HoursTracking::where('is_cancelled', false)->where('counts_for_group', true)
                ->whereIn('group_id', $groups->pluck('id'))
                ->where('academic_year_id', $yearId)
                ->whereDate('date', '>=', $period['from']->toDateString())
                ->whereDate('date', '<=', $period['end']->toDateString())
                ->get(['group_id', 'discipline_id', 'date', 'hours_conducted']);
            foreach ($entries as $entry) {
                $key = $entry->group_id.'|'.$entry->discipline_id;
                $counts[$key]['all'] = ($counts[$key]['all'] ?? 0) + (float) $entry->hours_conducted;
                if ($entry->date->lte($date)) {
                    $counts[$key]['done'] = ($counts[$key]['done'] ?? 0) + (float) $entry->hours_conducted;
                }
            }
        }

        // Преподаватели дисциплин групп — для ссылок на их карточки.
        $teachersOf = [];
        foreach (TeacherDiscipline::with('teacher:id,last_name,first_name,middle_name,short_name')
            ->whereIn('group_id', $groups->pluck('id'))->get(['teacher_id', 'discipline_id', 'group_id']) as $td) {
            if ($td->teacher) {
                $teachersOf[$td->group_id.'|'.$td->discipline_id][$td->teacher_id] = ['id' => $td->teacher_id, 'name' => $td->teacher->short_name ?: $td->teacher->last_name];
            }
        }

        $specialties = [];
        foreach ($groups as $group) {
            $semester = $group->getCurrentSemester($date);
            $rows = [];
            foreach ($plans[$group->id] ?? [] as $planId) {
                foreach ($disciplines[$planId] ?? [] as $discipline) {
                    if (! $this->coverage->needsTeacher($discipline)) {
                        continue;
                    }
                    $sem = $discipline->semesters->firstWhere('semester_number', $semester);
                    if (! $sem) {
                        continue;
                    }
                    $plan = (int) ($sem->hours_lecture + $sem->hours_practice + $sem->hours_lab) ?: (int) $sem->hours_total;
                    if ($plan <= 0) {
                        continue;
                    }
                    $key = $group->id.'|'.$discipline->id;
                    $rows[] = $this->row($discipline, $plan, (int) ($counts[$key]['done'] ?? 0), (int) ($counts[$key]['all'] ?? 0), $period)
                        + ['teachers' => array_values($teachersOf[$key] ?? [])];
                }
            }
            usort($rows, fn ($a, $b) => [$a['diff'], $a['name']] <=> [$b['diff'], $b['name']]);

            $row = [
                'id' => $group->id, 'name' => $group->name, 'course' => (int) $group->current_course, 'semester' => $semester,
                'plan' => array_sum(array_column($rows, 'plan')), 'done' => array_sum(array_column($rows, 'done')),
                'expected' => array_sum(array_column($rows, 'expected')), 'scheduled' => array_sum(array_column($rows, 'scheduled')),
                'behind' => count(array_filter($rows, fn ($r) => $r['status'] === 'behind')),
                'risk' => count(array_filter($rows, fn ($r) => $r['risk'])),
                'disciplines' => $rows, 'hasPlan' => ! empty($plans[$group->id]),
            ];

            $specialty = $group->specialty;
            $sid = (int) ($specialty?->id ?? 0);
            $specialties[$sid] ??= [
                'id' => $sid, 'code' => (string) ($specialty?->code ?? ''), 'name' => (string) ($specialty?->name ?? 'Без специальности'),
                'department' => (string) ($specialty?->department?->name ?? ''),
                'plan' => 0, 'done' => 0, 'expected' => 0, 'behind' => 0, 'risk' => 0, 'groups' => [],
            ];
            foreach (['plan', 'done', 'expected', 'behind', 'risk'] as $field) {
                $specialties[$sid][$field] += $row[$field];
            }
            $specialties[$sid]['groups'][] = $row;
        }

        $specialties = array_values($specialties);
        usort($specialties, fn ($a, $b) => [$b['behind'] + $b['risk'], $a['name']] <=> [$a['behind'] + $a['risk'], $b['name']]);
        foreach ($specialties as &$specialty) {
            usort($specialty['groups'], fn ($a, $b) => [$b['behind'] + $b['risk'], $a['name']] <=> [$a['behind'] + $a['risk'], $b['name']]);
        }

        return ['period' => $period, 'specialties' => $specialties];
    }

    /**
     * Полугодие даты: начало, конец, доля прошедшего времени, оставшиеся недели.
     *
     * @return array{start: ?Carbon, end: ?Carbon, progress: float, weeksLeft: int, weeksTotal: int, label: string}
     */
    public function period(Carbon $date): array
    {
        $year = AcademicYear::whereDate('date_start', '<=', $date->toDateString())->whereDate('date_end', '>=', $date->toDateString())->first()
            ?? AcademicYear::where('is_current', true)->first();
        if (! $year) {
            return ['start' => null, 'end' => null, 'progress' => 1.0, 'weeksLeft' => 0, 'weeksTotal' => 0, 'label' => ''];
        }
        $secondStart = $year->second_semester_start ? Carbon::parse($year->second_semester_start) : null;
        $isSecond = $secondStart && $date->gte($secondStart);
        $start = Carbon::parse($isSecond ? $year->second_semester_start : ($year->first_semester_start ?? $year->date_start))->startOfDay();
        $end = Carbon::parse($isSecond ? ($year->second_semester_end ?? $year->date_end) : ($year->first_semester_end ?? $year->date_end))->startOfDay();
        if ($end->lte($start)) {
            return ['start' => $start, 'end' => $end, 'progress' => 1.0, 'weeksLeft' => 0, 'weeksTotal' => 0, 'label' => ''];
        }
        $total = $start->diffInDays($end) + 1;
        $elapsed = min($total, max(0, $start->diffInDays($date, false) + 1));
        $weeksLeft = $date->lt($end) ? (int) ceil($date->diffInDays($end) / 7) : 0;

        return [
            'start' => $start, 'end' => $end, 'progress' => round($elapsed / $total, 4), 'weeksLeft' => $weeksLeft,
            'weeksTotal' => (int) ceil($total / 7),
            'label' => ($isSecond ? '2-е' : '1-е').' полугодие: '.$start->format('d.m.Y').' – '.$end->format('d.m.Y'),
        ];
    }

    /**
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    private function row(CurriculumDiscipline $discipline, int $plan, int $done, int $scheduled, array $period): array
    {
        $expected = (int) round($plan * $period['progress']);
        $diff = $done - $expected;
        $left = max(0, $plan - $scheduled);
        $needPerWeek = $period['weeksLeft'] > 0 ? round($left / 2 / $period['weeksLeft'], 1) : ($left > 0 ? INF : 0.0);

        return [
            'id' => $discipline->id,
            'plan_id' => $discipline->curriculum_plan_id,
            'name' => $discipline->display_name,
            'code' => $discipline->code,
            'plan' => $plan,
            'done' => $done,
            'expected' => $expected,
            'scheduled' => $scheduled,
            'diff' => $diff,
            'left' => $left,
            'needPerWeek' => is_infinite($needPerWeek) ? null : $needPerWeek,
            'status' => $diff <= -self::TOLERANCE_HOURS ? 'behind' : ($diff >= self::TOLERANCE_HOURS ? 'ahead' : 'ok'),
            // Не успеть: нужно больше 4 пар в неделю или семестр кончился, а часы остались.
            'risk' => $left > 0 && (is_infinite($needPerWeek) || $needPerWeek > self::MAX_PAIRS_PER_WEEK),
        ];
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return array<int, array<int, int>>
     */
    private function plansByGroup(Collection $groups, Carbon $date): array
    {
        $yearId = AcademicYear::whereDate('date_start', '<=', $date->toDateString())->whereDate('date_end', '>=', $date->toDateString())->value('id')
            ?? AcademicYear::where('is_current', true)->value('id');
        $rows = GroupCurriculumAssignment::whereIn('group_id', $groups->pluck('id'))->where('is_active', true)->get();
        $result = [];
        foreach ($rows->groupBy('group_id') as $groupId => $groupRows) {
            $current = $groupRows->where('academic_year_id', $yearId);
            $result[(int) $groupId] = ($current->isNotEmpty() ? $current : $groupRows)->pluck('curriculum_plan_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        return $result;
    }
}
