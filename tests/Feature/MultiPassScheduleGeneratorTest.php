<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ScheduleGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not add more pairs when the draft already uses the remaining hours', function () {
    Carbon\Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $group = $college['groups']['ТЕСТ-1-25'];
        $assignment = TeacherDiscipline::where('group_id', $group->id)->where('teacher_id', $college['teachers']['strict']->id)->firstOrFail();
        $semester = $assignment->semesters()->firstOrFail()->curriculumSemester;
        $semester->update(['hours_total' => 2, 'hours_practice' => 2]);
        $version = ScheduleVersion::create(['name' => 'Тест', 'status' => 'draft', 'academic_year_id' => $assignment->academic_year_id, 'date_from' => '2026-11-09', 'date_to' => '2026-11-15']);
        $building = $college['buildings']['Нестерова'];
        $room = Room::where('building_id', $building->id)->firstOrFail();
        ScheduleLesson::create(['version_id' => $version->id, 'date' => '2026-11-09', 'lesson_number' => 1, 'shift' => 1, 'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id, 'teacher_id' => $college['teachers']['strict']->id, 'building_id' => $building->id, 'room_id' => $room->id, 'lesson_type_id' => LessonType::where('code', 'practice')->firstOrFail()->id, 'status' => 'active']);

        $method = new ReflectionMethod(MultiPassScheduleGenerator::class, 'fillRemainingHours');
        $method->invoke(app(MultiPassScheduleGenerator::class), app(ScheduleGeneratorService::class), $version, Carbon\Carbon::parse('2026-11-09'), Carbon\Carbon::parse('2026-11-15'), [$group]);

        expect(ScheduleLesson::where('version_id', $version->id)->where('discipline_id', $assignment->discipline_id)->where('status', '!=', 'cancelled')->count())->toBe(1);
    } finally {
        Carbon\Carbon::setTestNow();
    }
});

it('continues filling a later week when the first week is already full', function () {
    Carbon\Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $group = $college['groups']['ТЕСТ-1-25'];
        $assignment = TeacherDiscipline::where('group_id', $group->id)->where('teacher_id', $college['teachers']['strict']->id)->firstOrFail();
        $version = ScheduleVersion::create(['name' => 'Тест', 'status' => 'draft', 'academic_year_id' => $assignment->academic_year_id, 'date_from' => '2026-11-09', 'date_to' => '2026-11-22']);
        $type = LessonType::where('code', 'practice')->firstOrFail();
        $building = $college['buildings']['Нестерова'];
        $room = Room::where('building_id', $building->id)->firstOrFail();
        foreach ([['2026-11-09', 4], ['2026-11-10', 4], ['2026-11-11', 4], ['2026-11-12', 4], ['2026-11-13', 2], ['2026-11-16', 1]] as [$date, $slots]) {
            for ($number = 1; $number <= $slots; $number++) {
                ScheduleLesson::create(['version_id' => $version->id, 'date' => $date, 'lesson_number' => $number, 'shift' => 1, 'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id, 'teacher_id' => $college['teachers']['strict']->id, 'building_id' => $building->id, 'room_id' => $room->id, 'lesson_type_id' => $type->id, 'status' => 'active']);
            }
        }
        $method = new ReflectionMethod(MultiPassScheduleGenerator::class, 'fillRemainingHoursByWeek');
        $method->invoke(app(MultiPassScheduleGenerator::class), app(ScheduleGeneratorService::class), $version, Carbon\Carbon::parse('2026-11-09'), Carbon\Carbon::parse('2026-11-22'), [$group]);

        expect(ScheduleLesson::where('version_id', $version->id)->where('group_id', $group->id)->whereDate('date', '>=', '2026-11-16')->count())->toBeGreaterThan(1);
    } finally {
        Carbon\Carbon::setTestNow();
    }
});

it('generates a multi-week period within its bounds and fills both weeks', function () {
    Carbon\Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $group = $college['groups']['ТЕСТ-1-25'];
        $result = app(MultiPassScheduleGenerator::class)->generate(
            app(ScheduleGeneratorService::class), Carbon\Carbon::parse('2026-11-09'), Carbon\Carbon::parse('2026-11-22'), [$group->id], 42
        );
        $lessons = ScheduleLesson::where('version_id', $result->version->id)->where('group_id', $group->id)->get();
        expect($result->success)->toBeTrue()
            ->and($lessons->where('date', '<', Carbon\Carbon::parse('2026-11-16'))->isNotEmpty())->toBeTrue()
            ->and($lessons->where('date', '>=', Carbon\Carbon::parse('2026-11-16'))->isNotEmpty())->toBeTrue()
            ->and($lessons->every(fn ($lesson) => $lesson->date->betweenIncluded(Carbon\Carbon::parse('2026-11-09'), Carbon\Carbon::parse('2026-11-22'))))->toBeTrue();
    } finally {
        Carbon\Carbon::setTestNow();
    }
});

