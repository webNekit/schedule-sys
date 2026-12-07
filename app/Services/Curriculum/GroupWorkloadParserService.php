<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\Department;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherPosition;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class GroupWorkloadParserService
{
    public function parseFile(string $filePath, Group $group): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheet(0);
        $rows = $sheet->toArray(null, true, true, false);

        $headerRowIndex = -1;
        foreach ($rows as $idx => $row) {
            $first = trim((string) ($row[0] ?? ''));
            $second = trim((string) ($row[1] ?? ''));
            if (mb_strtolower($first) === 'предмет' && mb_strtolower($second) === 'преподаватель') {
                $headerRowIndex = $idx;
                break;
            }
        }
        if ($headerRowIndex === -1) {
            foreach ($rows as $idx => $row) {
                $first = trim((string) ($row[0] ?? ''));
                if (mb_strtolower($first) === 'предмет') {
                    $headerRowIndex = $idx;
                    break;
                }
            }
        }

        if ($headerRowIndex === -1) {
            throw new \RuntimeException('Не найден заголовок "Предмет | Преподаватель" в файле.');
        }

        // Try to parse group info from Excel header (A3: "Группа    А-1-24      курс   3 ... 2026 - 2027")
        $excelGroupName = null;
        $excelCourse = null;
        $excelYearName = null;
        for ($r = 0; $r < min(5, count($rows)); $r++) {
            $line = implode(' ', array_map(fn ($v) => trim((string) ($v ?? '')), $rows[$r]));
            if (preg_match('/Группа\s+([А-Яа-я0-9\-\/]+)/iu', $line, $m)) {
                $excelGroupName = trim($m[1]);
            }
            if (preg_match('/курс\s*(\d)/iu', $line, $m)) {
                $excelCourse = (int) $m[1];
            }
            if (preg_match('/(\d{4})\s*-\s*(\d{4})\s*учебный год/iu', $line, $m)) {
                $excelYearName = $m[1].'-'.$m[2];
            }
        }
        $targetGroup = $group;
        $excelGroup = null;
        if ($excelGroupName) {
            $excelGroup = Group::where('name', $excelGroupName)->first();
            if ($excelGroup) {
                $targetGroup = $excelGroup;
            }
        }
        $academicYear = $targetGroup->academicYear ?? AcademicYear::where('is_current', true)->first();
        if ($excelYearName) {
            $ay = AcademicYear::where('name', 'like', '%'.$excelYearName.'%')->first();
            if ($ay) {
                $academicYear = $ay;
            }
        }
        // If Excel group not found in DB, try to find its specialty via name pattern (e.g., А-1-24 -> А?)
        $yearId = $academicYear?->id;
        $course = $targetGroup->current_course;
        $plan = $this->findPlanForGroup($targetGroup, $yearId, $course);
        // If plan not found and Excel group differs from target, try to find plan for Excel group's specialty/year/course
        if (! $plan && $excelGroupName && $excelGroup && $excelGroup->id !== $group->id) {
            $plan = $this->findPlanForGroup($excelGroup, $yearId, $excelCourse ?? $excelGroup->current_course);
        }
        // If still not found and Excel group not in DB, try to find plan by specialty of target group and Excel course/year
        if (! $plan && $excelGroupName && ! $excelGroup) {
            // Try to find any group with similar name pattern or specialty
            $plan = CurriculumPlan::where('specialty_id', $targetGroup->specialty_id)->where('academic_year_id', $yearId)->where(function ($q) use ($course) {
                $q->where('course_number', $course)->orWhereNull('course_number');
            })->where('is_active', true)->first();
        }

        $resultRows = [];
        $htmlRows = [];

        for ($i = $headerRowIndex + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $subject = trim((string) ($row[0] ?? ''));
            $teacherRaw = trim((string) ($row[1] ?? ''));
            if ($subject === '' && $teacherRaw === '') {
                continue;
            }
            if (mb_strtolower($subject) === 'итого' || $subject === '') {
                continue;
            }

            // Hours: only columns C (index 2) and D (index 3) are "Ауд. часы по уч.плану" for 1st/2nd semester
            $hours = [];
            for ($col = 2; $col <= 3; $col++) {
                $val = $row[$col] ?? null;
                if (is_numeric($val) && $val !== '' && $val !== null) {
                    $hours[] = (int) $val;
                } elseif (trim((string) $val) !== '' && is_numeric(trim((string) $val))) {
                    $hours[] = (int) trim((string) $val);
                } else {
                    $hours[] = 0;
                }
            }
            $semesterHours = $hours;
            if (count($semesterHours) === 1) {
                $semesterHours[] = 0;
            } elseif (empty($semesterHours)) {
                $semesterHours = [0, 0];
            }

            // Check discipline exists in plan — robust matching
            $discipline = null;
            $disciplineFound = false;
            $hoursMatch = false;
            $hoursInPlan = 0;
            $matchedDisciplineName = null;
            if ($plan) {
                $discipline = $this->findDisciplineInPlan($plan, $subject, $course);
                if ($discipline) {
                    $disciplineFound = true;
                    $contact = fn ($c) => ($c->hours_lecture ?? 0) + ($c->hours_practice ?? 0) + ($c->hours_lab ?? 0) + ($c->hours_consultation ?? 0);
                    $hoursInPlan = $discipline->semesters->sum(fn ($c) => $contact($c));
                    $hoursMatch = abs(array_sum($semesterHours) - $hoursInPlan) <= 20 || array_sum($semesterHours) <= $hoursInPlan;
                }
            }

            // Check teacher exists (handle "Алекс/Алекс" as two teachers)
            $teacherParts = preg_split('/[\/,;]+/', $teacherRaw);
            $teachersFound = [];
            $teacherLabels = [];
            $needsReplacement = false;
            $currentTeachers = collect();
            if (trim($teacherRaw) === '' || $teacherRaw === '—' || $teacherRaw === '-') {
                $teacherLabel = 'не указано';
                $teacherFound = false;
            } else {
                foreach ($teacherParts as $part) {
                    $part = trim($part);
                    if ($part === '' || $part === '—' || $part === '-') {
                        continue;
                    }
                    $t = $this->findTeacher($part);
                    if ($t) {
                        $teachersFound[] = $t;
                        $teacherLabels[] = $t->full_name;
                    } else {
                        $teacherLabels[] = $part.' (новый)';
                    }
                }
                $teacher = $teachersFound[0] ?? null;
                $teacherFound = ! empty($teachersFound);
                $teacherLabel = $teacherLabels ? implode(' / ', $teacherLabels) : 'не указано';
            }

            // Find current teachers for this discipline/group/year
            $currentTeachers = collect();
            $currentTeacherLabels = [];
            if ($discipline && $group) {
                $currentTds = TeacherDiscipline::where('discipline_id', $discipline->id)
                    ->where(function ($q) use ($group) {
                        $q->where('group_id', $group->id)->orWhereNull('group_id');
                    })
                    ->where('academic_year_id', $yearId)
                    ->with('teacher')
                    ->get();
                if ($currentTds->isEmpty()) {
                    $currentTds = TeacherDiscipline::where('discipline_id', $discipline->id)->where('academic_year_id', $yearId)->with('teacher')->get();
                }
                $currentTeachers = $currentTds->pluck('teacher')->filter()->unique('id');
                $currentTeacherLabels = $currentTeachers->pluck('full_name')->toArray();
                if ($currentTeachers->isNotEmpty()) {
                    $currentIds = $currentTeachers->pluck('id')->toArray();
                    $excelIds = collect($teachersFound)->pluck('id')->toArray();
                    if (array_diff($currentIds, $excelIds) || array_diff($excelIds, $currentIds)) {
                        $needsReplacement = true;
                    }
                }
            }
            $currentTeacher = $currentTeachers->first();
            $currentTeacherLabel = $currentTeacherLabels ? implode(' / ', $currentTeacherLabels) : null;

            $reasons = [];
            if (! $disciplineFound) {
                $reasons[] = 'Дисциплина не найдена в плане — будет предложено создать';
            } elseif (! $hoursMatch) {
                $reasons[] = 'Часы не совпадают: Excel '.implode('/', $semesterHours).' vs план '.$hoursInPlan;
            }
            if (! $teacherFound && trim($teacherRaw) !== '' && $teacherRaw !== '—') {
                $reasons[] = 'Преподаватель не найден — будет создан';
            } elseif ($needsReplacement) {
                $reasons[] = 'Преподаватель в нагрузке другой ('.($currentTeacherLabel ?? '—').' → '.$teacherLabel.') — требует замены';
            }
            if (empty($reasons) && $disciplineFound && $teacherFound && $hoursMatch && ! $needsReplacement) {
                $reasons[] = 'Готово к импорту';
            }
            $resultRows[] = [
                'subject' => $subject,
                'teacher_raw' => $teacherRaw,
                'teacher_found' => $teacherFound,
                'teacher' => $teacher ? ['id' => $teacher->id, 'name' => $teacher->full_name] : null,
                'teachers' => collect($teachersFound)->map(fn ($t) => ['id' => $t->id, 'name' => $t->full_name])->toArray(),
                'teacher_label' => $teacherLabel,
                'current_teachers' => $currentTeachers->map(fn ($t) => ['id' => $t->id, 'name' => $t->full_name])->toArray(),
                'current_teacher' => $currentTeacher ? ['id' => $currentTeacher->id, 'name' => $currentTeacher->full_name] : null,
                'current_teacher_label' => $currentTeacherLabel ? implode(' / ', $currentTeacherLabels) : null,
                'needs_replacement' => $needsReplacement,
                'hours' => $semesterHours,
                'hours_in_plan' => $hoursInPlan,
                'discipline_found' => $disciplineFound,
                'discipline' => $discipline ? ['id' => $discipline->id, 'name' => $discipline->name] : null,
                'hours_match' => $hoursMatch,
                'can_create_teacher' => ! $teacherFound && $teacherRaw !== '',
                'can_create_discipline' => ! $disciplineFound,
                'reasons' => $reasons,
                'status_comment' => implode('; ', $reasons),
            ];

            $htmlRows[] = $row;
        }

        return [
            'group' => ['id' => $group->id, 'name' => $group->name, 'course' => $course, 'year' => $academicYear?->name ?? ''],
            'plan' => $plan ? ['id' => $plan->id, 'name' => $plan->name] : null,
            'rows' => $resultRows,
            'html_rows' => $htmlRows,
            'raw_rows' => $rows,
            'header_index' => $headerRowIndex,
        ];
    }

    private function findPlanForGroup(Group $group, ?int $yearId, int $course): ?CurriculumPlan
    {
        $plan = $group->getCurriculumPlanForDate(now());
        if ($plan) {
            return $plan;
        }

        return CurriculumPlan::where('specialty_id', $group->specialty_id)->where('academic_year_id', $yearId)->where(function ($q) use ($course) {
            $q->where('course_number', $course)->orWhereNull('course_number');
        })->where('is_active', true)->first();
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
        $tokens = preg_split('/\s+/', $first);
        $lastName = trim($tokens[0] ?? $first);
        $lastName = preg_replace('/[^А-Яа-яЁёA-Za-z\-]/u', '', $lastName);
        if (mb_strlen($lastName) < 2) {
            return null;
        }
        $teacher = Teacher::whereRaw('LOWER(last_name) LIKE LOWER(?)', [$lastName.'%'])->first();
        if ($teacher) {
            return $teacher;
        }
        $teacher = Teacher::whereRaw('LOWER(full_name) LIKE LOWER(?)', [$lastName.'%'])->first();
        if ($teacher) {
            return $teacher;
        }

        return Teacher::where('short_name', 'like', $lastName.'%')->first();
    }

    private function normalizeDisciplineForMatch(string $text): string
    {
        $t = mb_strtolower(trim($text));
        $t = preg_replace('/[^a-zа-я0-9]/u', '', $t);
        $map = [
            'иняз' => 'иностранныйязык',
            'инязык' => 'иностранныйязык',
            'физкультура' => 'физическаякультура',
            'физра' => 'физическаякультура',
            'техавтмаш' => 'техническаямеханика',
            'оснпртехносн' => 'основы',
        ];
        foreach ($map as $abbr => $full) {
            if ($t === $abbr) {
                $t = $full;
                break;
            }
        }
        if (str_contains($t, 'иняз')) {
            $t = str_replace('иняз', 'иностранныйязык', $t);
            $t = str_replace('иностранныйязыкык', 'иностранныйязык', $t);
        }

        return $t;
    }

    private function findDisciplineInPlan(CurriculumPlan $plan, string $subject, ?int $course = null): ?CurriculumDiscipline
    {
        $normSubject = $this->normalizeDisciplineForMatch($subject);
        $query = CurriculumDiscipline::where('curriculum_plan_id', $plan->id)->with('semesters');
        if ($course) {
            $query->whereHas('semesters', fn ($q) => $q->where('course_number', $course));
        }
        $candidates = $query->get();
        if ($candidates->isEmpty()) {
            $candidates = CurriculumDiscipline::where('curriculum_plan_id', $plan->id)->with('semesters')->get();
        }
        if ($candidates->isEmpty()) {
            return null;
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
            } elseif ($normName && $normSubject && (str_contains($normName, $normSubject) || str_contains($normSubject, $normName))) {
                $score = 70;
            }
            if ($score === 0) {
                // Check abbreviation parts: "тех.авт.маш" -> ["тех","авт","маш"] should be prefixes of words in discipline
                $abbrParts = preg_split('/\s+/', str_replace(['.', ','], ' ', mb_strtolower($subject)));
                $abbrParts = array_filter(array_map(fn ($p) => preg_replace('/[^a-zа-я]/u', '', trim($p)), $abbrParts));
                $abbrParts = array_values(array_filter($abbrParts, fn ($p) => mb_strlen($p) >= 2));
                $discWords = preg_split('/\s+/', mb_strtolower($d->name));
                $discWords = array_values(array_filter(array_map(fn ($w) => preg_replace('/[^a-zа-я]/u', '', $w), $discWords), fn ($w) => $w !== '' && mb_strlen($w) >= 2));
                $matched = 0;
                foreach ($abbrParts as $ab) {
                    foreach ($discWords as $dw) {
                        if (str_starts_with($dw, $ab) || str_starts_with($ab, $dw)) {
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
            $fallback = $this->findDisciplineInPlan($plan, $subject, null);
            if ($fallback) {
                return $fallback;
            }
        }

        return $bestScore >= 60 ? $best : null;
    }

    public function importSelected(Group $group, array $previewData, array $selectedIndices): array
    {
        $imported = 0;
        $createdTeachers = 0;
        $errors = [];

        $year = $group->academicYear ?? AcademicYear::where('is_current', true)->first();
        $yearId = $year?->id;
        $course = $group->current_course;

        DB::transaction(function () use ($group, $previewData, $selectedIndices, $yearId, &$imported, &$createdTeachers, &$errors) {
            foreach ($selectedIndices as $idx) {
                $row = $previewData['rows'][$idx] ?? null;
                if (! $row) {
                    continue;
                }

                $discipline = $row['discipline'] ? CurriculumDiscipline::find($row['discipline']['id']) : null;
                if (! $discipline) {
                    $errors[] = "Строка {$idx}: дисциплина '{$row['subject']}' не найдена в плане";

                    continue;
                }

                $hours = $row['hours'];
                $totalHours = array_sum($hours);
                if ($totalHours === 0) {
                    continue;
                }

                $raw = trim($row['teacher_raw'] ?? '');
                $parts = preg_split('/[\/,;]+/', $raw);
                $teachers = [];
                foreach ($parts as $part) {
                    $part = trim($part);
                    if ($part === '' || $part === '—' || $part === '-') {
                        continue;
                    }
                    $found = null;
                    foreach ($row['teachers'] ?? [] as $t) {
                        if (mb_strtolower(trim($t['name'] ?? '')) === mb_strtolower($part) || str_contains(mb_strtolower($part), mb_strtolower($t['name'] ?? ''))) {
                            $found = Teacher::find($t['id']);
                            break;
                        }
                    }
                    if (! $found) {
                        $found = $this->findTeacher($part);
                    }
                    if (! $found && $part !== '') {
                        $p = preg_split('/\s+/', $part);
                        $lastName = $p[0] ?? $part;
                        $firstName = $p[1] ?? 'Новый';
                        $middleName = $p[2] ?? null;
                        $found = Teacher::where('last_name', $lastName)->where('first_name', $firstName)->first();
                        if (! $found) {
                            $deptId = Department::first()?->id ?? 1;
                            $posId = TeacherPosition::first()?->id;
                            $found = Teacher::create([
                                'last_name' => $lastName,
                                'first_name' => $firstName,
                                'middle_name' => $middleName,
                                'full_name' => trim($part),
                                'short_name' => $lastName.' '.mb_substr($firstName, 0, 1).'.'.($middleName ? mb_substr($middleName, 0, 1).'.' : ''),
                                'department_id' => $deptId,
                                'position_id' => $posId,
                                'is_active' => true,
                            ]);
                            $createdTeachers++;
                        }
                    }
                    if ($found) {
                        $teachers[$found->id] = $found;
                    }
                }
                if (empty($teachers) && $row['teacher_found'] && $row['teacher']) {
                    $t = Teacher::find($row['teacher']['id']);
                    if ($t) {
                        $teachers[$t->id] = $t;
                    }
                }
                if (empty($teachers)) {
                    $errors[] = "Строка {$idx}: преподаватель не найден и не создан";

                    continue;
                }

                foreach ($teachers as $teacher) {
                    $td = TeacherDiscipline::firstOrCreate([
                        'teacher_id' => $teacher->id,
                        'discipline_id' => $discipline->id,
                        'group_id' => $group->id,
                        'academic_year_id' => $yearId,
                    ], [
                        'planned_hours' => $totalHours,
                        'is_primary' => false,
                    ]);
                    if (! $td->wasRecentlyCreated) {
                        $td->update(['planned_hours' => $totalHours]);
                    }
                    $sems = $discipline->semesters()->orderBy('semester_number')->get();
                    $perSemester = $sems->count() > 0 ? intdiv($totalHours, $sems->count()) : $totalHours;
                    foreach ($sems as $sem) {
                        TeacherDisciplineSemester::updateOrCreate([
                            'teacher_discipline_id' => $td->id,
                            'curriculum_semester_id' => $sem->id,
                        ], [
                            'planned_hours' => $perSemester,
                            'sort_order' => $sem->semester_number,
                        ]);
                    }
                    $imported++;
                }
            }
        });

        return ['imported' => $imported, 'created_teachers' => $createdTeachers, 'errors' => $errors];
    }

    public function generateHtmlPreview(array $previewData): string
    {
        // This will be handled in Blade, but we can generate a simple HTML table here if needed
        return '';
    }
}
