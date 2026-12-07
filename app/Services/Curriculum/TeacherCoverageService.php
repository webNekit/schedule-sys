<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Статистика «загружено / не хватает»: часы дисциплин учебного плана группы, на которые
 * назначен преподаватель, и часы без преподавателя. Назначение — в тех же таблицах, что и
 * учебный план (teacher_disciplines + teacher_discipline_semesters), поэтому преподаватель
 * сразу виден в учебном плане, генераторе и подсказках ручной правки расписания.
 */
class TeacherCoverageService
{
    /** Полугодие: текущее (semester) или оба полугодия текущего курса (year). */
    public const SCOPES = ['semester', 'year'];

    /**
     * Специальности → группы с часами (загружено / не хватает) и дисциплинами без преподавателя.
     *
     * @return array<int, array{id: int, code: string, name: string, department: string, assigned: int, missing: int, groups: array<int, array<string, mixed>>}>
     */
    public function overview(string $scope = 'semester', ?int $departmentId = null, ?Carbon $date = null): array
    {
        $date ??= Carbon::now();
        $groups = Group::with(['specialty.department'])
            ->where('is_active', true)
            ->when($departmentId, fn ($q) => $q->whereHas('specialty', fn ($s) => $s->where('department_id', $departmentId)))
            ->orderBy('name')
            ->get();

        $plansByGroup = $this->plansByGroup($groups, $date);
        $planIds = collect($plansByGroup)->flatten()->unique()->values();

        $disciplines = CurriculumDiscipline::with('semesters')
            ->whereIn('curriculum_plan_id', $planIds)
            ->orderBy('sort_order')
            ->get()
            ->groupBy('curriculum_plan_id');

        // Все назначения преподавателей на семестры этих планов — одним запросом.
        $semesterIds = $disciplines->flatten()->flatMap(fn ($d) => $d->semesters->pluck('id'));
        $assignments = TeacherDisciplineSemester::with('teacherDiscipline.teacher')
            ->whereIn('curriculum_semester_id', $semesterIds)
            ->where('is_active', true)
            ->get()
            ->groupBy('curriculum_semester_id');

        $specialties = [];
        foreach ($groups as $group) {
            $semesters = $this->scopeSemesters($group, $scope, $date);
            $row = ['id' => $group->id, 'name' => $group->name, 'course' => (int) $group->current_course, 'semesters' => $semesters,
                'assigned' => 0, 'missing' => 0, 'missingDisciplines' => [], 'total' => 0];

            foreach ($plansByGroup[$group->id] ?? [] as $planId) {
                foreach ($disciplines[$planId] ?? [] as $discipline) {
                    if (! $this->needsTeacher($discipline)) {
                        continue;
                    }
                    foreach ($discipline->semesters as $semester) {
                        if (! in_array((int) $semester->semester_number, $semesters, true) || (int) $semester->hours_total <= 0) {
                            continue;
                        }
                        $teachers = $this->teachersFor($assignments[$semester->id] ?? collect(), $group->id);
                        $hours = (int) $semester->hours_total;
                        $row['total'] += $hours;
                        if ($teachers->isNotEmpty()) {
                            $row['assigned'] += $hours;

                            continue;
                        }
                        $row['missing'] += $hours;
                        $key = $group->id.'_'.$discipline->id;
                        $row['missingDisciplines'][$key] ??= [
                            'key' => $key,
                            'discipline_id' => $discipline->id,
                            'plan_id' => $discipline->curriculum_plan_id,
                            'name' => $discipline->display_name,
                            'code' => $discipline->code,
                            'category' => $discipline->category,
                            'hours' => 0,
                            'semesters' => [],
                        ];
                        $row['missingDisciplines'][$key]['hours'] += $hours;
                        $row['missingDisciplines'][$key]['semesters'][] = (int) $semester->semester_number;
                    }
                }
            }
            $row['missingDisciplines'] = array_values($row['missingDisciplines']);
            $row['hasPlan'] = ! empty($plansByGroup[$group->id]);

            $specialty = $group->specialty;
            $sid = (int) ($specialty?->id ?? 0);
            $specialties[$sid] ??= [
                'id' => $sid,
                'code' => (string) ($specialty?->code ?? ''),
                'name' => (string) ($specialty?->name ?? 'Без специальности'),
                'short' => (string) ($specialty?->short_name ?? ''),
                'department' => (string) ($specialty?->department?->name ?? ''),
                'assigned' => 0, 'missing' => 0, 'total' => 0, 'missingCount' => 0, 'groups' => [],
            ];
            $specialties[$sid]['assigned'] += $row['assigned'];
            $specialties[$sid]['missing'] += $row['missing'];
            $specialties[$sid]['total'] += $row['total'];
            $specialties[$sid]['missingCount'] += count($row['missingDisciplines']);
            $specialties[$sid]['groups'][] = $row;
        }

        // Сначала — где больше всего не хватает.
        $specialties = array_values($specialties);
        usort($specialties, fn ($a, $b) => [$b['missing'], $a['name']] <=> [$a['missing'], $b['name']]);
        foreach ($specialties as &$specialty) {
            usort($specialty['groups'], fn ($a, $b) => [$b['missing'], $a['name']] <=> [$a['missing'], $b['name']]);
        }

        return $specialties;
    }

