<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherPosition;
use App\Support\WorkloadGroupCipher;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

class CollegeWorkloadImportService
{
    /**
     * @return array{
     *     rows: int,
     *     assigned: int,
     *     created_teachers: int,
     *     unmatched_groups: array<string, int>,
     *     no_plan: array<string, int>,
     *     unmatched_disciplines: list<array{group: string, subject: string}>,
     *     skipped_no_teacher: int,
     *     skipped_zero_hours: int,
     *     skipped_existing: int
     * }
     */
    public function import(string $filePath, bool $dryRun = false, bool $onlyGroupPlans = true, bool $practicesOnly = false): array
    {
        return $this->importParsed($this->parseWorkbook($filePath), $dryRun, $onlyGroupPlans, $practicesOnly);
    }

    /**
     * @param  list<array{subject: string, group: string, teacher: string, hours_i: int, hours_ii: int}>  $parsed
     * @return array{
     *     rows: int,
     *     assigned: int,
     *     created_teachers: int,
     *     unmatched_groups: array<string, int>,
     *     no_plan: array<string, int>,
     *     unmatched_disciplines: list<array{group: string, subject: string}>,
     *     skipped_no_teacher: int,
     *     skipped_zero_hours: int,
     *     skipped_existing: int
     * }
     */
    public function importParsed(array $parsed, bool $dryRun = false, bool $onlyGroupPlans = true, bool $practicesOnly = false): array
    {
        if ($practicesOnly) {
            $parsed = array_values(array_filter(
                $parsed,
                fn (array $row): bool => preg_match('/^(?:УП|ПП)\b|практик/iu', $row['subject']) === 1,
            ));
        }
        $year = AcademicYear::query()->where('is_current', true)->first()
            ?? AcademicYear::query()->orderByDesc('year_start')->first();
        $yearId = $year?->id;
        $groupsByName = Group::query()->where('academic_year_id', $yearId)->get()->keyBy('name')->all();
        $resolved = $this->resolveGroups(array_unique(array_column($parsed, 'group')), $groupsByName);

        $unmatchedGroups = [];
        $noPlan = [];
        $unmatchedDisciplines = [];
        $skippedNoTeacher = 0;
        $skippedZeroHours = 0;
        $createdTeachers = 0;

        /** @var array<string, array{group: Group, plan: CurriculumPlan, discipline: CurriculumDiscipline, teacher: Teacher, hours_i: int, hours_ii: int}> $bucket */
        $bucket = [];

        $matched = [];
        $blocked = [];
        foreach ($parsed as $row) {
            if ($row['hours_i'] === 0 && $row['hours_ii'] === 0) {
                $skippedZeroHours++;

                continue;
            }

            $group = $resolved[$row['group']];
            if ($group === null) {
                $unmatchedGroups[$row['group']] = ($unmatchedGroups[$row['group']] ?? 0) + 1;

                continue;
            }

            $plan = $this->planForGroup($group, $yearId, $onlyGroupPlans);
            if ($plan === null) {
                $noPlan[$group->name] = ($noPlan[$group->name] ?? 0) + 1;

                continue;
            }

            $discipline = null;
            if (! empty($row['discipline_id'])) {
                $discipline = $this->disciplineOnPlan($plan, (int) $row['discipline_id'], $group->current_course);
            }
            $discipline ??= $this->findDisciplineInPlan($plan, $row['subject'], $group->current_course);
            if ($discipline === null) {
                $unmatchedDisciplines[] = ['group' => $group->name, 'subject' => $row['subject']];

                continue;
            }

            if ($practicesOnly) {
                $row['teacher'] = $this->cleanTeacherName($row['teacher']);
            }
            if ($row['teacher'] === '') {
                $skippedNoTeacher++;

                continue;
            }

            $pair = $group->id.'|'.$discipline->id;
            $semesters = $discipline->semesters->where('course_number', $group->current_course);
            foreach ([1 => 'hours_i', 2 => 'hours_ii'] as $term => $field) {
                if ($row[$field] > 0 && $semesters->filter(fn ($s) => $this->termNumber($s) === $term)->count() !== 1) {
                    $unmatchedDisciplines[] = ['group' => $group->name,
                        'subject' => $row['subject']." (проверьте курс {$group->current_course}, полугодие {$term})"];
                    if ($practicesOnly) {
                        $row[$field] = 0;
                    } else {
                        $blocked[$pair] = true;
                    }
                }
            }
            if ($practicesOnly && $row['hours_i'] === 0 && $row['hours_ii'] === 0) {
                continue;
            }
            $matched[] = [$pair, $row, $group, $plan, $discipline];
        }

        // Нельзя заменять прежнюю нагрузку частичным списком преподавателей.
        foreach ($matched as [$pair, $row, $group, $plan, $discipline]) {
            if (isset($blocked[$pair])) {
                continue;
            }
            $teacher = $this->findTeacher($row['teacher']);
            if ($teacher === null) {
                if ($dryRun) {
                    $teacher = new Teacher(['full_name' => $row['teacher']]);
                    $teacher->id = 0;
                } else {
                    $teacher = $this->createTeacher($row['teacher'], $group->department_id);
                    $createdTeachers++;
                }
            }

            $key = $group->id.'|'.$discipline->id.'|'.mb_strtolower($teacher->id > 0 ? (string) $teacher->id : $row['teacher']);
            if (! isset($bucket[$key])) {
                $bucket[$key] = [
                    'group' => $group,
                    'plan' => $plan,
                    'discipline' => $discipline,
                    'teacher' => $teacher,
                    'hours_i' => 0,
                    'hours_ii' => 0,
                ];
            }
            $bucket[$key]['hours_i'] += $row['hours_i'];
            $bucket[$key]['hours_ii'] += $row['hours_ii'];
        }

        $assigned = 0;
        $skippedExisting = 0;
        $current = $this->currentAssignments($yearId);
        $pending = [];
        foreach ($bucket as $item) {
            if ($item['teacher']->id === 0) {
                if ($dryRun) {
                    $pending[] = $item;
                }

                continue;
            }
            $key = $item['teacher']->id.'|'.$item['discipline']->id.'|'.$item['group']->id;
            if ($this->assignmentAlreadyCurrent($item, $current[$key] ?? null, $practicesOnly)) {
                $skippedExisting++;

                continue;
            }
            $pending[] = $item;
        }
        if (! $dryRun) {
            DB::transaction(function () use ($pending, $yearId, $practicesOnly, &$assigned): void {
                foreach ($pending as $item) {
                    $this->writeAssignment($item, $yearId, $practicesOnly);
                    $assigned++;
                }
            });
        } else {
            $assigned = count($pending);
        }

        $uniqueUnmatched = [];
        foreach ($unmatchedDisciplines as $item) {
            $uniqueUnmatched[$item['group'].'|'.$item['subject']] = $item;
        }

        return [
            'rows' => count($parsed),
            'assigned' => $assigned,
            'created_teachers' => $createdTeachers,
            'unmatched_groups' => $unmatchedGroups,
            'no_plan' => $noPlan,
            'unmatched_disciplines' => array_values($uniqueUnmatched),
            'skipped_no_teacher' => $skippedNoTeacher,
            'skipped_zero_hours' => $skippedZeroHours,
            'skipped_existing' => $skippedExisting,
        ];
    }

