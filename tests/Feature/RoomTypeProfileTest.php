<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\Department;
use App\Models\Group;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\ScheduleGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Минимальный стенд: корпус с двумя кабинетами разных типов, группа, преподаватель.
 */
function roomProfileFixture(): array
{
    $department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $year = AcademicYear::factory()->current()->create();

    $building = Building::create([
        'name' => 'Учебный корпус',
        'short_name' => 'УК',
        'is_active' => true,
    ]);

    $computerType = RoomType::create(['name' => 'Компьютерный класс']);
    $plainType = RoomType::create(['name' => 'Учебная аудитория']);

    $computerRoom = Room::create([
        'building_id' => $building->id,
        'room_type_id' => $computerType->id,
        'number' => '201',
        'capacity' => 40,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);

    $plainRoom = Room::create([
        'building_id' => $building->id,
        'room_type_id' => $plainType->id,
        'number' => '202',
        'capacity' => 40,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);

    $group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $department->id,
        'academic_year_id' => $year->id,
        'current_course' => 1,
        'students_count' => 25,
        'is_active' => true,
        'status' => 'active',
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);
    $teacher = Teacher::create([
        'department_id' => $department->id,
        'position_id' => $position->id,
        'last_name' => 'Сидоров',
        'first_name' => 'Семён',
        'middle_name' => 'Сергеевич',
        'short_name' => 'Сидоров С.С.',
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

    $lessonType = LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);

    return compact(
        'group', 'teacher', 'year', 'building', 'lessonType', 'plan',
        'computerRoom', 'plainRoom', 'computerType', 'plainType'
    );
}

/** Вызывает приватный метод генератора подбора аудитории. */
function callPickRoom(ScheduleGeneratorService $generator, string $method, array $args): ?Room
{
    $ref = new ReflectionMethod($generator, $method);
    $ref->setAccessible(true);

    return $ref->invokeArgs($generator, $args);
}

it('picks only a room of the required type', function () {
    $f = roomProfileFixture();
    $discipline = new CurriculumDiscipline(['required_room_type_id' => $f['computerType']->id]);

    $room = callPickRoom(app(ScheduleGeneratorService::class), 'pickRoomForLesson', [
        $f['building']->id, 25, $discipline, Carbon\Carbon::parse('2026-09-07'), 1, null, 'lecture', [],
    ]);

    expect($room?->id)->toBe($f['computerRoom']->id);
});

it('returns null when no room of the required type is free', function () {
    $f = roomProfileFixture();
    $f['computerRoom']->delete();

    $discipline = new CurriculumDiscipline(['required_room_type_id' => $f['computerType']->id]);

    $room = callPickRoom(app(ScheduleGeneratorService::class), 'pickRoomForLesson', [
        $f['building']->id, 25, $discipline, Carbon\Carbon::parse('2026-09-07'), 1, null, 'lecture', [],
    ]);

    expect($room)->toBeNull();
});

it('ignores the room type profile when the discipline has none', function () {
    $f = roomProfileFixture();
    $discipline = new CurriculumDiscipline;

    $room = callPickRoom(app(ScheduleGeneratorService::class), 'pickRoomForLesson', [
        $f['building']->id, 25, $discipline, Carbon\Carbon::parse('2026-09-07'), 1, null, 'lecture', [],
    ]);

    expect($room)->not->toBeNull()
        ->and($room->room_type_id)->toBeIn([$f['computerType']->id, $f['plainType']->id]);
});

it('applies the room type profile in the fallback picker too', function () {
    $f = roomProfileFixture();
    $discipline = new CurriculumDiscipline(['required_room_type_id' => $f['computerType']->id]);

    $room = callPickRoom(app(ScheduleGeneratorService::class), 'pickRoomForLessonFallback', [
        25, $discipline, Carbon\Carbon::parse('2026-09-07'), 1, null, 'lecture', [$f['building']->id], [],
    ]);

    expect($room?->id)->toBe($f['computerRoom']->id);
});

it('flags a room_type_mismatch conflict when the lesson room type is wrong', function () {
    $f = roomProfileFixture();

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $f['plan']->id,
        'name' => 'Информатика',
        'required_room_type_id' => $f['computerType']->id,
    ]);

    $version = ScheduleVersion::create([
        'name' => 'Версия',
        'status' => 'draft',
        'academic_year_id' => $f['year']->id,
        'date_from' => '2026-09-07',
        'date_to' => '2026-09-13',
    ]);

    ScheduleLesson::create([
        'version_id' => $version->id,
        'date' => '2026-09-07',
        'lesson_number' => 1,
        'shift' => 1,
        'group_id' => $f['group']->id,
        'discipline_id' => $discipline->id,
        'lesson_type_id' => $f['lessonType']->id,
        'teacher_id' => $f['teacher']->id,
        'room_id' => $f['plainRoom']->id,
        'building_id' => $f['building']->id,
        'status' => 'active',
    ]);

    $conflicts = collect(app(ConflictCheckerService::class)->checkVersion($version->id));
    $mismatch = $conflicts->firstWhere('conflict_type', 'room_type_mismatch');

    expect($mismatch)->not->toBeNull()
        ->and($mismatch['severity'])->toBe('error')
        ->and((int) $mismatch['room_id'])->toBe((int) $f['plainRoom']->id);
});