    /**
     * Преподаватели для выбора: сначала те, кто ведёт дисциплину с тем же названием в других
     * группах (с названиями групп), затем все активные.
     *
     * @return array<int, array{id: string, label: string, search: string}>
     */
    public function teacherOptions(CurriculumDiscipline $discipline): array
    {
        // Кто ведёт дисциплину с тем же названием в других группах — и у каких именно.
        $sameName = TeacherDiscipline::with('group')
            ->whereHas('discipline', fn ($q) => $q->where('name', $discipline->name))
            ->get()
            ->groupBy('teacher_id')
            ->map(fn ($rows) => $rows->map(fn ($td) => $td->group?->name)->filter()->unique()->sort()->values()->all());

        return Teacher::with('department')->where('is_active', true)->orderBy('last_name')->orderBy('first_name')->get()
            ->sortBy(fn (Teacher $t) => $sameName->has($t->id) ? 0 : 1, SORT_REGULAR, false)
            ->values()
            ->map(function (Teacher $t) use ($sameName) {
                $name = $t->short_name ?: trim($t->last_name.' '.$t->first_name);
                $label = $name.($t->department?->short_name ? ' · '.$t->department->short_name : '');
                if ($sameName->has($t->id)) {
                    $groups = $sameName[$t->id];
                    $label = '★ '.$label.' — ведёт эту дисциплину '.($groups ? 'у '.implode(', ', $groups) : 'в других группах');
                }

                return [
                    'id' => (string) $t->id,
                    'label' => $label,
                    'search' => mb_strtolower(trim(($t->full_name ?: $t->last_name.' '.$t->first_name.' '.$t->middle_name).' '.$name)),
                ];
            })
            ->all();
    }

    /**
     * Назначает преподавателя на дисциплину группы — на все полугодия текущего курса, где у
     * группы по этой дисциплине ещё нет преподавателя. Возвращает номера полугодий.
     *
     * @return array<int, int>
     */
    public function assign(Group $group, CurriculumDiscipline $discipline, Teacher $teacher, ?Carbon $date = null): array
    {
        $date ??= Carbon::now();
        $semesterNumbers = $this->scopeSemesters($group, 'year', $date);
        $yearId = $discipline->curriculumPlan?->academic_year_id
            ?? AcademicYear::where('is_current', true)->value('id');

        return DB::transaction(function () use ($group, $discipline, $teacher, $semesterNumbers, $yearId): array {
            $semesters = CurriculumSemester::where('discipline_id', $discipline->id)
                ->whereIn('semester_number', $semesterNumbers)
                ->where('hours_total', '>', 0)
                ->orderBy('semester_number')
                ->get();

            $hasPrimary = TeacherDiscipline::where('discipline_id', $discipline->id)->where('group_id', $group->id)->exists();
            $teacherDiscipline = TeacherDiscipline::firstOrCreate([
                'teacher_id' => $teacher->id,
                'discipline_id' => $discipline->id,
                'group_id' => $group->id,
                'academic_year_id' => $yearId,
            ], [
                'planned_hours' => 0,
                'is_primary' => ! $hasPrimary,
            ]);

            $done = [];
            foreach ($semesters as $semester) {
                $existing = TeacherDisciplineSemester::where('curriculum_semester_id', $semester->id)
                    ->where('is_active', true)
                    ->with('teacherDiscipline')
                    ->get();
                if ($this->teachersFor($existing, $group->id)->isNotEmpty()) {
                    continue;
                }
                TeacherDisciplineSemester::updateOrCreate([
                    'teacher_discipline_id' => $teacherDiscipline->id,
                    'curriculum_semester_id' => $semester->id,
                ], [
                    'group_id' => $group->id,
                    'planned_hours' => (int) $semester->hours_total,
                    'is_active' => true,
                    'sort_order' => (int) $existing->max('sort_order') + 1,
                ]);
                $done[] = (int) $semester->semester_number;
            }

            $teacherDiscipline->update(['planned_hours' => (int) $teacherDiscipline->semesters()->sum('planned_hours')]);

            return $done;
        });
    }

    /** Дисциплина, которой нужен преподаватель в учебном плане (не ПМ-заголовок, не практика/экзамен). */
    public function needsTeacher(CurriculumDiscipline $discipline): bool
    {
        return $discipline->is_schedulable
            && ! $discipline->isSectionHeader()
            && ! $discipline->isExamCategory()
            && ! in_array($discipline->category, ['practice', 'exam'], true);
    }

    /**
     * Номера семестров группы для статистики.
     *
     * @return array<int, int>
     */
    public function scopeSemesters(Group $group, string $scope, Carbon $date): array
    {
        $current = $group->getCurrentSemester($date);
        if ($scope !== 'year') {
            return [$current];
        }
        $course = (int) $group->current_course;

        return [$course * 2 - 1, $course * 2];
    }

    /**
     * Преподаватели семестра дисциплины для группы: назначения с этой группой или общие (без группы) —
     * так же, как их берёт генератор.
     *
     * @param  Collection<int, TeacherDisciplineSemester>  $assignments
     * @return Collection<int, TeacherDisciplineSemester>
     */
    private function teachersFor(Collection $assignments, int $groupId): Collection
    {
        return $assignments->filter(function (TeacherDisciplineSemester $a) use ($groupId) {
            $td = $a->teacherDiscipline;

            return $td && $td->teacher_id && ($td->group_id === null || (int) $td->group_id === $groupId);
        });
    }

    /**
     * Планы групп: активные привязки текущего учебного года (иначе — любые активные привязки).
     *
     * @param  Collection<int, Group>  $groups
     * @return array<int, array<int, int>>
     */
    private function plansByGroup(Collection $groups, Carbon $date): array
    {
        $yearId = AcademicYear::where('date_start', '<=', $date->toDateString())->where('date_end', '>=', $date->toDateString())->value('id')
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