    /**
     * @param  list<array{subject: string, group: string, teacher: string, hours_i: int, hours_ii: int, discipline_id?: int|null}>  $parsed
     * @return list<array{group: ?string, discipline: ?string, discipline_id: ?int, teacher: ?string, plan: ?string, plan_id: ?int, plan_url: ?string, course: ?int, existing: ?string, existing_note: ?string, ready: bool, note: string}>
     */
    public function previewParsed(array $parsed): array
    {
        $year = AcademicYear::query()->where('is_current', true)->first()
            ?? AcademicYear::query()->orderByDesc('year_start')->first();
        $groupsByName = Group::query()->where('academic_year_id', $year?->id)->get()->keyBy('name')->all();
        $resolved = $this->resolveGroups(array_values(array_unique(array_column($parsed, 'group'))), $groupsByName);
        $plans = [];
        $disciplines = [];
        $teachers = [];
        $loads = $this->existingLoads($year?->id);
        $out = [];
        foreach ($parsed as $row) {
            $group = $resolved[$row['group']] ?? null;
            $teacherName = $this->cleanTeacherName($row['teacher']);
            $teacher = null;
            if ($teacherName !== '') {
                if (! array_key_exists($teacherName, $teachers)) {
                    $teachers[$teacherName] = $this->findTeacher($teacherName);
                }
                $teacher = $teachers[$teacherName];
            }
            $plan = null;
            $discipline = null;
            $note = '';
            if ($group === null) {
                $note = 'Группа не найдена';
            } else {
                $plan = $plans[$group->id] ??= $this->planForGroup($group, $year?->id, true);
                if ($plan === null) {
                    $note = 'У группы нет учебного плана';
                } else {
                    if (! empty($row['discipline_id'])) {
                        $discipline = $this->disciplineOnPlan($plan, (int) $row['discipline_id'], $group->current_course);
                    }
                    $discipline ??= $disciplines[$plan->id.'|'.$group->current_course.'|'.$row['subject']]
                        ??= $this->findDisciplineInPlan($plan, $row['subject'], $group->current_course);
                    if ($discipline === null) {
                        $note = 'Дисциплина не найдена в плане группы';
                    }
                }
            }
            if ($note === '' && $teacher === null) {
                $note = $teacherName === '' ? 'В строке нет преподавателя' : 'Преподаватель не найден';
            }
            if ($note === '' && $row['hours_i'] === 0 && $row['hours_ii'] === 0) {
                $note = 'В строке нет часов';
            }
            $existing = $this->existingLoadStatus($loads, $group, $discipline, $teacher, (int) $row['hours_i'], (int) $row['hours_ii']);
            $out[] = [
                'group' => $group?->name,
                'discipline' => $discipline ? trim(($discipline->code ? $discipline->code.' ' : '').$discipline->name) : null,
                'discipline_id' => $discipline?->id,
                'teacher' => $teacher?->full_name,
                'plan' => $plan ? ($plan->name !== '' ? $plan->name : 'Учебный план #'.$plan->id) : null,
                'plan_id' => $plan?->id,
                'plan_url' => $plan ? route('curriculum.show', $plan) : null,
                'course' => $group?->current_course,
                'existing' => $existing['status'],
                'existing_note' => $existing['note'],
                'ready' => $note === '',
                'note' => $note === '' ? 'Система узнала группу, дисциплину и преподавателя' : $note,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, list<TeacherDiscipline>>
     */
    private function existingLoads(?int $yearId): array
    {
        if ($yearId === null) {
            return [];
        }
        $loads = [];
        $rows = TeacherDiscipline::query()
            ->where('academic_year_id', $yearId)
            ->with(['teacher:id,full_name,last_name,first_name,middle_name', 'semesters.curriculumSemester'])
            ->get();
        foreach ($rows as $assignment) {
            $loads[$assignment->group_id.'|'.$assignment->discipline_id][] = $assignment;
        }

        return $loads;
    }

    /**
     * @param  array<string, list<TeacherDiscipline>>  $loads
     * @return array{status: ?string, note: ?string}
     */
    private function existingLoadStatus(array $loads, ?Group $group, ?CurriculumDiscipline $discipline, ?Teacher $teacher, int $hoursI, int $hoursIi): array
    {
        if ($group === null || $discipline === null) {
            return ['status' => null, 'note' => null];
        }
        $candidates = $loads[$group->id.'|'.$discipline->id] ?? [];
        $mine = null;
        $others = [];
        foreach ($candidates as $assignment) {
            if ($teacher !== null && (int) $assignment->teacher_id === (int) $teacher->id) {
                $mine = $assignment;

                continue;
            }
            $name = trim((string) ($assignment->teacher?->full_name ?: $assignment->teacher?->last_name));
            if ($name !== '') {
                $others[] = $name;
            }
        }
        $others = array_values(array_unique($others));
        if ($mine !== null) {
            [$currentI, $currentIi] = $this->assignedHours($mine, $discipline, $group);
            if ($currentI === $hoursI && $currentIi === $hoursIi) {
                return ['status' => 'same', 'note' => 'Такая нагрузка уже есть в системе'];
            }

            return ['status' => 'hours', 'note' => 'Нагрузка уже есть в системе, часы другие: I '.$currentI.', II '.$currentIi];
        }
        if ($teacher === null) {
            if ($others !== []) {
                return ['status' => 'other', 'note' => 'В системе эта дисциплина уже есть, ведёт: '.implode(', ', $others)];
            }

            return ['status' => 'none', 'note' => 'Такой нагрузки в системе нет'];
        }
        if ($others !== []) {
            return ['status' => 'other', 'note' => 'Такой нагрузки в системе нет. Сейчас ведёт: '.implode(', ', $others)];
        }

        return ['status' => 'none', 'note' => 'Такой нагрузки в системе нет'];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function assignedHours(TeacherDiscipline $assignment, CurriculumDiscipline $discipline, Group $group): array
    {
        $hours = [1 => 0, 2 => 0];
        $semesters = $discipline->semesters->where('course_number', $group->current_course)->keyBy('id');
        foreach ($assignment->semesters as $row) {
            if ($row->is_active === false) {
                continue;
            }
            $semester = $semesters[$row->curriculum_semester_id] ?? $row->curriculumSemester;
            if ($semester === null || (int) $semester->course_number !== (int) $group->current_course) {
                continue;
            }
            $hours[$this->termNumber($semester)] += (int) $row->planned_hours;
        }
        if ($assignment->semesters->isEmpty() && (int) $assignment->planned_hours > 0) {
            return [(int) $assignment->planned_hours, 0];
        }

        return [$hours[1], $hours[2]];
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public function planSubjects(int $planId, ?int $course, string $search = ''): array
    {
        $query = CurriculumDiscipline::query()
            ->where('curriculum_plan_id', $planId)
            ->orderBy('sort_order')
            ->orderBy('name');
        if ($course) {
            $query->whereHas('semesters', fn ($q) => $q->where('course_number', $course));
        }
        $search = mb_strtolower(trim($search));

        return $query->get(['id', 'code', 'name'])
            ->filter(function (CurriculumDiscipline $discipline) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                return str_contains(mb_strtolower((string) $discipline->name), $search)
                    || str_contains(mb_strtolower((string) $discipline->code), $search);
            })
            ->map(fn (CurriculumDiscipline $discipline) => [
                'id' => $discipline->id,
                'label' => trim(($discipline->code ? $discipline->code.' ' : '').$discipline->name),
            ])
            ->values()
            ->all();
    }

    private function disciplineOnPlan(CurriculumPlan $plan, int $disciplineId, ?int $course): ?CurriculumDiscipline
    {
        $query = CurriculumDiscipline::query()
            ->where('curriculum_plan_id', $plan->id)
            ->whereKey($disciplineId)
            ->with('semesters');
        if ($course) {
            $query->whereHas('semesters', fn ($q) => $q->where('course_number', $course));
        }

        return $query->first();
    }

    /**
     * @return list<array{subject: string, group: string, teacher: string, hours_i: int, hours_ii: int}>
     */
    public function parseWorkbook(string $filePath): array
    {
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $names = $reader->listWorksheetNames($filePath);
        if ($names !== []) {
            $reader->setLoadSheetsOnly([$names[0]]);
        }
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return in_array($columnAddress, ['A', 'B', 'J', 'K', 'AP'], true);
            }
        });
        $spreadsheet = $reader->load($filePath);
        $sheet = $spreadsheet->getSheet(0);
        $highest = $sheet->getHighestDataRow();
        $out = [];

        for ($r = 7; $r <= $highest; $r++) {
            $subject = trim((string) $sheet->getCell([1, $r])->getValue());
            $group = trim((string) $sheet->getCell([2, $r])->getValue());
            if ($subject === '' || $group === '') {
                continue;
            }
            if (mb_strtolower($subject) === 'итого' || mb_strtolower($group) === 'итого') {
                continue;
            }

            $out[] = [
                'subject' => $subject,
                'group' => $group,
                'teacher' => trim((string) $sheet->getCell([42, $r])->getValue()),
                'hours_i' => $this->intHours($sheet->getCell([10, $r])->getValue()),
                'hours_ii' => $this->intHours($sheet->getCell([11, $r])->getValue()),
            ];
        }

        $spreadsheet->disconnectWorksheets();

        return $out;
    }

    /**
     * @param  array<int, string>  $ciphers
     * @param  array<string, Group>  $groupsByName
     * @return array<string, Group|null>
     */
    private function resolveGroups(array $ciphers, array $groupsByName): array
    {
        $aliases = config('workload.group_aliases', []);
        $names = array_map(fn (string $name) => mb_strtoupper(str_replace('*', '', trim($name))), $ciphers);
        $inFile = array_fill_keys($names, true);
        $resolved = [];
        foreach ($ciphers as $index => $cipher) {
            $name = $names[$index];
            $group = WorkloadGroupCipher::resolve($cipher, $groupsByName);
            if ($group === null && isset($aliases[$name])) {
                $group = WorkloadGroupCipher::resolve($aliases[$name], $groupsByName);
            }
            if ($group !== null) {
                $target = mb_strtoupper(str_replace('*', '', $group->name));
                if ($target !== $name && isset($inFile[$target])) {
                    $group = null;
                }
            }
            $resolved[$cipher] = $group;
        }

        return $resolved;
    }

    private function planForGroup(Group $group, ?int $yearId, bool $onlyGroupPlans): ?CurriculumPlan
    {
        $query = CurriculumPlan::query()
            ->where('group_id', $group->id)
            ->where('is_active', true);
        if ($yearId) {
            $query->where('academic_year_id', $yearId);
        }
        if ($group->current_course) {
            $query->where(function ($q) use ($group): void {
                $q->where('course_number', $group->current_course)->orWhereNull('course_number');
            });
        }
        $plan = $query->orderByDesc('course_number')->first();
        if ($plan !== null) {
            return $plan;
        }

        if ($onlyGroupPlans) {
            return CurriculumPlan::query()->where('group_id', $group->id)->where('is_active', true)->first();
        }

        $plan = $group->getCurriculumPlanForDate(now());
        if ($plan) {
            return $plan;
        }

        return CurriculumPlan::query()
            ->where('specialty_id', $group->specialty_id)
            ->where('academic_year_id', $yearId)
            ->where(function ($q) use ($group): void {
                $q->where('course_number', $group->current_course)->orWhereNull('course_number');
            })
            ->where('is_active', true)
            ->first();
    }

    /**
     * @return array<string, TeacherDiscipline>
     */
    private function currentAssignments(?int $yearId): array
    {
        if ($yearId === null) {
            return [];
        }
        $current = [];
        $rows = TeacherDiscipline::query()
            ->where('academic_year_id', $yearId)
            ->with('semesters')
            ->get();
        foreach ($rows as $assignment) {
            $current[$assignment->teacher_id.'|'.$assignment->discipline_id.'|'.$assignment->group_id] = $assignment;
        }

        return $current;
    }

    /**
     * @param  array{group: Group, plan: CurriculumPlan, discipline: CurriculumDiscipline, teacher: Teacher, hours_i: int, hours_ii: int}  $item
     */
    private function assignmentAlreadyCurrent(array $item, ?TeacherDiscipline $existing, bool $preserveOtherTerms): bool
    {
        if ($existing === null) {
            return false;
        }
        $semesters = $item['discipline']->semesters->where('course_number', $item['group']->current_course);
        if ($semesters->isEmpty()) {
            return false;
        }
        foreach ($semesters as $semester) {
            $wanted = $this->hoursForSemester($semester, $item['hours_i'], $item['hours_ii']);
            if ($preserveOtherTerms && $wanted <= 0) {
                continue;
            }
            $row = $existing->semesters->firstWhere('curriculum_semester_id', $semester->id);
            $current = ($row !== null && $row->is_active !== false) ? (int) $row->planned_hours : 0;
            if ($current !== $wanted) {
                return false;
            }
        }

        return true;
    }

    /**
     * Часы из файла записываются как есть и не складываются с уже сохранёнными.
     *
     * @param  array{group: Group, plan: CurriculumPlan, discipline: CurriculumDiscipline, teacher: Teacher, hours_i: int, hours_ii: int}  $item
     */
    private function writeAssignment(array $item, ?int $yearId, bool $preserveOtherTerms = false): void
    {
        $total = $item['hours_i'] + $item['hours_ii'];
        $td = TeacherDiscipline::query()->firstOrCreate([
            'teacher_id' => $item['teacher']->id,
            'discipline_id' => $item['discipline']->id,
            'group_id' => $item['group']->id,
            'academic_year_id' => $yearId,
        ], [
            'planned_hours' => $total,
            'is_primary' => false,
        ]);

        foreach ($item['discipline']->semesters->where('course_number', $item['group']->current_course) as $semester) {
            $hours = $this->hoursForSemester($semester, $item['hours_i'], $item['hours_ii']);
            if ($hours <= 0) {
                if (! $preserveOtherTerms) {
                    TeacherDisciplineSemester::query()
                        ->where('teacher_discipline_id', $td->id)
                        ->where('curriculum_semester_id', $semester->id)
                        ->delete();
                }

                continue;
            }

            TeacherDisciplineSemester::query()->updateOrCreate([
                'teacher_discipline_id' => $td->id,
                'curriculum_semester_id' => $semester->id,
            ], [
                'group_id' => $item['group']->id,
                'planned_hours' => $hours,
                'is_active' => true,
                'sort_order' => (int) ($semester->semester_in_course ?: $semester->semester_number),
            ]);
        }
        $td->update([
            'planned_hours' => $preserveOtherTerms
                ? (int) TeacherDisciplineSemester::query()->where('teacher_discipline_id', $td->id)->sum('planned_hours')
                : $total,
        ]);
    }

    private function cleanTeacherName(string $raw): string
    {
        $raw = preg_replace('/\s*\([^)]*\)/u', ' ', $raw) ?? $raw;
        $raw = preg_replace('/\s+(?:в совместительство|совмещение|мпо|нераспределяемый резерв)\b.*$/iu', '', $raw) ?? $raw;

        return trim((string) preg_replace('/\s+/u', ' ', $raw));
    }

    private function hoursForSemester(CurriculumSemester $semester, int $hoursI, int $hoursIi): int
    {
        return $this->termNumber($semester) === 1 ? $hoursI : $hoursIi;
    }

    private function termNumber(CurriculumSemester $semester): int
    {
        $inCourse = (int) $semester->semester_in_course;

        return in_array($inCourse, [1, 2], true) ? $inCourse : ((int) $semester->semester_number % 2 === 1 ? 1 : 2);
    }

    private function findTeacher(string $raw): ?Teacher
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '—' || $raw === '-') {
            return null;
        }
        $parts = preg_split('/[\/,;]+/', $raw);
        $first = trim($parts[0] ?? $raw);
        $first = trim($first, ' /');
        if ($first === '') {
            return null;
        }
        $tokens = preg_split('/\s+/', $first) ?: [];
        $lastName = preg_replace('/[^А-Яа-яЁёA-Za-z\-]/u', '', trim($tokens[0] ?? $first));
        if (mb_strlen($lastName) < 2) {
            return null;
        }
        $firstName = isset($tokens[1]) ? preg_replace('/[^А-Яа-яЁёA-Za-z\-]/u', '', $tokens[1]) : '';
        $middleName = isset($tokens[2]) ? preg_replace('/[^А-Яа-яЁёA-Za-z\-]/u', '', $tokens[2]) : '';

