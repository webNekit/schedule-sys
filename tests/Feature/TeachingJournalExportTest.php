<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Services\Export\ExcelExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

/**
 * Стенд: два преподавателя разных кафедр, опубликованная версия с парами
 * и учтёнными часами в двух разных месяцах.
 */
function teachingJournalFixture(): array
{
    $departmentA = Department::factory()->create(['is_active' => true, 'short_name' => 'ОИТ']);
    $departmentB = Department::factory()->create(['is_active' => true, 'short_name' => 'ОГД']);
    $specialty = Specialty::factory()->create(['department_id' => $departmentA->id]);
    $year = AcademicYear::factory()->current()->create();

    $building = Building::create(['name' => 'Корпус', 'short_name' => 'К', 'is_active' => true]);
    $roomType = RoomType::create(['name' => 'Аудитория']);
    $room = Room::create([
        'building_id' => $building->id, 'room_type_id' => $roomType->id,
        'number' => '101', 'capacity' => 40, 'is_active' => true, 'is_available_for_booking' => true,
    ]);

    $group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $departmentA->id,
        'academic_year_id' => $year->id,
        'current_course' => 1,
        'is_active' => true,
        'status' => 'active',
    ]);

    $plan = CurriculumPlan::create([
        'name' => 'План', 'academic_year_id' => $year->id,
        'specialty_id' => $specialty->id, 'group_id' => $group->id,
    ]);

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id, 'name' => 'Информатика', 'is_schedulable' => true,
    ]);

    $semester = CurriculumSemester::create([
        'discipline_id' => $discipline->id, 'semester_number' => 1, 'course_number' => 1,
        'semester_in_course' => 1, 'hours_total' => 100, 'hours_lecture' => 60,
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);

    $makeTeacher = function (Department $department, string $lastName) use ($position): Teacher {
        return Teacher::create([
            'department_id' => $department->id,
            'position_id' => $position->id,
            'last_name' => $lastName,
            'first_name' => 'Иван',
            'full_name' => "{$lastName} Иван Иванович",
            'short_name' => "{$lastName} И.И.",
            'is_active' => true,
        ]);
    };

    $teacherA = $makeTeacher($departmentA, 'Иванов');
    $teacherB = $makeTeacher($departmentB, 'Петров');

    $lessonType = LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);

    $version = ScheduleVersion::create([
        'name' => 'Версия', 'status' => 'draft', 'academic_year_id' => $year->id,
        'date_from' => '2026-09-01', 'date_to' => '2026-10-31',
    ]);

    $makeLesson = function (string $date, Teacher $teacher) use ($version, $group, $discipline, $room, $building, $lessonType): ScheduleLesson {
        return ScheduleLesson::create([
            'version_id' => $version->id, 'date' => $date, 'lesson_number' => 1, 'shift' => 1,
            'group_id' => $group->id, 'discipline_id' => $discipline->id,
            'lesson_type_id' => $lessonType->id, 'teacher_id' => $teacher->id,
            'room_id' => $room->id, 'building_id' => $building->id, 'status' => 'active',
        ]);
    };

    $lessons = [
        'september' => $makeLesson('2026-09-10', $teacherA),
        'october' => $makeLesson('2026-10-08', $teacherA),
    ];

    $makeHours = function (Teacher $teacher, ScheduleLesson $lesson, string $date, float $hours) use ($group, $discipline, $semester, $year, $lessonType): HoursTracking {
        return HoursTracking::create([
            'group_id' => $group->id,
            'discipline_id' => $discipline->id,
            'teacher_id' => $teacher->id,
            'semester_id' => $semester->id,
            'academic_year_id' => $year->id,
            'lesson_type_id' => $lessonType->id,
            'date' => $date,
            'hours_conducted' => $hours,
            'counts_for_group' => true,
            'schedule_lesson_id' => $lesson->id,
            'is_cancelled' => false,
        ]);
    };

    $makeHours($teacherA, $lessons['september'], '2026-09-10', 4);
    $makeHours($teacherA, $lessons['october'], '2026-10-08', 6);
    $makeHours($teacherB, $lessons['october'], '2026-10-08', 2);

    // Публикуем напрямую, минуя publish(): он бы начислил часы повторно
    // через ScheduleVersion::trackHours() и удвоил отчёт.
    $version->update(['status' => 'published']);

    return compact('departmentA', 'departmentB', 'year', 'version', 'teacherA', 'teacherB', 'discipline', 'group', 'room', 'building', 'semester', 'lessonType');
}

