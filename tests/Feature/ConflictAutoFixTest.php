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
use App\Models\SchedulingRule;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Services\Schedule\ConflictCheckerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Стенд с двумя кабинетами и группой — для проверок автоисправления.
 */
function autofixFixture(): array
{
    $department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $year = AcademicYear::factory()->current()->create();

    $building = Building::create(['name' => 'Корпус', 'short_name' => 'К', 'is_active' => true]);
    $roomType = RoomType::create(['name' => 'Аудитория']);

    $makeRoom = fn (string $number, int $capacity) => Room::create([
        'building_id' => $building->id, 'room_type_id' => $roomType->id,
        'number' => $number, 'capacity' => $capacity,
        'is_active' => true, 'is_available_for_booking' => true,
    ]);

    $smallRoom = $makeRoom('101', 10);
    $bigRoom = $makeRoom('102', 60);

    $group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $department->id,
        'academic_year_id' => $year->id,
        'current_course' => 1,
        'students_count' => 30,
        'is_active' => true,
        'status' => 'active',
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);
    $teacher = Teacher::create([
        'department_id' => $department->id, 'position_id' => $position->id,
        'last_name' => 'Сидоров', 'first_name' => 'Семён', 'short_name' => 'Сидоров С.С.',
        'is_active' => true,
    ]);

    $plan = CurriculumPlan::create([
        'name' => 'План', 'academic_year_id' => $year->id,
        'specialty_id' => $specialty->id, 'group_id' => $group->id,
    ]);

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id, 'name' => 'История',
    ]);

    $lessonType = LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);

    $version = ScheduleVersion::create([
        'name' => 'Версия', 'status' => 'draft', 'academic_year_id' => $year->id,
        'date_from' => '2026-09-07', 'date_to' => '2026-09-13',
    ]);

    return compact(
        'group', 'teacher', 'discipline', 'lessonType', 'version',
        'building', 'smallRoom', 'bigRoom', 'roomType'
    );
}

/** Создаёт урок в указанной аудитории на заданной паре. */
function autofixLesson(array $f, int $roomId, int $lessonNumber = 1, string $date = '2026-09-07'): ScheduleLesson
{
    return ScheduleLesson::create([
        'version_id' => $f['version']->id,
        'date' => $date,
        'lesson_number' => $lessonNumber,
        'shift' => 1,
        'group_id' => $f['group']->id,
        'discipline_id' => $f['discipline']->id,
        'lesson_type_id' => $f['lessonType']->id,
        'teacher_id' => $f['teacher']->id,
        'room_id' => $roomId,
        'building_id' => $f['building']->id,
        'status' => 'active',
    ]);
}

it('autofixes room capacity by moving the lesson to a bigger room', function () {
    SchedulingRule::create(['key' => 'distance_fallback', 'scope' => 'global', 'is_enabled' => false]);
    $f = autofixFixture();
    $lesson = autofixLesson($f, $f['smallRoom']->id);

    $result = app(ConflictCheckerService::class)->autoFix($f['version']->id);

    expect($result['fixed'])->toBeGreaterThan(0)
        ->and((int) $lesson->fresh()->room_id)->toBe((int) $f['bigRoom']->id);
});

it('autofixes a group window by pulling the lesson into the free slot', function () {
    $f = autofixFixture();

    // Пары 1 и 3 у группы — между ними «окно» на 2-й паре.
    autofixLesson($f, $f['bigRoom']->id, 1);
    $orphan = autofixLesson($f, $f['bigRoom']->id, 3);

    $service = app(ConflictCheckerService::class);

    $before = collect($service->checkVersion($f['version']->id))
        ->where('conflict_type', 'group_window');
    expect($before)->not->toBeEmpty();

    $service->autoFix($f['version']->id);

    // Изолированная пара сдвинулась на 2-ю, окно закрылось.
    expect((int) $orphan->fresh()->lesson_number)->toBe(2)
        ->and(collect($service->checkVersion($f['version']->id))->where('conflict_type', 'group_window'))->toBeEmpty();
});

it('resolves every reported conflict type after a full autofix pass', function () {
    $f = autofixFixture();
    autofixLesson($f, $f['smallRoom']->id);

    $service = app(ConflictCheckerService::class);
    $before = count($service->checkVersion($f['version']->id));

    expect($before)->toBeGreaterThan(0);

    $result = $service->autoFix($f['version']->id);
    $after = count($service->checkVersion($f['version']->id));

    expect($result)->toHaveKeys(['fixed', 'skipped', 'message', 'details'])
        ->and($result['fixed'] + $result['skipped'])->toBe($before)
        ->and($after)->toBeLessThan($before);
});