        if ($firstName !== '' && mb_strlen($firstName) > 1) {
            $query = Teacher::query()
                ->whereRaw('LOWER(last_name) = LOWER(?)', [$lastName])
                ->whereRaw('LOWER(first_name) LIKE LOWER(?)', [$firstName.'%']);
            if ($middleName !== '' && mb_strlen($middleName) > 1) {
                $query->whereRaw('LOWER(middle_name) LIKE LOWER(?)', [$middleName.'%']);
            }
            $teacher = $query->first();
            if ($teacher) {
                return $teacher;
            }
        }

        $byLast = Teacher::query()->whereRaw('LOWER(last_name) = LOWER(?)', [$lastName])->get();
        if ($byLast->count() === 1) {
            return $byLast->first();
        }

        return Teacher::query()->whereRaw('LOWER(full_name) = LOWER(?)', [$raw])->first();
    }

    private function normalizeDisciplineForMatch(string $text): string
    {
        $t = mb_strtolower(trim($text));
        $t = preg_replace('/[^a-zа-я0-9]/u', '', $t);

        return $t ?? '';
    }

    private function findDisciplineInPlan(CurriculumPlan $plan, string $subject, ?int $course = null): ?CurriculumDiscipline
    {
        $normSubject = $this->normalizeDisciplineForMatch($subject);
        $query = CurriculumDiscipline::query()->where('curriculum_plan_id', $plan->id)->with('semesters');
        if ($course) {
            $query->whereHas('semesters', fn ($q) => $q->where('course_number', $course));
        }
        $candidates = $query->get();
        if ($candidates->isEmpty()) {
            return null;
        }
        // У практики и родительского модуля часто одно название. Код строки
        // определяет вид нагрузки и не должен проигрывать совпадению названия.
        if (preg_match('/^(МДК|УП|ПП)\s*\.?\s*(\d{2})\s*\.\s*(\d{2})(?!\d|\.\d)/iu', trim($subject), $parts)) {
            $code = mb_strtolower($parts[1]).$parts[2].$parts[3];
            $exact = $candidates->filter(fn ($d) => $this->normalizeDisciplineForMatch($d->code ?? '') === $code);

            return $exact->count() === 1 ? $exact->first() : null;
        }
        $best = null;
        $bestScore = 0;
        foreach ($candidates as $d) {
            $normCode = $this->normalizeDisciplineForMatch($d->code ?? '');
            $normName = $this->normalizeDisciplineForMatch($d->name ?? '');
            $score = 0;
            if ($normCode && $normSubject === $normCode) {
                $score = 100;
            } elseif ($normName && $normSubject === $normName) {
                $score = 100;
            } elseif ($normName && (str_contains($normName, $normSubject) || str_contains($normSubject, $normName))) {
                $score = 80;
            } elseif ($normCode && $normSubject && (str_contains($normCode, $normSubject) || str_contains($normSubject, $normCode))) {
                $score = 90;
            }
            if ($score === 0) {
                $abbrParts = preg_split('/\s+/', str_replace(['.', ','], ' ', mb_strtolower($subject))) ?: [];
                $abbrParts = array_values(array_filter(array_map(fn ($p) => preg_replace('/[^a-zа-я]/u', '', trim($p)), $abbrParts), fn ($p) => mb_strlen((string) $p) >= 2));
                $discWords = preg_split('/\s+/', mb_strtolower($d->name)) ?: [];
                $discWords = array_values(array_filter(array_map(fn ($w) => preg_replace('/[^a-zа-я]/u', '', $w), $discWords), fn ($w) => $w !== '' && mb_strlen((string) $w) >= 2));
                $matched = 0;
                foreach ($abbrParts as $ab) {
                    foreach ($discWords as $dw) {
                        if (str_starts_with((string) $dw, (string) $ab) || str_starts_with((string) $ab, (string) $dw)) {
                            $matched++;
                            break;
                        }
                    }
                }
                if ($matched > 0 && $matched / max(1, count($abbrParts)) >= 0.6) {
                    $score = 65;
                }
            }
            if ($score === 0 && mb_substr($normSubject, 0, 6) === mb_substr($normName, 0, 6) && mb_strlen($normSubject) > 5) {
                $score = 60;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $d;
            }
        }

        if ($bestScore < 60 && $course !== null) {
            return $this->findDisciplineInPlan($plan, $subject, null);
        }

        return $bestScore >= 60 ? $best : null;
    }

    private function createTeacher(string $raw, ?int $departmentId): Teacher
    {
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        $lastName = $parts[0] ?? $raw;
        $firstName = $parts[1] ?? 'Новый';
        $middleName = $parts[2] ?? null;
        $short = $lastName.' '.mb_substr($firstName, 0, 1).'.'.($middleName ? mb_substr($middleName, 0, 1).'.' : '');

        return Teacher::query()->create([
            'last_name' => $lastName,
            'first_name' => $firstName,
            'middle_name' => $middleName,
            'full_name' => trim($raw),
            'short_name' => $short,
            'department_id' => $departmentId ?? Department::query()->value('id') ?? 1,
            'position_id' => TeacherPosition::query()->value('id'),
            'is_active' => true,
        ]);
    }

    private function intHours(mixed $value): int
    {
        if (is_numeric($value)) {
            return (int) round((float) $value);
        }
        $trimmed = trim((string) $value);

        return is_numeric($trimmed) ? (int) round((float) $trimmed) : 0;
    }
}