/** Читает лист сформированного файла в виде строк. */
function readJournalSheet(string $path): array
{
    $sheet = IOFactory::load($path)->getActiveSheet();

    return $sheet->toArray(null, true, false, false);
}

it('exports a teaching journal file with totals per teacher and month', function () {
    $f = teachingJournalFixture();

    $path = app(ExcelExportService::class)->exportTeachingJournal();

    expect($path)->toBe(storage_path('app/public/exports/journal_vychetka.xlsx'))
        ->and(file_exists($path))->toBeTrue();

    $rows = readJournalSheet($path);
    $flat = collect($rows)->flatten()->filter()->values();

    expect($rows[0][0])->toContain('ЖУРНАЛ ВЫЧИТКИ')
        ->and($rows[2][0])->toBe('Преподаватель')
        ->and($rows[2][4])->toBe('Проведено часов');

    // Строки данных: 3 записи (Иванов × сентябрь, Иванов × октябрь, Петров × октябрь).
    $dataRows = collect($rows)->slice(3, 3)->values();
    expect($dataRows->pluck(0)->unique()->all())->toEqualCanonicalizing(['Иванов Иван Иванович', 'Петров Иван Иванович']);

    // Итоговая строка: 4 + 6 + 2 = 12.
    $totalRow = collect($rows)->firstWhere(0, 'ИТОГО');
    expect($totalRow[4])->toEqual(12)
        ->and($flat->contains('Информатика'))->toBeTrue();
});

it('filters the teaching journal by department', function () {
    $f = teachingJournalFixture();

    $path = app(ExcelExportService::class)->exportTeachingJournal($f['departmentB']->id);

    $rows = readJournalSheet($path);
    $names = collect($rows)->slice(3)->pluck(0)->filter()->values();

    expect($names)->toContain('Петров Иван Иванович')
        ->and($names)->not->toContain('Иванов Иван Иванович');
});

it('excludes cancelled hours and unpublished versions from the journal', function () {
    $f = teachingJournalFixture();

    // Отменённые часы не должны попадать в отчёт.
    HoursTracking::where('teacher_id', $f['teacherB']->id)->update(['is_cancelled' => true]);
    $f['version']->update(['status' => 'draft']);

    $path = app(ExcelExportService::class)->exportTeachingJournal();

    $rows = readJournalSheet($path);
    $names = collect($rows)->pluck(0)->filter()->reject(fn ($v) => $v === 'Преподаватель');

    expect($names)->not->toContain('Иванов Иван Иванович')
        ->and($names)->not->toContain('Петров Иван Иванович');
});

it('includes historical Excel hours in the teaching journal', function () {
    $f = teachingJournalFixture();
    HoursTracking::create([
        'group_id' => $f['group']->id, 'discipline_id' => $f['discipline']->id,
        'teacher_id' => $f['teacherA']->id, 'semester_id' => $f['semester']->id,
        'academic_year_id' => $f['year']->id, 'lesson_type_id' => $f['lessonType']->id,
        'date' => '2026-09-01', 'hours_conducted' => 2, 'counts_for_group' => true,
        'notes' => 'Excel schedule.xlsx | Sheet!A1', 'is_cancelled' => false,
    ]);

    $rows = readJournalSheet(app(ExcelExportService::class)->exportTeachingJournal());
    expect(collect($rows)->firstWhere(0, 'ИТОГО')[4])->toEqual(14);
});

it('adds the academic year suffix to the journal file name', function () {
    $f = teachingJournalFixture();

    $path = app(ExcelExportService::class)->exportTeachingJournal(null, $f['year']->id);

    expect(basename($path))->toBe("journal_vychetka_{$f['year']->id}.xlsx");
});