it('does not flag room_type_mismatch when the room matches', function () {
    $f = roomProfileFixture();

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $f['plan']->id,
        'name' => 'Информатика',
        'required_room_type_id' => $f['computerType']->id,
    ]);

    $version = ScheduleVersion::create([
        'name' => 'Версия',
        'status' => 'draft',
        'academic_year_id' => $f['year']->id,
        'date_from' => '2026-09-07',
        'date_to' => '2026-09-13',
    ]);

    ScheduleLesson::create([
        'version_id' => $version->id,
        'date' => '2026-09-07',
        'lesson_number' => 1,
        'shift' => 1,
        'group_id' => $f['group']->id,
        'discipline_id' => $discipline->id,
        'lesson_type_id' => $f['lessonType']->id,
        'teacher_id' => $f['teacher']->id,
        'room_id' => $f['computerRoom']->id,
        'building_id' => $f['building']->id,
        'status' => 'active',
    ]);

    $conflicts = collect(app(ConflictCheckerService::class)->checkVersion($version->id));

    expect($conflicts->where('conflict_type', 'room_type_mismatch'))->toBeEmpty();
});

it('does not flag a mismatch when the discipline has no required room type', function () {
    $f = roomProfileFixture();

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $f['plan']->id,
        'name' => 'История',
    ]);

    $version = ScheduleVersion::create([
        'name' => 'Версия',
        'status' => 'draft',
        'academic_year_id' => $f['year']->id,
        'date_from' => '2026-09-07',
        'date_to' => '2026-09-13',
    ]);

    ScheduleLesson::create([
        'version_id' => $version->id,
        'date' => '2026-09-07',
        'lesson_number' => 1,
        'shift' => 1,
        'group_id' => $f['group']->id,
        'discipline_id' => $discipline->id,
        'lesson_type_id' => $f['lessonType']->id,
        'teacher_id' => $f['teacher']->id,
        'room_id' => $f['plainRoom']->id,
        'building_id' => $f['building']->id,
        'status' => 'active',
    ]);

    $conflicts = collect(app(ConflictCheckerService::class)->checkVersion($version->id));

    expect($conflicts->where('conflict_type', 'room_type_mismatch'))->toBeEmpty();
});

it('autofixes a room_type_mismatch into a room of the required type', function () {
    $f = roomProfileFixture();

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $f['plan']->id,
        'name' => 'Информатика',
        'required_room_type_id' => $f['computerType']->id,
    ]);

    $version = ScheduleVersion::create([
        'name' => 'Версия',
        'status' => 'draft',
        'academic_year_id' => $f['year']->id,
        'date_from' => '2026-09-07',
        'date_to' => '2026-09-13',
    ]);

    $lesson = ScheduleLesson::create([
        'version_id' => $version->id,
        'date' => '2026-09-07',
        'lesson_number' => 1,
        'shift' => 1,
        'group_id' => $f['group']->id,
        'discipline_id' => $discipline->id,
        'lesson_type_id' => $f['lessonType']->id,
        'teacher_id' => $f['teacher']->id,
        'room_id' => $f['plainRoom']->id,
        'building_id' => $f['building']->id,
        'status' => 'active',
    ]);

    app(ConflictCheckerService::class)->autoFix($version->id);

    expect((int) $lesson->fresh()->room_id)->toBe((int) $f['computerRoom']->id);
});
