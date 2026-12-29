<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherPosition;
use App\Services\Curriculum\CollegeWorkloadImportService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

it('matches an explicit practice code before a module title and rejects an unknown code', function () {
    $group = buildCollege()['groups']['ТЕСТ-1-26'];
    $plan = CurriculumPlan::where('group_id', $group->id)->firstOrFail();
    foreach (['ПМ.01', 'УП.01.01'] as $code) {
        $subject = CurriculumDiscipline::create([
            'curriculum_plan_id' => $plan->id, 'code' => $code, 'name' => 'Разработка программных модулей',
            'is_schedulable' => false, 'sort_order' => 10,
        ]);
        CurriculumSemester::create(['discipline_id' => $subject->id, 'course_number' => 1,
            'semester_number' => 1, 'semester_in_course' => 1, 'hours_total' => 36]);
    }
    $book = new Spreadsheet;
    foreach ([7 => 'УП 01.01', 8 => 'УП.01.02'] as $row => $prefix) {
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('A'.$row, $prefix.' Разработка программных модулей');
        $sheet->setCellValue('B'.$row, $group->name);
        $sheet->setCellValue('J'.$row, 36);
        $sheet->setCellValue('AP'.$row, 'Строгий Тест');
    }
    $path = tempnam(sys_get_temp_dir(), 'practice');
    try {
        (new Xlsx($book))->save($path);
        $result = app(CollegeWorkloadImportService::class)->import($path);
        expect($result['assigned'])->toBe(1)
            ->and($result['unmatched_disciplines'])->toHaveCount(1)
            ->and(TeacherDiscipline::where('discipline_id', $subject->id)->value('planned_hours'))->toBe(36);
    } finally {
        unlink($path);
    }
});

it('assigns teacher hours to both semesters of a group curriculum plan', function () {
    $year = AcademicYear::factory()->current()->create([
        'name' => '2026-2027',
        'year_start' => 2026,
        'year_end' => 2027,
    ]);
    $department = Department::factory()->create();
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $position = TeacherPosition::create(['name' => 'Преподаватель', 'is_active' => true]);
    $teacher = Teacher::create([
        'department_id' => $department->id,
        'position_id' => $position->id,
        'last_name' => 'Лисова',
        'first_name' => 'Елена',
        'middle_name' => 'Юрьевна',
        'full_name' => 'Лисова Елена Юрьевна',
        'is_active' => true,
    ]);
    $group = Group::factory()->create([
        'name' => 'Сса-1-26',
        'specialty_id' => $specialty->id,
        'department_id' => $department->id,
        'academic_year_id' => $year->id,
        'current_course' => 1,
    ]);
    $plan = CurriculumPlan::create([
        'specialty_id' => $specialty->id,
        'academic_year_id' => $year->id,
        'group_id' => $group->id,
        'course_number' => 1,
        'name' => 'План Сса-1-26',
        'is_active' => true,
    ]);
    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id,
        'code' => 'ОУД.01',
        'name' => 'Русский язык',
        'is_schedulable' => true,
        'sort_order' => 1,
    ]);
    $sem1 = CurriculumSemester::create([
        'discipline_id' => $discipline->id,
        'course_number' => 1,
        'semester_number' => 1,
        'semester_in_course' => 1,
        'hours_total' => 20,
    ]);
    $sem2 = CurriculumSemester::create([
        'discipline_id' => $discipline->id,
        'course_number' => 1,
        'semester_number' => 2,
        'semester_in_course' => 2,
        'hours_total' => 46,
    ]);

    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setCellValue([1, 6], 'Наименование дисциплины, МДК, практик');
    $sheet->setCellValue([2, 6], 'Шифр группы');
    $sheet->setCellValue([10, 6], 'Часы  I п');
    $sheet->setCellValue([11, 6], 'Часы II п');
    $sheet->setCellValue([42, 6], 'ФИО');
    $sheet->setCellValue([1, 7], 'Русский язык');
    $sheet->setCellValue([2, 7], 'Сса-1-26');
    $sheet->setCellValue([10, 7], 20);
    $sheet->setCellValue([11, 7], 46);
    $sheet->setCellValue([42, 7], 'Лисова Елена Юрьевна');

    $path = sys_get_temp_dir().'/college-workload-test.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $result = app(CollegeWorkloadImportService::class)->import($path, false, true);

    expect($result['assigned'])->toBe(1)
        ->and($result['created_teachers'])->toBe(0);

    $td = TeacherDiscipline::query()
        ->where('teacher_id', $teacher->id)
        ->where('discipline_id', $discipline->id)
        ->where('group_id', $group->id)
        ->first();

    expect($td)->not->toBeNull()
        ->and($td->planned_hours)->toBe(66);

    expect(TeacherDisciplineSemester::query()->where('teacher_discipline_id', $td->id)->where('curriculum_semester_id', $sem1->id)->value('planned_hours'))->toBe(20)
        ->and(TeacherDisciplineSemester::query()->where('teacher_discipline_id', $td->id)->where('curriculum_semester_id', $sem2->id)->value('planned_hours'))->toBe(46);

    // Повторный импорт с часами для отсутствующего семестра не должен затереть первое назначение.
    $sem2->update(['course_number' => 2, 'semester_number' => 4]);
    $sheet->setCellValue([10, 7], 10);
    $sheet->setCellValue([11, 7], 0);
    $sheet->setCellValue([1, 8], 'Русский язык');
    $sheet->setCellValue([2, 8], 'Сса-1-26');
    $sheet->setCellValue([11, 8], 30);
    $sheet->setCellValue([42, 8], 'Лисин Иван Петрович');
    (new Xlsx($spreadsheet))->save($path);

    foreach ([true, false] as $preview) {
        $retry = app(CollegeWorkloadImportService::class)->import($path, $preview, true);
        expect($retry['assigned'])->toBe(0)
            ->and($retry['created_teachers'])->toBe(0)
            ->and($retry['unmatched_disciplines'][0]['subject'])->toContain('полугодие 2')
            ->and($td->refresh()->planned_hours)->toBe(66)
            ->and($td->semesters()->sum('planned_hours'))->toBe(66);
    }
    @unlink($path);
});