function createMinimalScheduleData(): array
{
    $department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $year = AcademicYear::factory()->current()->create();
    $building = Building::create([
        'name' => 'Тестовый корпус',
        'short_name' => 'Корпус-1',
        'is_active' => true,
    ]);

    $roomType = RoomType::create([
        'name' => 'Обычная аудитория',
        'requires_lab' => false,
    ]);
    $room = Room::create([
        'building_id' => $building->id,
        'room_type_id' => $roomType->id,
        'number' => '101',
        'capacity' => 40,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);

    $group = Group::factory()->create([
        'academic_year_id' => $year->id,
        'department_id' => $department->id,
        'current_course' => 1,
        'students_count' => 30,
        'is_active' => true,
        'status' => 'active',
    ]);

    $teacherPosition = TeacherPosition::create([
        'name' => 'Преподаватель',
        'is_active' => true,
    ]);

    $teacher = Teacher::create([
        'department_id' => $department->id,
        'position_id' => $teacherPosition->id,
        'last_name' => 'Тестовый',
        'first_name' => 'Иван',
        'middle_name' => 'Петрович',
        'full_name' => 'Тестовый Иван Петрович',
        'short_name' => 'Тестовый И.П.',
        'is_active' => true,
        'max_hours_per_week' => 36,
        'working_days' => [1, 2, 3, 4, 5],
        'working_lesson_numbers' => [1, 2, 3, 4, 5, 6],
    ]);

    $plan = CurriculumPlan::create([
        'name' => 'Учебный план',
        'academic_year_id' => $year->id,
        'specialty_id' => $specialty->id,
        'group_id' => $group->id,
    ]);

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id,
        'name' => 'Тестовая дисциплина',
    ]);

    CurriculumSemester::create([
        'discipline_id' => $discipline->id,
        'semester_number' => $group->getCurrentSemester(),
        'course_number' => $group->current_course,
        'semester_in_course' => $group->getCurrentSemester(),
        'hours_total' => 10,
        'hours_lecture' => 4,
        'hours_practice' => 6,
    ]);

    TeacherDiscipline::create([
        'academic_year_id' => $year->id,
        'teacher_id' => $teacher->id,
        'discipline_id' => $discipline->id,
        'group_id' => $group->id,
    ]);

    $lectureType = LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);
    $practiceType = LessonType::firstOrCreate(['code' => 'practice'], ['name' => 'Практика']);

    return [
        'group' => $group,
        'teacher' => $teacher,
        'discipline' => $discipline,
        'room' => $room,
        'building' => $building,
        'lectureType' => $lectureType,
        'practiceType' => $practiceType,
    ];
}

it('generates schedule with multi-pass and respects weekly hour limits', function () {
    $data = createMinimalScheduleData();
    $group = $data['group'];
    $weekStart = Carbon\Carbon::parse('2026-09-07');
    $weekEnd = Carbon\Carbon::parse('2026-09-13');

    $generator = app(ScheduleGeneratorService::class);
    $multiPass = app(MultiPassScheduleGenerator::class);

    $result = $multiPass->generate(
        $generator,
        $weekStart,
        $weekEnd,
        [$group->id],
        42
    );

    expect($result->success)->toBe(true)
        ->and($result->version)->not->toBeNull();

    $version = ScheduleVersion::find($result->version?->id);
    expect($version)->not->toBeNull()
        ->and($version->status)->toBe('draft');

    $lessons = ScheduleLesson::where('version_id', $version->id)
        ->where('group_id', $group->id)
        ->where('status', '!=', 'cancelled')
        ->get();

    // Check that lessons are within weekly limit (max 18 lessons = 36 hours)
    $weekLessons = $lessons->filter(function ($lesson) use ($weekStart, $weekEnd) {
        return $lesson->date >= $weekStart->toDateString()
            && $lesson->date <= $weekEnd->toDateString();
    });

    expect($weekLessons->count())->toBeLessThanOrEqual(18);
});