it('keeps distinct workload ciphers separate and preserves unlisted teachers', function () {
    $college = buildCollege();
    [$base, $other] = array_values($college['groups']);
    $base->update(['name' => 'СП-1-23']);
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    foreach ([7 => ['СП-1-23', 20], 8 => ['сп*-1-23-м', 32]] as $row => [$name, $hours]) {
        $sheet->setCellValue("A{$row}", 'Математика');
        $sheet->setCellValue("B{$row}", $name);
        $sheet->setCellValue("J{$row}", $hours);
        $sheet->setCellValue("AP{$row}", 'Второй Тест');
    }
    $path = tempnam(sys_get_temp_dir(), 'workload-');
    try {
        $import = app(CollegeWorkloadImportService::class);
        (new Xlsx($spreadsheet))->save($path);
        $preview = $import->import($path, true);
        expect($preview['unmatched_groups'])->toBe(['сп*-1-23-м' => 1])
            ->and($preview['assigned'])->toBe(1);

        $other->update(['name' => 'СП-1-23-М']);
        $result = $import->import($path);
        expect($result['unmatched_groups'])->toBeEmpty()
            ->and($result['assigned'])->toBe(2);
        foreach ([[$base, 20], [$other, 32]] as [$group, $hours]) {
            $assignments = $group->teacherDisciplines()->whereHas('discipline', fn ($q) => $q->where('name', 'Математика'));
            expect((clone $assignments)->where('teacher_id', $college['teachers']['other']->id)->value('planned_hours'))->toBe($hours)
                ->and($assignments->where('teacher_id', $college['teachers']['strict']->id)->value('planned_hours'))->toBe(64);
        }
        $base->update(['name' => 'СП-3-23']);
        $sheet->setCellValue('B7', 'СП-3-23');
        $sheet->setCellValue('B8', 'СП*-3-23-М');
        (new Xlsx($spreadsheet))->save($path);
        expect($import->import($path, true)['unmatched_groups'])->toBe(['СП*-3-23-М' => 1]);
        $sheet->setCellValue('B7', null);
        (new Xlsx($spreadsheet))->save($path);
        expect($import->import($path, true)['assigned'])->toBe(1);
    } finally {
        unlink($path);
    }
});

it('replaces different hours from the file and skips hours that are already stored', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $teacher = $college['teachers']['strict'];
    $teacher->update(['full_name' => 'Строгий Тест']);
    $assignment = TeacherDiscipline::query()
        ->where('group_id', $group->id)
        ->where('teacher_id', $teacher->id)
        ->whereHas('discipline', fn ($query) => $query->where('name', 'Математика'))
        ->firstOrFail();
    expect($assignment->planned_hours)->toBe(64);

    $import = app(CollegeWorkloadImportService::class);
    $changed = $import->importParsed([[
        'subject' => 'Математика',
        'group' => $group->name,
        'teacher' => 'Строгий Тест',
        'hours_i' => 18,
        'hours_ii' => 0,
    ]]);
    expect($changed['assigned'])->toBe(1)
        ->and($changed['skipped_existing'])->toBe(0)
        ->and($assignment->refresh()->planned_hours)->toBe(18)
        ->and($assignment->semesters()->sum('planned_hours'))->toBe(18);

    $same = $import->importParsed([[
        'subject' => 'Математика',
        'group' => $group->name,
        'teacher' => 'Строгий Тест',
        'hours_i' => 18,
        'hours_ii' => 0,
    ]]);
    expect($same['assigned'])->toBe(0)
        ->and($same['skipped_existing'])->toBe(1)
        ->and($assignment->refresh()->planned_hours)->toBe(18)
        ->and($assignment->semesters()->sum('planned_hours'))->toBe(18);
});

it('moves practice teachers from the workload file without touching other subjects', function () {
    $group = buildCollege()['groups']['ТЕСТ-1-26'];
    $group->update(['current_course' => 3]);
    $plan = CurriculumPlan::where('group_id', $group->id)->firstOrFail();
    $practice = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id, 'code' => 'УП.02.01', 'name' => 'Интеграция модулей',
        'is_schedulable' => false, 'sort_order' => 20,
    ]);
    $first = CurriculumSemester::create(['discipline_id' => $practice->id, 'course_number' => 3,
        'semester_number' => 5, 'semester_in_course' => 1, 'hours_total' => 36]);
    $second = CurriculumSemester::create(['discipline_id' => $practice->id, 'course_number' => 3,
        'semester_number' => 6, 'semester_in_course' => 2, 'hours_total' => 108]);
    $teacher = Teacher::where('last_name', 'Строгий')->first()
        ?? Teacher::query()->where('is_active', true)->firstOrFail();
    $teacher->update(['last_name' => 'Сигитов', 'first_name' => 'Иван', 'middle_name' => 'Олегович', 'full_name' => 'Сигитов Иван Олегович']);
    $td = TeacherDiscipline::create([
        'teacher_id' => $teacher->id, 'discipline_id' => $practice->id, 'group_id' => $group->id,
        'academic_year_id' => $group->academic_year_id, 'planned_hours' => 36, 'is_primary' => false,
    ]);
    TeacherDisciplineSemester::create([
        'teacher_discipline_id' => $td->id, 'curriculum_semester_id' => $first->id, 'group_id' => $group->id,
        'planned_hours' => 36, 'is_active' => true, 'sort_order' => 5,
    ]);

    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setCellValue('A7', 'УП.02.01 Интеграция модулей');
    $sheet->setCellValue('B7', $group->name);
    $sheet->setCellValue('K7', 108);
    $sheet->setCellValue('AP7', 'Сигитов Иван Олегович (Нераспределяемый резерв)');
    $sheet->setCellValue('A8', 'Математика');
    $sheet->setCellValue('B8', $group->name);
    $sheet->setCellValue('K8', 40);
    $sheet->setCellValue('AP8', 'Сигитов Иван Олегович');
    $mathHours = TeacherDiscipline::where('group_id', $group->id)->whereHas('discipline', fn ($q) => $q->where('name', 'Математика'))->value('planned_hours');
    $path = tempnam(sys_get_temp_dir(), 'practice-teachers');
    try {
        (new Xlsx($book))->save($path);
        $result = app(CollegeWorkloadImportService::class)->import($path, false, true, true);
        expect($result['assigned'])->toBe(1)
            ->and($result['created_teachers'])->toBe(0)
            ->and(TeacherDisciplineSemester::where('teacher_discipline_id', $td->id)->where('curriculum_semester_id', $first->id)->value('planned_hours'))->toBe(36)
            ->and(TeacherDisciplineSemester::where('teacher_discipline_id', $td->id)->where('curriculum_semester_id', $second->id)->value('planned_hours'))->toBe(108)
            ->and($td->refresh()->planned_hours)->toBe(144)
            ->and(TeacherDiscipline::where('group_id', $group->id)->whereHas('discipline', fn ($q) => $q->where('name', 'Математика'))->value('planned_hours'))->toBe($mathHours);
    } finally {
        unlink($path);
    }
});