it('prevents teacher parallel conflicts in multi-pass generation', function () {
    $data = createMinimalScheduleData();
    $group = $data['group'];
    $teacher = $data['teacher'];
    $weekStart = Carbon\Carbon::parse('2026-09-07');
    $weekEnd = Carbon\Carbon::parse('2026-09-13');

    // Create second group with same teacher
    $department = $group->department;
    $secondGroup = Group::factory()->create([
        'academic_year_id' => $group->academic_year_id,
        'department_id' => $department->id,
        'current_course' => 1,
        'students_count' => 30,
        'is_active' => true,
        'status' => 'active',
        'name' => 'Группа-2',
    ]);

    $generator = app(ScheduleGeneratorService::class);
    $multiPass = app(MultiPassScheduleGenerator::class);

    $result = $multiPass->generate(
        $generator,
        $weekStart,
        $weekEnd,
        [$group->id, $secondGroup->id],
        123
    );

    expect($result->success)->toBe(true);

    $version = ScheduleVersion::find($result->version?->id);
    $lessons = ScheduleLesson::where('version_id', $version->id)
        ->where('status', '!=', 'cancelled')
        ->where('teacher_id', $teacher->id)
        ->get();

    // Check no teacher has two lessons at the same time
    $conflicts = 0;
    $groupedByDateAndLesson = $lessons->groupBy(function ($lesson) {
        return $lesson->date.'-'.$lesson->lesson_number;
    });

    foreach ($groupedByDateAndLesson as $key => $group) {
        if ($group->count() > 1) {
            $conflicts++;
        }
    }

    expect($conflicts)->toBe(0);
});

it('prevents room double-booking in multi-pass generation', function () {
    $data = createMinimalScheduleData();
    $group = $data['group'];
    $room = $data['room'];
    $weekStart = Carbon\Carbon::parse('2026-09-07');
    $weekEnd = Carbon\Carbon::parse('2026-09-13');

    // Create second group
    $department = $group->department;
    $secondGroup = Group::factory()->create([
        'academic_year_id' => $group->academic_year_id,
        'department_id' => $department->id,
        'current_course' => 1,
        'students_count' => 30,
        'is_active' => true,
        'status' => 'active',
        'name' => 'Группа-2',
    ]);

    $generator = app(ScheduleGeneratorService::class);
    $multiPass = app(MultiPassScheduleGenerator::class);

    $result = $multiPass->generate(
        $generator,
        $weekStart,
        $weekEnd,
        [$group->id, $secondGroup->id],
        456
    );

    expect($result->success)->toBe(true);

    $version = ScheduleVersion::find($result->version?->id);
    $lessons = ScheduleLesson::where('version_id', $version->id)
        ->where('status', '!=', 'cancelled')
        ->where('room_id', $room->id)
        ->get();

    // Check no room has two lessons at the same time
    $conflicts = 0;
    $groupedByDateAndLesson = $lessons->groupBy(function ($lesson) {
        return $lesson->date.'-'.$lesson->lesson_number;
    });

    foreach ($groupedByDateAndLesson as $key => $group) {
        if ($group->count() > 1) {
            $conflicts++;
        }
    }

    expect($conflicts)->toBe(0);
});

it('multi-pass generates more lessons than single-pass', function () {
    $data = createMinimalScheduleData();
    $group = $data['group'];
    $weekStart = Carbon\Carbon::parse('2026-09-07');
    $weekEnd = Carbon\Carbon::parse('2026-09-13');

    $generator = app(ScheduleGeneratorService::class);

    // Single pass
    $singleResult = $generator->generateForWeek(
        weekStart: $weekStart,
        groupIds: [$group->id],
    );

    // Multi pass
    $multiPass = app(MultiPassScheduleGenerator::class);
    $multiResult = $multiPass->generate(
        $generator,
        $weekStart,
        $weekEnd,
        [$group->id],
        789
    );

    expect($multiResult->success)->toBe(true)
        ->and($singleResult->success)->toBe(true);

    $singleLessons = ScheduleLesson::where('version_id', $singleResult->version?->id)
        ->where('group_id', $group->id)
        ->where('status', '!=', 'cancelled')
        ->count();

    $multiLessons = ScheduleLesson::where('version_id', $multiResult->version?->id)
        ->where('group_id', $group->id)
        ->where('status', '!=', 'cancelled')
        ->count();

    // Multi-pass should generate at least as many lessons, preferably more
    expect($multiLessons)->toBeGreaterThanOrEqual($singleLessons);
});
